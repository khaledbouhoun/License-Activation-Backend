<?php

namespace App\Services\Cloudflare;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper over the Cloudflare API v4 (tunnels, tunnel configuration,
 * zones and DNS records). Credentials come from config/cloudflare.php only.
 *
 * @see https://developers.cloudflare.com/api/resources/zero_trust/subresources/tunnels/
 */
class CloudflareClient
{
    public function __construct(
        private readonly string $apiToken,
        private readonly string $accountId,
        private readonly string $baseUrl = 'https://api.cloudflare.com/client/v4',
        private readonly int $timeout = 20,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            (string) config('cloudflare.api_token', ''),
            (string) config('cloudflare.account_id', ''),
            (string) config('cloudflare.base_url', 'https://api.cloudflare.com/client/v4'),
            (int) config('cloudflare.timeout', 20),
        );
    }

    public function configured(): bool
    {
        return $this->apiToken !== '' && $this->accountId !== '';
    }

    // ---- Tunnels ---------------------------------------------------------

    public function createTunnel(string $name): array
    {
        return $this->send('post', $this->account('cfd_tunnel'), ['name' => $name, 'config_src' => 'cloudflare']);
    }

    public function getTunnel(string $tunnelId): array
    {
        return $this->send('get', $this->account("cfd_tunnel/{$tunnelId}"));
    }

    /** @return array<int, array> tunnels of the account that are not deleted */
    public function listTunnels(): array
    {
        return $this->send('get', $this->account('cfd_tunnel'), ['is_deleted' => 'false', 'per_page' => 1000]);
    }

    public function getTunnelToken(string $tunnelId): string
    {
        $result = $this->send('get', $this->account("cfd_tunnel/{$tunnelId}/token"));

        return is_string($result) ? $result : (string) ($result['token'] ?? '');
    }

    public function getConnections(string $tunnelId): array
    {
        return $this->send('get', $this->account("cfd_tunnel/{$tunnelId}/connections"));
    }

    public function cleanupConnections(string $tunnelId): void
    {
        $this->send('delete', $this->account("cfd_tunnel/{$tunnelId}/connections"));
    }

    public function deleteTunnel(string $tunnelId): void
    {
        $this->send('delete', $this->account("cfd_tunnel/{$tunnelId}"));
    }

    /** @param array<int, array{hostname?: string, service: string}> $ingress */
    public function putConfiguration(string $tunnelId, array $ingress): void
    {
        $this->send('put', $this->account("cfd_tunnel/{$tunnelId}/configurations"), ['config' => ['ingress' => $ingress]]);
    }

    // ---- Zones and DNS ---------------------------------------------------

    public function listZones(): array
    {
        return $this->send('get', 'zones', ['account.id' => $this->accountId, 'status' => 'active', 'per_page' => 50]);
    }

    public function getZone(string $zoneId): array
    {
        return $this->send('get', "zones/{$zoneId}");
    }

    public function findDnsRecords(string $zoneId, string $name): array
    {
        return $this->send('get', "zones/{$zoneId}/dns_records", ['name' => $name]);
    }

    public function getDnsRecord(string $zoneId, string $recordId): array
    {
        return $this->send('get', "zones/{$zoneId}/dns_records/{$recordId}");
    }

    public function createTunnelCname(string $zoneId, string $hostname, string $tunnelId): array
    {
        return $this->send('post', "zones/{$zoneId}/dns_records", [
            'type' => 'CNAME',
            'name' => $hostname,
            'content' => self::tunnelTarget($tunnelId),
            'proxied' => true,
            'comment' => 'Managed by Softel Control',
        ]);
    }

    public function deleteDnsRecord(string $zoneId, string $recordId): void
    {
        $this->send('delete', "zones/{$zoneId}/dns_records/{$recordId}");
    }

    public static function tunnelTarget(string $tunnelId): string
    {
        return $tunnelId.'.cfargotunnel.com';
    }

    // ---- Transport -------------------------------------------------------

    private function account(string $path): string
    {
        return "accounts/{$this->accountId}/{$path}";
    }

    private function request(): PendingRequest
    {
        if (! $this->configured()) {
            throw new CloudflareNotConfiguredException();
        }

        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withToken($this->apiToken)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    private function send(string $method, string $path, array $data = []): mixed
    {
        try {
            /** @var Response $response */
            $response = $this->request()->{$method}($path, $data);
        } catch (ConnectionException) {
            throw new CloudflareException('Could not reach the Cloudflare API.', 504);
        }

        $body = $response->json() ?? [];

        if ($response->failed() || ($body['success'] ?? false) !== true) {
            $errors = $body['errors'] ?? [];
            $message = collect($errors)->pluck('message')->filter()->implode(' ') ?: 'Cloudflare API error (HTTP '.$response->status().').';

            throw new CloudflareException($message, $response->status() === 404 ? 404 : 502, $errors);
        }

        return $body['result'] ?? null;
    }
}
