<?php

namespace Tests\Feature;

use App\Models\License;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ActivationTest extends TestCase
{
    use RefreshDatabase;

    private function activate(Subscription $subscription, string $device = 'device-1', array $extra = [])
    {
        return $this->postJson('/api/activate', array_merge([
            'license_key' => $subscription->license_key,
            'device_id' => $device,
            'device_model' => 'Pixel',
            'app_id' => $subscription->application_id,
        ], $extra));
    }

    public function test_first_activation_starts_the_clock_and_registers_the_device(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        $subscription = Subscription::factory()->create(['duration' => 6]);

        $this->activate($subscription)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Device activated successfully')
            ->assertJsonPath('license.device_id', 'device-1')
            ->assertJsonStructure(['success', 'message', 'subscription' => ['id', 'license_key', 'is_active', 'expiry_date'], 'license']);

        $subscription->refresh();
        $this->assertSame('2026-12-14', $subscription->start_date->format('Y-m-d'));
        $this->assertSame('2027-06-14', $subscription->expiry_date->format('Y-m-d'));
        $this->assertSame('2027-06-14', License::first()->expiry_date->format('Y-m-d'));
    }

    public function test_multiple_devices_share_the_subscription_expiry(): void
    {
        $subscription = Subscription::factory()->create(['max_devices' => 3]);

        $this->activate($subscription, 'a')->assertOk();
        $this->activate($subscription, 'b')->assertOk();

        $this->assertSame(2, $subscription->licenses()->count());
        $this->assertSame(1, $subscription->licenses()->distinct()->count('expiry_date'));
    }

    public function test_reactivating_the_same_device_does_not_use_another_slot(): void
    {
        $subscription = Subscription::factory()->create(['max_devices' => 1]);

        $this->activate($subscription, 'a')->assertOk();
        $this->activate($subscription, 'a')->assertOk();

        $this->assertSame(1, $subscription->licenses()->count());
    }

    public function test_device_limit_is_enforced(): void
    {
        $subscription = Subscription::factory()->create(['max_devices' => 2]);

        $this->activate($subscription, 'a')->assertOk();
        $this->activate($subscription, 'b')->assertOk();
        $this->activate($subscription, 'c')
            ->assertForbidden()
            ->assertExactJson(['error' => 'Device limit reached']);

        $this->assertSame(2, $subscription->licenses()->count());
    }

    public function test_clock_does_not_restart_when_all_devices_are_removed(): void
    {
        Carbon::setTestNow('2026-01-01 09:00:00');
        $subscription = Subscription::factory()->create(['duration' => 12]);
        $this->activate($subscription, 'a')->assertOk();

        $subscription->licenses()->delete();

        Carbon::setTestNow('2026-09-01 09:00:00');
        $this->activate($subscription, 'b')->assertOk();

        $subscription->refresh();
        $this->assertSame('2026-01-01', $subscription->start_date->format('Y-m-d'));
        $this->assertSame('2027-01-01', $subscription->expiry_date->format('Y-m-d'));
    }

    public function test_expired_subscription_cannot_activate_even_with_no_devices(): void
    {
        $subscription = Subscription::factory()->expired()->create();

        $this->activate($subscription)
            ->assertForbidden()
            ->assertExactJson(['error' => 'Subscription expired or inactive']);

        $this->assertSame(0, License::count());
        $this->assertTrue($subscription->fresh()->expiry_date->isPast());
    }

    public function test_inactive_subscription_stays_inactive_on_first_activation(): void
    {
        $subscription = Subscription::factory()->inactive()->create();

        $this->activate($subscription)
            ->assertForbidden()
            ->assertExactJson(['error' => 'Subscription expired or inactive']);

        $subscription->refresh();
        $this->assertSame(0, $subscription->is_active);
        $this->assertNull($subscription->start_date);
        $this->assertSame(0, License::count());
    }

    public function test_inactive_started_subscription_cannot_add_devices(): void
    {
        $subscription = Subscription::factory()->started()->inactive()->create();

        $this->activate($subscription)->assertForbidden();
        $this->assertSame(0, $subscription->fresh()->is_active);
    }

    public function test_unknown_key_is_rejected(): void
    {
        $subscription = Subscription::factory()->create();

        $this->activate($subscription, 'a', ['license_key' => 'XXXX-XXXX-XXXX-XXXX'])
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'Invalid license key']);
    }

    public function test_key_only_works_for_its_own_application(): void
    {
        $subscription = Subscription::factory()->create();

        $this->activate($subscription, 'a', ['app_id' => $subscription->application_id + 100])->assertUnauthorized();
        $this->activate($subscription, 'a', ['app_id' => null])->assertUnauthorized();
        $this->assertSame(0, License::count());
    }

    public function test_validation_errors(): void
    {
        $this->postJson('/api/activate', [])->assertStatus(422)->assertJsonValidationErrors(['license_key', 'device_id']);
    }

    public function test_responses_are_unsigned_when_no_key_is_configured(): void
    {
        $subscription = Subscription::factory()->create();

        $this->activate($subscription)->assertOk()->assertJsonMissingPath('verification');
        $this->getJson('/api/public-key')->assertNotFound();
    }

    public function test_responses_are_signed_with_ed25519_when_configured(): void
    {
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        config(['licensing.signing_key' => base64_encode($secret)]);
        $this->app->forgetInstance(\App\Services\LicenseSigner::class);

        $subscription = Subscription::factory()->create();
        $response = $this->activate($subscription, 'dev-9', ['nonce' => 'n-123'])->assertOk();

        $verification = $response->json('verification');
        $publicKey = base64_decode($this->getJson('/api/public-key')->assertOk()->json('public_key'));

        $this->assertSame('Ed25519', $verification['alg']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($verification['signature']), $verification['payload'], $publicKey));

        $payload = json_decode($verification['payload'], true);
        $this->assertSame($subscription->license_key, $payload['license_key']);
        $this->assertSame('dev-9', $payload['device_id']);
        $this->assertSame('n-123', $payload['nonce']);
        $this->assertTrue($payload['is_active']);

        // A tampered payload must not verify.
        $tampered = str_replace('"is_active":true', '"is_active":false', $verification['payload']);
        $this->assertFalse(sodium_crypto_sign_verify_detached(base64_decode($verification['signature']), $tampered, $publicKey));
    }
}
