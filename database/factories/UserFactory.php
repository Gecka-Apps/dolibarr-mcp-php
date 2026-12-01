<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dolibarr_id' => fake()->unique()->numberBetween(1, 100000),
            'login' => fake()->unique()->userName(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'api_key' => fake()->unique()->sha256(),
            'can_use' => true,
        ];
    }

    /**
     * A Dolibarr administrator, allowed into the administration pages.
     */
    public function admin(): static
    {
        return $this->state(fn(array $attributes) => ['is_admin' => true]);
    }

    /**
     * A user known to the server with no permission granted yet.
     */
    public function withoutAccess(): static
    {
        return $this->state(fn(array $attributes) => ['can_use' => false]);
    }
}
