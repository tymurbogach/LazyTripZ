<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

/**
 * Sesiones acotadas y entrega del token de Google de un solo uso (F07).
 *
 * Tests de comportamiento HTTP real (sin Passport::actingAs): los tokens se
 * crean con createToken y viajan en la cabecera Bearer o en la cookie.
 */
class SessionTest extends TestCase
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

    private function googleCallbackResponse()
    {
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
            'id' => '1122334455',
            'name' => 'Persona Sesion',
            'email' => 'persona.sesion@example.com',
            'avatar' => null,
            'email_verified' => true,
        ]));

        return $this->withUnencryptedCookies($galletas)
            ->get('/auth/google/callback?state=' . ($query['state'] ?? ''));
    }

    public function test_logout_revoca_solo_el_token_actual(): void
    {
        $this->createPersonalClient();
        $user = User::factory()->create();

        $tokenA = $user->createToken('DeviceA')->accessToken;
        $tokenB = $user->createToken('DeviceB')->accessToken;

        $this->postJson('/api/auth/logout', [], ['Authorization' => 'Bearer ' . $tokenA])
            ->assertOk();

        // Cada petición HTTP modela un proceso PHP independiente: se descarta
        // el guard cacheado en la app compartida del test.
        auth()->forgetGuards();

        $this->getJson('/api/user', ['Authorization' => 'Bearer ' . $tokenA])
            ->assertUnauthorized();

        auth()->forgetGuards();

        $this->getJson('/api/user', ['Authorization' => 'Bearer ' . $tokenB])
            ->assertOk();
    }

    public function test_el_token_emitido_caduca_a_los_7_dias(): void
    {
        $this->createPersonalClient();
        $user = User::factory()->create();

        $result = $user->createToken('AuthToken');

        $this->assertEqualsWithDelta(
            now()->addDays(7)->timestamp,
            $result->token->expires_at->timestamp,
            120
        );
    }

    public function test_el_intercambio_es_de_un_solo_uso(): void
    {
        $this->createPersonalClient();
        $user = User::factory()->create();
        $token = $user->createToken('AuthToken')->accessToken;

        $this->withCredentials()->withCookie('auth_token', $token)
            ->postJson('/api/auth/token-from-cookie')
            ->assertOk()
            ->assertJsonPath('data', $token);

        $this->withCredentials()->withCookie('auth_token', $token)
            ->postJson('/api/auth/token-from-cookie')
            ->assertNotFound();
    }

    public function test_la_cookie_del_callback_viaja_cifrada_con_ttl_60s(): void
    {
        $this->createPersonalClient();

        $response = $this->googleCallbackResponse();
        $response->assertRedirect('http://localhost:4200/auth/callback');

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'auth_token');
        $this->assertNotNull($cookie);

        // TTL de 60 s.
        $this->assertGreaterThanOrEqual(50, $cookie->getMaxAge());
        $this->assertLessThanOrEqual(60, $cookie->getMaxAge());

        // El valor viaja cifrado: descifra con la clave de la app y el
        // Set-Cookie no contiene el token en claro.
        $raw = $cookie->getValue();
        $plain = decrypt($raw, false);
        $this->assertNotSame($raw, $plain);
        $this->assertStringNotContainsString(
            $plain,
            (string) $response->headers->get('Set-Cookie')
        );
    }

    public function test_el_intercambio_tiene_throttle(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.99.99.99']);

        $this->postJson('/api/auth/token-from-cookie')->assertNotFound();

        $last = null;
        for ($i = 0; $i < 11; $i++) {
            $last = $this->postJson('/api/auth/token-from-cookie');
        }

        $last->assertStatus(429);
    }

    public function test_la_migracion_revoca_tokens_con_caducidad_lejana(): void
    {
        $this->createPersonalClient();
        $user = User::factory()->create();

        $far = $user->createToken('Far')->token;
        DB::table('oauth_access_tokens')
            ->where('id', $far->id)
            ->update(['expires_at' => now()->addYear()->toDateTimeString()]);

        $near = $user->createToken('Near')->token;

        $migration = require base_path(
            'database/migrations/2026_11_24_000001_revoke_tokens_beyond_new_expiry.php'
        );
        $migration->up();

        $this->assertDatabaseHas('oauth_access_tokens', [
            'id' => $far->id,
            'revoked' => 1,
        ]);
        $this->assertDatabaseHas('oauth_access_tokens', [
            'id' => $near->id,
            'revoked' => 0,
        ]);
    }
}
