<?php

namespace Tests\Feature;

use App\Jobs\GeneratePetRecommendationsJob;
use App\Models\Location;
use App\Models\LocationTrip;
use App\Models\Pet;
use App\Models\RecommendationType;
use App\Models\Trip;
use App\Models\User;
use App\Services\RecommendationService;
use App\Services\WeatherForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Clima, cuotas y validación de IA (F20).
 *
 * Todo lo externo va con `Http::fake`: ningún test llama a Gemini ni a
 * OpenWeather de verdad. Cada test falla sin su fix correspondiente.
 */
class WeatherAndQuotaTest extends TestCase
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

    private function attachLocation(Trip $trip, ?string $locality = null): LocationTrip
    {
        $location = Location::factory()->create(
            $locality ? ['locality' => $locality] : []
        );

        return LocationTrip::create([
            'trip_id' => $trip->id,
            'location_id' => $location->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
        ]);
    }

    private function forecastEntry(int $timestamp): array
    {
        return [
            'dt' => $timestamp,
            'main' => ['temp' => 21.5],
            'pop' => 0.2,
            'weather' => [['main' => 'Clear']],
        ];
    }

    private function fakeWeatherOk(): void
    {
        $dt = now()->addDay()->timestamp;
        Http::fake([
            '*geo/1.0/direct*' => Http::response([['lat' => 40.4, 'lon' => -3.7]], 200),
            '*data/2.5/forecast*' => Http::response(['list' => [$this->forecastEntry($dt)]], 200),
        ]);
    }

    public function test_url_del_clima_correcta_con_valor_nuevo(): void
    {
        config(['services.openweather.url' => 'https://api.openweathermap.org']);

        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $this->attachLocation($trip);
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $this->postJson("/api/trip/{$trip->id}/weather_forecasts")->assertSuccessful();

        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://api.openweathermap.org/geo/1.0/direct');
        });
        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://api.openweathermap.org/data/2.5/forecast');
        });
    }

    public function test_url_del_clima_correcta_con_valor_antiguo(): void
    {
        // Secretos antiguos guardan la ruta completa; el servicio la recorta una vez.
        config(['services.openweather.url' => 'https://api.openweathermap.org/data/2.5']);

        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $this->attachLocation($trip);
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $this->postJson("/api/trip/{$trip->id}/weather_forecasts")->assertSuccessful();

        // Sin el recorte del valor antiguo, el geo pediría .../data/2.5/geo/...
        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://api.openweathermap.org/geo/1.0/direct');
        });
        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://api.openweathermap.org/data/2.5/forecast');
        });
    }

    public function test_segunda_sincronizacion_no_duplica_filas(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $locationTrip = $this->attachLocation($trip);
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $this->postJson("/api/trip/{$trip->id}/weather_forecasts")->assertSuccessful();
        $first = $locationTrip->weatherForecasts()->count();
        $this->assertSame(1, $first);

        $this->postJson("/api/trip/{$trip->id}/weather_forecasts")->assertSuccessful();
        $this->assertSame(1, $locationTrip->refresh()->weatherForecasts()->count());
    }

    public function test_sexta_peticion_de_clima_responde_429_y_comparte_cubo(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user, 'user');
        $this->attachLocation($trip);
        $type = $this->makeType('tipo_cuota_clima');
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $payload = ['recommendations_types' => [['name' => $type->name]]];

        // 3 recomendaciones + 2 climas = 5 dentro del límite compartido.
        $this->postJson("/api/trip/{$trip->id}/recommendations", $payload)->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/recommendations", $payload)->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/recommendations", $payload)->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/weather_forecasts")->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/weather_forecasts")->assertSuccessful();

        // La sexta (de clima) se rechaza: sin throttle en la ruta de creación pasaría.
        $this->postJson("/api/trip/{$trip->id}/weather_forecasts")->assertTooManyRequests();
    }

    public function test_fallo_total_del_clima_responde_502(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $this->attachLocation($trip);
        Http::fake([
            '*geo/1.0/direct*' => Http::response([], 200),
            '*data/2.5/forecast*' => Http::response(['list' => []], 200),
        ]);

        Passport::actingAs($user);

        $response = $this->postJson("/api/trip/{$trip->id}/weather_forecasts");

        $response->assertStatus(502);
        $response->assertJson(['success' => false]);
        $response->assertJsonPath('data.failed', fn ($failed) => is_array($failed) && count($failed) === 1);
        $this->assertSame(0, $trip->locationTrips()->first()->weatherForecasts()->count());
    }

    public function test_fallo_parcial_del_clima_responde_200_con_avisos(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $this->attachLocation($trip, 'LocalidadOkUnica');
        $this->attachLocation($trip, 'LocalidadFallaUnica');

        $dt = now()->addDay()->timestamp;
        Http::fake(function ($request) use ($dt) {
            $url = $request->url();
            if (str_contains($url, '/geo/1.0/direct')) {
                // Una localidad resuelve y la otra no.
                if (($request->data()['q'] ?? '') !== '' && str_contains((string) ($request->data()['q'] ?? ''), 'LocalidadFallaUnica')) {
                    return Http::response([], 200);
                }

                return Http::response([['lat' => 40.4, 'lon' => -3.7]], 200);
            }

            return Http::response(['list' => [$this->forecastEntry($dt)]], 200);
        });

        Passport::actingAs($user);

        $response = $this->postJson("/api/trip/{$trip->id}/weather_forecasts");

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('data.failed', ['LocalidadFallaUnica']);
        $response->assertJsonPath('data.saved', 1);
    }

    public function test_id_ajeno_no_llega_al_cuerpo_de_gemini(): void
    {
        $owner = User::factory()->create();
        $trip = $this->tripOwnedBy($owner);
        $otherTrip = $this->tripOwnedBy(User::factory()->create());
        $pet = Pet::factory()->create(['trip_id' => $trip->id, 'type' => 'dog']);
        $foreignPet = Pet::factory()->create(['trip_id' => $otherTrip->id, 'type' => 'cat']);
        $this->makeType('alojamiento_mascotas', 'mascotas');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        ['pet_id' => [$pet->id], 'recomendacion' => 'Hotel', 'motivo' => 'Acepta perros'],
                    ])]]],
                ]],
            ], 200),
        ]);

        $job = new GeneratePetRecommendationsJob(
            [['name' => 'Madrid', 'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString()]],
            'alojamiento_mascotas',
            $trip->id,
            [
                ['id' => $pet->id, 'type' => 'dog'],
                ['id' => $foreignPet->id, 'type' => 'cat'],
            ]
        );
        $job->handle(app(RecommendationService::class));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($foreignPet) {
            // El prompt lista cada mascota como "con ID {id}": el ajeno no aparece.
            $text = (string) json_encode($request->data());

            return ! str_contains($text, 'ID '.$foreignPet->id);
        });
        Http::assertSent(function ($request) use ($pet) {
            // La mascota propia sí llega al cuerpo que lee Gemini.
            $text = (string) json_encode($request->data());

            return str_contains($text, 'ID '.$pet->id);
        });
    }

    public function test_geocodificacion_fallida_no_se_cachea(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $locationTrip = $this->attachLocation($trip, 'CacheFallaUnica');
        $location = $locationTrip->location;

        Http::fake([
            '*geo/1.0/direct*' => Http::response([], 200),
        ]);

        $service = app(WeatherForecastService::class);
        $service->getWeatherForecastFromApi($location, now()->toDateString(), now()->addDay()->toDateString());
        $service->getWeatherForecastFromApi($location, now()->toDateString(), now()->addDay()->toDateString());

        $geoCalls = Http::recorded(fn ($request) => str_contains($request->url(), '/geo/1.0/direct'));
        // Sin el fix el fallo quedaría cacheado y solo habría una llamada.
        $this->assertCount(2, $geoCalls);
    }

    public function test_gemini_429_reintenta_y_luego_crea(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $this->makeType('alojamiento');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['error' => 'límite'], 429)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            ['recomendacion' => 'Hotel Centro', 'motivo' => 'Bien situado'],
                        ])]]],
                    ]],
                ], 200),
        ]);

        $items = app(RecommendationService::class)->generateRecommendations(
            [['name' => 'Madrid', 'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString()]],
            RecommendationType::where('name', 'alojamiento')->firstOrFail()
        );

        $this->assertSame('Hotel Centro', $items[0]['recomendacion']);
        Http::assertSentCount(2);
    }

    public function test_mas_de_23_tipos_responde_422(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);

        // 24 tipos DISTINTOS: con copias del mismo tipo el 422 llegaría por
        // `distinct` y este test no cubriría el `max:23`. Así solo el tope
        // puede rechazar la petición.
        $names = [];
        for ($i = 0; $i < 24; $i++) {
            $names[] = ['name' => $this->makeType('tipo_limite_23_'.$i)->name];
        }
        $big = ['recommendations_types' => $names];

        Passport::actingAs($user);

        $this->postJson("/api/trip/{$trip->id}/recommendations", $big)->assertUnprocessable();
        Pet::factory()->create(['trip_id' => $trip->id]);
        $this->postJson("/api/trip/{$trip->id}/pet_recommendations", $big)->assertUnprocessable();
    }

    public function test_tipos_repetidos_responden_422(): void
    {
        Bus::fake();
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $type = $this->makeType('tipo_repetido_distinct');

        Passport::actingAs($user);

        // El mismo tipo dos veces: sin "distinct" pasaría y encolaría dos jobs.
        $dup = ['recommendations_types' => [['name' => $type->name], ['name' => $type->name]]];

        $this->postJson("/api/trip/{$trip->id}/recommendations", $dup)->assertUnprocessable();
        Pet::factory()->create(['trip_id' => $trip->id]);
        $this->postJson("/api/trip/{$trip->id}/pet_recommendations", $dup)->assertUnprocessable();
    }

    public function test_tope_de_10_mascotas_por_viaje_responde_422(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        Pet::factory()->count(9)->create(['trip_id' => $trip->id]);

        Passport::actingAs($user);

        // Pasa el tope del viaje (9 + 2): el max: por petición ya no existe
        // porque era redundante con este tope (cualquier exceso por petición
        // supera también el del viaje), así que este test cubre ambos casos.
        $this->postJson("/api/trip/{$trip->id}/pets", [
            'pets' => [['type' => 'dog'], ['type' => 'cat']],
        ])->assertUnprocessable();
        $this->assertSame(9, $trip->pets()->count());
    }

    public function test_put_de_ubicaciones_guarda_el_clima(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $locationTrip = $this->attachLocation($trip, 'LocalidadPutClima');
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        // Sin el return de la transacción esto devolvía 500 (null['success']).
        $response = $this->putJson("/api/trip/{$trip->id}/locations", ['locations' => [[
            'locality' => 'LocalidadPutClima',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]]]);

        $response->assertOk();
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('data.failed', []);
        $this->assertSame(1, $locationTrip->refresh()->weatherForecasts()->count());
    }

    public function test_sexto_put_de_ubicaciones_en_un_minuto_responde_429(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $this->attachLocation($trip, 'LocalidadPutCuota');
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $payload = ['locations' => [[
            'locality' => 'LocalidadPutCuota',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]]];

        // El PUT comparte el cubo "generation": 5 pasan y el 6º se rechaza.
        // Sin el throttle en esta ruta, los 6 pasarían.
        for ($i = 0; $i < 5; $i++) {
            $this->putJson("/api/trip/{$trip->id}/locations", $payload)->assertOk();
        }
        $this->putJson("/api/trip/{$trip->id}/locations", $payload)->assertTooManyRequests();
    }

    public function test_viaje_lejano_sin_cobertura_responde_200_sin_fallo(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $location = Location::factory()->create(['locality' => 'LocalidadLejana']);
        LocationTrip::create([
            'trip_id' => $trip->id,
            'location_id' => $location->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(12)->toDateString(),
        ]);
        // El pronóstico solo trae mañana: no cubre las fechas del viaje.
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $response = $this->postJson("/api/trip/{$trip->id}/weather_forecasts");

        $response->assertOk();
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('data.failed', []);
        $response->assertJsonPath(
            'message',
            fn ($message) => is_string($message) && str_contains($message, '5 días')
        );
    }

    public function test_refresco_solo_pendiente_responde_200_sin_mover_marcador(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $location = Location::factory()->create(['locality' => 'LocalidadPendiente']);
        $locationTrip = LocationTrip::create([
            'trip_id' => $trip->id,
            'location_id' => $location->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(12)->toDateString(),
        ]);
        // El pronóstico solo trae mañana: no cubre las fechas del viaje.
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $response = $this->postJson("/api/trip/{$trip->id}/weather_forecasts/refresh");

        // Pendiente no es fallo: 200 con `failed` vacío y el marcador quieto.
        $response->assertOk();
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('data.failed', []);
        $this->assertNull($trip->refresh()->last_weather_sync_at);
        $this->assertSame(0, $locationTrip->refresh()->weatherForecasts()->count());
    }

    public function test_put_con_fechas_lejanas_guarda_fechas_y_failed_vacio(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $locationTrip = $this->attachLocation($trip, 'LocalidadPutLejana');
        // El pronóstico solo trae mañana: no cubre las fechas lejanas.
        $this->fakeWeatherOk();

        Passport::actingAs($user);

        $response = $this->putJson("/api/trip/{$trip->id}/locations", ['locations' => [[
            'locality' => 'LocalidadPutLejana',
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(12)->toDateString(),
        ]]]);

        // Las fechas siempre se guardan: 200 aunque el clima aún no cubra.
        $response->assertOk();
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('data.failed', []);
        $this->assertSame(now()->addDays(10)->toDateString(), $locationTrip->refresh()->start_date);
    }

    public function test_error_de_la_api_del_clima_responde_502(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $this->attachLocation($trip, 'LocalidadErrorApi');
        Http::fake([
            '*geo/1.0/direct*' => Http::response([['lat' => 40.4, 'lon' => -3.7]], 200),
            '*data/2.5/forecast*' => Http::response(['error' => 'fallo'], 500),
        ]);

        Passport::actingAs($user);

        // Un error real de OpenWeather sí es un fallo total: 502 con la lista.
        $response = $this->postJson("/api/trip/{$trip->id}/weather_forecasts");

        $response->assertStatus(502);
        $response->assertJson(['success' => false]);
        $response->assertJsonPath('data.failed', ['LocalidadErrorApi']);
    }

    public function test_refresco_fallido_conserva_filas_y_marcador(): void
    {
        $user = User::factory()->create();
        $trip = $this->tripOwnedBy($user);
        $locationTrip = $this->attachLocation($trip, 'LocalidadRefresco');

        Passport::actingAs($user);

        // Un solo Http::fake para las dos llamadas: un segundo Http::fake no
        // sustituye al primero (los stubs se acumulan y gana el primero).
        $dt = now()->addDay()->timestamp;
        $forecastCalls = 0;
        Http::fake(function ($request) use (&$forecastCalls, $dt) {
            if (str_contains($request->url(), '/geo/1.0/direct')) {
                return Http::response([['lat' => 40.4, 'lon' => -3.7]], 200);
            }
            $forecastCalls++;
            if ($forecastCalls === 1) {
                return Http::response(['list' => [$this->forecastEntry($dt)]], 200);
            }

            return Http::response(['error' => 'fallo'], 500);
        });

        $this->postJson("/api/trip/{$trip->id}/weather_forecasts/refresh")->assertOk();
        $this->assertSame(1, $locationTrip->refresh()->weatherForecasts()->count());
        $syncedAt = (string) $trip->refresh()->last_weather_sync_at;
        $this->assertNotEmpty($syncedAt);

        // El segundo refresco falla de verdad (500): ni se borran las filas
        // ni se mueve el marcador.
        $this->postJson("/api/trip/{$trip->id}/weather_forecasts/refresh")->assertStatus(502);
        $this->assertSame(1, $locationTrip->refresh()->weatherForecasts()->count());
        $this->assertSame($syncedAt, (string) $trip->refresh()->last_weather_sync_at);
    }
}
