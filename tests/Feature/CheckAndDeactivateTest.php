<?php

namespace Tests\Feature;

use App\Models\License;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckAndDeactivateTest extends TestCase
{
    use RefreshDatabase;

    private function deviceOn(Subscription $subscription, string $device = 'device-1'): License
    {
        return License::factory()->create(['subscription_id' => $subscription->id, 'device_id' => $device]);
    }

    public function test_check_confirms_a_registered_device_and_updates_last_sync(): void
    {
        $subscription = Subscription::factory()->started()->create();
        $license = $this->deviceOn($subscription);
        License::whereKey($license->id)->update(['last_sync_date' => now()->subDays(5)]);

        $this->postJson('/api/check', ['license_key' => $subscription->license_key, 'device_id' => 'device-1'])
            ->assertOk()
            ->assertJsonPath('message', 'License is valid')
            ->assertJsonPath('license.device_id', 'device-1');

        $this->assertTrue($license->fresh()->last_sync_date->isToday());
    }

    public function test_check_rejects_unknown_device_expired_and_inactive(): void
    {
        $active = Subscription::factory()->started()->create();
        $this->postJson('/api/check', ['license_key' => $active->license_key, 'device_id' => 'nope'])
            ->assertForbidden()->assertExactJson(['error' => 'Device not registered for this license']);

        $expired = Subscription::factory()->expired()->create();
        $this->deviceOn($expired, 'e');
        $this->postJson('/api/check', ['license_key' => $expired->license_key, 'device_id' => 'e'])
            ->assertForbidden()->assertExactJson(['error' => 'Subscription expired or inactive']);

        $inactive = Subscription::factory()->started()->inactive()->create();
        $this->deviceOn($inactive, 'i');
        $this->postJson('/api/check', ['license_key' => $inactive->license_key, 'device_id' => 'i'])
            ->assertForbidden();

        $this->postJson('/api/check', ['license_key' => 'NOPE', 'device_id' => 'i'])->assertUnauthorized();
    }

    public function test_check_ignores_extra_fields_sent_by_clients(): void
    {
        $subscription = Subscription::factory()->started()->create();
        $this->deviceOn($subscription);

        $this->postJson('/api/check', ['license_key' => $subscription->license_key, 'device_id' => 'device-1', 'app_id' => 999])
            ->assertOk();
    }

    public function test_deactivation_without_licence_key_is_refused(): void
    {
        $subscription = Subscription::factory()->started()->create();
        $this->deviceOn($subscription);

        $this->deleteJson('/api/deactivate', ['subscription_id' => $subscription->id, 'device_id' => 'device-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('license_key');

        $this->assertSame(1, License::count());
    }

    public function test_deactivation_with_a_wrong_key_is_refused(): void
    {
        $subscription = Subscription::factory()->started()->create();
        $other = Subscription::factory()->started()->create();
        $this->deviceOn($subscription);

        $this->deleteJson('/api/deactivate', [
            'license_key' => $other->license_key,
            'subscription_id' => $subscription->id,
            'device_id' => 'device-1',
        ])->assertNotFound();

        $this->assertSame(1, License::count());
    }

    public function test_deactivation_with_the_right_key_removes_only_that_device(): void
    {
        $subscription = Subscription::factory()->started()->create();
        $other = Subscription::factory()->started()->create();
        $this->deviceOn($subscription, 'shared-id');
        $this->deviceOn($other, 'shared-id');

        $this->deleteJson('/api/deactivate', [
            'license_key' => $subscription->license_key,
            'subscription_id' => $subscription->id,
            'device_id' => 'shared-id',
        ])->assertOk()->assertExactJson(['message' => 'License deactivated successfully']);

        $this->assertSame(0, $subscription->licenses()->count());
        $this->assertSame(1, $other->licenses()->count());
    }

    public function test_deactivation_works_without_subscription_id_when_key_is_given(): void
    {
        $subscription = Subscription::factory()->started()->create();
        $this->deviceOn($subscription);

        $this->deleteJson('/api/deactivate', ['license_key' => $subscription->license_key, 'device_id' => 'device-1'])
            ->assertOk();

        $this->assertSame(0, License::count());
    }

    public function test_legacy_mode_allows_old_clients_during_transition(): void
    {
        config(['licensing.deactivate_requires_key' => false]);
        $subscription = Subscription::factory()->started()->create();
        $this->deviceOn($subscription);

        $this->deleteJson('/api/deactivate', ['subscription_id' => $subscription->id, 'device_id' => 'device-1'])
            ->assertOk();

        $this->assertSame(0, License::count());
    }
}
