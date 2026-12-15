<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CloudflareTunnel;
use App\Models\CloudflareTunnelRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Every Cloudflare call is faked: these tests never reach the real API.
 */
class CloudflareTunnelTest extends TestCase
{
    use RefreshDatabase;

    private const ACC = 'acc123';
    private const ZONE = 'zone123';
    private const TID = '11111111-2222-3333-4444-555555555555';
    private const API = 'https://api.cloudflare.com/client/v4';

    /** @var array<int, array> DNS records the fake Cloudflare holds */
    private array $dns = [];
    private array $ingress = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['cloudflare.api_token' => 'cf-test-token', 'cloudflare.account_id' => self::ACC]);
        $this->fakeCloudflare();
    }

    private function ok($result): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['success' => true, 'errors' => [], 'result' => $result]);
    }

    private function fakeCloudflare(array $overrides = []): void
    {
        $acc = self::API.'/accounts/'.self::ACC;
        Http::swap(new \Illuminate\Http\Client\Factory());

        Http::fake($overrides + [
            self::API.'/zones?*' => $this->ok([['id' => self::ZONE, 'name' => 'example.com'], ['id' => 'other', 'name' => 'softel.dz']]),
            "$acc/cfd_tunnel/*/token" => $this->ok('eyJ-secret-token'),
            "$acc/cfd_tunnel/*/connections" => function (Request $r) {
                return $r->method() === 'DELETE' ? $this->ok(null) : $this->ok([[
                    'id' => 'conn', 'version' => '2026.11.0', 'arch' => 'windows_amd64',
                    'conns' => [['colo_name' => 'mrs01', 'opened_at' => '2026-12-15T08:00:00Z', 'origin_ip' => '10.0.0.5']],
                ]]);
            },
            "$acc/cfd_tunnel/*/configurations" => function (Request $r) {
                $this->ingress = json_decode($r->body(), true)['config']['ingress'];

                return $this->ok(['config' => $r->data()['config']]);
            },
            "$acc/cfd_tunnel/*" => function (Request $r) {
                return $r->method() === 'DELETE' ? $this->ok(['id' => self::TID]) : $this->ok(['id' => self::TID, 'status' => 'healthy']);
            },
            "$acc/cfd_tunnel?*" => $this->ok([['id' => self::TID, 'status' => 'healthy'], ['id' => 'someone-elses-tunnel', 'status' => 'healthy']]),
            "$acc/cfd_tunnel" => $this->ok(['id' => self::TID, 'name' => 'clinic', 'status' => 'inactive', 'token' => 'eyJ-secret-token']),
            self::API.'/zones/*/dns_records?*' => function (Request $r) {
                parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);

                return $this->ok(array_values(array_filter($this->dns, fn ($d) => $d['name'] === $q['name'])));
            },
            self::API.'/zones/*/dns_records/*' => function (Request $r) {
                $id = basename(parse_url($r->url(), PHP_URL_PATH));
                if ($r->method() === 'DELETE') {
                    unset($this->dns[$id]);

                    return $this->ok(['id' => $id]);
                }

                return isset($this->dns[$id]) ? $this->ok($this->dns[$id])
                    : Http::response(['success' => false, 'errors' => [['code' => 81044, 'message' => 'Record does not exist.']]], 404);
            },
            self::API.'/zones/*/dns_records' => function (Request $r) {
                $id = 'rec'.(count($this->dns) + 1);
                $this->dns[$id] = ['id' => $id] + $r->data();

                return $this->ok($this->dns[$id]);
            },
        ]);
    }

    private function makeTunnel(): CloudflareTunnel
    {
        return CloudflareTunnel::create(['client_id' => Client::factory()->create()->id, 'cf_tunnel_id' => self::TID, 'name' => 'clinic']);
    }

    private function route(CloudflareTunnel $t, string $sub = 'app', string $url = 'http://localhost:8080')
    {
        return $this->admin()->postJson("/api/cloudflare/tunnels/{$t->id}/routes", ['subdomain' => $sub, 'zone_id' => self::ZONE, 'service_url' => $url]);
    }

    public function test_cloudflare_routes_require_the_admin_key(): void
    {
        $this->getJson('/api/cloudflare/tunnels')->assertUnauthorized();
        $this->postJson('/api/cloudflare/tunnels', [])->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_not_configured_returns_503_without_calling_cloudflare(): void
    {
        config(['cloudflare.api_token' => '']);
        $client = Client::factory()->create();

        $this->admin()->postJson('/api/cloudflare/tunnels', ['client_id' => $client->id, 'name' => 'x1'])
            ->assertStatus(503)->assertJsonPath('error', 'Cloudflare is not configured on the server.');
        Http::assertNothingSent();
    }

    public function test_create_tunnel_for_a_client_stores_no_token(): void
    {
        $client = Client::factory()->create();

        $this->admin()->postJson('/api/cloudflare/tunnels', ['client_id' => $client->id, 'name' => 'clinic'])
            ->assertCreated()
            ->assertJsonPath('cf_tunnel_id', self::TID)
            ->assertJsonPath('client.id', $client->id)
            ->assertJsonMissingPath('token');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/cfd_tunnel')
            && $r['config_src'] === 'cloudflare' && $r['name'] === 'clinic' && $r->hasHeader('Authorization', 'Bearer cf-test-token'));

        $this->assertDatabaseHas('cloudflare_tunnels', ['client_id' => $client->id, 'cf_tunnel_id' => self::TID]);
        $this->assertStringNotContainsString('eyJ-secret-token', json_encode(CloudflareTunnel::first()->getAttributes()));
    }

    public function test_create_tunnel_validates_input(): void
    {
        $this->admin()->postJson('/api/cloudflare/tunnels', ['client_id' => 999, 'name' => 'bad name!'])
            ->assertStatus(422)->assertJsonValidationErrors(['client_id', 'name']);
        Http::assertNothingSent();
    }

    public function test_install_returns_the_real_command_without_caching(): void
    {
        $tunnel = $this->makeTunnel();

        $this->admin()->getJson("/api/cloudflare/tunnels/{$tunnel->id}/install")
            ->assertOk()
            ->assertJsonPath('command', 'cloudflared.exe service install eyJ-secret-token')
            ->assertJsonPath('download_url', 'https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-windows-amd64.exe')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_list_shows_only_our_tunnels_with_live_status_and_filters_by_client(): void
    {
        $tunnel = $this->makeTunnel();
        CloudflareTunnel::create(['client_id' => Client::factory()->create()->id, 'cf_tunnel_id' => 'gone-id', 'name' => 'old']);

        $all = $this->admin()->getJson('/api/cloudflare/tunnels')->assertOk()->json();
        $this->assertCount(2, $all);
        $this->assertSame(['healthy', 'deleted'], collect($all)->sortBy('id')->pluck('status')->values()->all());

        $this->admin()->getJson('/api/cloudflare/tunnels?client_id='.$tunnel->client_id)->assertOk()->assertJsonCount(1);
    }

    public function test_details_include_status_and_connections(): void
    {
        $tunnel = $this->makeTunnel();

        $this->admin()->getJson("/api/cloudflare/tunnels/{$tunnel->id}")
            ->assertOk()
            ->assertJsonPath('status', 'healthy')
            ->assertJsonPath('connections.0.colo_name', 'mrs01')
            ->assertJsonPath('connections.0.client_version', '2026.11.0');
    }

    public function test_add_routes_sets_ingress_with_catch_all_last_and_creates_dns(): void
    {
        $tunnel = $this->makeTunnel();

        $this->route($tunnel, 'App', 'http://localhost:8080/')->assertCreated()
            ->assertJsonPath('hostname', 'app.example.com')
            ->assertJsonPath('public_url', 'https://app.example.com')
            ->assertJsonMissingPath('dns_record_id');
        $this->route($tunnel, 'api', 'https://192.168.1.10:8443')->assertCreated();

        $this->assertSame([
            ['hostname' => 'app.example.com', 'service' => 'http://localhost:8080', 'originRequest' => []],
            ['hostname' => 'api.example.com', 'service' => 'https://192.168.1.10:8443', 'originRequest' => []],
            ['service' => 'http_status:404'],
        ], $this->ingress);

        $this->assertSame(self::TID.'.cfargotunnel.com', $this->dns['rec1']['content']);
        $this->assertTrue($this->dns['rec1']['proxied']);
        $this->assertSame(2, CloudflareTunnelRoute::count());
    }

    public function test_route_validation(): void
    {
        $tunnel = $this->makeTunnel();

        foreach (['ftp://localhost', 'http://user:pw@localhost', 'http://localhost:8080/path', 'localhost:8080', 'http://localhost:99999'] as $bad) {
            $this->route($tunnel, 'app', $bad)->assertStatus(422)->assertJsonValidationErrors('service_url');
        }
        $this->route($tunnel, '-bad-', 'http://localhost')->assertStatus(422)->assertJsonValidationErrors('subdomain');
        $this->admin()->postJson("/api/cloudflare/tunnels/{$tunnel->id}/routes", ['subdomain' => 'app', 'zone_id' => 'notours', 'service_url' => 'http://localhost'])
            ->assertStatus(422)->assertJsonValidationErrors('zone_id');
    }

    public function test_hostname_must_be_unique_and_not_already_in_dns(): void
    {
        $tunnel = $this->makeTunnel();
        $this->route($tunnel, 'app')->assertCreated();
        $this->route($tunnel, 'app')->assertStatus(422)->assertJsonValidationErrors('subdomain');

        $this->dns['foreign'] = ['id' => 'foreign', 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4'];
        $this->route($tunnel, 'www')->assertStatus(422)->assertJsonValidationErrors('subdomain');
        $this->assertArrayHasKey('foreign', $this->dns);
    }

    public function test_edit_route_moves_dns_and_removes_only_our_old_record(): void
    {
        $tunnel = $this->makeTunnel();
        $id = $this->route($tunnel, 'app')->json('id');

        $this->admin()->putJson("/api/cloudflare/tunnels/{$tunnel->id}/routes/{$id}", ['subdomain' => 'portal', 'zone_id' => self::ZONE, 'service_url' => 'http://localhost:9000'])
            ->assertOk()->assertJsonPath('hostname', 'portal.example.com');

        $this->assertSame(['portal.example.com'], array_values(array_column($this->dns, 'name')));
        $this->assertSame('http://localhost:9000', $this->ingress[0]['service']);
        $this->assertSame(['service' => 'http_status:404'], end($this->ingress));
    }

    public function test_edit_service_only_keeps_dns(): void
    {
        $tunnel = $this->makeTunnel();
        $id = $this->route($tunnel, 'app')->json('id');

        $this->admin()->putJson("/api/cloudflare/tunnels/{$tunnel->id}/routes/{$id}", ['subdomain' => 'app', 'zone_id' => self::ZONE, 'service_url' => 'http://localhost:81'])->assertOk();

        $this->assertCount(1, $this->dns);
        $this->assertSame('http://localhost:81', $this->ingress[0]['service']);
    }

    public function test_delete_route_updates_ingress_and_dns(): void
    {
        $tunnel = $this->makeTunnel();
        $a = $this->route($tunnel, 'a')->json('id');
        $this->route($tunnel, 'b')->assertCreated();

        $this->admin()->deleteJson("/api/cloudflare/tunnels/{$tunnel->id}/routes/{$a}")->assertOk();

        $this->assertSame(['b.example.com'], array_values(array_column($this->dns, 'name')));
        $this->assertSame([['hostname' => 'b.example.com', 'service' => 'http://localhost:8080', 'originRequest' => []], ['service' => 'http_status:404']], $this->ingress);
    }

    public function test_route_of_another_tunnel_is_404(): void
    {
        $tunnel = $this->makeTunnel();
        $id = $this->route($tunnel, 'a')->json('id');
        $other = CloudflareTunnel::create(['client_id' => $tunnel->client_id, 'cf_tunnel_id' => 'x', 'name' => 'other']);

        $this->admin()->deleteJson("/api/cloudflare/tunnels/{$other->id}/routes/{$id}")->assertNotFound();
        $this->assertSame(1, CloudflareTunnelRoute::count());
    }

    public function test_delete_tunnel_never_touches_dns_records_that_are_not_ours(): void
    {
        $tunnel = $this->makeTunnel();
        $this->route($tunnel, 'a')->assertCreated();
        // Someone repointed our record elsewhere in the Cloudflare dashboard.
        $this->dns['rec1']['content'] = 'somewhere-else.example.net';
        $this->dns['unrelated'] = ['id' => 'unrelated', 'name' => 'mail.example.com', 'content' => '1.1.1.1'];

        $this->admin()->deleteJson("/api/cloudflare/tunnels/{$tunnel->id}")->assertOk();

        $this->assertArrayHasKey('rec1', $this->dns);
        $this->assertArrayHasKey('unrelated', $this->dns);
        $this->assertSame(0, CloudflareTunnel::count());
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/cfd_tunnel/'.self::TID));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'someone-elses-tunnel'));
    }

    public function test_delete_tunnel_removes_our_dns_records(): void
    {
        $tunnel = $this->makeTunnel();
        $this->route($tunnel, 'a')->assertCreated();
        $this->route($tunnel, 'b')->assertCreated();

        $this->admin()->deleteJson("/api/cloudflare/tunnels/{$tunnel->id}")->assertOk();

        $this->assertSame([], $this->dns);
        $this->assertSame(0, CloudflareTunnelRoute::count());
    }

    public function test_cloudflare_errors_are_reported_and_leave_nothing_behind(): void
    {
        $tunnel = $this->makeTunnel();
        $this->fakeCloudflare([
            self::API.'/zones/*/dns_records' => Http::response(['success' => false, 'errors' => [['code' => 9109, 'message' => 'Unauthorized to access requested resource']]], 403),
        ]);

        $this->route($tunnel, 'a')->assertStatus(502)->assertJsonPath('error', 'Cloudflare: Unauthorized to access requested resource');

        $this->assertSame(0, CloudflareTunnelRoute::count());
        $this->assertSame([['service' => 'http_status:404']], $this->ingress);
    }

    public function test_failed_tunnel_creation_on_cloudflare_saves_nothing(): void
    {
        $this->fakeCloudflare([
            self::API.'/accounts/'.self::ACC.'/cfd_tunnel' => Http::response(['success' => false, 'errors' => [['code' => 1013, 'message' => 'Tunnel name already exists']]], 409),
        ]);

        $this->admin()->postJson('/api/cloudflare/tunnels', ['client_id' => Client::factory()->create()->id, 'name' => 'dup'])
            ->assertStatus(502)->assertJsonPath('error', 'Cloudflare: Tunnel name already exists');
        $this->assertSame(0, CloudflareTunnel::count());
    }

    public function test_client_with_tunnels_cannot_be_deleted(): void
    {
        $tunnel = $this->makeTunnel();

        $this->admin()->deleteJson('/api/clients/'.$tunnel->client_id)->assertStatus(409);
        $this->assertDatabaseHas('clients', ['id' => $tunnel->client_id]);
    }

    public function test_zones_list(): void
    {
        $this->admin()->getJson('/api/cloudflare/zones')->assertOk()
            ->assertExactJson([['id' => self::ZONE, 'name' => 'example.com'], ['id' => 'other', 'name' => 'softel.dz']]);
    }
}
