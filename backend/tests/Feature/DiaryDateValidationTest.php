<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Fecha del diario en español: una fecha futura se rechaza con 422 y el
 * mensaje usa "hoy", no la palabra inglesa "today" (F13).
 */
class DiaryDateValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_fecha_futura_responde_422_en_espanol_con_hoy(): void
    {
        // La lengua de la app en despliegue es el español.
        App::setLocale('es');

        $user = User::factory()->create();
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => 'admin']);
        Passport::actingAs($user);

        $response = $this->postJson("/api/trip/{$trip->id}/diaries", [
            'description' => 'Una descripción de diario válida y larga',
            'date' => now()->addDay()->format('Y-m-d'),
        ]);

        $response->assertStatus(422);
        $mensajes = $response->json('data.date');
        $this->assertNotEmpty($mensajes, 'la fecha futura debe fallar la validación');
        $texto = implode(' ', (array) $mensajes);
        $this->assertStringContainsString('hoy', $texto);
        $this->assertStringNotContainsStringIgnoringCase('today', $texto);
        $this->assertStringNotContainsStringIgnoringCase('tomorrow', $texto);
        $this->assertStringNotContainsStringIgnoringCase('yesterday', $texto);
    }
}
