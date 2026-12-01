<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Location;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Borrado de cuenta (F15): vista previa, borrado total y limpieza de ficheros.
 *
 * Fijan comportamiento observable (estado HTTP, filas en BD, ficheros en
 * disco, claves JSON); nunca el código. Hoy pasan en verde con el borrado
 * implementado.
 */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function createPersonalClient(): void
    {
        Artisan::call('passport:client', [
            '--personal' => true,
            '--name' => 'Test personal',
            '--provider' => 'users',
        ]);
    }

    private function tripWithMember(User $user, string $permission = 'admin'): Trip
    {
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => $permission]);

        return $trip;
    }

    private function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    private function jpgBytes(): string
    {
        return base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAAAP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AK//9k=');
    }

    private function pngFile(string $name = 'foto.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pngBytes());
    }

    private function jpgFile(string $name = 'foto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->jpgBytes());
    }

    /** Busca un valor en cualquier nivel del JSON sin fijar la envoltura. */
    private function jsonContains(mixed $json, string $key, mixed $value): bool
    {
        if (is_array($json)) {
            foreach ($json as $k => $v) {
                if ($k === $key && $v === $value) {
                    return true;
                }
                if ($this->jsonContains($v, $key, $value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function validDiaryPayload(): array
    {
        return [
            'description' => 'Una entrada de diario válida y larga',
            'date' => now()->format('Y-m-d'),
        ];
    }

    // Vista previa: GET /api/user/deletion-preview.

    public function test_preview_sin_autenticacion_responde_401(): void
    {
        $this->getJson('/api/user/deletion-preview')->assertUnauthorized();
    }

    public function test_preview_vacia_sin_viajes_que_requieran_decision(): void
    {
        $user = User::factory()->create();
        $otro = User::factory()->create();

        // Miembro sin admin: no decide.
        $ajeno = $this->tripWithMember($otro, 'admin');
        $ajeno->users()->attach($user->id, ['permission' => 'user']);

        // Viaje de un solo miembro: se borra solo, sin decisión.
        $this->tripWithMember($user, 'admin');

        // Co-admin con otro admin: no es el último admin.
        $compartido = $this->tripWithMember($user, 'admin');
        $compartido->users()->attach($otro->id, ['permission' => 'admin']);

        Passport::actingAs($user);

        $response = $this->getJson('/api/user/deletion-preview')->assertOk();

        $this->assertSame([], $response->json('data.trips'));
    }

    public function test_preview_lista_solo_viajes_donde_es_ultimo_admin(): void
    {
        $user = User::factory()->create();
        $companero = User::factory()->create();
        $extra = User::factory()->create();

        // Único viaje que requiere decisión: último admin con más miembros.
        $decide = $this->tripWithMember($user, 'admin');
        $decide->users()->attach($companero->id, ['permission' => 'user']);
        $decide->users()->attach($extra->id, ['permission' => 'user']);

        // Ruido que no debe salir: miembro raso, viaje propio y co-admin.
        $ajeno = $this->tripWithMember($companero, 'admin');
        $ajeno->users()->attach($user->id, ['permission' => 'user']);
        $this->tripWithMember($user, 'admin');
        $coadmin = $this->tripWithMember($user, 'admin');
        $coadmin->users()->attach($companero->id, ['permission' => 'admin']);

        Passport::actingAs($user);

        $response = $this->getJson('/api/user/deletion-preview')->assertOk();

        $trips = $response->json('data.trips');
        $this->assertCount(1, $trips);
        $this->assertSame($decide->id, $trips[0]['id']);
        // El campo de título es el que usa Trip.
        $this->assertSame($decide->name, $trips[0]['name']);

        $memberIds = collect($trips[0]['members'])->pluck('id')->all();
        $this->assertContains($companero->id, $memberIds);
        $this->assertContains($extra->id, $memberIds);

        foreach ($trips[0]['members'] as $member) {
            foreach (['id', 'name', 'username', 'avatar_url', 'permission'] as $key) {
                $this->assertArrayHasKey($key, $member);
            }
            foreach (['email', 'password', 'google_id', 'must_set_password'] as $sensible) {
                $this->assertArrayNotHasKey($sensible, $member);
            }
        }
    }

    // DELETE /api/user: autenticación y validación sin borrado.

    public function test_borrado_sin_autenticacion_responde_401(): void
    {
        $this->deleteJson('/api/user', ['current_password' => 'sea-lo-que-sea'])
            ->assertUnauthorized();
    }

    public function test_borrado_con_password_erronea_responde_422_sin_borrar_nada(): void
    {
        Storage::fake('public');
        $this->createPersonalClient();
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        Storage::disk('public')->put('avatars/mia.jpg', 'avatar');
        $user->avatar = 'avatars/mia.jpg';
        $user->save();

        $trip = $this->tripWithMember($user, 'admin');
        Storage::disk('public')->put('diaries/entrada.jpg', 'diario');
        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id, 'image_path' => 'diaries/entrada.jpg']
        ));
        $tokenId = $user->createToken('Movil')->token->id;

        Passport::actingAs($user);

        $this->deleteJson('/api/user', ['current_password' => 'otra-erronea'])
            ->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
        $this->assertDatabaseHas('diaries', ['id' => $diary->id]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $tokenId]);
        Storage::disk('public')->assertExists('avatars/mia.jpg');
        Storage::disk('public')->assertExists('diaries/entrada.jpg');
    }

    public function test_borrado_sin_password_responde_422_sin_borrar_nada(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $trip = $this->tripWithMember($user, 'admin');

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [])->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
    }

    public function test_borrado_cuenta_google_sin_password_propia_responde_403_sin_borrar_nada(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('temporal-aleatoria'),
            'must_set_password' => true,
        ]);
        $trip = $this->tripWithMember($user, 'admin');
        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id]
        ));

        Passport::actingAs($user);

        $response = $this->deleteJson('/api/user', ['current_password' => 'cualquiera']);
        $response->assertForbidden();
        $this->assertTrue(
            $this->jsonContains($response->json(), 'must_set_password', true),
            'el 403 debe señalar must_set_password'
        );

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
        $this->assertDatabaseHas('diaries', ['id' => $diary->id]);
    }

    public function test_borrado_ultimo_admin_sin_decisiones_responde_422_con_viajes_sin_borrar_nada(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $companero = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        $trip->users()->attach($companero->id, ['permission' => 'user']);
        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id]
        ));

        Passport::actingAs($user);

        $response = $this->deleteJson('/api/user', ['current_password' => 'correcta-secreta-1']);
        $response->assertUnprocessable();
        $this->assertTrue(
            $this->jsonContains($response->json(), 'id', $trip->id),
            'el 422 debe listar el viaje pendiente'
        );
        $this->assertTrue(
            $this->jsonContains($response->json(), 'id', $companero->id),
            'el 422 debe listar a los miembros del viaje pendiente'
        );

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
        $this->assertDatabaseHas('trip_user', ['trip_id' => $trip->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('diaries', ['id' => $diary->id]);
    }

    public function test_borrado_traspaso_a_no_miembro_responde_422_sin_borrar_nada(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $companero = User::factory()->create();
        $ajeno = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        $trip->users()->attach($companero->id, ['permission' => 'user']);

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
            'decisions' => [[
                'trip_id' => $trip->id,
                'action' => 'transfer',
                'new_admin_user_id' => $ajeno->id,
            ]],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
        $this->assertSame(
            'admin',
            $trip->users()->where('user_id', $user->id)->first()->pivot->permission
        );
    }

    public function test_borrado_con_viaje_duplicado_en_decisiones_responde_422(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $companero = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        $trip->users()->attach($companero->id, ['permission' => 'user']);

        Passport::actingAs($user);

        // El mismo viaje dos veces en `decisions` no tiene sentido: el
        // `distinct` del FormRequest lo rechaza antes de tocar nada.
        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
            'decisions' => [
                ['trip_id' => $trip->id, 'action' => 'delete', 'confirm' => true],
                ['trip_id' => $trip->id, 'action' => 'delete', 'confirm' => true],
            ],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
    }

    public function test_borrado_con_delete_sin_confirmacion_responde_422_sin_borrar_nada(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $companero = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        $trip->users()->attach($companero->id, ['permission' => 'user']);

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
            'decisions' => [['trip_id' => $trip->id, 'action' => 'delete']],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
    }

    // DELETE /api/user: caminos de éxito.

    public function test_borrado_miembro_raso_con_delete_confirmado_responde_422_sin_borrar_nada(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create();
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $trip = $this->tripWithMember($admin, 'admin');
        $trip->users()->attach($user->id, ['permission' => 'user']);
        Storage::disk('public')->put('diaries/ajeno.jpg', 'ajeno');
        $diario = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $admin->id, 'image_path' => 'diaries/ajeno.jpg']
        ));

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
            'decisions' => [[
                'trip_id' => $trip->id,
                'action' => 'delete',
                'confirm' => true,
            ]],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
        $this->assertDatabaseHas('trip_user', ['trip_id' => $trip->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('trip_user', ['trip_id' => $trip->id, 'user_id' => $admin->id]);
        $this->assertDatabaseHas('diaries', ['id' => $diario->id]);
        Storage::disk('public')->assertExists('diaries/ajeno.jpg');
    }

    public function test_borrado_con_traspaso_convierte_al_elegido_en_admin_y_conserva_el_viaje(): void
    {
        Storage::fake('public');
        $this->createPersonalClient();
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        Storage::disk('public')->put('avatars/mia.jpg', 'avatar');
        $user->avatar = 'avatars/mia.jpg';
        $user->save();

        $sucesor = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        $trip->users()->attach($sucesor->id, ['permission' => 'user']);
        $lugar = Location::factory()->create();
        $trip->locations()->attach($lugar->id, [
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]);

        Storage::disk('public')->put('diaries/mia.jpg', 'mia');
        Storage::disk('public')->put('diaries/suya.jpg', 'suya');
        $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id, 'image_path' => 'diaries/mia.jpg']
        ));
        $diarioSucesor = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $sucesor->id, 'image_path' => 'diaries/suya.jpg']
        ));

        $tokenId = $user->createToken('Movil')->token->id;
        DB::table('oauth_refresh_tokens')->insert([
            'id' => (string) Str::uuid(),
            'access_token_id' => $tokenId,
            'revoked' => false,
            'expires_at' => now()->addWeek(),
        ]);

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
            'decisions' => [[
                'trip_id' => $trip->id,
                'action' => 'transfer',
                'new_admin_user_id' => $sucesor->id,
            ]],
        ])->assertOk();

        // La cuenta desaparece en todas sus huellas.
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('trip_user', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('diaries', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('oauth_access_tokens', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('oauth_refresh_tokens', ['access_token_id' => $tokenId]);
        Storage::disk('public')->assertMissing('avatars/mia.jpg');
        Storage::disk('public')->assertMissing('diaries/mia.jpg');

        // El viaje sigue con el sucesor como admin y sus datos intactos.
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
        $this->assertSame(
            'admin',
            $trip->users()->where('user_id', $sucesor->id)->first()->pivot->permission
        );
        $this->assertDatabaseHas('locations', ['id' => $lugar->id]);
        $this->assertDatabaseHas('diaries', ['id' => $diarioSucesor->id]);
        Storage::disk('public')->assertExists('diaries/suya.jpg');
    }

    public function test_borrado_confirmado_elimina_el_viaje_compartido_con_sus_ficheros(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $companero = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        $trip->users()->attach($companero->id, ['permission' => 'user']);
        $lugar = Location::factory()->create();
        $trip->locations()->attach($lugar->id, [
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]);

        Storage::disk('public')->put('diaries/borrar.jpg', 'borrar');
        $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id, 'image_path' => 'diaries/borrar.jpg']
        ));

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
            'decisions' => [[
                'trip_id' => $trip->id,
                'action' => 'delete',
                'confirm' => true,
            ]],
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('trips', ['id' => $trip->id]);
        $this->assertDatabaseMissing('diaries', ['trip_id' => $trip->id]);
        Storage::disk('public')->assertMissing('diaries/borrar.jpg');

        // Las ubicaciones se comparten: nunca se borran. El compañero sigue.
        $this->assertDatabaseHas('locations', ['id' => $lugar->id]);
        $this->assertDatabaseHas('users', ['id' => $companero->id]);
    }

    public function test_borrado_sin_mas_miembros_elimina_el_viaje_sin_decisiones(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $trip = $this->tripWithMember($user, 'admin');
        $lugar = Location::factory()->create();
        $trip->locations()->attach($lugar->id, [
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]);
        Storage::disk('public')->put('diaries/solo.jpg', 'solo');
        $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id, 'image_path' => 'diaries/solo.jpg']
        ));

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('trips', ['id' => $trip->id]);
        $this->assertDatabaseMissing('diaries', ['trip_id' => $trip->id]);
        Storage::disk('public')->assertMissing('diaries/solo.jpg');
        $this->assertDatabaseHas('locations', ['id' => $lugar->id]);
    }

    public function test_borrado_conserva_viajes_ajenos_y_borra_solo_su_diario(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);
        $admin = User::factory()->create();
        $trip = $this->tripWithMember($admin, 'admin');
        $trip->users()->attach($user->id, ['permission' => 'user']);

        Storage::disk('public')->put('diaries/mia.jpg', 'mia');
        Storage::disk('public')->put('diaries/admin.jpg', 'admin');
        $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id, 'image_path' => 'diaries/mia.jpg']
        ));
        $diarioAdmin = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $admin->id, 'image_path' => 'diaries/admin.jpg']
        ));

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseHas('trips', ['id' => $trip->id]);
        $this->assertSame(
            'admin',
            $trip->users()->where('user_id', $admin->id)->first()->pivot->permission
        );
        $this->assertDatabaseMissing('diaries', ['user_id' => $user->id]);
        Storage::disk('public')->assertMissing('diaries/mia.jpg');
        $this->assertDatabaseHas('diaries', ['id' => $diarioAdmin->id]);
        Storage::disk('public')->assertExists('diaries/admin.jpg');
    }

    public function test_borrado_elimina_tokens_y_respeta_el_avatar_por_defecto(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('avatars/default.jpg', 'defecto');
        $this->createPersonalClient();
        $user = User::factory()->create([
            'password' => Hash::make('correcta-secreta-1'),
            'avatar' => 'avatars/default.jpg',
        ]);

        $tokenId = $user->createToken('Movil')->token->id;
        DB::table('oauth_refresh_tokens')->insert([
            'id' => (string) Str::uuid(),
            'access_token_id' => $tokenId,
            'revoked' => false,
            'expires_at' => now()->addWeek(),
        ]);

        Passport::actingAs($user);

        $this->deleteJson('/api/user', [
            'current_password' => 'correcta-secreta-1',
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('oauth_access_tokens', ['id' => $tokenId]);
        $this->assertDatabaseMissing('oauth_refresh_tokens', ['access_token_id' => $tokenId]);
        Storage::disk('public')->assertExists('avatars/default.jpg');
    }

    public function test_borrado_limitado_a_10_por_minuto(): void
    {
        // Usa el limitador real de la ruta, sin fakes.
        $user = User::factory()->create(['password' => Hash::make('correcta-secreta-1')]);

        Passport::actingAs($user);

        $ultima = null;
        for ($i = 0; $i < 11; $i++) {
            $ultima = $this->deleteJson('/api/user', ['current_password' => 'erronea']);
        }

        $ultima->assertStatus(429);
    }

    // Limpieza de ficheros en viajes y diario (criterios 3 y 4).

    public function test_borrar_viaje_elimina_los_ficheros_del_diario(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create();
        $trip = $this->tripWithMember($admin, 'admin');
        Storage::disk('public')->put('diaries/viaje.jpg', 'viaje');
        $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $admin->id, 'image_path' => 'diaries/viaje.jpg']
        ));

        Passport::actingAs($admin);

        $this->deleteJson("/api/trips/{$trip->id}")->assertOk();

        $this->assertDatabaseMissing('trips', ['id' => $trip->id]);
        $this->assertDatabaseMissing('diaries', ['trip_id' => $trip->id]);
        Storage::disk('public')->assertMissing('diaries/viaje.jpg');
    }

    public function test_actualizar_diario_con_imagen_sustituye_el_fichero(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        Storage::disk('public')->put('diaries/vieja.jpg', 'vieja');
        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id, 'image_path' => 'diaries/vieja.jpg']
        ));

        Passport::actingAs($user);

        // Laravel no parsea multipart en PUT: el frontend usa POST con _method=PUT.
        $response = $this->post("/api/trip/{$trip->id}/diaries/{$diary->id}", [
            '_method' => 'PUT',
            'image' => $this->jpgFile('nueva.jpg'),
        ]);
        $response->assertOk();

        $nueva = $response->json('data.image_path');
        $this->assertNotEmpty($nueva);
        $this->assertNotSame('diaries/vieja.jpg', $nueva);
        $this->assertSame($nueva, $diary->fresh()->image_path);
        Storage::disk('public')->assertMissing('diaries/vieja.jpg');
        Storage::disk('public')->assertExists($nueva);
    }

    public function test_actualizar_diario_invalido_conserva_fichero_y_fila(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        Storage::disk('public')->put('diaries/vieja.jpg', 'vieja');
        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            [
                'user_id' => $user->id,
                'image_path' => 'diaries/vieja.jpg',
                'description' => 'Descripción original bastante larga',
            ]
        ));

        Passport::actingAs($user);

        $this->post("/api/trip/{$trip->id}/diaries/{$diary->id}", [
            '_method' => 'PUT',
            'description' => 'corta',
            'image' => $this->jpgFile('nueva.jpg'),
        ])->assertUnprocessable();

        $this->assertSame('diaries/vieja.jpg', $diary->fresh()->image_path);
        $this->assertSame('Descripción original bastante larga', $diary->fresh()->description);
        Storage::disk('public')->assertExists('diaries/vieja.jpg');
    }

    public function test_actualizar_diario_con_fallo_de_bd_borra_la_imagen_nueva(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $trip = $this->tripWithMember($user, 'admin');
        Storage::disk('public')->put('diaries/vieja.jpg', 'vieja');
        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            [
                'user_id' => $user->id,
                'image_path' => 'diaries/vieja.jpg',
                'description' => 'Descripción original bastante larga',
            ]
        ));
        // La BD falla DESPUÉS de guardar la imagen nueva en disco.
        Diary::saving(function () {
            throw new \RuntimeException('fallo simulado de BD');
        });

        Passport::actingAs($user);

        // Laravel no parsea multipart en PUT: el frontend usa POST con _method=PUT.
        $this->post("/api/trip/{$trip->id}/diaries/{$diary->id}", [
            '_method' => 'PUT',
            'image' => $this->jpgFile('nueva.jpg'),
        ])->assertStatus(500);

        // Rollback: la fila sigue como estaba y la imagen nueva no queda huérfana.
        $this->assertSame('diaries/vieja.jpg', $diary->fresh()->image_path);
        $this->assertSame('Descripción original bastante larga', $diary->fresh()->description);
        Storage::disk('public')->assertExists('diaries/vieja.jpg');
        $this->assertSame(['diaries/vieja.jpg'], Storage::disk('public')->allFiles('diaries'));
    }
}
