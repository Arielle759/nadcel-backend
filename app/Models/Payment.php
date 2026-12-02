<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un paiement reçu pour un rendez-vous. Un rendez-vous peut en avoir
 * plusieurs (acompte puis solde, ou deux modes différents). Une erreur de
 * saisie se corrige en annulant le paiement : il n'est jamais effacé.
 *
 * @property int $id
 * @property int $appointment_id
 * @property int|null $payment_method_id
 * @property numeric $amount
 * @property string $status
 * @property \Illuminate\Support\Carbon $paid_at
 * @property int|null $recorded_by
 */
class Payment extends Model
{
    public const VALID = 'valid';
    public const CANCELLED = 'cancelled';

    protected $fillable = ['appointment_id', 'payment_method_id', 'amount', 'status', 'paid_at', 'recorded_by'];

    protected $casts = [
        'amount'  => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }
}
