<?php

namespace App\Services\Cloudflare;

use App\Models\CloudflareTunnel;
use App\Models\CloudflareTunnelRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Business rules for remotely managed tunnels (config_src = cloudflare).
 *
 * Every operation is limited to tunnels and DNS records recorded in our own
 * tables: nothing else in the Cloudflare account is listed, changed or
 * deleted. Tunnel tokens are never stored.
 */
class TunnelManager
{
    public const CATCH_ALL = ['service' => 'http_status:404'];

    public function __construct(private readonly CloudflareClient $cloudflare)
    {
    }

    // ---- Zones -----------------------------------------------------------

    /** @return array<int, array{id: string, name: string}> */
    public function zones(): array
    {
        return Cache::remember('cloudflare.zones', 600, fn () => collect($this->cloudflare->listZones())
            ->map(fn ($zone) => ['id' => $zone['id'], 'name' => $zone['name']])
            ->sortBy('name')->values()->all());
    }

    // ---- Tunnels ---------------------------------------------------------

    public function create(int $clientId, ?int $applicationId, string $name): CloudflareTunnel
    {
        $remote = $this->cloudflare->createTunnel($name);

        try {
            return CloudflareTunnel::create([
                'client_id' => $clientId,
                'application_id' => $applicationId,
                'cf_tunnel_id' => $remote['id'],
                'name' => $name,
                'status' => $remote['status'] ?? 'inactive',
                'status_checked_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Do not leave an orphan tunnel in Cloudflare.
            $this->quietly(fn () => $this->cloudflare->deleteTunnel($remote['id']));
            throw $e;
        }
    }

    /**
     * Refresh the status of our tunnels with one Cloudflare call.
     *
     * @param  iterable<CloudflareTunnel>  $tunnels
     */
    public function refreshStatuses(iterable $tunnels): void
    {
        $remote = collect($this->cloudflare->listTunnels())->keyBy('id');

        foreach ($tunnels as $tunnel) {
            $status = $remote->get($tunnel->cf_tunnel_id)['status'] ?? 'deleted';
            $tunnel->forceFill(['status' => $status, 'status_checked_at' => now()])->save();
        }
    }

    /** Live status plus a flat list of the connector's edge connections. */
    public function details(CloudflareTunnel $tunnel): array
    {
        $remote = $this->cloudflare->getTunnel($tunnel->cf_tunnel_id);
        $tunnel->forceFill(['status' => $remote['status'] ?? $tunnel->status, 'status_checked_at' => now()])->save();

        $connections = [];
        foreach ($this->cloudflare->getConnections($tunnel->cf_tunnel_id) ?? [] as $connector) {
            foreach ($connector['conns'] ?? [] as $conn) {
                $connections[] = [
                    'colo_name' => $conn['colo_name'] ?? null,
                    'opened_at' => $conn['opened_at'] ?? null,
                    'origin_ip' => $conn['origin_ip'] ?? null,
                    'client_version' => $connector['version'] ?? ($conn['client_version'] ?? null),
                    'arch' => $connector['arch'] ?? null,
                ];
            }
        }

        return $connections;
    }

    public function installInstructions(CloudflareTunnel $tunnel): array
    {
        $token = $this->cloudflare->getTunnelToken($tunnel->cf_tunnel_id);

        return [
            'download_url' => config('cloudflare.cloudflared_windows_url'),
            'token' => $token,
            'command' => 'cloudflared.exe service install '.$token,
        ];
    }

    public function delete(CloudflareTunnel $tunnel): void
    {
        foreach ($tunnel->routes as $route) {
            $this->deleteOwnDnsRecord($route, $tunnel);
        }

        // Stale connector records block deletion; a running connector will still make it fail.
        $this->quietly(fn () => $this->cloudflare->cleanupConnections($tunnel->cf_tunnel_id));

        try {
            $this->cloudflare->deleteTunnel($tunnel->cf_tunnel_id);
        } catch (CloudflareException $e) {
            if ($e->httpStatus !== 404) {
                throw $e;
            }
        }

        $tunnel->delete();
        Log::info('Cloudflare tunnel deleted', ['tunnel' => $tunnel->cf_tunnel_id]);
    }

    // ---- Routes ----------------------------------------------------------

    public function addRoute(CloudflareTunnel $tunnel, string $subdomain, string $zoneId, string $serviceUrl): CloudflareTunnelRoute
    {
        $zoneName = $this->zoneName($zoneId);
        $hostname = strtolower($subdomain.'.'.$zoneName);
        $this->assertHostnameFree($hostname, $zoneId);

        $route = $tunnel->routes()->create([
            'zone_id' => $zoneId,
            'zone_name' => $zoneName,
            'hostname' => $hostname,
            'service_url' => $serviceUrl,
        ]);

        try {
            $this->pushIngress($tunnel);
            $record = $this->cloudflare->createTunnelCname($zoneId, $hostname, $tunnel->cf_tunnel_id);
            $route->forceFill(['dns_record_id' => $record['id']])->save();
        } catch (\Throwable $e) {
            $route->delete();
            $this->quietly(fn () => $this->pushIngress($tunnel->fresh()));
            throw $e;
        }

        return $route;
    }

    public function updateRoute(CloudflareTunnelRoute $route, string $subdomain, string $zoneId, string $serviceUrl): CloudflareTunnelRoute
    {
        $tunnel = $route->tunnel;
        $zoneName = $route->zone_id === $zoneId ? $route->zone_name : $this->zoneName($zoneId);
        $hostname = strtolower($subdomain.'.'.$zoneName);
        $old = $route->only(['zone_id', 'zone_name', 'hostname', 'service_url', 'dns_record_id']);
        $hostnameChanged = $hostname !== $route->hostname;

        if ($hostnameChanged) {
            $this->assertHostnameFree($hostname, $zoneId, $route->id);
        }

        $route->update(['zone_id' => $zoneId, 'zone_name' => $zoneName, 'hostname' => $hostname, 'service_url' => $serviceUrl]);

        try {
            $this->pushIngress($tunnel);

            if ($hostnameChanged) {
                $record = $this->cloudflare->createTunnelCname($zoneId, $hostname, $tunnel->cf_tunnel_id);
                $route->forceFill(['dns_record_id' => $record['id']])->save();
            }
        } catch (\Throwable $e) {
            $route->forceFill($old)->save();
            $this->quietly(fn () => $this->pushIngress($tunnel->fresh()));
            throw $e;
        }

        if ($hostnameChanged) {
            $previous = new CloudflareTunnelRoute($old);
            $previous->dns_record_id = $old['dns_record_id'];
            $this->deleteOwnDnsRecord($previous, $tunnel);
        }

        return $route->fresh();
    }

    public function deleteRoute(CloudflareTunnelRoute $route): void
    {
        $tunnel = $route->tunnel;

        DB::transaction(function () use ($route, $tunnel) {
            $route->delete();
            $this->pushIngress($tunnel->fresh());
        });

        $this->deleteOwnDnsRecord($route, $tunnel);
    }

    /** Ingress = every route of the tunnel, in order, then the mandatory catch-all. */
    public function ingressFor(CloudflareTunnel $tunnel): array
    {
        return $tunnel->routes()->get()
            ->map(fn (CloudflareTunnelRoute $r) => ['hostname' => $r->hostname, 'service' => $r->service_url, 'originRequest' => (object) []])
            ->push(self::CATCH_ALL)
            ->values()->all();
    }

    private function pushIngress(CloudflareTunnel $tunnel): void
    {
        $this->cloudflare->putConfiguration($tunnel->cf_tunnel_id, $this->ingressFor($tunnel));
    }

    private function zoneName(string $zoneId): string
    {
        $zone = collect($this->zones())->firstWhere('id', $zoneId);

        if (! $zone) {
            throw ValidationException::withMessages(['zone_id' => 'This domain is not in the Cloudflare account.']);
        }

        return $zone['name'];
    }

    private function assertHostnameFree(string $hostname, string $zoneId, ?int $ignoreRouteId = null): void
    {
        $taken = CloudflareTunnelRoute::where('hostname', $hostname)
            ->when($ignoreRouteId, fn ($q) => $q->whereKeyNot($ignoreRouteId))
            ->exists();

        if ($taken || ! empty($this->cloudflare->findDnsRecords($zoneId, $hostname))) {
            throw ValidationException::withMessages(['subdomain' => "{$hostname} is already in use."]);
        }
    }

    /**
     * Delete a route's DNS record only if we created it and it still points
     * to this tunnel; any other record is left untouched.
     */
    private function deleteOwnDnsRecord(CloudflareTunnelRoute $route, CloudflareTunnel $tunnel): void
    {
        if (! $route->dns_record_id) {
            return;
        }

        try {
            $record = $this->cloudflare->getDnsRecord($route->zone_id, $route->dns_record_id);
        } catch (CloudflareException $e) {
            if ($e->httpStatus === 404) {
                return; // already gone
            }
            throw $e;
        }

        if (($record['content'] ?? null) === CloudflareClient::tunnelTarget($tunnel->cf_tunnel_id)
            && strtolower($record['name'] ?? '') === strtolower($route->hostname)) {
            $this->cloudflare->deleteDnsRecord($route->zone_id, $route->dns_record_id);
        } else {
            Log::warning('DNS record not deleted: it no longer points to our tunnel', ['tunnel' => $tunnel->cf_tunnel_id]);
        }
    }

    private function quietly(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::warning('Cloudflare cleanup step failed: '.$e->getMessage());
        }
    }
}
