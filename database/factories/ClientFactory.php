<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ClientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'phone' => '0555'.fake()->numerify('######'),
            'email' => fake()->unique()->safeEmail(),
            'address' => fake()->city(),
        ];
    }
}
