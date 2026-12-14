<?php

namespace App\Services;

use App\Models\License;
use App\Models\Subscription;

/**
 * Signs licence validation results with Ed25519 so client apps can verify
 * that an "activated" or "valid" answer really came from this server.
 *
 * The signed payload is sent as the exact JSON string that was signed, so
 * clients verify the bytes they received without re-encoding anything.
 */
class LicenseSigner
{
    public const ALGORITHM = 'Ed25519';

    public function __construct(private readonly string $secretKey = '')
    {
    }

    public static function fromConfig(): self
    {
        $encoded = (string) config('licensing.signing_key', '');
        $decoded = $encoded === '' ? '' : base64_decode($encoded, true);

        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            $decoded = '';
        }

        return new self($decoded);
    }

    public function enabled(): bool
    {
        return $this->secretKey !== '';
    }

    public function publicKey(): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        return base64_encode(sodium_crypto_sign_publickey_from_secretkey($this->secretKey));
    }

    public function keyId(): ?string
    {
        $public = $this->publicKey();

        return $public === null ? null : substr(hash('sha256', $public), 0, 16);
    }

    /**
     * Build the "verification" block for an activate/check response,
     * or null when signing is not configured.
     */
    public function sign(Subscription $subscription, License $license, ?string $nonce = null): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $payload = json_encode([
            'license_key' => $subscription->license_key,
            'app_id' => $subscription->application_id,
            'type_app' => $subscription->type_app,
            'device_id' => $license->device_id,
            'is_active' => (bool) $subscription->is_active,
            'max_devices' => $subscription->max_devices,
            'expiry_date' => $subscription->expiry_date?->format('Y-m-d'),
            'issued_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'nonce' => $nonce,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'alg' => self::ALGORITHM,
            'kid' => $this->keyId(),
            'payload' => $payload,
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $this->secretKey)),
        ];
    }
}
