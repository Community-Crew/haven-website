<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            // Reserving needs a real one (Phone::isReal()).
            'phone' => '+31631415926',
        ];
    }

    public function withoutPhone(): static
    {
        return $this->state(['phone' => null]);
    }
}
