<?php

namespace Database\Factories;

use App\Models\Pet;
use App\Models\Trip;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Pet>
 */
class PetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => fake()->randomElement(['dog', 'cat']),
            'trip_id' => Trip::factory(),
        ];
    }
}
