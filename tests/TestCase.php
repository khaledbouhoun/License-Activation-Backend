<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected const ADMIN_KEY = 'test-admin-key-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'licensing.desktop_app_key' => self::ADMIN_KEY,
            'licensing.signing_key' => '',
            'licensing.deactivate_requires_key' => true,
        ]);
    }

    protected function admin(): static
    {
        return $this->withHeaders(['X-Desktop-App-Key' => self::ADMIN_KEY, 'Accept' => 'application/json']);
    }
}
