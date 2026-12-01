<?php

namespace App\Jobs;

use App\Models\Recommendation;
use App\Models\RecommendationType;
use App\Services\RecommendationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateRecommendationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30; // 30s entre reintentos para respetar rate limits de Gemini

    protected $locations;

    protected $type;

    protected $trip_id;

    /**
     * Create a new job instance.
     */
    public function __construct(array $locations, string $type, int $trip_id)
    {
        $this->locations = $locations;
        $this->type = $type;
        $this->trip_id = $trip_id;
    }

    /**
     * Execute the job.
     *
     * Sin capturas: si Gemini falla, la excepción sube y el job termina
     * en failed_jobs tras agotar sus reintentos. La escritura es idempotente
     * por (trip, tipo) dentro de una transacción para no duplicar filas.
     */
    public function handle(RecommendationService $service): void
    {
        $type_model = RecommendationType::where('name', $this->type)->firstOrFail();

        $recommendations = $service->generateRecommendations($this->locations, $type_model);

        DB::transaction(function () use ($type_model, $recommendations) {
            Recommendation::where('trip_id', $this->trip_id)
                ->where('recommendation_type_id', $type_model->id)
                ->delete();

            foreach ($recommendations as $item) {
                Recommendation::create([
                    'trip_id' => $this->trip_id,
                    'recommendation_type_id' => $type_model->id,
                    'recommendation' => $item['recomendacion'],
                    'reason' => $item['motivo'],
                ]);
            }
        });
    }

    /**
     * Registra contexto útil cuando el job agota sus reintentos.
     */
    public function failed(\Throwable $e): void
    {
        Log::error('GenerateRecommendationsJob failed', [
            'type' => $this->type,
            'trip_id' => $this->trip_id,
            'error' => $e->getMessage(),
        ]);
    }
}
