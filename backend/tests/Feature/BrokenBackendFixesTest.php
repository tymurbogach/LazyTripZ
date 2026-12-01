<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Location;
use App\Models\LocationTrip;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Funciones rotas del backend (F05).
 *
 * Fija el comportamiento esperado antes de la implementación: hoy estos
 * tests están en ROJO contra el código actual y deben pasar en verde
 * cuando se apliquen los cambios de F05.
 */
class BrokenBackendFixesTest extends TestCase
{
    use RefreshDatabase;

    private function tripOwnedBy(User $user, string $permission = 'admin'): Trip
    {
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => $permission]);

        return $trip;
    }

    private function tripWithLocation(User $user): array
    {
        $trip = $this->tripOwnedBy($user);
        $location = Location::factory()->create();
        LocationTrip::create([
            'trip_id' => $trip->id,
            'location_id' => $location->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
        ]);

        return [$trip, $location];
    }

    public function test_el_admin_actualiza_el_viaje_y_last_weather_sync_at_no_cambia(): void
    {
        $admin = User::factory()->create();
        $trip = $this->tripOwnedBy($admin);
        $trip->update(['last_weather_sync_at' => '2024-01-01 10:00:00']);

        Passport::actingAs($admin);

        $this->putJson("/api/trips/{$trip->id}", [
            'id' => $trip->id,
            'name' => 'Viaje renovado',
            'adults' => 3,
            'children' => 0,
            'transport' => ['train', 'bus'],
            'last_weather_sync_at' => now()->toDateTimeString(),
        ])->assertOk();

        $trip->refresh();
        $this->assertSame('Viaje renovado', $trip->name);
        $this->assertSame(3, $trip->adults);
        $this->assertSame('2024-01-01 10:00:00', (string) $trip->last_weather_sync_at);
    }

    public function test_un_miembro_no_admin_no_puede_actualizar_el_viaje(): void
    {
        $member = User::factory()->create();
        $trip = $this->tripOwnedBy($member, 'user');

        Passport::actingAs($member);

        $this->putJson("/api/trips/{$trip->id}", [
            'name' => 'Viaje renovado',
        ])->assertForbidden();
    }

    public function test_put_user_ignora_password(): void
    {
        $user = User::factory()->create();

        Passport::actingAs($user);

        $this->putJson('/api/user', [
            'name' => 'Nombre nuevo',
            'password' => 'corta',
        ])->assertOk();

        $user->refresh();
        $this->assertSame('Nombre nuevo', $user->name);
        $this->assertTrue(Hash::check('password', $user->password));
        $this->assertFalse(Hash::check('corta', $user->password));
    }

    public function test_anadir_actividades_acepta_time_of_day_limpio_y_recortado(): void
    {
        $member = User::factory()->create();
        [$trip, $location] = $this->tripWithLocation($member);

        Passport::actingAs($member);

        $this->postJson("/api/trip/{$trip->id}/activities", [
            'activities' => [
                [
                    'description' => 'Paseo por el centro histórico de la ciudad',
                    'day' => now()->toDateString(),
                    'time_of_day' => 'afternoon',
                    'locality' => $location->locality,
                ],
                [
                    'description' => 'Cena en un restaurante típico de la zona',
                    'day' => now()->toDateString(),
                    'time_of_day' => ' afternoon ',
                    'locality' => $location->locality,
                ],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('activities', [
            'trip_id' => $trip->id,
            'description' => 'Paseo por el centro histórico de la ciudad',
            'time_of_day' => 'afternoon',
        ]);
        $this->assertDatabaseHas('activities', [
            'trip_id' => $trip->id,
            'description' => 'Cena en un restaurante típico de la zona',
            'time_of_day' => 'afternoon',
        ]);
    }

    public function test_actualizar_actividades_acepta_time_of_day_afternoon(): void
    {
        $member = User::factory()->create();
        [$trip, $location] = $this->tripWithLocation($member);
        $activity = Activity::factory()->create([
            'trip_id' => $trip->id,
            'location_id' => $location->id,
            'day' => now()->toDateString(),
            'time_of_day' => 'morning',
        ]);

        Passport::actingAs($member);

        $this->putJson("/api/trip/{$trip->id}/activities", [
            'activities' => [
                [
                    'id' => $activity->id,
                    'description' => 'Visita al museo principal de la ciudad',
                    'day' => now()->toDateString(),
                    'time_of_day' => 'afternoon',
                    'locality' => $location->locality,
                ],
            ],
        ])->assertOk();

        $this->assertSame('afternoon', $activity->fresh()->time_of_day);
    }

    public function test_avatar_url_es_null_para_un_usuario_sin_avatar(): void
    {
        $user = User::factory()->create(['avatar' => null]);

        Passport::actingAs($user);

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.avatar_url', null);
    }

    public function test_el_primer_login_de_google_guarda_google_id(): void
    {
        Artisan::call('passport:client', [
            '--personal' => true,
            '--name' => 'Test personal',
            '--provider' => 'users',
        ]);

        // El navegador real pide primero /auth/google y reenvía sus cookies:
        // sin la cookie de estado el callback se rechaza (F19 m2).
        $redirect = $this->get('/auth/google');
        $partes = parse_url((string) $redirect->headers->get('Location'));
        parse_str($partes['query'] ?? '', $query);

        $galletas = [];
        foreach ($redirect->headers->getCookies() as $galleta) {
            $galletas[$galleta->getName()] = $galleta->getValue();
        }

        Socialite::fake('google', GoogleUser::fake([
            'id' => '999888777',
            'name' => 'Persona Nueva',
            'email' => 'persona.nueva@example.com',
            'avatar' => null,
            'email_verified' => true,
        ]));

        $this->withUnencryptedCookies($galletas)
            ->get('/auth/google/callback?state=' . ($query['state'] ?? ''))
            ->assertRedirect('http://localhost:4200/auth/callback');

        $this->assertDatabaseHas('users', [
            'email' => 'persona.nueva@example.com',
            'google_id' => '999888777',
        ]);
    }
}
