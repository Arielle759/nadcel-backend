<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// Paiements d'un rendez-vous : un rendez-vous peut être réglé en plusieurs
// fois (acompte puis solde) ou par plusieurs modes (espèces et Wave). Un
// paiement saisi par erreur est annulé, jamais effacé.
class PaymentController extends Controller
{
    /** Règles de validation d'un paiement, réutilisées à la clôture. */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'amount'         => 'required|numeric|min:1|max:10000000',
            $prefix.'payment_method' => ['required', 'string', Rule::exists('payment_methods', 'code')->where('is_active', true)],
        ];
    }

    public static function record(Appointment $appointment, float $amount, string $methodCode, ?int $userId): Payment
    {
        return $appointment->payments()->create([
            'payment_method_id' => PaymentMethod::where('code', $methodCode)->value('id'),
            'amount'            => $amount,
            'status'            => Payment::VALID,
            'paid_at'           => now(),
            'recorded_by'       => $userId,
        ]);
    }

    // GET /appointments/{appointment}/payments
    public function index(Appointment $appointment): JsonResponse
    {
        $this->authorize('pay', $appointment);

        return response()->json($appointment->payments()->with('method')->orderBy('paid_at')->get());
    }

    // POST /appointments/{appointment}/payments
    public function store(Request $request, Appointment $appointment): JsonResponse
    {
        $validated = $request->validate(self::rules());

        $payment = DB::transaction(function () use ($appointment, $validated, $request) {
            $locked = Appointment::lockForUpdate()->findOrFail($appointment->id);
            $this->authorize('pay', $locked);
            if (in_array($locked->status, ['cancelled', 'no_show'], true)) {
                throw ValidationException::withMessages(['status' => ['Ce rendez-vous est annulé ou la cliente est absente : aucun paiement possible.']]);
            }

            $payment = self::record($locked, (float) $validated['amount'], $validated['payment_method'], $request->user()->id);
            $locked->refreshPaymentTotals();

            return $payment;
        }, attempts: 3);

        return response()->json($payment->load('method'), 201);
    }

    // PATCH /payments/{payment}/cancel
    public function cancel(Request $request, Payment $payment): JsonResponse
    {
        $payment = DB::transaction(function () use ($payment) {
            $appointment = Appointment::lockForUpdate()->findOrFail($payment->appointment_id);
            $this->authorize('pay', $appointment);

            $locked = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($locked->status !== Payment::VALID) {
                throw ValidationException::withMessages(['status' => ['Ce paiement est déjà annulé.']]);
            }
            $locked->update(['status' => Payment::CANCELLED]);
            $appointment->refreshPaymentTotals();

            return $locked;
        }, attempts: 3);

        return response()->json($payment->load('method'));
    }
}
