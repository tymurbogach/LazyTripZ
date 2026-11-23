<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationTrip;
use App\Models\Pet;
use App\Models\RecommendationType;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Toma de cuenta y límites de intentos (F04).
 *
 * Fija el comportamiento esperado antes de la implementación: hoy estos
 * tests están en ROJO contra el código actual (salvo los que ya se cumplan)
 * y deben pasar en verde cuando se apliquen los cambios de F04.
 *
 * Límite fijado para la generación (criterio 5): 5 peticiones por minuto y
 * usuario, compartido entre la generación general, la de mascotas y el
 * refresco de clima. El wizard completo consume 3 (una general + una de
 * mascotas + un refresco de clima), así que 5/min lo permite con margen y
 * frena el abuso de la IA y del clima.
 */
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function tripOwnedBy(User $user, string $permission = 'admin'): Trip
    {
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => $permission]);

        return $trip;
    }

    private function recommendationType(string $name): RecommendationType
    {
        return RecommendationType::factory()->create([
            'name' => $name,
            'label' => 'Etiqueta de prueba',
            'category' => 'general',
            'icon' => 'plane',
        ]);
    }

    public function test_el_login_con_changeme_de_una_cuenta_google_responde_403(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('changeme'),
            'must_set_password' => true,
        ]);

        // El hash valida: el 403 debe venir del flag, no de una contraseña errónea.
        $this->assertTrue(Hash::check('changeme', $user->password));

        $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'changeme',
        ])->assertForbidden();
    }

    public function test_el_sexto_login_fallido_en_un_minuto_responde_429(): void
    {
        $user = User::factory()->create();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/auth/login', [
                'username' => $user->username,
                'password' => 'contrasena-incorrecta',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'contrasena-incorrecta',
        ])->assertTooManyRequests();
    }

    public function test_el_registro_con_contrasena_de_7_caracteres_responde_422(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Usuario Prueba',
            'email' => 'corta7@example.com',
            'username' => 'usuariocorto7',
            'password' => 'siete77',
            'password_confirmation' => 'siete77',
        ])->assertUnprocessable();
    }

    public function test_el_registro_sin_confirmacion_de_contrasena_responde_422(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Usuario Prueba',
            'email' => 'sinconf@example.com',
            'username' => 'usuariosinconf',
            'password' => 'contrasena-valida',
        ])->assertUnprocessable();
    }

    public function test_el_registro_con_confirmacion_distinta_responde_422(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Usuario Prueba',
            'email' => 'distinta@example.com',
            'username' => 'usuariodistinto',
            'password' => 'contrasena-valida',
            'password_confirmation' => 'otra-contrasena',
        ])->assertUnprocessable();
    }

    public function test_la_sexta_generacion_en_un_minuto_responde_429(): void
    {
        Bus::fake();
        Http::fake();

        $member = User::factory()->create();
        $trip = $this->tripOwnedBy($member, 'user');
        Pet::factory()->create(['trip_id' => $trip->id]);
        $location = Location::factory()->create();
        LocationTrip::create([
            'trip_id' => $trip->id,
            'location_id' => $location->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]);
        $typeName = 'tipo_prueba_limite';
        $this->recommendationType($typeName);

        Passport::actingAs($member);

        $generalPayload = ['recommendations_types' => [['name' => $typeName]]];

        // El wizard completo consume 3 (general + mascotas + clima) y cabe en el límite.
        $this->postJson("/api/trip/{$trip->id}/recommendations", $generalPayload)
            ->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/pet_recommendations", $generalPayload)
            ->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/weather_forecasts/refresh")
            ->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/recommendations", $generalPayload)
            ->assertSuccessful();
        $this->postJson("/api/trip/{$trip->id}/recommendations", $generalPayload)
            ->assertSuccessful();

        // La sexta petición de generación en el mismo minuto se rechaza.
        $this->postJson("/api/trip/{$trip->id}/recommendations", $generalPayload)
            ->assertTooManyRequests();
    }

    public function test_el_cambio_de_contrasena_corta_responde_422(): void
    {
        $user = User::factory()->create();

        Passport::actingAs($user);

        $this->postJson('/api/user/password', [
            'password' => 'corta12',
            'password_confirmation' => 'corta12',
        ])->assertUnprocessable();
    }
}
