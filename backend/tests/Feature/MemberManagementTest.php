<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Gestión de miembros y minimización de datos personales (F06).
 *
 * Un viaje nunca puede quedarse sin admin, y las respuestas de miembros
 * solo exponen datos identificativos más el permiso.
 */
class MemberManagementTest extends TestCase
{
    use RefreshDatabase;

    private function tripWithMembers(array $members): Trip
    {
        $trip = Trip::factory()->create();
        foreach ($members as [$user, $permission]) {
            $trip->users()->attach($user->id, ['permission' => $permission]);
        }

        return $trip;
    }

    public function test_degradar_al_ultimo_admin_responde_422_y_sigue_siendolo(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $trip = $this->tripWithMembers([[$admin, 'admin'], [$member, 'user']]);

        Passport::actingAs($admin);

        $this->putJson("/api/trip/{$trip->id}/users/{$admin->id}", ['permission' => 'user'])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertSame(
            'admin',
            $trip->users()->where('user_id', $admin->id)->first()->pivot->permission
        );
    }

    public function test_expulsar_al_ultimo_admin_responde_422_y_sigue_en_el_viaje(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $trip = $this->tripWithMembers([[$admin, 'admin'], [$member, 'user']]);

        Passport::actingAs($admin);

        $this->deleteJson("/api/trip/{$trip->id}/users/{$admin->id}")
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertTrue($trip->users()->where('user_id', $admin->id)->exists());
    }

    public function test_salir_siendo_el_ultimo_admin_responde_422_y_sigue_en_el_viaje(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $trip = $this->tripWithMembers([[$admin, 'admin'], [$member, 'user']]);

        Passport::actingAs($admin);

        $this->deleteJson("/api/trip/{$trip->id}/user")
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertTrue($trip->users()->where('user_id', $admin->id)->exists());
    }

    public function test_con_dos_admins_degradar_a_uno_funciona(): void
    {
        $adminA = User::factory()->create();
        $adminB = User::factory()->create();
        $trip = $this->tripWithMembers([[$adminA, 'admin'], [$adminB, 'admin']]);

        Passport::actingAs($adminA);

        $this->putJson("/api/trip/{$trip->id}/users/{$adminB->id}", ['permission' => 'user'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(
            'user',
            $trip->users()->where('user_id', $adminB->id)->first()->pivot->permission
        );
    }

    public function test_con_dos_admins_un_admin_puede_degradarse_a_si_mismo(): void
    {
        $adminA = User::factory()->create();
        $adminB = User::factory()->create();
        $trip = $this->tripWithMembers([[$adminA, 'admin'], [$adminB, 'admin']]);

        Passport::actingAs($adminA);

        $this->putJson("/api/trip/{$trip->id}/users/{$adminA->id}", ['permission' => 'user'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(
            'user',
            $trip->users()->where('user_id', $adminA->id)->first()->pivot->permission
        );
    }

    public function test_con_dos_admins_expulsar_a_uno_funciona(): void
    {
        $adminA = User::factory()->create();
        $adminB = User::factory()->create();
        $trip = $this->tripWithMembers([[$adminA, 'admin'], [$adminB, 'admin']]);

        Passport::actingAs($adminA);

        $this->deleteJson("/api/trip/{$trip->id}/users/{$adminB->id}")
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertFalse($trip->users()->where('user_id', $adminB->id)->exists());
        $this->assertSame(
            'admin',
            $trip->users()->where('user_id', $adminA->id)->first()->pivot->permission
        );
    }

    public function test_con_dos_admins_salir_del_viaje_funciona(): void
    {
        $adminA = User::factory()->create();
        $adminB = User::factory()->create();
        $trip = $this->tripWithMembers([[$adminA, 'admin'], [$adminB, 'admin']]);

        Passport::actingAs($adminB);

        $this->deleteJson("/api/trip/{$trip->id}/user")
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertFalse($trip->users()->where('user_id', $adminB->id)->exists());
        $this->assertTrue($trip->users()->where('user_id', $adminA->id)->exists());
    }

    public function test_la_lista_de_miembros_solo_expone_datos_minimos(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $trip = $this->tripWithMembers([[$admin, 'admin'], [$member, 'user']]);

        Passport::actingAs($member);

        $response = $this->getJson("/api/trip/{$trip->id}/users")->assertOk();

        $members = $response->json('data');
        $this->assertCount(2, $members);

        foreach ($members as $item) {
            foreach (['email', 'number_phone', 'google_id', 'must_set_password', 'password', 'remember_token'] as $sensitive) {
                $this->assertArrayNotHasKey($sensitive, $item);
            }
            foreach (['id', 'name', 'username', 'avatar_url', 'permission'] as $exposed) {
                $this->assertArrayHasKey($exposed, $item);
            }
        }

        $byId = collect($members)->keyBy('id');
        $this->assertSame('admin', $byId[$admin->id]['permission']);
        $this->assertSame('user', $byId[$member->id]['permission']);
    }

    public function test_la_busqueda_de_usuarios_solo_expone_datos_minimos(): void
    {
        $admin = User::factory()->create();
        $trip = $this->tripWithMembers([[$admin, 'admin']]);
        $outsider = User::factory()->create(['username' => 'viajero_busqueda_unico']);

        Passport::actingAs($admin);

        $response = $this->getJson("/api/user/{$trip->id}/search?query=busqueda_unico")->assertOk();

        $results = $response->json('data');
        $this->assertCount(1, $results);

        $item = $results[0];
        $this->assertSame($outsider->id, $item['id']);
        foreach (['email', 'number_phone', 'google_id', 'must_set_password', 'password', 'remember_token'] as $sensitive) {
            $this->assertArrayNotHasKey($sensitive, $item);
        }
        foreach (['id', 'name', 'username', 'avatar_url', 'permission'] as $exposed) {
            $this->assertArrayHasKey($exposed, $item);
        }
    }

    public function test_la_busqueda_no_devuelve_a_miembros_del_viaje(): void
    {
        $admin = User::factory()->create(['username' => 'miembro_zzz_unico']);
        $trip = $this->tripWithMembers([[$admin, 'admin']]);

        Passport::actingAs($admin);

        $response = $this->getJson("/api/user/{$trip->id}/search?query=miembro_zzz_unico")->assertOk();

        $this->assertCount(0, $response->json('data'));
    }

    public function test_anadir_un_miembro_solo_expone_datos_minimos(): void
    {
        $admin = User::factory()->create();
        $trip = $this->tripWithMembers([[$admin, 'admin']]);
        $newcomer = User::factory()->create();

        Passport::actingAs($admin);

        $response = $this->postJson("/api/trip/{$trip->id}/users/{$newcomer->id}")
            ->assertOk()
            ->assertJson(['success' => true]);

        $item = $response->json('data');
        $this->assertSame($newcomer->id, $item['id']);
        $this->assertSame('user', $item['permission']);
        foreach (['email', 'number_phone', 'google_id', 'must_set_password', 'password', 'remember_token'] as $sensitive) {
            $this->assertArrayNotHasKey($sensitive, $item);
        }
        foreach (['id', 'name', 'username', 'avatar_url', 'permission'] as $exposed) {
            $this->assertArrayHasKey($exposed, $item);
        }
        $this->assertTrue($trip->users()->where('user_id', $newcomer->id)->exists());
    }
}
