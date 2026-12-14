<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use RefreshDatabase;

    public static function adminRoutes(): array
    {
        return [
            ['GET', '/api/applications'], ['POST', '/api/applications'],
            ['GET', '/api/clients'], ['PUT', '/api/clients/1'],
            ['GET', '/api/subscriptions'], ['DELETE', '/api/subscriptions/1'],
            ['GET', '/api/licenses'], ['POST', '/api/licenses'],
            ['GET', '/api/admin/ping'],
        ];
    }

    /** @dataProvider adminRoutes */
    public function test_admin_routes_reject_missing_or_wrong_key(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized()->assertExactJson(['error' => 'Unauthorized']);
        $this->withHeader('X-Desktop-App-Key', 'wrong')->json($method, $uri)->assertUnauthorized();
    }

    public function test_correct_key_is_accepted(): void
    {
        $this->admin()->getJson('/api/admin/ping')->assertOk()->assertExactJson(['ok' => true]);
        $this->admin()->getJson('/api/subscriptions')->assertOk();
    }

    public function test_an_unconfigured_key_locks_admin_routes_instead_of_opening_them(): void
    {
        config(['licensing.desktop_app_key' => '']);

        $this->withHeader('X-Desktop-App-Key', '')->getJson('/api/admin/ping')->assertUnauthorized();
        $this->getJson('/api/admin/ping')->assertUnauthorized();
    }

    public function test_key_is_read_from_config_not_from_env_at_runtime(): void
    {
        // Simulates a cached configuration whose value differs from the process env.
        config(['licensing.desktop_app_key' => 'from-config']);

        $this->withHeader('X-Desktop-App-Key', 'from-config')->getJson('/api/admin/ping')->assertOk();
    }

    public function test_public_activation_routes_need_no_admin_key(): void
    {
        $this->postJson('/api/check', [])->assertStatus(422);
        $this->getJson('/api/test')->assertOk();
    }

    public function test_configuration_can_be_cached_and_keeps_the_licensing_settings(): void
    {
        $cached = $this->app->getCachedConfigPath();
        @unlink($cached);

        try {
            $this->assertSame(0, Artisan::call('config:cache'));
            $config = require $cached;

            $this->assertArrayHasKey('licensing', $config);
            $this->assertArrayHasKey('desktop_app_key', $config['licensing']);
            $this->assertArrayHasKey('signing_key', $config['licensing']);
            $this->assertTrue($config['licensing']['deactivate_requires_key']);
        } finally {
            Artisan::call('config:clear');
            @unlink($cached);
        }
    }

    public function test_application_code_never_calls_env_directly(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));

        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && preg_match('/(?<![\w>:$.])env\s*\(/', file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'env() must only be used in config/*.php so config:cache keeps working.');
    }
}
