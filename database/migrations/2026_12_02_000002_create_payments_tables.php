<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Paiements fractionnés (classes Paiement et ModePaiement du diagramme) :
// un rendez-vous peut être réglé en zéro, un ou plusieurs paiements, chacun
// avec son montant, son mode et son statut (valide ou annulé). Un paiement
// saisi par erreur est annulé, jamais effacé.
// Le paiement unique déjà noté sur chaque rendez-vous devient une ligne de
// la table payments. amount_paid et payment_status restent sur le rendez-vous
// comme valeurs calculées (somme des paiements valides), pour les statistiques.
return new class extends Migration
{
    private const METHODS = [
        ['especes', 'Espèces'],
        ['wave', 'Wave'],
        ['orange_money', 'Orange Money'],
    ];

    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 60);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        foreach (self::METHODS as [$code, $name]) {
            DB::table('payment_methods')->insert([
                'code' => $code, 'name' => $name, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained('appointments')->restrictOnDelete();
            // Facultatif uniquement pour d'anciens rendez-vous marqués payés sans
            // moyen noté ; toute nouvelle saisie exige un mode de paiement.
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('status', 20)->default('valid');
            $table->timestamp('paid_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['appointment_id', 'status']);
        });

        $methods = DB::table('payment_methods')->pluck('id', 'code');
        DB::table('appointments')->where('payment_status', 'paid')->orderBy('id')
            ->chunkById(500, function ($rows) use ($methods) {
                foreach ($rows as $a) {
                    $paidAt = $a->paid_at ?? $a->updated_at ?? $a->scheduled_at;
                    DB::table('payments')->insert([
                        'appointment_id'    => $a->id,
                        'payment_method_id' => $a->payment_method ? ($methods[$a->payment_method] ?? null) : null,
                        'amount'            => $a->amount_paid ?? $a->price,
                        'status'            => 'valid',
                        'paid_at'           => $paidAt,
                        'created_at'        => $paidAt,
                        'updated_at'        => $paidAt,
                    ]);
                    if ($a->amount_paid === null) {
                        DB::table('appointments')->where('id', $a->id)->update(['amount_paid' => $a->price]);
                    }
                }
            });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn(['payment_method', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('payment_method', 20)->nullable()->after('amount_paid');
            $table->timestamp('paid_at')->nullable()->after('payment_method');
        });

        $methods = DB::table('payment_methods')->pluck('code', 'id');
        foreach (DB::table('payments')->where('status', 'valid')->orderBy('paid_at')->get() as $p) {
            DB::table('appointments')->where('id', $p->appointment_id)->update([
                'payment_method' => $p->payment_method_id ? ($methods[$p->payment_method_id] ?? null) : null,
                'paid_at'        => $p->paid_at,
            ]);
        }

        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_methods');
    }
};
