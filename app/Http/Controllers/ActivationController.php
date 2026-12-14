<?php

namespace App\Http\Controllers;

use App\Models\License;
use App\Models\Subscription;
use App\Services\LicenseSigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public endpoints used by the client (mobile) applications.
 *
 * Response bodies and status codes are kept identical to the previous
 * production version; the only addition is an optional "verification"
 * block (ECDSA P-256 signature) when a signing key is configured.
 */
class ActivationController extends Controller
{
    public function __construct(private readonly LicenseSigner $signer)
    {
    }

    /**
     * Activate a device with a licence key.
     */
    public function activate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'license_key' => 'required|string|max:64',
            'device_id' => 'required|string|max:255',
            'device_model' => 'nullable|string|max:255',
            'app_id' => 'nullable|numeric',
            'nonce' => 'nullable|string|max:128',
        ]);

        try {
            return DB::transaction(function () use ($validated) {
                // A key only works for the application it was sold for. Without
                // app_id nothing matches, as in the production version.
                $subscription = empty($validated['app_id']) ? null : Subscription::query()
                    ->where('license_key', $validated['license_key'])
                    ->where('application_id', $validated['app_id'])
                    ->lockForUpdate()
                    ->first();

                if (! $subscription) {
                    return response()->json(['error' => 'Invalid license key'], Response::HTTP_UNAUTHORIZED);
                }

                // A disabled subscription stays disabled: activation never re-enables it.
                if (! $subscription->is_active) {
                    return $this->expiredOrInactive();
                }

                // The clock starts once, on the very first activation, and never
                // restarts (not even when every device has been removed).
                if (! $subscription->hasStarted()) {
                    $subscription->start_date = now()->startOfDay();
                    $subscription->expiry_date = Subscription::expiryFrom(now(), $subscription->duration);
                    $subscription->save();
                }

                if ($subscription->isExpired()) {
                    return $this->expiredOrInactive();
                }

                $license = $subscription->licenses()
                    ->where('device_id', $validated['device_id'])
                    ->first();

                if (! $license) {
                    if ($subscription->licenses()->count() >= $subscription->max_devices) {
                        return response()->json(['error' => 'Device limit reached'], Response::HTTP_FORBIDDEN);
                    }

                    $license = $subscription->licenses()->create([
                        'device_id' => $validated['device_id'],
                        'device_model' => $validated['device_model'] ?? null,
                        'last_sync_date' => now(),
                        'start_date' => now()->startOfDay(),
                        'expiry_date' => $subscription->expiry_date,
                    ]);
                }

                return $this->validResponse('Device activated successfully', $subscription, $license, $validated['nonce'] ?? null);
            });
        } catch (\Throwable $e) {
            // Never log the licence key or device id.
            Log::error('Activation error: '.get_class($e).': '.$e->getMessage());

            return response()->json([
                'error' => 'A server error occurred. Please try again later.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Periodic check: is this device still licensed?
     */
    public function check(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'license_key' => 'required|string|max:64',
            'device_id' => 'required|string|max:255',
            'nonce' => 'nullable|string|max:128',
        ]);

        // Matched by licence key only, exactly as before: live clients may send
        // other fields (app_id included) that must not change the result.
        $subscription = Subscription::with([
            'licenses' => fn ($query) => $query->where('device_id', $validated['device_id']),
        ])
            ->where('license_key', $validated['license_key'])
            ->first();

        if (! $subscription) {
            return response()->json(['error' => 'Invalid license key'], Response::HTTP_UNAUTHORIZED);
        }

        if (! $subscription->isUsable()) {
            return $this->expiredOrInactive();
        }

        $license = $subscription->licenses->first();
        if (! $license) {
            return response()->json(['error' => 'Device not registered for this license'], Response::HTTP_FORBIDDEN);
        }

        $license->update(['last_sync_date' => now()]);

        return $this->validResponse('License is valid', $subscription, $license, $validated['nonce'] ?? null);
    }

    /**
     * Release a device from a subscription. The caller must prove it holds
     * the licence key; knowing a subscription id is not enough.
     */
    public function deactivate(Request $request): JsonResponse
    {
        $requiresKey = (bool) config('licensing.deactivate_requires_key', true);

        $validated = $request->validate([
            'license_key' => ($requiresKey ? 'required' : 'nullable').'|string|max:64',
            'device_id' => 'required|string|max:255',
            'subscription_id' => ($requiresKey ? 'nullable' : 'required').'|integer',
        ]);

        $query = License::query()->where('device_id', $validated['device_id']);

        if (! empty($validated['license_key'])) {
            $query->whereHas('subscription', fn ($q) => $q->where('license_key', $validated['license_key']));

            if (! empty($validated['subscription_id'])) {
                $query->where('subscription_id', $validated['subscription_id']);
            }
        } else {
            // Transitional legacy mode (LICENSE_DEACTIVATE_REQUIRES_KEY=false).
            Log::warning('Deactivation without licence key (legacy mode).');
            $query->where('subscription_id', $validated['subscription_id']);
        }

        $license = $query->first();

        if (! $license) {
            return response()->json(['message' => 'License not found'], Response::HTTP_NOT_FOUND);
        }

        $license->delete();

        return response()->json(['message' => 'License deactivated successfully']);
    }

    /**
     * Public verification key for signed responses.
     */
    public function publicKey(): JsonResponse
    {
        if (! $this->signer->enabled()) {
            return response()->json(['error' => 'Signing is not configured'], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'alg' => LicenseSigner::ALGORITHM,
            'kid' => $this->signer->keyId(),
            'public_key' => $this->signer->publicKey(),
        ]);
    }

    private function expiredOrInactive(): JsonResponse
    {
        return response()->json(['error' => 'Subscription expired or inactive'], Response::HTTP_FORBIDDEN);
    }

    private function validResponse(string $message, Subscription $subscription, License $license, ?string $nonce): JsonResponse
    {
        $body = [
            'success' => true,
            'message' => $message,
            'subscription' => $subscription,
            'license' => $license,
        ];

        if ($verification = $this->signer->sign($subscription, $license, $nonce)) {
            $body['verification'] = $verification;
        }

        return response()->json($body, Response::HTTP_OK);
    }
}
