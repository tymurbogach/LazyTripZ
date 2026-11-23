<?php

namespace Tests\Feature;

use App\Jobs\GeneratePetRecommendationsJob;
use App\Jobs\GenerateRecommendationsJob;
use App\Models\Location;
use App\Models\LocationTrip;
use App\Models\Pet;
use App\Models\Recommendation;
use App\Models\RecommendationType;
use App\Models\Trip;
use App\Models\User;
use App\Services\RecommendationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Fiabilidad de Gemini y de los jobs de recomendaciones (F08).
 *
 * Todo lo externo va con `Http::fake`: ningún test llama a Gemini,
 * OpenWeather ni Nominatim de verdad.
 */
class RecommendationReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private function tripOwnedBy(User $user, string $permission = 'admin'): Trip
    {
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => $permission]);

        return $trip;
    }

    private function makeType(string $name, string $category = 'general'): RecommendationType
    {
        return RecommendationType::create([
            'name' => $name,
            'label' => $name,
            'prompt_template' => 'Dame 2 recomendaciones útiles.',
            'category' => $category,
            'icon' => 'recommend',
        ]);
    }

    private function tripWithLocation(User $user): Trip
    {
        $trip = $this->tripOwnedBy($user);
        $location = Location::factory()->create();
        LocationTrip::create([
            'trip_id' => $trip->id,
            'location_id' => $location->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
        ]);

        return $trip->refresh();
    }

    private function locationsPayload(): array
    {
        return [[
            'name' => 'Madrid',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
        ]];
    }

    private function fakeGeminiOk(array $items): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($items)]]],
                ]],
            ], 200),
        ]);
    }

    private function fakeGeminiStatus(int $status): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'fake'], $status),
        ]);
    }

    /**
     * Ejecuta el worker de cola hasta agotar los reintentos del job
     * (tries = 3 con backoff de 30s): tras cada pase se reabre la ventana
     * de disponibilidad para no esperar el backoff real.
     */
    private function runWorkerUntilExhausted(int $passes = 3): void
    {
        for ($i = 0; $i < $passes; $i++) {
            Artisan::call('queue:work', ['--once' => true]);
            DB::table('jobs')->update(['available_at' => 0]);
        }
    }

    public function test_gemini_200_el_job_crea_filas(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $type = $this->makeType('alojamiento');

        $this->fakeGeminiOk([
            ['recomendacion' => 'Hotel Centro', 'motivo' => 'Bien situado'],
            ['recomendacion' => 'Hostal Norte', 'motivo' => 'Barato'],
        ]);

        (new GenerateRecommendationsJob($this->locationsPayload(), 'alojamiento', $trip->id))
            ->handle(app(RecommendationService::class));

        $this->assertSame(2, Recommendation::where('trip_id', $trip->id)
            ->where('recommendation_type_id', $type->id)->count());
        $this->assertDatabaseHas('recommendations', [
            'trip_id' => $trip->id,
            'recommendation_type_id' => $type->id,
            'recommendation' => 'Hotel Centro',
            'reason' => 'Bien situado',
        ]);
    }

    public function test_gemini_404_el_job_acaba_en_failed_jobs_sin_filas(): void
    {
        config(['queue.default' => 'database']);

        $user = User::factory()->create();
        $trip = $this->tripWithLocation($user);
        $this->makeType('alojamiento');

        Passport::actingAs($user);

        $this->fakeGeminiStatus(404);

        $this->postJson("/api/trip/{$trip->id}/recommendations", [
            'recommendations_types' => [['name' => 'alojamiento']],
        ])->assertOk();

        $this->runWorkerUntilExhausted();

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString(
            'Gemini API error [404]',
            (string) DB::table('failed_jobs')->first()->exception
        );
        $this->assertSame(0, Recommendation::where('trip_id', $trip->id)->count());
    }

    public function test_gemini_500_el_job_acaba_en_failed_jobs_sin_filas(): void
    {
        config(['queue.default' => 'database']);

        $user = User::factory()->create();
        $trip = $this->tripWithLocation($user);
        $this->makeType('cultura');

        Passport::actingAs($user);

        $this->fakeGeminiStatus(500);

        $this->postJson("/api/trip/{$trip->id}/recommendations", [
            'recommendations_types' => [['name' => 'cultura']],
        ])->assertOk();

        $this->runWorkerUntilExhausted();

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString(
            'Gemini API error [500]',
            (string) DB::table('failed_jobs')->first()->exception
        );
        $this->assertSame(0, Recommendation::where('trip_id', $trip->id)->count());
    }

    public function test_repetir_el_job_con_exito_no_duplica_filas_del_tipo(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $type = $this->makeType('alojamiento');
        $otherType = $this->makeType('cultura');

        Recommendation::create([
            'trip_id' => $trip->id,
            'recommendation_type_id' => $otherType->id,
            'recommendation' => 'Museo Nacional',
            'reason' => 'Imprescindible',
        ]);

        $this->fakeGeminiOk([
            ['recomendacion' => 'Hotel Centro', 'motivo' => 'Bien situado'],
            ['recomendacion' => 'Hostal Norte', 'motivo' => 'Barato'],
        ]);

        $service = app(RecommendationService::class);
        (new GenerateRecommendationsJob($this->locationsPayload(), 'alojamiento', $trip->id))->handle($service);
        (new GenerateRecommendationsJob($this->locationsPayload(), 'alojamiento', $trip->id))->handle($service);

        $this->assertSame(2, Recommendation::where('trip_id', $trip->id)
            ->where('recommendation_type_id', $type->id)->count());
        // El tipo no solicitado conserva su fila.
        $this->assertSame(1, Recommendation::where('trip_id', $trip->id)
            ->where('recommendation_type_id', $otherType->id)->count());
    }

    public function test_pet_job_descarta_pet_id_ajeno_sin_error(): void
    {
        $owner = User::factory()->create();
        $trip = $this->tripOwnedBy($owner);
        $otherTrip = $this->tripOwnedBy(User::factory()->create());

        $pet = Pet::factory()->create(['trip_id' => $trip->id, 'type' => 'dog']);
        $foreignPet = Pet::factory()->create(['trip_id' => $otherTrip->id, 'type' => 'cat']);

        $type = $this->makeType('alojamiento_mascotas', 'mascotas');

        $this->fakeGeminiOk([
            ['pet_id' => [$pet->id], 'recomendacion' => 'Hotel dog-friendly', 'motivo' => 'Acepta perros'],
            ['pet_id' => [$foreignPet->id], 'recomendacion' => 'Hotel cats', 'motivo' => 'Acepta gatos'],
        ]);

        $job = new GeneratePetRecommendationsJob(
            $this->locationsPayload(),
            'alojamiento_mascotas',
            $trip->id,
            [
                ['id' => $pet->id, 'type' => 'dog'],
                ['id' => $foreignPet->id, 'type' => 'cat'],
            ]
        );

        // No debe lanzar: el pet_id ajeno se descarta sin error.
        $job->handle(app(RecommendationService::class));

        $this->assertSame(1, DB::table('pet_recommendations')
            ->where('pet_id', $pet->id)
            ->where('recommendation_type_id', $type->id)->count());
        $this->assertSame(0, DB::table('pet_recommendations')
            ->where('pet_id', $foreignPet->id)->count());
        Http::assertSentCount(1);
    }

    public function test_pet_job_repetido_no_duplica_filas(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $pet = Pet::factory()->create(['trip_id' => $trip->id, 'type' => 'dog']);
        $type = $this->makeType('alojamiento_mascotas', 'mascotas');

        $this->fakeGeminiOk([
            ['pet_id' => [$pet->id], 'recomendacion' => 'Hotel dog-friendly', 'motivo' => 'Acepta perros'],
        ]);

        $service = app(RecommendationService::class);
        $makeJob = fn () => new GeneratePetRecommendationsJob(
            $this->locationsPayload(),
            'alojamiento_mascotas',
            $trip->id,
            [['id' => $pet->id, 'type' => 'dog']]
        );

        $makeJob()->handle($service);
        $makeJob()->handle($service);

        $this->assertSame(1, DB::table('pet_recommendations')
            ->where('pet_id', $pet->id)
            ->where('recommendation_type_id', $type->id)->count());
    }
}
