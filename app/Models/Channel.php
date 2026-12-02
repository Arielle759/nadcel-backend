<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Canal de réservation (en ligne, WhatsApp, téléphone, sur place…).
 * L'administrateur peut en ajouter ; un canal n'est jamais supprimé, il est
 * désactivé pour que l'historique des rendez-vous reste lisible.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property bool $is_online
 * @property bool $is_active
 */
class Channel extends Model
{
    public const ONLINE = 'online';

    protected $fillable = ['code', 'name', 'is_online', 'is_active'];

    protected $casts = [
        'is_online' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public static function idFor(string $code): ?int
    {
        return static::where('code', $code)->value('id');
    }
}
