<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

/**
 * Estado OAuth ligado al navegador (m2) y un solo uso largo del
 * intercambio por cookie (m1). Escritos antes de la implementación desde
 * los criterios: los de estado sin cookie y el de 11 minutos están en ROJO
 * contra el código actual y deben pasar en verde con el fix.
 */
class OAuthStateTest extends TestCase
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

    /**
     * Pide /auth/google sin faking y devuelve el estado de su Location más
     * las cookies que fijó. Así el test no ata el nombre de la cookie: usa
     * las que ponga la propia redirección.
     */
    private function redireccionGoogle(): array
    {
        $respuesta = $this->get('/auth/google');

        $estado = null;
        $ubicacion = (string) $respuesta->headers->get('Location');
        if ($ubicacion !== '') {
            $partes = parse_url($ubicacion);
            if (isset($partes['query'])) {
                parse_str($partes['query'], $query);
                $estado = $query['state'] ?? null;
            }
        }

        $cookies = [];
        foreach ($respuesta->headers->getCookies() as $galleta) {
            $cookies[$galleta->getName()] = $galleta->getValue();
        }

        return [$estado, $cookies];
    }

    private function fakeGoogle(string $googleId, string $email): void
    {
        Socialite::fake('google', GoogleUser::fake([
            'id' => $googleId,
            'name' => 'Persona Navegador',
            'email' => $email,
            'avatar' => null,
            'email_verified' => true,
        ]));
    }

    // Criterio 3 (m1): el intercambio vale una sola vez durante la sesión.

    public function test_el_segundo_intercambio_falla_pasados_6_dias(): void
    {
        $this->createPersonalClient();
        $user = User::factory()->create();
        $token = $user->createToken('AuthToken')->accessToken;

        $this->withCredentials()->withCookie('auth_token', $token)
            ->postJson('/api/auth/token-from-cookie')
            ->assertOk()
            ->assertJsonPath('data', $token);

        // La marca de un solo uso debe vivir al menos lo mismo que el token
        // (7 días): 6 días después el mismo valor sigue rechazado.
        $this->travel(6)->days();

        $respuesta = $this->withCredentials()->withCookie('auth_token', $token)
            ->postJson('/api/auth/token-from-cookie');

        $this->travelBack();

        $respuesta->assertNotFound();
    }

    // Criterio 4 (m2): el estado va ligado al navegador que lo pidió.

    public function test_callback_sin_cookie_de_estado_no_inicia_sesion(): void
    {
        $this->createPersonalClient();

        $estado = 'estado-sin-navegador';
        cache()->put('oauth_state_' . $estado, true, now()->addMinutes(10));

        $this->fakeGoogle('google-404', 'sin.navegador@example.com');

        // El estado existe en caché pero no hay cookie: no entra.
        $this->get('/auth/google/callback?state=' . $estado)
            ->assertRedirect('http://localhost:4200/auth/err?err=googleAuthFailed');

        $this->assertDatabaseMissing('users', ['email' => 'sin.navegador@example.com']);
    }

    public function test_callback_con_cookie_distinta_no_inicia_sesion(): void
    {
        $this->createPersonalClient();

        [$estado, $cookies] = $this->redireccionGoogle();
        $this->assertNotNull($estado);

        // Manipulo el valor: este navegador no pidió el estado.
        if ($cookies === []) {
            $falsas = ['oauth_state' => 'valor-distinto'];
        } else {
            $falsas = $cookies;
            $falsas[array_key_first($falsas)] = 'valor-distinto';
        }

        $this->fakeGoogle('google-405', 'distinto.navegador@example.com');

        // Las cookies se reenvían tal cual las fijó el servidor.
        $this->withUnencryptedCookies($falsas)
            ->get('/auth/google/callback?state=' . $estado)
            ->assertRedirect('http://localhost:4200/auth/err?err=googleAuthFailed');

        $this->assertDatabaseMissing('users', ['email' => 'distinto.navegador@example.com']);
    }

    public function test_callback_con_cookie_coincidente_si_inicia_sesion(): void
    {
        $this->createPersonalClient();

        [$estado, $cookies] = $this->redireccionGoogle();
        $this->assertNotNull($estado);

        $this->fakeGoogle('google-406', 'con.navegador@example.com');

        $this->withUnencryptedCookies($cookies)
            ->get('/auth/google/callback?state=' . $estado)
            ->assertRedirect('http://localhost:4200/auth/callback');

        $this->assertDatabaseHas('users', ['email' => 'con.navegador@example.com']);
    }

    // M1 guardia: el estado va atado al navegador que lo pidió. Con la cookie
    // del primer flujo y el estado del segundo el callback no entra; si se
    // quitara la comparación con hash_equals, este test fallaría porque el
    // segundo estado sí existe en caché.

    public function test_estado_cruzado_entre_navegadores_no_inicia_sesion(): void
    {
        $this->createPersonalClient();

        [$estado1, $galletas1] = $this->redireccionGoogle();
        [$estado2] = $this->redireccionGoogle();
        $this->assertNotNull($estado1);
        $this->assertNotNull($estado2);
        $this->assertNotSame($estado1, $estado2);

        $this->fakeGoogle('google-407', 'cruzado.navegador@example.com');

        $this->withUnencryptedCookies($galletas1)
            ->get('/auth/google/callback?state=' . $estado2)
            ->assertRedirect('http://localhost:4200/auth/err?err=googleAuthFailed');

        $this->assertDatabaseMissing('users', ['email' => 'cruzado.navegador@example.com']);
    }
}
