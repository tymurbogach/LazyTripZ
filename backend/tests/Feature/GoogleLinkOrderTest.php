<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

/**
 * Vínculo con Google heredado de F19: orden de búsqueda, alta verificada.
 *
 * Escritos desde los criterios: el orden google_id-antes-que-email y el alta
 * solo con email verificado deben cumplirse. Solo fijan comportamiento
 * observable (redirecciones, filas en BD); nunca el código.
 */
class GoogleLinkOrderTest extends TestCase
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
        // sin la cookie de estado el callback se rechaza. El fixture reproduce
        // ese flujo completo en vez de sembrar la caché a mano.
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

    public function test_callback_busca_por_google_id_antes_que_por_email(): void
    {
        $this->createPersonalClient();

        // A ya cuelga de este Google; B usa el email que trae Google pero no
        // está vinculada. El orden correcto entra como A sin tocar a B; con el
        // orden invertido (email primero) vincularía a B por error.
        $vinculada = User::factory()->create([
            'email' => 'vinculada@example.com',
            'password' => Hash::make('firme-secreta-1'),
            'google_id' => 'g-100',
            'must_set_password' => false,
        ]);
        $otra = User::factory()->create([
            'email' => 'otra@example.com',
            'password' => Hash::make('firme-secreta-2'),
            'google_id' => null,
            'must_set_password' => false,
        ]);
        $usuariosAntes = User::count();

        $this->googleCallback('g-100', 'otra@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/callback');

        $this->assertSame($usuariosAntes, User::count(), 'no se crea una cuenta nueva');
        $this->assertSame('g-100', $vinculada->fresh()->google_id);
        $this->assertNull($otra->fresh()->google_id, 'la cuenta del email no se vincula');
        $this->assertTrue(Hash::check('firme-secreta-2', $otra->fresh()->password));
        $this->assertFalse((bool) $otra->fresh()->must_set_password);
    }

    public function test_alta_google_sin_email_verificado_no_crea_usuario(): void
    {
        $this->createPersonalClient();

        $this->googleCallback('google-nueva-1', 'nueva.sin.verificar@example.com', ['email_verified' => false])
            ->assertRedirect('http://localhost:4200/auth/err?err=googleEmailNotVerified');

        $this->assertDatabaseMissing('users', ['email' => 'nueva.sin.verificar@example.com']);
    }

    public function test_alta_google_sin_dato_de_verificacion_no_crea_usuario(): void
    {
        $this->createPersonalClient();

        $this->googleCallback('google-nueva-2', 'nueva.sin.dato@example.com')
            ->assertRedirect('http://localhost:4200/auth/err?err=googleEmailNotVerified');

        $this->assertDatabaseMissing('users', ['email' => 'nueva.sin.dato@example.com']);
    }

    public function test_alta_google_verificada_marca_email_verified_at(): void
    {
        $this->createPersonalClient();

        $this->googleCallback('google-nueva-3', 'nueva.verificada@example.com', ['email_verified' => true])
            ->assertRedirect('http://localhost:4200/auth/callback');

        $creada = User::where('email', 'nueva.verificada@example.com')->firstOrFail();
        $this->assertNotNull($creada->email_verified_at);
        $this->assertSame('google-nueva-3', $creada->google_id);
    }
}
