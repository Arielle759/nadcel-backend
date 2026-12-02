<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api;

Route::get('/health', function () {
    return response()->json(['status' => 'ok']);
});

Route::post('/auth/login', function (Request $request) {
    $credentials = $request->validate([
        'email' => 'required|email',
        'password' => 'required|string|max:1024',
    ]);

    $token = auth('api')->attempt($credentials);

    if (!$token) {
        return response()->json(['error' => 'Invalid credentials'], 401);
    }

    if (auth('api')->user()->suspended_at !== null) {
        auth('api')->logout();

        return response()->json(['message' => 'Ce compte a été suspendu. Contactez l\'équipe NADCEL.'], 403);
    }

    return response()->json([
        'token' => $token,
        'user' => auth('api')->user()->load('roles'),
    ]);
})->middleware('throttle:5,1');

// Déconnexion : le jeton courant est invalidé côté serveur (liste noire JWT),
// il ne peut plus servir même s'il a été copié avant la déconnexion.
Route::post('/auth/logout', function () {
    auth('api')->logout();

    return response()->json(['message' => 'Déconnexion réussie.']);
})->middleware('auth:api');

// Mot de passe oublié : lien par e-mail, valable 60 minutes, usage unique.
Route::post('/auth/forgot-password', [Api\PasswordResetController::class, 'forgot'])->middleware('throttle:5,1');
Route::post('/auth/reset-password', [Api\PasswordResetController::class, 'reset'])->middleware('throttle:10,1');

Route::post('/auth/register', function (Request $request) {
    $validated = $request->validate([
        'name'     => 'required|string|max:255',
        'email'    => 'required|email|unique:users,email',
        'password' => 'required|string|min:12|max:72',
        // Toute inscription crée un compte client. Le rôle gérant s'obtient
        // uniquement quand l'administrateur valide une demande de partenariat.
        'role'     => 'sometimes|string|in:client',
        // Facultatifs : statistiques de fréquentation (femmes / hommes, âge).
        'gender'     => 'sometimes|nullable|string|in:femme,homme',
        'birth_date' => 'sometimes|nullable|date|before:today|after:1900-01-01',
    ]);

    return \Illuminate\Support\Facades\DB::transaction(function () use ($validated) {
    $user = User::create([
        'name'     => $validated['name'],
        'email'    => $validated['email'],
        'password' => Hash::make($validated['password']),
        'gender'     => $validated['gender'] ?? null,
        'birth_date' => $validated['birth_date'] ?? null,
    ]);

    $user->assignRole('client');

    $token = auth('api')->login($user);

    return response()->json([
        'token' => $token,
        'user'  => $user->load('roles'),
    ], 201);
    });
})->middleware('throttle:10,1');

// Routes publiques (lecture seule uniquement)
Route::get('/salons', [Api\SalonController::class, 'index']);
Route::get('/salons/{salon}/availability', [Api\AvailabilityController::class, 'month'])->middleware('throttle:60,1');
Route::get('/salons/{salon}/availability/{date}', [Api\AvailabilityController::class, 'day'])->middleware('throttle:60,1');
Route::get('/salons/{salon}', [Api\SalonController::class, 'show']);
// Avis mis en avant sur l'accueil (vrais avis uniquement, prénom et initiale).
Route::get('/reviews/highlights', [Api\ReviewController::class, 'highlights'])->middleware('throttle:60,1');
// Avis d'un salon sur sa page publique (prénom et initiale uniquement).
Route::get('/salons/{salon}/reviews', [Api\ReviewController::class, 'forSalon'])->middleware('throttle:60,1');
Route::get('/services', [Api\ServiceController::class, 'index']);
Route::get('/categories', Api\CategoryController::class)->middleware('throttle:120,1');
// Suggestions pendant la saisie dans la recherche (salons, services, lieux).
Route::get('/search/suggestions', Api\SearchSuggestionController::class)->middleware('throttle:120,1');
Route::get('/services/{service}', [Api\ServiceController::class, 'show']);

// Routes protégées
Route::middleware(['auth:api', 'active'])->group(function () {
    // Demande de partenariat : limitée pour éviter les créations de salons en masse.
    Route::post('salons', [Api\SalonController::class, 'store'])->middleware('throttle:10,60');
    Route::get('my-salons', [Api\SalonController::class, 'mine']);

    // Mon profil : nom, téléphone et mot de passe de l'utilisateur connecté.
    Route::get('profile', [Api\ProfileController::class, 'show']);
    Route::patch('profile', [Api\ProfileController::class, 'update'])->middleware('throttle:20,1');
    Route::put('profile/password', [Api\ProfileController::class, 'updatePassword'])->middleware('throttle:5,1');
    // Pas de suppression de salon : le gérant le désactive (données conservées).
    Route::apiResource('salons', Api\SalonController::class)->except(['index', 'show', 'store', 'destroy']);
    Route::patch('salons/{salon}/deactivate', [Api\SalonController::class, 'deactivate']);
    Route::patch('salons/{salon}/activate', [Api\SalonController::class, 'activate']);
    Route::apiResource('services', Api\ServiceController::class)->except(['index', 'show', 'destroy']);
    Route::patch('services/{service}/deactivate', [Api\ServiceController::class, 'deactivate']);
    Route::patch('services/{service}/activate', [Api\ServiceController::class, 'activate']);
    Route::apiResource('employees', Api\EmployeeController::class)->except(['destroy']);
    Route::patch('employees/{employee}/deactivate', [Api\EmployeeController::class, 'deactivate']);
    Route::patch('employees/{employee}/activate', [Api\EmployeeController::class, 'activate']);
    // Réservation en ligne limitée : 10 par minute et par compte, contre le
    // blocage volontaire de créneaux.
    Route::apiResource('appointments', Api\AppointmentController::class)
        ->except(['destroy'])
        ->middlewareFor('store', 'throttle:10,1');
    Route::patch('appointments/{appointment}/complete', [Api\AppointmentController::class, 'complete']);
    // Paiements d'un rendez-vous : plusieurs paiements possibles, annulation
    // d'un paiement saisi par erreur (jamais de suppression).
    Route::get('appointments/{appointment}/payments', [Api\PaymentController::class, 'index']);
    Route::post('appointments/{appointment}/payments', [Api\PaymentController::class, 'store'])->middleware('throttle:60,1');
    Route::patch('payments/{payment}/cancel', [Api\PaymentController::class, 'cancel']);
    // Listes actives pour les formulaires : canaux de réservation, modes de
    // paiement et catalogue commun des services.
    Route::get('channels', [Api\ChannelController::class, 'index']);
    Route::get('payment-methods', [Api\PaymentMethodController::class, 'index']);
    Route::get('catalog-services', [Api\ServiceController::class, 'catalog']);
    Route::apiResource('reviews', Api\ReviewController::class);

    Route::middleware('role:gerant')->prefix('manager')->group(function () {
        Route::get('salons', [Api\ManagerController::class, 'salons']);
        Route::get('stats', [Api\ManagerController::class, 'stats']);
        Route::get('stats/activity', [Api\ManagerController::class, 'activity'])->middleware('throttle:30,1');
        Route::get('clients', [Api\ManagerController::class, 'clients'])->middleware('throttle:60,1');
        // Rendez-vous pris par WhatsApp, téléphone ou sur place, saisi par le gérant.
        Route::post('appointments', [Api\AppointmentController::class, 'storeOffline'])->middleware('throttle:60,1');
        // Rappel envoyé à la main par WhatsApp (cliente sans compte, donc sans e-mail).
        Route::patch('appointments/{appointment}/reminder', [Api\AppointmentController::class, 'markReminderSent']);
    });

    Route::middleware('role:admin')->prefix('admin')->group(function () {
        // Routes statiques en premier (évite la capture par {salon})
        Route::get('salons', [Api\AdminController::class, 'allSalons']);
        Route::get('salons/pending', [Api\AdminController::class, 'pendingSalons']);
        Route::get('stats', [Api\AdminController::class, 'stats']);
        Route::get('users', [Api\AdminController::class, 'users']);
        // Routes paramétriques
        Route::patch('users/{user}/suspend', [Api\AdminController::class, 'suspendUser']);
        Route::patch('users/{user}/reactivate', [Api\AdminController::class, 'reactivateUser']);
        Route::patch('salons/{salon}/verify', [Api\AdminController::class, 'verifySalon']);
        Route::patch('salons/{salon}/reject', [Api\AdminController::class, 'rejectSalon']);
        Route::patch('salons/{salon}/suspend', [Api\AdminController::class, 'suspendSalon']);
        Route::patch('salons/{salon}/reactivate', [Api\AdminController::class, 'reactivateSalon']);
        // Canaux de réservation et modes de paiement : consulter, ajouter,
        // modifier, désactiver, réactiver (jamais supprimer).
        foreach (['channels' => Api\ChannelController::class, 'payment-methods' => Api\PaymentMethodController::class] as $uri => $controller) {
            Route::get($uri, [$controller, 'adminIndex']);
            Route::post($uri, [$controller, 'store']);
            Route::patch($uri.'/{id}', [$controller, 'update'])->whereNumber('id');
            Route::patch($uri.'/{id}/deactivate', [$controller, 'deactivate'])->whereNumber('id');
            Route::patch($uri.'/{id}/activate', [$controller, 'activate'])->whereNumber('id');
        }
        // Pas de suppression : un salon se suspend (ses données et son historique
        // sont conservés) et un avis authentique n'est jamais retiré par la plateforme.
    });
});
