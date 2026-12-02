<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mode de paiement accepté au salon (espèces, Wave, Orange Money…).
 * Désactivé plutôt que supprimé : les anciens paiements le gardent.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 */
class PaymentMethod extends Model
{
    protected $fillable = ['code', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
