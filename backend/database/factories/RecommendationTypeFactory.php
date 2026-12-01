<?php

namespace Database\Factories;

use App\Models\RecommendationType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecommendationType>
 */
class RecommendationTypeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->word(),
        ];
    }
}
