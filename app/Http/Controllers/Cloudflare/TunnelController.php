<?php

namespace App\Http\Controllers\Cloudflare;

use App\Http\Controllers\Controller;
use App\Models\CloudflareTunnel;
use App\Models\CloudflareTunnelRoute;
use App\Rules\LocalServiceUrl;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareNotConfiguredException;
use App\Services\Cloudflare\TunnelManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin API (desktop app, X-Desktop-App-Key) for remotely managed tunnels.
 */
class TunnelController extends Controller
{
    public function __construct(private readonly TunnelManager $tunnels)
    {
    }

    public function zones(): JsonResponse
    {
        return $this->cloudflare(fn () => response()->json($this->tunnels->zones()));
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['client_id' => 'nullable|integer', 'refresh' => 'nullable|boolean']);

        $tunnels = CloudflareTunnel::with(['client:id,name', 'application:id,name', 'routes'])
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->latest()->get();

        if ($request->boolean('refresh', true) && $tunnels->isNotEmpty()) {
            try {
                $this->tunnels->refreshStatuses($tunnels);
            } catch (CloudflareException|CloudflareNotConfiguredException) {
                // The list still loads with the last known status.
            }
        }

        return response()->json($tunnels);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => 'required|integer|exists:clients,id',
            'application_id' => 'nullable|integer|exists:applications,id',
            'name' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', 'unique:cloudflare_tunnels,name'],
        ]);

        return $this->cloudflare(function () use ($data) {
            $tunnel = $this->tunnels->create($data['client_id'], $data['application_id'] ?? null, $data['name']);

            return response()->json($tunnel->load(['client:id,name', 'application:id,name', 'routes']), 201);
        });
    }

    public function show(CloudflareTunnel $tunnel): JsonResponse
    {
        return $this->cloudflare(function () use ($tunnel) {
            $connections = $this->tunnels->details($tunnel);

            return response()->json(
                $tunnel->load(['client:id,name', 'application:id,name', 'routes'])->toArray() + ['connections' => $connections]
            );
        });
    }

    public function install(CloudflareTunnel $tunnel): JsonResponse
    {
        return $this->cloudflare(fn () => response()
            ->json($this->tunnels->installInstructions($tunnel))
            ->header('Cache-Control', 'no-store, private'));
    }

    public function destroy(CloudflareTunnel $tunnel): JsonResponse
    {
        return $this->cloudflare(function () use ($tunnel) {
            $this->tunnels->delete($tunnel);

            return response()->json(['message' => 'Tunnel deleted successfully']);
        });
    }

    public function storeRoute(Request $request, CloudflareTunnel $tunnel): JsonResponse
    {
        $data = $this->validateRoute($request);

        return $this->cloudflare(fn () => response()->json(
            $this->tunnels->addRoute($tunnel, $data['subdomain'], $data['zone_id'], $data['service_url']), 201
        ));
    }

    public function updateRoute(Request $request, CloudflareTunnel $tunnel, CloudflareTunnelRoute $route): JsonResponse
    {
        abort_unless($route->cloudflare_tunnel_id === $tunnel->id, 404);
        $data = $this->validateRoute($request);

        return $this->cloudflare(fn () => response()->json(
            $this->tunnels->updateRoute($route, $data['subdomain'], $data['zone_id'], $data['service_url'])
        ));
    }

    public function destroyRoute(CloudflareTunnel $tunnel, CloudflareTunnelRoute $route): JsonResponse
    {
        abort_unless($route->cloudflare_tunnel_id === $tunnel->id, 404);

        return $this->cloudflare(function () use ($route) {
            $this->tunnels->deleteRoute($route);

            return response()->json(['message' => 'Route deleted successfully']);
        });
    }

    private function validateRoute(Request $request): array
    {
        $data = $request->validate([
            'subdomain' => ['required', 'string', 'max:63', 'regex:/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/'],
            'zone_id' => 'required|string|max:64|alpha_num',
            'service_url' => ['required', new LocalServiceUrl()],
        ]);
        $data['subdomain'] = strtolower($data['subdomain']);
        $data['service_url'] = rtrim($data['service_url'], '/');

        return $data;
    }

    /** Map Cloudflare failures to clear JSON errors (never exposing the API token). */
    private function cloudflare(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (CloudflareNotConfiguredException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        } catch (CloudflareException $e) {
            return response()->json(['error' => 'Cloudflare: '.$e->getMessage()], $e->httpStatus === 404 ? 404 : $e->httpStatus);
        }
    }
}
