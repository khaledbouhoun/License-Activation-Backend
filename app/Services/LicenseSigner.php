<?php

namespace App\Services;

use App\Models\License;
use App\Models\Subscription;

/**
 * Signs licence validation results (ECDSA P-256 / SHA-256, "ES256") so
 * client apps can verify that an "activated" or "valid" answer really came
 * from this server and was not altered or replayed.
 *
 * OpenSSL is used because it is available in every PHP build on the
 * server (the web PHP has no sodium extension). The signed payload is sent
 * as the exact JSON string that was signed, so clients verify the bytes
 * they received without re-encoding anything.
 */
class LicenseSigner
{
    public const ALGORITHM = 'ES256';

    /** @var \OpenSSLAsymmetricKey|null */
    private $privateKey = null;

    public function __construct(string $privateKeyPem = '')
    {
        if ($privateKeyPem !== '' && function_exists('openssl_pkey_get_private')) {
            $key = @openssl_pkey_get_private($privateKeyPem);
            $details = $key ? openssl_pkey_get_details($key) : false;

            if ($details && ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC && ($details['ec']['curve_name'] ?? null) === 'prime256v1') {
                $this->privateKey = $key;
            }
        }
    }

    /**
     * LICENSE_SIGNING_KEY holds the PEM private key, base64 encoded so it fits on one .env line.
     */
    public static function fromConfig(): self
    {
        $encoded = (string) config('licensing.signing_key', '');
        $pem = $encoded === '' ? '' : base64_decode($encoded, true);

        return new self($pem === false ? '' : $pem);
    }

    public static function generatePrivateKeyPem(): string
    {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $key = @openssl_pkey_new($options);

        // Some PHP builds (Windows) ship without an openssl.cnf: use a minimal one.
        if ($key === false) {
            $config = tempnam(sys_get_temp_dir(), 'ossl');
            file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
            $options['config'] = $config;
            $key = openssl_pkey_new($options);
        }

        if ($key === false || ! openssl_pkey_export($key, $pem, null, $options)) {
            throw new \RuntimeException('OpenSSL could not create an EC P-256 key.');
        }

        if (isset($config)) {
            @unlink($config);
        }

        return $pem;
    }

    public function enabled(): bool
    {
        return $this->privateKey !== null;
    }

    /** Public key as PEM (SubjectPublicKeyInfo). */
    public function publicKey(): ?string
    {
        return $this->enabled() ? openssl_pkey_get_details($this->privateKey)['key'] : null;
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

        if (! openssl_sign($payload, $signature, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            return null;
        }

        return [
            'alg' => self::ALGORITHM,
            'kid' => $this->keyId(),
            'payload' => $payload,
            // DER-encoded ECDSA signature, base64.
            'signature' => base64_encode($signature),
        ];
    }
}
