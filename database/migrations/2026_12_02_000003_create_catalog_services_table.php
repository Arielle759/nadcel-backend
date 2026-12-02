<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Catalogue commun des services (classe Service du diagramme). Un même
// service (« Tresses », « Manucure »…) n'est enregistré qu'une fois et peut
// être proposé par plusieurs salons. La table services devient l'offre d'un
// salon (classe d'association SalonService) : prix, durée, description,
// photo et activation propres à chaque salon.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_services', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Nom normalisé (minuscules, espaces réduits) : évite les doublons
            // « Tresses » / « tresses » dans le catalogue.
            $table->string('name_key')->unique();
            $table->string('category');
            $table->timestamps();
        });

        Schema::table('services', function (Blueprint $table) {
            $table->foreignId('catalog_service_id')->nullable()->after('salon_id')
                ->constrained('catalog_services')->restrictOnDelete();
        });

        $catalog = [];
        foreach (DB::table('services')->orderBy('id')->get(['id', 'name', 'category', 'created_at']) as $service) {
            $name = trim(preg_replace('/\s+/u', ' ', $service->name));
            $key = mb_strtolower($name);
            if (!isset($catalog[$key])) {
                $catalog[$key] = DB::table('catalog_services')->insertGetId([
                    'name' => $name, 'name_key' => $key, 'category' => $service->category,
                    'created_at' => $service->created_at ?? now(), 'updated_at' => now(),
                ]);
            }
            DB::table('services')->where('id', $service->id)->update(['catalog_service_id' => $catalog[$key]]);
        }

        Schema::table('services', function (Blueprint $table) {
            $table->foreignId('catalog_service_id')->nullable(false)->change();
            $table->dropColumn(['name', 'category']);
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->string('name')->default('')->after('salon_id');
            $table->string('category')->default('')->after('duration');
        });

        foreach (DB::table('catalog_services')->get() as $entry) {
            DB::table('services')->where('catalog_service_id', $entry->id)
                ->update(['name' => $entry->name, 'category' => $entry->category]);
        }

        Schema::table('services', function (Blueprint $table) {
            $table->dropConstrainedForeignId('catalog_service_id');
        });
        Schema::dropIfExists('catalog_services');
    }
};
