<?php

namespace Database\Factories;

use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

class LicenseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'subscription_id' => Subscription::factory()->started(),
            'device_id' => fake()->unique()->uuid(),
            'device_model' => 'Test device',
            'last_sync_date' => now(),
            'start_date' => now()->startOfDay(),
            'expiry_date' => fn (array $attributes) => Subscription::find($attributes['subscription_id'])?->expiry_date ?? now()->addYear(),
        ];
    }
}
