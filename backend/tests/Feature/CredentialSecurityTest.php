<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

/**
 * Credenciales y sesión (F19): pre-secuestro por enlace Google (M3),
 * contraseña actual para cambios sensibles (M4) y cobertura de F04.
 *
 * Escritos antes de la implementación desde los criterios: los de M3 y M4
 * están en ROJO contra el código actual y deben pasar en verde con el fix.
 * Los dos últimos cubren fixes de F04 ya aplicados (verdes desde hoy).
 */
class CredentialSecurityTest extends TestCase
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

    private function googleCallback(string $googleId, string $email, array $extra = [])
    {
        // El navegador real pide primero /auth/google y reenvía sus cookies:
        // sin la cookie de estado el callback se rechaza (m2). El fixture
        // reproduce ese flujo completo en vez de sembrar la caché a mano.
        // No cambia ninguna aserción: solo prepara el estado como un navegador.
        $respuesta = $this->get('/auth/google');
        $ubicacion = (string) $respuesta->headers->get('Location');
        $partes = parse_url($ubicacion);
        parse_str($partes['query'] ?? '', $query);

        $galletas = [];
        foreach ($respuesta->headers->getCookies() as $galleta) {
            $galletas[$galleta->getName()] = $galleta->getValue();
        }

        Socialite::fake('google', GoogleUser::fake(array_merge([
            'id' => $googleId,
            'name' => 'Persona Google',
            'email' => $email,
            'avatar' => null,
        ], $extra)));

        return $this->withUnencryptedCookies($galletas)
            ->get('/auth/google/callback?state=' . ($query['state'] ?? ''));
    }

    // Criterio 1 (M3): cuenta con email+contraseña que Google verifica.

    public function test_google_verificado_rota_password_revoca_tokens_y_verifica_email(): void
    {
        $this->createPersonalClient();

        // Cuenta registrada solo con email y contraseña, sin verificar.
        $user = User::factory()->unverified()->create([
            'email' => 'victima@example.com',
            'password' => Hash::make('vieja-secreta-1'),
            'google_id' => null,
            'must_set_password' => false,
        ]);

        $viejoA = $user->createToken('Viejo A');
        $viejoB = $user->createToken('Viejo B');

        $this->googleCallback('google-999', 'victima@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/callback');

        $fresco = $user->fresh();

        // La contraseña anterior ya no abre la cuenta.
        $this->assertFalse(Hash::check('vieja-secreta-1', $fresco->password));
        $this->postJson('/api/auth/login', [
            'username' => 'victima@example.com',
            'password' => 'vieja-secreta-1',
        ])->assertUnauthorized();

        // Hay que fijar contraseña y los tokens previos mueren.
        $this->assertTrue((bool) $fresco->must_set_password);
        $this->assertSame('google-999', $fresco->google_id);
        $this->assertNotNull($fresco->email_verified_at);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $viejoA->token->id, 'revoked' => 1]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $viejoB->token->id, 'revoked' => 1]);
    }

    public function test_google_sin_verificar_no_vincula_ni_entra(): void
    {
        $this->createPersonalClient();

        $user = User::factory()->unverified()->create([
            'email' => 'victima@example.com',
            'password' => Hash::make('vieja-secreta-1'),
            'google_id' => null,
            'must_set_password' => false,
        ]);

        $viejo = $user->createToken('Viejo');

        $this->googleCallback('google-999', 'victima@example.com', ['email_verified' => false])
            ->assertRedirect('http://localhost:4200/auth/err?err=googleEmailNotVerified');

        $fresco = $user->fresh();
        $this->assertNull($fresco->google_id);
        $this->assertFalse((bool) $fresco->must_set_password);
        $this->assertNull($fresco->email_verified_at);
        $this->assertTrue(Hash::check('vieja-secreta-1', $fresco->password));
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $viejo->token->id, 'revoked' => 0]);

        // La contraseña original sigue entrando.
        $this->postJson('/api/auth/login', [
            'username' => 'victima@example.com',
            'password' => 'vieja-secreta-1',
        ])->assertOk();
    }

    public function test_google_sin_dato_de_verificacion_no_vincula_ni_entra(): void
    {
        $this->createPersonalClient();

        $user = User::factory()->unverified()->create([
            'email' => 'victima@example.com',
            'password' => Hash::make('vieja-secreta-1'),
            'google_id' => null,
            'must_set_password' => false,
        ]);

        // Sin clave email_verified en los datos de Google: tampoco vale.
        $this->googleCallback('google-999', 'victima@example.com')
            ->assertRedirect('http://localhost:4200/auth/err?err=googleEmailNotVerified');

        $fresco = $user->fresh();
        $this->assertNull($fresco->google_id);
        $this->assertTrue(Hash::check('vieja-secreta-1', $fresco->password));
    }

    public function test_cuenta_ya_vinculada_conserva_password_y_tokens(): void
    {
        $this->createPersonalClient();

        $user = User::factory()->create([
            'email' => 'vinculada@example.com',
            'password' => Hash::make('firme-secreta-2'),
            'google_id' => 'google-111',
            'must_set_password' => false,
        ]);

        $fijo = $user->createToken('Fijo');

        $this->googleCallback('google-111', 'vinculada@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/callback');

        $fresco = $user->fresh();
        $this->assertTrue(Hash::check('firme-secreta-2', $fresco->password));
        $this->assertFalse((bool) $fresco->must_set_password);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $fijo->token->id, 'revoked' => 0]);
    }

    public function test_cuenta_con_email_verificado_conserva_password_y_tokens(): void
    {
        $this->createPersonalClient();

        $user = User::factory()->create([
            'email' => 'verificada@example.com',
            'password' => Hash::make('firme-secreta-3'),
            'google_id' => null,
            'must_set_password' => false,
        ]);

        $fijo = $user->createToken('Fijo');

        $this->googleCallback('google-222', 'verificada@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/callback');

        $fresco = $user->fresh();
        $this->assertTrue(Hash::check('firme-secreta-3', $fresco->password));
        $this->assertFalse((bool) $fresco->must_set_password);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $fijo->token->id, 'revoked' => 0]);
    }

    // Criterio 2 (M4): la contraseña actual protege los cambios sensibles.

    public function test_cambiar_password_sin_actual_responde_422(): void
    {
        $user = User::factory()->create(['password' => Hash::make('actual-secreta-1')]);

        Passport::actingAs($user);

        $this->postJson('/api/user/password', [
            'password' => 'nueva-secreta-2',
            'password_confirmation' => 'nueva-secreta-2',
        ])->assertUnprocessable();

        $this->assertTrue(Hash::check('actual-secreta-1', $user->fresh()->password));
    }

    public function test_cambiar_password_con_actual_erronea_responde_422(): void
    {
        $user = User::factory()->create(['password' => Hash::make('actual-secreta-1')]);

        Passport::actingAs($user);

        $this->postJson('/api/user/password', [
            'current_password' => 'otra-erronea',
            'password' => 'nueva-secreta-2',
            'password_confirmation' => 'nueva-secreta-2',
        ])->assertUnprocessable();

        $this->assertTrue(Hash::check('actual-secreta-1', $user->fresh()->password));
    }

    public function test_cambiar_password_correcta_revoca_los_demas_tokens(): void
    {
        $this->createPersonalClient();
        $user = User::factory()->create(['password' => Hash::make('actual-secreta-1')]);

        $actual = $user->createToken('Actual');
        $otro = $user->createToken('Otro');

        $this->postJson('/api/user/password', [
            'current_password' => 'actual-secreta-1',
            'password' => 'nueva-secreta-2',
            'password_confirmation' => 'nueva-secreta-2',
        ], ['Authorization' => 'Bearer ' . $actual->accessToken])->assertOk();

        $this->assertTrue(Hash::check('nueva-secreta-2', $user->fresh()->password));
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $otro->token->id, 'revoked' => 1]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $actual->token->id, 'revoked' => 0]);

        // Cada petición HTTP modela un proceso PHP: se descarta el guard cacheado.
        auth()->forgetGuards();

        $this->getJson('/api/user', ['Authorization' => 'Bearer ' . $actual->accessToken])
            ->assertOk();

        auth()->forgetGuards();

        $this->getJson('/api/user', ['Authorization' => 'Bearer ' . $otro->accessToken])
            ->assertUnauthorized();
    }

    public function test_cuenta_por_fijar_puede_fijar_password_sin_actual(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('temporal-aleatoria'),
            'must_set_password' => true,
        ]);

        Passport::actingAs($user);

        // Flujo existente de primer acceso con Google: sin contraseña actual.
        $this->postJson('/api/user/password', [
            'password' => 'nueva-secreta-3',
            'password_confirmation' => 'nueva-secreta-3',
        ])->assertOk();

        $fresco = $user->fresh();
        $this->assertTrue(Hash::check('nueva-secreta-3', $fresco->password));
        $this->assertFalse((bool) $fresco->must_set_password);
    }

    public function test_cambiar_email_sin_actual_responde_422(): void
    {
        $user = User::factory()->create([
            'email' => 'antes@example.com',
            'password' => Hash::make('actual-secreta-1'),
        ]);

        Passport::actingAs($user);

        $this->putJson('/api/user', ['email' => 'despues@example.com'])
            ->assertUnprocessable();

        $this->assertSame('antes@example.com', $user->fresh()->email);
    }

    public function test_cambiar_email_con_actual_correcta_funciona(): void
    {
        $user = User::factory()->create([
            'email' => 'antes@example.com',
            'password' => Hash::make('actual-secreta-1'),
        ]);

        Passport::actingAs($user);

        $this->putJson('/api/user', [
            'email' => 'despues@example.com',
            'current_password' => 'actual-secreta-1',
        ])->assertOk();

        $this->assertSame('despues@example.com', $user->fresh()->email);
    }

    public function test_cambiar_solo_nombre_no_exige_actual(): void
    {
        $user = User::factory()->create(['password' => Hash::make('actual-secreta-1')]);

        Passport::actingAs($user);

        $this->putJson('/api/user', ['name' => 'Nombre Nuevo'])->assertOk();

        $this->assertSame('Nombre Nuevo', $user->fresh()->name);
    }

    // Criterio 5 (F04): el alta Google nunca deja una contraseña conocida.

    // B1: cambiar el email invalida la verificación anterior.

    public function test_cambiar_email_verificado_pierde_verificacion(): void
    {
        $user = User::factory()->create([
            'email' => 'antes@example.com',
            'password' => Hash::make('actual-secreta-1'),
            'email_verified_at' => now(),
        ]);

        Passport::actingAs($user);

        $this->putJson('/api/user', [
            'email' => 'despues@example.com',
            'current_password' => 'actual-secreta-1',
        ])->assertOk();

        $fresco = $user->fresh();
        $this->assertSame('despues@example.com', $fresco->email);
        $this->assertNull($fresco->email_verified_at);
    }

    public function test_cambiar_email_con_actual_erronea_responde_422(): void
    {
        $user = User::factory()->create([
            'email' => 'antes@example.com',
            'password' => Hash::make('actual-secreta-1'),
        ]);

        Passport::actingAs($user);

        $this->putJson('/api/user', [
            'email' => 'despues@example.com',
            'current_password' => 'otra-erronea',
        ])->assertUnprocessable();

        $this->assertSame('antes@example.com', $user->fresh()->email);
    }

    // B1 extremo a extremo: el atacante verifica su email, lo cambia por el de
    // la víctima y el login posterior de la víctima con Google debe rotar la
    // contraseña (el atacante ya no entra con ella).

    public function test_cambio_de_email_pierde_verificacion_y_google_posterior_rota_password(): void
    {
        $this->createPersonalClient();

        $atacante = User::factory()->create([
            'email' => 'atacante@example.com',
            'password' => Hash::make('atacante-secreta-1'),
            'email_verified_at' => now(),
            'google_id' => null,
            'must_set_password' => false,
        ]);

        // Token real (no actingAs) para que el PUT pase por auth:api como en
        // una petición de verdad.
        $sesionAtacante = $atacante->createToken('Atacante');

        $this->putJson('/api/user', [
            'email' => 'victima@example.com',
            'current_password' => 'atacante-secreta-1',
        ], ['Authorization' => 'Bearer ' . $sesionAtacante->accessToken])->assertOk();

        $this->assertNull($atacante->fresh()->email_verified_at);

        // Dentro de un mismo proceso de test, auth:api del PUT deja el guard
        // por defecto en api; se restaura web como en una petición nueva.
        auth()->forgetGuards();
        Auth::shouldUse('web');

        $this->googleCallback('google-victima-1', 'victima@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/callback');

        $fresco = $atacante->fresh();
        $this->assertSame('google-victima-1', $fresco->google_id);
        $this->assertFalse(Hash::check('atacante-secreta-1', $fresco->password));

        $this->postJson('/api/auth/login', [
            'username' => 'victima@example.com',
            'password' => 'atacante-secreta-1',
        ])->assertUnauthorized();
    }

    // B2: la cuenta ya vinculada a otro Google no se sobrescribe.

    public function test_google_con_otro_id_no_sobrescribe_vinculo(): void
    {
        $this->createPersonalClient();

        $user = User::factory()->create([
            'email' => 'vinculada@example.com',
            'password' => Hash::make('firme-secreta-4'),
            'google_id' => 'g-1',
            'must_set_password' => false,
        ]);

        $tokensAntes = $user->tokens()->count();

        $this->googleCallback('g-2', 'vinculada@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/err?err=googleAccountMismatch');

        $fresco = $user->fresh();
        $this->assertSame('g-1', $fresco->google_id);
        $this->assertSame($tokensAntes, $fresco->tokens()->count());
        $this->assertTrue(Hash::check('firme-secreta-4', $fresco->password));
    }

    // B2: vincular exige que Google confirme el email aunque el local esté verificado.

    public function test_google_sin_verificar_no_vincula_cuenta_verificada(): void
    {
        $this->createPersonalClient();

        $user = User::factory()->create([
            'email' => 'verificada@example.com',
            'password' => Hash::make('firme-secreta-5'),
            'google_id' => null,
            'must_set_password' => false,
            'email_verified_at' => now(),
        ]);

        $this->googleCallback('google-333', 'verificada@example.com', ['email_verified' => false])
            ->assertRedirect('http://localhost:4200/auth/err?err=googleEmailNotVerified');

        $fresco = $user->fresh();
        $this->assertNull($fresco->google_id);
        $this->assertTrue(Hash::check('firme-secreta-5', $fresco->password));
    }

    public function test_alta_google_no_deja_password_conocida(): void
    {
        $this->createPersonalClient();

        $this->googleCallback('google-nueva-1', 'nueva.alta@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/callback');

        $creado = User::where('email', 'nueva.alta@example.com')->firstOrFail();
        $this->assertNotNull($creado->password);
        $this->assertFalse(Hash::check('changeme', $creado->password));
        $this->assertTrue((bool) $creado->must_set_password);
    }

    public function test_migracion_changeme_sustituye_el_hash(): void
    {
        $user = User::factory()->create(['password' => Hash::make('changeme')]);
        $this->assertTrue(Hash::check('changeme', $user->password));

        $migration = require base_path(
            'database/migrations/2026_11_23_020454_replace_changeme_passwords_with_random.php'
        );
        $migration->up();

        $fresco = $user->fresh();
        $this->assertNotNull($fresco->password);
        $this->assertFalse(Hash::check('changeme', $fresco->password));
    }
}
