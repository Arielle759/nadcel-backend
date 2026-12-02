<?php

namespace App\Http\Controllers\Api;

use App\Mail\PartnerRequestApproved;
use App\Mail\PartnerRequestRejected;
use App\Models\Appointment;
use App\Models\Channel;
use App\Models\Review;
use App\Models\Salon;
use App\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Carbon;

class AdminController extends Controller
{
    // GET /admin/salons
    // Filtre facultatif par état : online, pending, suspended, rejected.
    public function allSalons(Request $request)
    {
        $validated = $request->validate([
            'status'   => 'sometimes|string|in:online,pending,suspended,rejected',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        $salons = Salon::with('manager:id,name,email')
            ->withCount('reviews')
            ->withAvg('reviews', 'rating')
            ->when($validated['status'] ?? null, function ($query, string $status) {
                match ($status) {
                    'online'    => $query->public(),
                    'suspended' => $query->where('is_verified', true)->where('is_active', false),
                    'pending'   => $query->where('is_verified', false)->where('is_active', true),
                    'rejected'  => $query->where('is_verified', false)->where('is_active', false),
                };
            })
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 50);

        return response()->json($salons);
    }

    // GET /admin/salons/pending
    // Les plus anciennes demandes d'abord : premier arrivé, premier traité.
    public function pendingSalons()
    {
        $salons = Salon::where('is_verified', false)
            ->where('is_active', true)
            ->with('manager:id,name,email')
            ->oldest()
            ->paginate(50);

        return response()->json($salons);
    }

    // Chaque action n'a de sens que depuis un état précis. Sans ce contrôle,
    // suspendre une demande en attente la ferait passer pour « refusée ».

    // PATCH /admin/salons/{salon}/verify (demande en attente ou refusée)
    public function verifySalon(Salon $salon)
    {
        if ($salon->is_verified) {
            return $this->invalidTransition('Ce salon est déjà validé.');
        }

        $salon->verify();

        // La validation de la demande fait du demandeur un gérant.
        $manager = $salon->manager;
        if ($manager && !$manager->hasRole('gerant')) {
            $manager->assignRole('gerant');
        }
        if ($manager) {
            Mail::to($manager->email)->send(new PartnerRequestApproved($salon));
        }

        return response()->json($salon);
    }

    // PATCH /admin/salons/{salon}/reject (demande en attente uniquement)
    public function rejectSalon(Salon $salon)
    {
        if ($salon->is_verified || !$salon->is_active) {
            return $this->invalidTransition('Seule une demande en attente peut être refusée.');
        }

        $salon->reject();

        if ($salon->manager) {
            Mail::to($salon->manager->email)->send(new PartnerRequestRejected($salon));
        }

        return response()->json($salon);
    }

    // PATCH /admin/salons/{salon}/suspend (salon en ligne uniquement)
    public function suspendSalon(Salon $salon)
    {
        if (!$salon->is_verified || !$salon->is_active) {
            return $this->invalidTransition('Seul un salon en ligne peut être suspendu.');
        }

        $salon->suspend();

        return response()->json($salon);
    }

    // PATCH /admin/salons/{salon}/reactivate (salon suspendu uniquement)
    public function reactivateSalon(Salon $salon)
    {
        if (!$salon->is_verified || $salon->is_active) {
            return $this->invalidTransition('Seul un salon suspendu peut être remis en ligne.');
        }

        $salon->reactivate();

        return response()->json($salon);
    }

    private function invalidTransition(string $message)
    {
        return response()->json(['message' => $message], 422);
    }

    // GET /admin/stats
    // Santé de la plateforme. Aucun montant : les salons encaissent eux-mêmes,
    // sur place ; la plateforme n'a pas à centraliser leur chiffre d'affaires.
    public function stats()
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth();
        $previousStart = $monthStart->copy()->subMonth();
        $sameDayLastMonth = $now->copy()->subMonthNoOverflow();
        $last30 = $now->copy()->subDays(30);

        $salons = [
            'total'     => Salon::count(),
            'online'    => Salon::public()->count(),
            'pending'   => Salon::where('is_verified', false)->where('is_active', true)->count(),
            'suspended' => Salon::where('is_verified', true)->where('is_active', false)->count(),
            'rejected'  => Salon::where('is_verified', false)->where('is_active', false)->count(),
        ];

        $clients = $this->usersWithRole('client')->count();
        $newClients = $this->usersWithRole('client')->where('created_at', '>=', $monthStart)->count();
        // Croissance des inscriptions, à date égale (même logique que les rendez-vous).
        $newClientsLastMonth = $this->usersWithRole('client')
            ->whereBetween('created_at', [$previousStart, $sameDayLastMonth])
            ->count();


        // Comparaison à date égale : du 1er au jour J ce mois-ci, contre la même
        // période le mois dernier (sinon un mois en cours paraît toujours en baisse).
        $thisMonth = Appointment::whereBetween('scheduled_at', [$monthStart, $now])->count();
        $lastMonthSamePeriod = Appointment::whereBetween('scheduled_at', [$previousStart, $sameDayLastMonth])->count();

        $recent = Appointment::where('scheduled_at', '>=', $last30)->where('scheduled_at', '<=', $now);
        $recentTotal = (clone $recent)->count();
        $recentCancelled = (clone $recent)->where('status', 'cancelled')->count();
        $channels = Channel::orderBy('id')->get();
        $recentOnline = (clone $recent)->whereIn('channel_id', $channels->where('is_online', true)->pluck('id'))->count();

        // Détail par canal (table channels), toujours dans le même ordre.
        $byChannel = (clone $recent)->reorder()->selectRaw('channel_id, COUNT(*) as total')->groupBy('channel_id')->pluck('total', 'channel_id');
        $sources = $channels->map(fn (Channel $channel) => [
            'source' => $channel->code,
            'label'  => $channel->name,
            'count'  => (int) ($byChannel[$channel->id] ?? 0),
            'share'  => $recentTotal > 0 ? round(($byChannel[$channel->id] ?? 0) / $recentTotal * 100, 1) : 0,
        ])->values()->all();

        return response()->json([
            'salons' => $salons,
            'users'  => [
                'clients'      => $clients,
                'new_clients'  => $newClients,
                'signup_trend' => $newClientsLastMonth > 0
                    ? round(($newClients - $newClientsLastMonth) / $newClientsLastMonth * 100, 1)
                    : null,
                'managers'     => $this->usersWithRole('gerant')->count(),
            ],
            'appointments' => [
                'total'                    => Appointment::count(),
                'this_month'               => $thisMonth,
                'last_month_same_period'   => $lastMonthSamePeriod,
                'trend'                    => $lastMonthSamePeriod > 0
                    ? round(($thisMonth - $lastMonthSamePeriod) / $lastMonthSamePeriod * 100, 1)
                    : null,
                'cancellation_rate'        => $recentTotal > 0 ? round($recentCancelled / $recentTotal * 100, 1) : null,
                'online_share'             => $recentTotal > 0 ? round($recentOnline / $recentTotal * 100, 1) : null,
                'sources'                  => $sources,
                'recent_total'             => $recentTotal,
            ],
            'to_review' => [
                'pending_salons' => $salons['pending'],
                'low_reviews'    => Review::where('rating', '<=', 2)->where('created_at', '>=', $last30)->count(),
            ],
            'monthly' => $this->monthly($now),
            'recent_appointments' => $this->recentAppointments(),
            'recent_signups'      => $this->recentSignups(),
            'cities'  => $this->cities(),
        ]);
    }

    // Derniers rendez-vous enregistrés sur la plateforme (en ligne ou saisis par un salon).
    private function recentAppointments(): array
    {
        return Appointment::with(['salon:id,name', 'service:id,catalog_service_id'])
            ->latest('created_at')
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (Appointment $a) => [
                'id'           => $a->id,
                'salon'        => $a->salon?->name,
                'service'      => $a->service?->name,
                'scheduled_at' => $a->scheduled_at,
                'price'        => (float) $a->price,
                'status'       => $a->status,
            ])
            ->all();
    }

    // Dernières inscriptions de clientes et de gérants (les administrateurs ne
    // sont pas listés). Nom, rôle et date seulement : le détail est dans Utilisateurs.
    private function recentSignups(): array
    {
        return User::with('roles:id,name')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['client', 'gerant']))
            ->latest('created_at')
            ->latest('id')
            ->limit(6)
            ->get(['id', 'name', 'created_at'])
            ->map(fn (User $u) => [
                'id'         => $u->id,
                'name'       => $u->name,
                'role'       => $u->roles->pluck('name')->contains('gerant') ? 'gerant' : 'client',
                'created_at' => $u->created_at,
            ])
            ->all();
    }

    // Répartition des salons en ligne par ville.
    private function cities(): array
    {
        $byCity = Salon::public()->selectRaw('city, COUNT(*) as total')->groupBy('city')->orderByDesc('total')->pluck('total', 'city');
        $total = $byCity->sum();

        return $byCity->map(fn ($count, $city) => [
            'city'  => $city,
            'count' => (int) $count,
            'share' => $total > 0 ? round($count / $total * 100, 1) : 0,
        ])->values()->all();
    }

    /** Rendez-vous (par date de passage) et nouvelles clientes, sur 12 mois complets + le mois en cours. */
    private function monthly(Carbon $now): array
    {
        $months = [];
        // Une requête COUNT par mois : portable (MySQL, SQLite) et indexable,
        // sans charger les lignes en mémoire.
        for ($offset = 12; $offset >= 0; $offset--) {
            $start = $now->copy()->startOfMonth()->subMonthsNoOverflow($offset);
            $end = $start->copy()->addMonth();
            $months[] = [
                'month'        => $start->format('Y-m'),
                'appointments' => Appointment::where('scheduled_at', '>=', $start)->where('scheduled_at', '<', $end)->count(),
                'new_clients'  => $this->usersWithRole('client')->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
                'new_salons'   => Salon::where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
                'cancelled'    => Appointment::where('status', 'cancelled')->where('scheduled_at', '>=', $start)->where('scheduled_at', '<', $end)->count(),
                'is_partial'   => $offset === 0,
            ];
        }

        return $months;
    }

    /** Équivalent de User::role(), sans exception si le rôle n'existe pas encore. */
    // GET /admin/users?search=&role=client|gerant|admin&page=
    public function users(Request $request)
    {
        $validated = $request->validate([
            'search' => 'sometimes|nullable|string|max:100',
            'role'   => 'sometimes|nullable|string|in:client,gerant,admin',
            'status' => 'sometimes|nullable|string|in:active,suspended',
        ]);

        $users = User::query()
            ->with('roles:id,name')
            ->withCount(['clientAppointments as appointments_count', 'salons as salons_count'])
            ->when($validated['search'] ?? null, function ($query, string $search) {
                $like = '%'.mb_strtolower(trim($search)).'%';
                $query->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]));
            })
            ->when($validated['role'] ?? null, fn ($query, string $role) => $query->whereHas('roles', fn ($q) => $q->where('name', $role)))
            ->when(($validated['status'] ?? null) === 'suspended', fn ($query) => $query->whereNotNull('suspended_at'))
            ->when(($validated['status'] ?? null) === 'active', fn ($query) => $query->whereNull('suspended_at'))
            ->latest()
            ->paginate(20, ['id', 'name', 'email', 'phone', 'created_at', 'suspended_at']);

        return response()->json($users);
    }

    // PATCH /admin/users/{user}/suspend : jamais un administrateur, ni soi-même.
    public function suspendUser(Request $request, User $user)
    {
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Vous ne pouvez pas suspendre votre propre compte.'], 422);
        }
        if ($user->hasRole('admin')) {
            return response()->json(['message' => 'Un compte administrateur ne peut pas être suspendu.'], 422);
        }

        $user->forceFill(['suspended_at' => now()])->save();

        return response()->json($this->userRow($user));
    }

    // PATCH /admin/users/{user}/reactivate
    public function reactivateUser(User $user)
    {
        $user->forceFill(['suspended_at' => null])->save();

        return response()->json($this->userRow($user));
    }

    private function userRow(User $user): User
    {
        return $user->load('roles:id,name')->loadCount(['clientAppointments as appointments_count', 'salons as salons_count']);
    }

    private function usersWithRole(string $role)
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', $role));
    }
}
