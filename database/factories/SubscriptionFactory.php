<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\Client;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class SubscriptionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'application_id' => Application::factory(),
            'type_app' => 0,
            'license_key' => implode('-', array_map(fn () => Str::upper(Str::random(4)), range(1, 4))),
            'max_devices' => 2,
            'duration' => 12,
            'start_date' => null,
            'expiry_date' => null,
            'is_active' => 1,
        ];
    }

    /** A subscription whose clock has already started. */
    public function started(string $start = '-1 month', ?int $months = null): static
    {
        return $this->state(function (array $attributes) use ($start, $months) {
            $startDate = now()->modify($start)->startOfDay();

            return [
                'start_date' => $startDate,
                'expiry_date' => Subscription::expiryFrom($startDate, $months ?? $attributes['duration']),
            ];
        });
    }

    public function expired(): static
    {
        return $this->state(fn () => [
            'start_date' => now()->subYear()->startOfDay(),
            'expiry_date' => now()->subDay()->startOfDay(),
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => 0]);
    }
}
