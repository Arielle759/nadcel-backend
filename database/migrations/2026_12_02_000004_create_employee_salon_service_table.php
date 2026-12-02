<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Classe d'association EmployeSalonService du diagramme : « tel employé
// réalise tel service dans tel salon ». L'ancienne table employee_service
// est renommée et reçoit l'identifiant du salon ; chaque ligne est unique
// pour un employé et une offre de service.
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('employee_service', 'employee_salon_service');

        Schema::table('employee_salon_service', function (Blueprint $table) {
            $table->foreignId('salon_id')->nullable()->after('employee_id')
                ->constrained('salons')->restrictOnDelete();
        });

        foreach (DB::table('services')->get(['id', 'salon_id']) as $service) {
            DB::table('employee_salon_service')->where('service_id', $service->id)
                ->update(['salon_id' => $service->salon_id]);
        }

        // Doublons éventuels (même employé, même service) : un seul lien suffit.
        $keep = DB::table('employee_salon_service')
            ->selectRaw('MIN(id) as id')->groupBy('employee_id', 'service_id')->pluck('id');
        DB::table('employee_salon_service')->whereNotIn('id', $keep)->delete();

        Schema::table('employee_salon_service', function (Blueprint $table) {
            $table->foreignId('salon_id')->nullable(false)->change();
            $table->unique(['employee_id', 'salon_id', 'service_id']);
        });
    }

    public function down(): void
    {
        Schema::table('employee_salon_service', function (Blueprint $table) {
            $table->dropUnique(['employee_id', 'salon_id', 'service_id']);
            $table->dropConstrainedForeignId('salon_id');
        });
        Schema::rename('employee_salon_service', 'employee_service');
    }
};
