<?php

namespace Tests\Unit;

use App\Models\License;
use App\Models\Subscription;
use App\Services\LicenseSigner;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LicenseSignerTest extends TestCase
{
    public function test_disabled_without_a_valid_key(): void
    {
        config(['licensing.signing_key' => 'not-base64-of-64-bytes']);
        $signer = LicenseSigner::fromConfig();

        $this->assertFalse($signer->enabled());
        $this->assertNull($signer->publicKey());
        $this->assertNull($signer->sign(new Subscription(), new License()));
    }

    public function test_signature_covers_the_licence_state(): void
    {
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $signer = new LicenseSigner($secret);

        $subscription = new Subscription(['license_key' => 'K', 'application_id' => 1, 'type_app' => 1, 'is_active' => 1, 'max_devices' => 2]);
        $subscription->expiry_date = Carbon::parse('2027-01-01');
        $license = new License(['device_id' => 'D']);

        $block = $signer->sign($subscription, $license, 'abc');
        $public = base64_decode($signer->publicKey());

        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($block['signature']), $block['payload'], $public));
        $this->assertSame($signer->keyId(), $block['kid']);
        $this->assertSame('2027-01-01', json_decode($block['payload'], true)['expiry_date']);
    }
}
