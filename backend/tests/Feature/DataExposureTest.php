<?php

namespace Tests\Feature;

use App\Models\RecommendationType;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Datos expuestos: diario, tipos de recomendación y búsqueda (M2 + F18).
 *
 * El diario devolvía el modelo User entero (con email, teléfono y google_id);
 * los tipos exponían el prompt interno; la búsqueda interpolaba el query en
 * LIKE sin escapar `%` ni `_`. Estos tests fijan el comportamiento mínimo.
 */
class DataExposureTest extends TestCase
{
    use RefreshDatabase;

    private const SENSITIVE = [
        'email',
        'number_phone',
        'google_id',
        'must_set_password',
        'password',
        'remember_token',
    ];

    private function tripWith(User $user, string $permission = 'admin'): Trip
    {
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => $permission]);

        return $trip;
    }

    public function test_diary_list_no_expone_datos_sensibles_de_colegas(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $trip = $this->tripWith($author, 'admin');
        $trip->users()->attach($reader->id, ['permission' => 'user']);

        $trip->diaries()->create([
            'user_id' => $author->id,
            'description' => 'Una entrada de diario con texto suficiente',
            'date' => now()->format('Y-m-d'),
        ]);

        Passport::actingAs($reader);

        $response = $this->getJson("/api/trip/{$trip->id}/diaries")->assertOk();

        $diaries = $response->json('data');
        $this->assertNotEmpty($diaries, 'el lector debería ver la entrada del colega');

        foreach ($diaries as $diary) {
            $this->assertArrayHasKey('user', $diary, 'la entrada debe identificar al autor');
            $user = $diary['user'];
            foreach (self::SENSITIVE as $field) {
                $this->assertArrayNotHasKey($field, $user, "el diario expone user.{$field} a un colega");
            }
        }

        $firstUser = $diaries[0]['user'];
        $this->assertSame($author->id, $firstUser['id']);
        $this->assertSame(['id', 'name', 'username', 'avatar_url'], array_keys($firstUser));
        $this->assertTrue(
            isset($firstUser['name']) || isset($firstUser['username']),
            'el autor sigue identificable por id, name o username'
        );
    }

    public function test_recommendation_types_no_expone_prompt_template(): void
    {
        $types = collect(['alfa', 'beta', 'gamma'])->map(
            fn (string $name) => RecommendationType::factory()->create([
                'name' => "tipo_{$name}_unico",
                'label' => "Tipo {$name}",
                'prompt_template' => "PLANTILLA SECRETA {$name}",
                'category' => 'general',
                'icon' => 'hotel',
            ])
        );

        Passport::actingAs(User::factory()->create());

        $response = $this->getJson('/api/recommendation_types')->assertOk();

        $data = $response->json('data');
        $this->assertCount(3, $data, 'siguen llegando los tipos creados');

        foreach ($data as $item) {
            $this->assertArrayNotHasKey(
                'prompt_template',
                $item,
                'recommendation_types expone el prompt interno'
            );
        }

        $names = collect($data)->pluck('name')->all();
        foreach ($types as $type) {
            $this->assertContains($type->name, $names);
        }
    }

    public function test_user_search_escapa_porcentaje(): void
    {
        $admin = User::factory()->create();
        $trip = $this->tripWith($admin);
        foreach (['alfauno', 'betados', 'gammatres', 'deltacuatro'] as $username) {
            User::factory()->create(['username' => $username]);
        }

        Passport::actingAs($admin);

        $response = $this->getJson("/api/user/{$trip->id}/search?query=%")->assertOk();

        $this->assertCount(
            0,
            $response->json('data'),
            'la búsqueda de "%" coincidió con todos los usuarios: el LIKE no escapa el comodín'
        );
    }

    public function test_user_search_escapa_guion_bajo(): void
    {
        $admin = User::factory()->create();
        $trip = $this->tripWith($admin);
        foreach (['alfauno', 'betados', 'gammatres', 'deltacuatro'] as $username) {
            User::factory()->create(['username' => $username]);
        }

        Passport::actingAs($admin);

        $response = $this->getJson("/api/user/{$trip->id}/search?query=_")->assertOk();

        $this->assertCount(
            0,
            $response->json('data'),
            'la búsqueda de "_" coincidió con todos los usuarios: el LIKE no escapa el comodín'
        );
    }

    public function test_user_search_parcial_sigue_funcionando(): void
    {
        $admin = User::factory()->create();
        $trip = $this->tripWith($admin);
        $match = User::factory()->create(['username' => 'viajero_parcial_unico']);

        Passport::actingAs($admin);

        $response = $this->getJson("/api/user/{$trip->id}/search?query=parcial_unico")->assertOk();

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($match->id, $data[0]['id']);
    }
}
