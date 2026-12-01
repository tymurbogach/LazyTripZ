<?php

namespace Database\Factories;

use App\Models\Pet;
use App\Models\PetRecomendation;
use App\Models\PetRecommendation;
use App\Models\RecommendationType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PetRecomendation>
 */
class PetRecommendationFactory extends Factory
{
    protected $model = PetRecommendation::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $petRecommendations = [
            'Llevar cartilla de vacunación',
            'Preparar transportín adecuado',
            'Llevar comida específica',
            'Reservar hotel pet-friendly',
            'Programar descansos frecuentes',
            'Llevar juguete favorito',
            'Visitar veterinario antes del viaje',
        ];

        $petReasons = [
            'Requisito obligatorio para viajar',
            'Para un transporte seguro y cómodo',
            'Para evitar problemas digestivos',
            'Para asegurar el alojamiento',
            'Para el bienestar del animal',
            'Para reducir el estrés del viaje',
            'Para verificar el estado de salud',
        ];

        return [
            'recommendation' => fake()->randomElement($petRecommendations),
            'reason' => fake()->randomElement($petReasons),
            'pet_id' => Pet::factory(),
            'recommendation_type_id' => RecommendationType::factory(),
        ];
    }
}
