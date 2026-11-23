<?php

namespace Tests\Feature;

use App\Models\Pet;
use App\Models\RecommendationType;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Cierre de endpoints globales (IDOR, OWASP API1 — F03).
 *
 * Los recursos de un viaje solo deben exponerse bajo `/api/trip/{trip}/...`
 * con `trip.permission`. Las rutas globales (`apiResource` sin middleware de
 * pertenencia) permitían a cualquier usuario autenticado listar, crear o
 * borrar datos de viajes ajenos. Estos tests fijan el cierre esperado.
 *
 * Se escriben ANTES de la implementación: hoy están en ROJO contra el código
 * actual y deben pasar en verde cuando se cierren las rutas.
 */
class GlobalEndpointsClosureTest extends TestCase
{
    use RefreshDatabase;

    private function tripOwnedBy(User $user, string $permission = 'admin'): Trip
    {
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => $permission]);

        return $trip;
    }

    private function recommendationType(): RecommendationType
    {
        return RecommendationType::factory()->create([
            'label' => 'Etiqueta de prueba',
            'category' => 'general',
            'icon' => 'plane',
        ]);
    }

    public function test_el_listado_global_de_viajes_esta_cerrado(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->getJson('/api/trips')
            ->assertMethodNotAllowed();
    }

    public function test_un_ajeno_no_ve_el_viaje_en_su_listado(): void
    {
        $member = User::factory()->create();
        $trip = $this->tripOwnedBy($member);
        $stranger = User::factory()->create();

        Passport::actingAs($stranger);

        $this->getJson('/api/user/trips')
            ->assertOk()
            ->assertJsonMissing(['id' => $trip->id]);
    }

    public function test_un_miembro_si_ve_su_viaje_en_su_listado(): void
    {
        $member = User::factory()->create();
        $trip = $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->getJson('/api/user/trips')
            ->assertOk()
            ->assertJsonFragment(['id' => $trip->id]);
    }

    public function test_el_listado_global_de_mascotas_esta_cerrado(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->getJson('/api/pets')
            ->assertNotFound();
    }

    public function test_la_creacion_global_de_mascotas_esta_cerrada(): void
    {
        $member = User::factory()->create();
        $trip = $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->postJson('/api/pets', [
            'type' => 'dog',
            'trip_id' => $trip->id,
        ])->assertNotFound();
    }

    public function test_el_borrado_global_de_mascotas_esta_cerrado(): void
    {
        $member = User::factory()->create();
        $trip = $this->tripOwnedBy($member);
        $pet = Pet::factory()->create(['trip_id' => $trip->id]);

        Passport::actingAs($member);

        $this->deleteJson("/api/pets/{$pet->id}")
            ->assertNotFound();
    }

    public function test_el_listado_global_de_destinos_esta_cerrado(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->getJson('/api/locations')
            ->assertNotFound();
    }

    public function test_el_listado_global_de_actividades_esta_cerrado(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->getJson('/api/activities')
            ->assertNotFound();
    }

    public function test_el_listado_global_de_previsiones_esta_cerrado(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->getJson('/api/weather_forecasts')
            ->assertNotFound();
    }

    public function test_la_creacion_de_tipos_de_recomendacion_esta_cerrada(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);

        Passport::actingAs($member);

        $this->postJson('/api/recommendation_types', [
            'name' => 'tipo_'.Str::random(8),
            'label' => 'Etiqueta de prueba',
            'category' => 'general',
        ])->assertMethodNotAllowed();
    }

    public function test_la_edicion_de_tipos_de_recomendacion_esta_cerrada(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);
        $type = $this->recommendationType();

        Passport::actingAs($member);

        $this->putJson("/api/recommendation_types/{$type->id}", [
            'label' => 'Etiqueta cambiada',
        ])->assertMethodNotAllowed();
    }

    public function test_el_borrado_de_tipos_de_recomendacion_esta_cerrado(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);
        $type = $this->recommendationType();

        Passport::actingAs($member);

        $this->deleteJson("/api/recommendation_types/{$type->id}")
            ->assertMethodNotAllowed();
    }

    public function test_el_listado_de_tipos_de_recomendacion_sigue_abierto(): void
    {
        $member = User::factory()->create();
        $this->tripOwnedBy($member);
        $this->recommendationType();

        Passport::actingAs($member);

        $this->getJson('/api/recommendation_types')
            ->assertOk();
    }
}
