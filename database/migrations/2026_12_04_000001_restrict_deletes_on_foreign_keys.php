<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Aucune suppression en cascade : NADCEL ne supprime jamais un salon, un
 * service, un employé, un compte ou un rendez-vous (on désactive ou on
 * suspend). Les clés étrangères des tables métier passent donc en
 * ON DELETE RESTRICT : la base refuse de supprimer une donnée encore
 * reliée à d'autres, ce qui protège l'historique.
 *
 * La migration initiale a été alignée pour les nouvelles installations ;
 * celle-ci convertit les bases déjà créées (locale et production). Les
 * noms réels des contraintes sont lus dans le catalogue, car la table
 * employee_service a été renommée en employee_salon_service.
 */
return new class extends Migration
{
    /** Clés concernées et leur règle d'origine, rétablie par down(). */
    private const ORIGINAL = [
        'salons.manager_id' => 'CASCADE',
        'services.salon_id' => 'CASCADE',
        'employees.user_id' => 'CASCADE',
        'employees.salon_id' => 'CASCADE',
        'employee_salon_service.employee_id' => 'CASCADE',
        'employee_salon_service.service_id' => 'CASCADE',
        'appointments.client_id' => 'CASCADE',
        'appointments.salon_id' => 'CASCADE',
        'appointments.service_id' => 'CASCADE',
        'appointments.employee_id' => 'SET NULL',
        'reviews.client_id' => 'CASCADE',
        'reviews.appointment_id' => 'CASCADE',
        'reviews.salon_id' => 'CASCADE',
        'salon_closures.salon_id' => 'CASCADE',
    ];

    public function up(): void
    {
        $this->setRule(fn () => 'RESTRICT');
    }

    public function down(): void
    {
        $this->setRule(fn (string $key) => self::ORIGINAL[$key]);
    }

    /**
     * @param  callable(string): string  $to  règle à poser pour « table.colonne »
     */
    private function setRule(callable $to): void
    {
        // SQLite (tests) ne sait pas modifier une contrainte : ses bases de
        // test sont recréées à partir de la migration initiale, déjà alignée.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $tables = '{'.implode(',', array_unique(array_map(fn ($k) => explode('.', $k)[0], array_keys(self::ORIGINAL)))).'}';

        $foreignKeys = DB::select(<<<'SQL'
            SELECT tc.table_name, kcu.column_name, tc.constraint_name, ccu.table_name AS ref_table, ccu.column_name AS ref_column
            FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu
              ON kcu.constraint_name = tc.constraint_name AND kcu.table_schema = tc.table_schema
            JOIN information_schema.referential_constraints rc
              ON rc.constraint_name = tc.constraint_name AND rc.constraint_schema = tc.table_schema
            JOIN information_schema.constraint_column_usage ccu
              ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema
            WHERE tc.constraint_type = 'FOREIGN KEY'
              AND tc.table_schema = current_schema()
              AND tc.table_name = ANY (?::text[])
            SQL, [$tables]);

        foreach ($foreignKeys as $fk) {
            $key = $fk->table_name.'.'.$fk->column_name;
            if (! isset(self::ORIGINAL[$key])) {
                continue;
            }
            DB::statement(sprintf(
                'ALTER TABLE "%s" DROP CONSTRAINT "%s", ADD CONSTRAINT "%s" FOREIGN KEY ("%s") REFERENCES "%s" ("%s") ON DELETE %s',
                $fk->table_name, $fk->constraint_name, $fk->constraint_name,
                $fk->column_name, $fk->ref_table, $fk->ref_column, $to($key),
            ));
        }
    }
};
