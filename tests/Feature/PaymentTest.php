<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Payment;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Paiements fractionnés : un rendez-vous peut être réglé en plusieurs fois
// et par plusieurs modes ; un paiement saisi par erreur est annulé, jamais
// effacé, et le montant payé du rendez-vous est recalculé.
class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Salon $salon;
    private Service $service;
    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['name' => 'admin']);

        $this->manager = User::factory()->create();
        $this->salon   = Salon::factory()->for($this->manager, 'manager')->verified()->create();
        $this->service = Service::factory()->for($this->salon)->create(['price' => 15000]);
        $this->client  = User::factory()->create();
    }

    private function makeAppointment(array $overrides = []): Appointment
    {
        return Appointment::factory()->create(array_merge([
            'client_id'  => $this->client->id,
            'salon_id'   => $this->salon->id,
            'service_id' => $this->service->id,
            'price'      => 15000,
            'status'     => 'confirmed',
        ], $overrides));
    }

    private function pay(Appointment $appointment, float $amount, string $method, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->manager, 'api')
            ->postJson("/api/appointments/{$appointment->id}/payments", ['amount' => $amount, 'payment_method' => $method]);
    }

    public function test_appointment_can_be_paid_in_several_payments_with_different_methods(): void
    {
        $appt = $this->makeAppointment();

        // Acompte Wave puis solde en espèces.
        $this->pay($appt, 5000, 'wave')->assertCreated()->assertJsonPath('method.code', 'wave');
        $this->pay($appt, 10000, 'especes')->assertCreated()->assertJsonPath('method.code', 'especes');

        $fresh = $appt->fresh();
        $this->assertEquals(15000, $fresh->amount_paid);
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertSame(2, $fresh->payments()->count());

        $this->actingAs($this->manager, 'api')->getJson("/api/appointments/{$appt->id}/payments")
            ->assertOk()->assertJsonCount(2);
    }

    public function test_cancelled_payment_is_kept_and_no_longer_counted(): void
    {
        $appt = $this->makeAppointment();
        $wrong = $this->pay($appt, 50000, 'wave')->json('id');
        $this->pay($appt, 15000, 'wave');

        $this->actingAs($this->manager, 'api')->patchJson("/api/payments/{$wrong}/cancel")
            ->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertDatabaseHas('payments', ['id' => $wrong, 'status' => Payment::CANCELLED]);
        $this->assertEquals(15000, $appt->fresh()->amount_paid);

        // Un paiement annulé ne s'annule pas une deuxième fois.
        $this->actingAs($this->manager, 'api')->patchJson("/api/payments/{$wrong}/cancel")->assertStatus(422);
    }

    public function test_cancelling_the_only_payment_makes_the_appointment_unpaid(): void
    {
        $appt = $this->makeAppointment();
        $id = $this->pay($appt, 15000, 'especes')->json('id');

        $this->actingAs($this->manager, 'api')->patchJson("/api/payments/{$id}/cancel")->assertOk();

        $fresh = $appt->fresh();
        $this->assertSame('unpaid', $fresh->payment_status);
        $this->assertNull($fresh->amount_paid);
    }

    public function test_unknown_or_deactivated_method_and_zero_amount_are_rejected(): void
    {
        $appt = $this->makeAppointment();

        $this->pay($appt, 5000, 'carte')->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->pay($appt, 0, 'wave')->assertStatus(422)->assertJsonValidationErrors('amount');

        \App\Models\PaymentMethod::where('code', 'wave')->update(['is_active' => false]);
        $this->pay($appt, 5000, 'wave')->assertStatus(422)->assertJsonValidationErrors('payment_method');
    }

    public function test_cannot_pay_cancelled_appointment(): void
    {
        $appt = $this->makeAppointment(['status' => 'cancelled']);

        $this->pay($appt, 5000, 'wave')->assertStatus(422);
        $this->assertSame(0, $appt->payments()->count());
    }

    public function test_stranger_and_admin_cannot_record_or_cancel_payments(): void
    {
        $appt = $this->makeAppointment();
        $id = $this->pay($appt, 5000, 'wave')->json('id');

        $stranger = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        foreach ([$stranger, $admin, $this->client] as $user) {
            $this->pay($appt, 5000, 'wave', $user)->assertForbidden();
            $this->actingAs($user, 'api')->patchJson("/api/payments/{$id}/cancel")->assertForbidden();
            $this->app['auth']->forgetGuards();
        }

        $this->assertSame(1, $appt->payments()->count());
    }

    public function test_completion_accepts_several_payments(): void
    {
        $appt = $this->makeAppointment(['scheduled_at' => now()->subHour()]);

        $this->actingAs($this->manager, 'api')
            ->patchJson("/api/appointments/{$appt->id}/complete", ['payments' => [
                ['amount' => 10000, 'payment_method' => 'especes'],
                ['amount' => 5000, 'payment_method' => 'orange_money'],
            ]])
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonCount(2, 'payments');

        $this->assertEquals(15000, $appt->fresh()->amount_paid);
    }
}
