<?php

namespace App\Http\Controllers\Api;

use App\Models\PaymentMethod;

// Modes de paiement acceptés au salon (classe ModePaiement du diagramme).
class PaymentMethodController extends ReferenceListController
{
    protected function model(): string
    {
        return PaymentMethod::class;
    }

    protected function table(): string
    {
        return 'payment_methods';
    }
}
