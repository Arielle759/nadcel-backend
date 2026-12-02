<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Canal de réservation (classe Canal du diagramme) : une table au lieu d'une
// liste figée dans le code. L'administrateur peut ainsi ajouter un canal
// (par exemple Snapchat) sans modifier l'application, et les statistiques
// par canal restent possibles. Les rendez-vous existants gardent leur canal.
return new class extends Migration
{
    private const CHANNELS = [
        ['online', 'En ligne', true],
        ['whatsapp', 'WhatsApp', false],
        ['instagram', 'Instagram', false],
        ['facebook', 'Facebook', false],
        ['tiktok', 'TikTok', false],
        ['phone', 'Téléphone', false],
        ['walk_in', 'Sur place', false],
    ];

    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 60);
            $table->boolean('is_online')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        foreach (self::CHANNELS as [$code, $name, $online]) {
            DB::table('channels')->insert([
                'code' => $code, 'name' => $name, 'is_online' => $online,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Schema::table('appointments', function (Blueprint $table) {
            $table->foreignId('channel_id')->nullable()->after('client_phone')
                ->constrained('channels')->restrictOnDelete();
        });

        foreach (DB::table('channels')->get(['id', 'code']) as $channel) {
            DB::table('appointments')->where('source', $channel->code)->update(['channel_id' => $channel->id]);
        }
        // Valeur inconnue (ne devrait pas exister) : rattachée au canal en ligne.
        DB::table('appointments')->whereNull('channel_id')
            ->update(['channel_id' => DB::table('channels')->where('code', 'online')->value('id')]);

        Schema::table('appointments', function (Blueprint $table) {
            $table->foreignId('channel_id')->nullable(false)->change();
            $table->index('channel_id');
            $table->dropColumn('source');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('source', 20)->default('online')->after('client_phone');
        });

        foreach (DB::table('channels')->get(['id', 'code']) as $channel) {
            DB::table('appointments')->where('channel_id', $channel->id)->update(['source' => $channel->code]);
        }

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['channel_id']);
            $table->dropConstrainedForeignId('channel_id');
        });
        Schema::dropIfExists('channels');
    }
};
