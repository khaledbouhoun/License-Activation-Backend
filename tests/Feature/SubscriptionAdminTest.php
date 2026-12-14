<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Client;
use App\Models\License;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SubscriptionAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_subscription_creation_generates_a_key_and_waits_for_first_activation(): void
    {
        $client = Client::factory()->create();
        $application = Application::factory()->create();

        $response = $this->admin()->postJson('/api/subscriptions', [
            'client_id' => $client->id,
            'application_id' => $application->id,
            'max_devices' => 3,
            'duration' => 12,
            'is_active' => 1,
            'type_app' => 2,
            'note' => 'hello',
            'created_at' => '2000-01-01 00:00:00',
        ])->assertCreated();

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}(-[A-Z0-9]{4}){3}$/', $response->json('data.license_key'));

        $subscription = Subscription::first();
        $this->assertSame(2, $subscription->type_app);
        $this->assertSame('hello', $subscription->note);
        $this->assertNull($subscription->start_date);
        $this->assertNotSame('2000', $subscription->created_at->format('Y'));
    }

    public function test_subscription_creation_validates_input(): void
    {
        $this->admin()->postJson('/api/subscriptions', ['max_devices' => 0])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['client_id', 'application_id', 'max_devices', 'duration']]);
    }

    public function test_renewal_by_duration_recomputes_expiry_and_syncs_devices(): void
    {
        $subscription = Subscription::factory()->create(['duration' => 6, 'start_date' => '2026-01-10', 'expiry_date' => '2026-07-10']);
        License::factory()->count(2)->create(['subscription_id' => $subscription->id, 'expiry_date' => '2026-07-10']);

        // The desktop app renews by sending the whole subscription with a new duration.
        $this->admin()->putJson("/api/subscriptions/{$subscription->id}", [
            'client_id' => $subscription->client_id,
            'application_id' => $subscription->application_id,
            'max_devices' => 2,
            'duration' => 18,
            'is_active' => 1,
            'type_app' => 0,
            'note' => null,
        ])->assertOk();

        $subscription->refresh();
        $this->assertSame('2027-07-10', $subscription->expiry_date->format('Y-m-d'));
        $this->assertSame(['2027-07-10'], License::pluck('expiry_date')->map->format('Y-m-d')->unique()->values()->all());
    }

    public function test_explicit_expiry_change_syncs_devices(): void
    {
        $subscription = Subscription::factory()->started('-1 month')->create();
        License::factory()->create(['subscription_id' => $subscription->id]);

        $this->admin()->putJson("/api/subscriptions/{$subscription->id}", ['expiry_date' => '2030-05-05'])->assertOk();

        $this->assertSame('2030-05-05', License::first()->expiry_date->format('Y-m-d'));
    }

    public function test_expiry_must_be_after_stored_start_date(): void
    {
        $subscription = Subscription::factory()->create(['start_date' => '2026-05-01', 'expiry_date' => '2026-11-01', 'duration' => 6]);

        $this->admin()->putJson("/api/subscriptions/{$subscription->id}", ['expiry_date' => '2026-04-01'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['expiry_date']]);
    }

    public function test_editing_an_unstarted_subscription_does_not_start_it(): void
    {
        $subscription = Subscription::factory()->create();

        $this->admin()->putJson("/api/subscriptions/{$subscription->id}", ['duration' => 24])->assertOk();

        $this->assertNull($subscription->fresh()->start_date);
        $this->assertNull($subscription->fresh()->expiry_date);
    }

    public function test_index_keeps_the_shape_the_desktop_app_reads(): void
    {
        Subscription::factory()->started()->create();

        $this->admin()->getJson('/api/subscriptions')->assertOk()->assertJsonStructure([[
            'id', 'client_id', 'application_id', 'type_app', 'license_key', 'max_devices', 'duration',
            'start_date', 'expiry_date', 'is_active', 'note', 'created_at', 'updated_at', 'licenses_count',
            'client' => ['name', 'email', 'phone'], 'application' => ['name'],
        ]]);
        $this->assertIsInt($this->admin()->getJson('/api/subscriptions')->json('0.is_active'));
    }

    public function test_manual_device_registration_without_dates_uses_the_subscription_dates(): void
    {
        Carbon::setTestNow('2026-12-14 12:00:00');
        $subscription = Subscription::factory()->create(['duration' => 12, 'start_date' => '2026-06-01', 'expiry_date' => '2027-06-01', 'max_devices' => 1]);

        $this->admin()->postJson('/api/licenses', ['subscription_id' => $subscription->id, 'device_id' => 'pc-1'])
            ->assertCreated()
            ->assertJsonPath('data.device_id', 'pc-1');

        $this->assertSame('2027-06-01', License::first()->expiry_date->format('Y-m-d'));
        $this->assertSame('2026-12-14', License::first()->start_date->format('Y-m-d'));

        $this->admin()->postJson('/api/licenses', ['subscription_id' => $subscription->id, 'device_id' => 'pc-1'])
            ->assertStatus(422);
        $this->admin()->postJson('/api/licenses', ['subscription_id' => $subscription->id, 'device_id' => 'pc-2'])
            ->assertStatus(422)->assertJsonPath('errors.subscription_id.0', 'Device limit reached.');
    }

    public function test_manual_device_registration_requires_a_started_subscription(): void
    {
        $subscription = Subscription::factory()->create();

        $this->admin()->postJson('/api/licenses', ['subscription_id' => $subscription->id, 'device_id' => 'pc-1'])
            ->assertStatus(422);
        $this->admin()->postJson('/api/licenses', [])->assertStatus(422);
    }

    public function test_same_device_may_belong_to_two_subscriptions(): void
    {
        $a = Subscription::factory()->started()->create();
        $b = Subscription::factory()->started()->create();

        $this->admin()->postJson('/api/licenses', ['subscription_id' => $a->id, 'device_id' => 'pc'])->assertCreated();
        $this->admin()->postJson('/api/licenses', ['subscription_id' => $b->id, 'device_id' => 'pc'])->assertCreated();
    }
}
