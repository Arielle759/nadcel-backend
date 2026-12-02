<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Channel;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Statistiques d'activité du tableau de bord gérant.
 *
 * Seules les prestations réellement réalisées (statut "completed") sont comptées.
 * Les agrégations sont faites en PHP plutôt qu'en SQL pour rester identiques
 * sur PostgreSQL (production) et SQLite (tests) : le volume d'un salon reste faible.
 */
class ManagerActivityStatsService
{
    /** Fenêtres glissantes : comparer 30 jours complets à 30 jours complets reste équitable. */
    public const PERIODS = [
        'month'   => 30,
        'quarter' => 90,
        'year'    => 365,
    ];

    /** Nombre minimal de mois d'historique avant d'afficher une prévision. */
    public const FORECAST_MIN_MONTHS = 3;

    private const TOP_SERVICES_LIMIT = 5;

    /**
     * @param  Collection<int, int>  $salonIds  Salons du gérant connecté (jamais fournis par le client)
     * @return array<string, mixed>
     */
    public function build(Collection $salonIds, string $period, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $days = self::PERIODS[$period];

        $end = $now->copy();
        $start = $now->copy()->subDays($days);
        $previousStart = $start->copy()->subDays($days);

        // Douze mois complets + le mois en cours, pour le graphique et la prévision.
        $historyStart = $now->copy()->startOfMonth()->subMonths(12);
        $loadFrom = $previousStart->lt($historyStart) ? $previousStart : $historyStart;

        $appointments = Appointment::query()
            ->whereIn('salon_id', $salonIds)
            ->where('status', 'completed')
            ->whereBetween('scheduled_at', [$loadFrom, $end])
            ->with(['service:id,catalog_service_id', 'employee:id,name', 'client:id,name,phone,gender,birth_date', 'payments' => fn ($q) => $q->where('status', Payment::VALID)->with('method:id,code,name')])
            ->get(['id', 'client_id', 'client_name', 'client_phone', 'channel_id', 'service_id', 'employee_id', 'scheduled_at', 'price', 'amount_paid']);

        $current = $appointments->filter(fn (Appointment $a) => $a->scheduled_at->between($start, $end));
        $previous = $appointments->filter(
            fn (Appointment $a) => $a->scheduled_at->gte($previousStart) && $a->scheduled_at->lt($start)
        );

        $topServices = $this->topServices($current, $previous);
        $monthly = $this->monthly($appointments, $historyStart, $now, array_column($topServices, 'service_id'));

        return [
            'period' => [
                'key'   => $period,
                'days'  => $days,
                'start' => $start->toIso8601String(),
                'end'   => $end->toIso8601String(),
            ],
            'totals' => [
                'completed'          => $current->count(),
                'revenue'            => round((float) $this->revenue($current), 2),
                'previous_completed' => $previous->count(),
                'previous_revenue'   => round((float) $this->revenue($previous), 2),
                'trend'              => $this->trend($current->count(), $previous->count()),
            ],
            'top_services' => $topServices,
            'monthly'      => $monthly,
            'busy_slots'   => $this->busySlots($current),
            'employees'    => $this->employees($current),
            'loyalty'      => $this->loyalty($current),
            'top_clients'  => $this->topClients($current),
            'payment_methods' => $this->paymentMethods($current),
            'sources'      => $this->sources($current),
            'audience'     => $this->audience($current, $now),
            'forecast'     => $this->forecast($monthly, $now),
        ];
    }

    /**
     * @param  Collection<int, Appointment>  $current
     * @param  Collection<int, Appointment>  $previous
     * @return list<array<string, mixed>>
     */
    private function topServices(Collection $current, Collection $previous): array
    {
        $total = $current->count();
        $previousCounts = $previous->countBy('service_id');

        return $current
            ->groupBy('service_id')
            ->map(function (Collection $group, $serviceId) use ($total, $previousCounts) {
                $count = $group->count();
                $previousCount = (int) ($previousCounts[$serviceId] ?? 0);

                return [
                    'service_id'     => (int) $serviceId,
                    'name'           => $group->first()->service?->name ?? 'Service supprimé',
                    'count'          => $count,
                    'share'          => $total > 0 ? round($count / $total * 100, 1) : 0.0,
                    'revenue'        => round((float) $this->revenue($group), 2),
                    'previous_count' => $previousCount,
                    'trend'          => $this->trend($count, $previousCount),
                ];
            })
            ->sortByDesc('count')
            ->take(self::TOP_SERVICES_LIMIT)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @param  list<int>  $topServiceIds
     * @return list<array<string, mixed>>
     */
    private function monthly(Collection $appointments, Carbon $historyStart, Carbon $now, array $topServiceIds): array
    {
        $byMonth = $appointments
            ->filter(fn (Appointment $a) => $a->scheduled_at->gte($historyStart))
            ->groupBy(fn (Appointment $a) => $a->scheduled_at->format('Y-m'));

        $months = [];
        $cursor = $historyStart->copy();

        while ($cursor->lte($now)) {
            $key = $cursor->format('Y-m');
            /** @var Collection<int, Appointment> $group */
            $group = $byMonth->get($key, collect());

            $byService = [];
            foreach ($topServiceIds as $serviceId) {
                $byService[(string) $serviceId] = $group->where('service_id', $serviceId)->count();
            }

            $months[] = [
                'month'      => $key,
                'total'      => $group->count(),
                'revenue'    => round((float) $this->revenue($group), 2),
                'by_service' => $byService,
                'is_partial' => $key === $now->format('Y-m'),
            ];

            $cursor->addMonth();
        }

        return $months;
    }

    /**
     * Affluence par jour de la semaine (1 = lundi … 7 = dimanche) et moment de la journée.
     *
     * @param  Collection<int, Appointment>  $current
     * @return list<array<string, mixed>>
     */
    private function busySlots(Collection $current): array
    {
        $counts = $current->countBy(
            fn (Appointment $a) => $a->scheduled_at->dayOfWeekIso.'|'.$this->dayPart($a->scheduled_at)
        );

        $slots = [];
        foreach (range(1, 7) as $day) {
            foreach (['matin', 'apres_midi', 'soir'] as $part) {
                $slots[] = [
                    'day'   => $day,
                    'part'  => $part,
                    'count' => (int) ($counts["{$day}|{$part}"] ?? 0),
                ];
            }
        }

        return $slots;
    }

    private function dayPart(Carbon $moment): string
    {
        return match (true) {
            $moment->hour < 12 => 'matin',
            $moment->hour < 17 => 'apres_midi',
            default            => 'soir',
        };
    }

    /**
     * @param  Collection<int, Appointment>  $current
     * @return list<array<string, mixed>>
     */
    private function employees(Collection $current): array
    {
        return $current
            ->whereNotNull('employee_id')
            ->groupBy('employee_id')
            ->map(fn (Collection $group, $employeeId) => [
                'employee_id' => (int) $employeeId,
                'name'        => $group->first()->employee?->name ?? 'Employé retiré',
                'count'       => $group->count(),
                'revenue'     => round((float) $this->revenue($group), 2),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Appointment>  $current
     * @return array<string, int|float>
     */
    private function loyalty(Collection $current): array
    {
        // Une cliente est reconnue par son compte, ou à défaut par son téléphone
        // quand le rendez-vous a été saisi par le salon.
        $visitsByClient = $current
            ->map(fn (Appointment $a) => $a->client_id
                ? 'u'.$a->client_id
                : ($a->client_phone ? 'p'.preg_replace('/\D+/', '', $a->client_phone) : null))
            ->filter()
            ->countBy();
        $clients = $visitsByClient->count();
        $returning = $visitsByClient->filter(fn (int $visits) => $visits >= 2)->count();

        return [
            'clients'   => $clients,
            'returning' => $returning,
            'rate'      => $clients > 0 ? round($returning / $clients * 100, 1) : 0.0,
        ];
    }

    /**
     * Clientes les plus fidèles de la période (« cliente du mois » sur 30 jours,
     * « de l'année » sur 12 mois) : nombre de visites, puis montant dépensé.
     * Même identification que loyalty() : le compte, ou à défaut le téléphone.
     *
     * @param  Collection<int, Appointment>  $current
     * @return list<array<string, mixed>>
     */
    private function topClients(Collection $current, int $limit = 5): array
    {
        return $current
            ->groupBy(fn (Appointment $a) => $a->client_id
                ? 'u'.$a->client_id
                : ($a->client_phone ? 'p'.preg_replace('/\D+/', '', $a->client_phone) : ''))
            ->forget('')
            ->map(function (Collection $visits) {
                $latest = $visits->sortByDesc('scheduled_at')->first();

                return [
                    'name'       => $latest->client?->name ?? $latest->client_name ?? 'Client',
                    'phone'      => $latest->client?->phone ?? $latest->client_phone,
                    'has_account' => $latest->client_id !== null,
                    'visits'     => $visits->count(),
                    'spent'      => round((float) $this->revenue($visits), 2),
                    'last_visit' => $latest->scheduled_at->toIso8601String(),
                ];
            })
            ->sort(fn (array $a, array $b) => [$b['visits'], $b['spent']] <=> [$a['visits'], $a['spent']])
            ->take($limit)
            ->values()
            ->all();
    }

    /** Tranches d'âge affichées au gérant : [libellé, âge minimum, âge maximum]. */
    private const AGE_GROUPS = [
        ['Moins de 18 ans', 0, 17],
        ['18-24 ans', 18, 24],
        ['25-34 ans', 25, 34],
        ['35-44 ans', 35, 44],
        ['45-54 ans', 45, 54],
        ['55 ans et plus', 55, 200],
    ];

    /**
     * Profil de la clientèle sur la période : répartition par sexe et par tranche
     * d'âge des clientes ayant un compte, avec la prestation la plus demandée par
     * chaque groupe. Ces deux informations sont facultatives à l'inscription :
     * les clientes qui ne les ont pas données et celles reçues sans compte
     * (WhatsApp, téléphone, sur place) sont comptées à part, « non précisé ».
     * Aucune donnée individuelle n'est renvoyée, seulement des totaux.
     *
     * @param  Collection<int, Appointment>  $current
     * @return array<string, mixed>
     */
    private function audience(Collection $current, Carbon $now): array
    {
        $withAccount = $current->whereNotNull('client_id');
        $clients = $withAccount->pluck('client')->filter()->unique('id');

        $group = function (string $label, Collection $ids) use ($withAccount): array {
            $visits = $withAccount->whereIn('client_id', $ids);
            $top = $visits->groupBy('service_id')->sortByDesc(fn (Collection $g) => $g->count())->first();

            return [
                'label'       => $label,
                'clients'     => $ids->count(),
                'visits'      => $visits->count(),
                'top_service' => $top?->first()->service?->name,
            ];
        };

        $byGender = collect(['femme' => 'Femmes', 'homme' => 'Hommes'])
            ->map(fn (string $label, string $code) => $group($label, $clients->where('gender', $code)->pluck('id')))
            ->values();

        $ages = $clients->filter(fn ($c) => $c->birth_date !== null)
            ->mapWithKeys(fn ($c) => [$c->id => (int) floor($c->birth_date->diffInYears($now, true))]);
        $byAge = collect(self::AGE_GROUPS)
            ->map(fn (array $g) => $group($g[0], $ages->filter(fn ($age) => $age >= $g[1] && $age <= $g[2])->keys()))
            ->filter(fn (array $row) => $row['clients'] > 0)
            ->values();

        $withoutAccount = $current->whereNull('client_id')
            ->map(fn (Appointment $a) => $a->client_phone ? preg_replace('/\D+/', '', $a->client_phone) : 'a'.$a->id)
            ->unique()->count();

        return [
            'clients'            => $clients->count(),
            'gender'             => $byGender->all(),
            'gender_unknown'     => $clients->whereNotIn('gender', ['femme', 'homme'])->count(),
            'age_groups'         => $byAge->all(),
            'age_unknown'        => $clients->count() - $ages->count(),
            'average_age'        => $ages->isNotEmpty() ? (int) round($ages->avg()) : null,
            'clients_without_account' => $withoutAccount,
        ];
    }

    /**
     * Répartition des prestations réalisées par canal de réservation.
     *
     * @param  Collection<int, Appointment>  $current
     * @return list<array{source: string, count: int, share: float}>
     */
    private function sources(Collection $current): array
    {
        $total = $current->count();

        return Channel::orderBy('id')->get()
            ->map(function (Channel $channel) use ($current, $total) {
                $count = $current->where('channel_id', $channel->id)->count();
                return [
                    'source' => $channel->code,
                    'label'  => $channel->name,
                    'count'  => $count,
                    'share'  => $total > 0 ? round($count / $total * 100, 1) : 0.0,
                ];
            })
            ->filter(fn (array $row) => $row['count'] > 0)
            ->values()
            ->all();
    }

    /**
     * Prévision du nombre de prestations du mois prochain, par une règle explicable :
     * - avec un historique de 12 mois : même mois l'an dernier × tendance des 3 derniers mois
     *   (3 derniers mois de cette année ÷ les 3 mêmes mois l'an dernier) ;
     * - sinon : moyenne des 3 derniers mois complets.
     * Aucune prévision sans au moins 3 mois complets ayant de l'activité.
     *
     * @param  list<array<string, mixed>>  $monthly
     * @return array<string, mixed>
     */
    private function forecast(array $monthly, Carbon $now): array
    {
        $complete = array_values(array_filter($monthly, fn (array $m) => ! $m['is_partial']));
        $active = array_filter($complete, fn (array $m) => $m['total'] > 0);
        $nextMonth = $now->copy()->startOfMonth()->addMonth()->format('Y-m');

        if (count($active) < self::FORECAST_MIN_MONTHS) {
            return [
                'month'    => $nextMonth,
                'expected' => null,
                'method'   => 'insufficient_data',
                'months_of_history' => count($active),
                'peak_month' => null,
            ];
        }

        $byKey = array_column($complete, 'total', 'month');
        $lastThree = array_slice($complete, -3);
        $recentSum = array_sum(array_column($lastThree, 'total'));

        $sameMonthLastYear = $byKey[$now->copy()->startOfMonth()->addMonth()->subYear()->format('Y-m')] ?? null;
        $lastYearSum = 0;
        foreach ($lastThree as $month) {
            $lastYearSum += $byKey[Carbon::createFromFormat('Y-m', $month['month'])->subYear()->format('Y-m')] ?? 0;
        }

        if ($sameMonthLastYear !== null && $sameMonthLastYear > 0 && $lastYearSum > 0) {
            $expected = (int) round($sameMonthLastYear * ($recentSum / $lastYearSum));
            $method = 'seasonal';
        } else {
            $expected = (int) round($recentSum / count($lastThree));
            $method = 'moving_average';
        }

        $peak = collect($complete)->sortByDesc('total')->first();

        return [
            'month'    => $nextMonth,
            'expected' => $expected,
            'method'   => $method,
            'months_of_history' => count($active),
            'peak_month' => $peak && $peak['total'] > 0 ? ['month' => $peak['month'], 'total' => $peak['total']] : null,
        ];
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     */
    private function revenue(Collection $appointments): float
    {
        return (float) $appointments->sum(fn (Appointment $a) => $a->collectedAmount());
    }

    /**
     * Répartition des encaissements par moyen de paiement (espèces, Wave, Orange Money).
     *
     * @param  Collection<int, Appointment>  $current
     * @return list<array<string, mixed>>
     */
    private function paymentMethods(Collection $current): array
    {
        // Un rendez-vous peut avoir plusieurs paiements : on additionne les
        // paiements valides de chaque mode.
        $payments = $current->flatMap(fn (Appointment $a) => $a->payments);
        $total = (float) $payments->sum('amount');

        return PaymentMethod::orderBy('id')->get()
            ->map(function (PaymentMethod $method) use ($payments, $total) {
                $group = $payments->where('payment_method_id', $method->id);
                $amount = (float) $group->sum('amount');

                return [
                    'method' => $method->code,
                    'label'  => $method->name,
                    'count'  => $group->pluck('appointment_id')->unique()->count(),
                    'amount' => round($amount, 2),
                    'share'  => $total > 0 ? round($amount / $total * 100, 1) : 0.0,
                ];
            })
            ->all();
    }

    private function trend(int $current, int $previous): ?float
    {
        if ($previous === 0) {
            return null; // Pas de base de comparaison : on n'affiche pas de pourcentage trompeur.
        }

        return round(($current - $previous) / $previous * 100, 1);
    }
}
