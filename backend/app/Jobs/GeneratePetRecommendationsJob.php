<?php

namespace App\Jobs;

use App\Models\Pet;
use App\Models\PetRecommendation;
use App\Models\RecommendationType;
use App\Services\RecommendationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GeneratePetRecommendationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30; // 30s entre reintentos para respetar rate limits de Gemini

    protected $locations;

    protected $type;

    protected $trip_id;

    protected $pets;

    public function __construct(array $locations, string $type, int $trip_id, array $pets)
    {
        $this->locations = $locations;
        $this->type = $type;
        $this->trip_id = $trip_id;
        $this->pets = $pets;
    }

    /**
     * Execute the job.
     *
     * Sin capturas: si Gemini falla, la excepción sube y el job termina
     * en failed_jobs tras agotar sus reintentos. Los pet_id que no pertenecen
     * al viaje se descartan antes de llamar a Gemini, sin error. La escritura
     * es idempotente por (trip, tipo, mascota) dentro de una transacción.
     */
    public function handle(RecommendationService $service): void
    {
        $type_model = RecommendationType::where('name', $this->type)->firstOrFail();

        $tripPetIds = Pet::where('trip_id', $this->trip_id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $pets = collect($this->pets)
            ->filter(fn ($pet) => in_array((int) ($pet['id'] ?? 0), $tripPetIds, true))
            ->values()
            ->all();

        if (empty($pets)) {
            Log::warning('GeneratePetRecommendationsJob without valid pets for trip', [
                'type' => $this->type,
                'trip_id' => $this->trip_id,
            ]);

            return;
        }

        $recommendations = $service->generatePetRecommendationsForEachPet($this->locations, $type_model, $pets);

        DB::transaction(function () use ($type_model, $tripPetIds, $recommendations) {
            PetRecommendation::where('recommendation_type_id', $type_model->id)
                ->whereIn('pet_id', $tripPetIds)
                ->delete();

            foreach ($recommendations as $recommendation) {
                foreach ((array) ($recommendation['pet_id'] ?? []) as $pet_id) {
                    if (! in_array((int) $pet_id, $tripPetIds, true)) {
                        continue;
                    }
                    PetRecommendation::create([
                        'pet_id' => (int) $pet_id,
                        'recommendation_type_id' => $type_model->id,
                        'recommendation' => $recommendation['recomendacion'],
                        'reason' => $recommendation['motivo'],
                    ]);
                }
            }
        });
    }

    /**
     * Registra contexto útil cuando el job agota sus reintentos.
     */
    public function failed(\Throwable $e): void
    {
        Log::error('GeneratePetRecommendationsJob failed', [
            'type' => $this->type,
            'trip_id' => $this->trip_id,
            'pets' => $this->pets,
            'error' => $e->getMessage(),
        ]);
    }
}
