<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\CatalogService;
use App\Models\Channel;
use App\Models\Employee;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Modèle validé par le directeur de mémoire : catalogue commun de services,
// association salon-service, triplet employé-salon-service, canaux et modes
// de paiement gérés par l'administrateur, attributs propres au client.
class ReferenceModelTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private Salon $salon;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        foreach (['admin', 'gerant', 'client'] as $role) {
            Role::create(['name' => $role]);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->manager = User::factory()->create();
        $this->manager->assignRole('gerant');
        $this->salon = Salon::factory()->for($this->manager, 'manager')->verified()->create();
    }

    public function test_same_service_offered_by_two_salons_is_stored_once_in_the_catalogue(): void
    {
        $other = Salon::factory()->verified()->create();

        $a = Service::factory()->for($this->salon)->create(['name' => 'Tresses', 'category' => 'Coiffure', 'price' => 15000]);
        $b = Service::factory()->for($other)->create(['name' => '  tresses ', 'category' => 'Coiffure', 'price' => 12000]);

        $this->assertSame(1, CatalogService::where('name_key', 'tresses')->count());
        $this->assertSame($a->catalog_service_id, $b->catalog_service_id);
        // Le prix reste propre à chaque salon (classe d'association SalonService).
        $this->assertEquals(15000, $a->fresh()->price);
        $this->assertEquals(12000, $b->fresh()->price);
        $this->assertSame('Tresses', $b->fresh()->name);

        $this->actingAs($this->manager, 'api')->getJson('/api/catalog-services?q=tres')
            ->assertOk()->assertJsonPath('0.name', 'Tresses');
    }

    public function test_renaming_a_service_links_it_to_another_catalogue_entry(): void
    {
        $service = Service::factory()->for($this->salon)->create(['name' => 'Tresses', 'category' => 'Coiffure']);

        $this->actingAs($this->manager, 'api')
            ->putJson("/api/services/{$service->id}", ['name' => 'Tresses collées'])
            ->assertOk()->assertJsonPath('name', 'Tresses collées');

        $this->assertDatabaseHas('catalog_services', ['name_key' => 'tresses collées']);
        $this->assertDatabaseHas('catalog_services', ['name_key' => 'tresses']);
    }

    public function test_employee_competence_row_holds_employee_salon_and_service(): void
    {
        $service = Service::factory()->for($this->salon)->create();
        $employee = Employee::factory()->for($this->salon)->create();

        $this->actingAs($this->manager, 'api')
            ->putJson("/api/employees/{$employee->id}", ['service_ids' => [$service->id]])
            ->assertOk();

        $this->assertDatabaseHas('employee_salon_service', [
            'employee_id' => $employee->id,
            'salon_id'    => $this->salon->id,
            'service_id'  => $service->id,
        ]);
    }

    public function test_admin_manages_channels_and_manager_uses_a_new_one(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-28 08:00:00'));
        $service = Service::factory()->for($this->salon)->create(['duration' => 60]);
        $service->employees()->attach(Employee::factory()->for($this->salon)->create());

        $id = $this->actingAs($this->admin, 'api')->postJson('/api/admin/channels', ['name' => 'Snapchat'])
            ->assertCreated()->assertJsonPath('code', 'snapchat')->json('id');
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/channels', ['name' => 'Snapchat'])->assertStatus(422);
        $this->actingAs($this->admin, 'api')->patchJson("/api/admin/channels/{$id}", ['name' => 'Snapchat (messages)'])
            ->assertOk()->assertJsonPath('name', 'Snapchat (messages)');

        $online = Channel::idFor('online');
        $this->actingAs($this->admin, 'api')->patchJson("/api/admin/channels/{$online}/deactivate")->assertStatus(422);
        $this->app['auth']->forgetGuards();

        $payload = [
            'salon_id' => $this->salon->id, 'service_id' => $service->id, 'scheduled_at' => '2026-10-29 10:00:00',
            'client_name' => 'Awa', 'client_phone' => '77 123 45 67', 'source' => 'snapchat',
        ];
        $this->actingAs($this->manager, 'api')->postJson('/api/manager/appointments', $payload)
            ->assertCreated()->assertJsonPath('source', 'snapchat');
        $this->assertSame($id, Appointment::latest('id')->first()->channel_id);

        // Désactivé : le canal n'est plus proposé, l'historique le garde.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'api')->patchJson("/api/admin/channels/{$id}/deactivate")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->manager, 'api')->postJson('/api/manager/appointments', array_merge($payload, ['scheduled_at' => '2026-10-29 14:00:00']))
            ->assertStatus(422)->assertJsonValidationErrors('source');
        $codes = collect($this->actingAs($this->manager, 'api')->getJson('/api/channels')->json())->pluck('code');
        $this->assertNotContains('snapchat', $codes);
        $this->assertDatabaseHas('channels', ['id' => $id]);

        Carbon::setTestNow();
    }

    public function test_only_admin_manages_reference_lists_and_payment_methods_can_be_added(): void
    {
        $this->actingAs($this->manager, 'api')->postJson('/api/admin/payment-methods', ['name' => 'Free Money'])->assertForbidden();
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->admin, 'api')->postJson('/api/admin/payment-methods', ['name' => 'Free Money'])
            ->assertCreated()->assertJsonPath('code', 'free_money');
        $this->app['auth']->forgetGuards();

        $codes = collect($this->actingAs($this->manager, 'api')->getJson('/api/payment-methods')->json())->pluck('code');
        $this->assertContains('free_money', $codes);
    }

    public function test_client_can_give_gender_and_birth_date(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Fatou Diop', 'email' => 'fatou@example.test', 'password' => 'un-mot-de-passe-long',
            'gender' => 'femme', 'birth_date' => '1998-04-12',
        ])->assertCreated()->assertJsonPath('user.gender', 'femme')->assertJsonPath('user.birth_date', '1998-04-12');

        $this->postJson('/api/auth/register', [
            'name' => 'Test', 'email' => 'test2@example.test', 'password' => 'un-mot-de-passe-long', 'gender' => 'autre',
        ])->assertStatus(422)->assertJsonValidationErrors('gender');

        $client = User::where('email', 'fatou@example.test')->first();
        $this->actingAs($client, 'api')->patchJson('/api/profile', ['name' => 'Fatou Diop', 'gender' => 'femme', 'birth_date' => null])
            ->assertOk()->assertJsonPath('birth_date', null);
    }
}
