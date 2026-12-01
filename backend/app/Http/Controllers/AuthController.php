<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Storage;

class AuthController extends Controller
{
    // Función para comprobar si ya existe el nombre de usuario o email a la hora de un nuevo registro
    public function checkField(Request $request, $field)
    {
        if (! in_array($field, ['username', 'email'])) {
            return $this->sendResponse(false, 'Campo no válido', null, 400);
        }

        $value = $request->$field;
        $exists = User::where($field, $value)->exists();

        if (! $exists) {
            return $this->sendResponse(true, ucfirst($field).' disponible');
        }

        if ($field === 'username') {
            $message = 'Ya existe un usuario con este nombre';
        }
        if ($field === 'email') {
            $message = 'Ya existe una cuenta con este email';
        }

        return $this->sendResponse(false, $message, null, 409);
    }

    // Función para generar nombre de usuario único cuando te registras por Google y ya existe uno con el mismo nombre
    private function generateUniqueUsername($base)
    {
        $username = $base;
        $counter = 1;

        // Me aseguro de que sea único en la tabla users
        while (User::where('username', $username)->exists()) {
            $username = $base.$counter;
            $counter++;
        }

        return $username;
    }

    // Guardo el avatar de Google en local solo si no existe ya uno para el usuario
    private function saveGoogleAvatar($url, $userId = null)
    {
        if (! $url) {
            return 'avatars/default.jpg';
        }

        // Si ya existe un avatar para este usuario, no lo sobrescribo
        if ($userId) {
            $user = User::find($userId);
            if ($user && $user->avatar && Storage::disk('public')->exists($user->avatar)) {
                return $user->avatar;
            }
        }

        $avatarContents = @file_get_contents($url);
        if ($avatarContents === false) {
            return 'avatars/default.jpg';
        }

        $avatarName = 'avatar_'.uniqid().'.jpg';
        $avatarPath = 'avatars/'.$avatarName;
        Storage::disk('public')->put($avatarPath, $avatarContents);

        return $avatarPath;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function register(Request $request)
    {
        try {
            $params = $request->validate([
                'name' => 'required|string|max:32',
                'email' => 'required|email|max:32|unique:users',
                'password' => 'required|string|min:8|confirmed',
                'number_phone' => 'nullable|string|max:16|unique:users',
                'username' => 'required|string|max:32|unique:users',
            ]);
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $user = User::create($params);

        return $this->sendResponse(true, 'User successfully created', $user, 201);
    }

    /**
     * Authenticate a user and return a token.
     */
    public function login(Request $request)
    {
        try {
            $credentials = $request->validate([
                'username' => 'required|string',
                'password' => 'required|string',
            ]);
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $login = $credentials['username'];

        // 1.Compruebo si es username o email lo que recibo en el input del login
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        // 2.Intento autenticarme
        if (! Auth::attempt([$field => $login, 'password' => $credentials['password']])) {
            return $this->sendResponse(false, 'Invalid credentials', null, 401);
        }

        // 3.Si la cuenta es de Google y aún no fijó contraseña, no emito token
        $user = Auth::user();
        if ($user->must_set_password) {
            return $this->sendResponse(false, 'Esta cuenta usa inicio de sesión con Google. Inicia sesión con Google y fija una contraseña primero.', null, 403);
        }

        // 4.Creo el token
        $token = $user->createToken('AuthToken')->accessToken;

        return $this->sendResponse(true, 'User logged in successfully', $token);
    }

    /**
     * Logout por dispositivo (F07): revoca SOLO el token de la petición
     * actual, no todos los del usuario. Otras sesiones siguen válidas.
     */
    public function logout(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return $this->sendResponse(false, 'User not authenticated', null, 401);
        }

        $token = $user->token();
        if ($token) {
            $token->revoke();
        }

        return $this->sendResponse(true, 'User logged out successfully', null);
    }

    /**
     * Intercambio de un solo uso del token de la cookie (F07).
     *
     * Lee la cookie cifrada `auth_token`, la marca como consumida en caché
     * (una segunda llamada con el mismo valor da 404), la borra en la
     * misma respuesta y devuelve el token.
     */
    public function exchangeTokenFromCookie(Request $request)
    {
        $token = $request->cookie('auth_token');

        if (! $token) {
            return $this->sendResponse(false, 'No token found', null, 404);
        }

        $key = 'google_token_exchange_'.sha1((string) $token);
        // add() es atómico: solo el primer canje guarda la marca. Vive 7 días,
        // como mínimo lo mismo que el token, para que el valor no se reutilice.
        if (! cache()->add($key, true, now()->addDays(7))) {
            return $this->sendResponse(false, 'No token found', null, 404);
        }

        return $this->sendResponse(true, 'Token retrieved', $token)
            ->withoutCookie(cookie()->forget('auth_token'));
    }

    public function redirectToGoogle()
    {
        $state = bin2hex(random_bytes(16));
        cache()->put('oauth_state_'.$state, true, now()->addMinutes(10));
        $respuesta = Socialite::driver('google')->stateless()->with(['state' => $state])->redirect();

        // m2: el estado viaja también en una cookie httpOnly de vida corta
        // para comprobar en el callback que responde el mismo navegador.
        return $respuesta->withCookie(cookie('oauth_state', $state, 10, '/', null, null, true, false, 'Lax'));
    }

    public function googleCallback()
    {
        try {
            $state = request('state', '');
            $estadoNavegador = request()->cookie('oauth_state');
            // El estado debe venir de la caché y coincidir con la cookie del
            // navegador que inició el flujo; si no, alguien reenvía el enlace.
            if (! $state || ! $estadoNavegador || ! hash_equals((string) $estadoNavegador, (string) $state) || ! cache()->pull('oauth_state_'.$state)) {
                throw new \RuntimeException('Invalid or expired OAuth state');
            }
            $googleUser = Socialite::driver('google')->stateless()->user();

            // 1.Obtengo la URL del avatar de Google
            $avatarUrl = $googleUser->getAvatar();

            // 2.Busco primero por google_id y luego por email, sin mezclar
            // cuentas: un orWhere podría traer la fila del email aunque su
            // google_id sea de otra persona.
            $porGoogle = User::where('google_id', $googleUser->id)->first();
            $user = $porGoogle ?? User::where('email', $googleUser->email)->first();

            // 3.Si el usuario no existe, creo uno nuevo con una contraseña temporal.
            // El alta exige que Google confirme el email; sin verificación
            // no se crea la cuenta ni se descarga el avatar.
            if (! $user) {
                $verificadoEnGoogle = (($googleUser->getRaw()['email_verified'] ?? false) === true);
                if (! $verificadoEnGoogle) {
                    return redirect(rtrim(config('app.frontend_url'), '/').'/auth/err?err=googleEmailNotVerified')
                        ->withCookie(cookie()->forget('oauth_state'));
                }

                // Uso la parte local del email como nombre de usuario base
                $baseUsername = explode('@', $googleUser->email)[0];
                $username = $this->generateUniqueUsername($baseUsername);

                // El alta se acepta: ya se puede descargar el avatar.
                $avatarFilePath = $this->saveGoogleAvatar($avatarUrl, null);

                $user = User::create([
                    'google_id' => $googleUser->id,
                    'name' => $googleUser->name,
                    'username' => $username,
                    'avatar' => $avatarFilePath,
                    'email' => $googleUser->email,
                    'password' => Str::random(40),
                    'must_set_password' => true,
                    // El email lo verificó Google: se fija en el alta, sin segundo save().
                    'email_verified_at' => now(),
                ]);
            } elseif ($porGoogle) {
                // 4.Cuenta ya vinculada a este Google: entra sin rotar.
                // El avatar solo se descarga tras aceptar (sin huérfanos).
                if (! $user->avatar) {
                    $user->avatar = $this->saveGoogleAvatar($avatarUrl, $user->id);
                    $user->save();
                }
            } else {
                // 5.La cuenta existe por email pero aún no está vinculada.
                // B2: si ya cuelga de otro google_id, se rechaza sin tocarla.
                if ($user->google_id !== null && $user->google_id !== $googleUser->id) {
                    return redirect(rtrim(config('app.frontend_url'), '/').'/auth/err?err=googleAccountMismatch')
                        ->withCookie(cookie()->forget('oauth_state'));
                }
                // B2: vincular exige que Google confirme el email; si no,
                // se rechaza sin tocar la cuenta ni descargar el avatar.
                $verificadoEnGoogle = (($googleUser->getRaw()['email_verified'] ?? false) === true);
                if (! $verificadoEnGoogle) {
                    return redirect(rtrim(config('app.frontend_url'), '/').'/auth/err?err=googleEmailNotVerified')
                        ->withCookie(cookie()->forget('oauth_state'));
                }
                $user->google_id = $googleUser->id;
                // M3: con el email sin verificar se rota la contraseña a una
                // aleatoria, se exige fijar una nueva y se revocan los tokens.
                // Un solo save() para todos los cambios del vínculo.
                $rotaPassword = $user->email_verified_at === null;
                if ($rotaPassword) {
                    $user->password = Str::random(40);
                    $user->must_set_password = true;
                    $user->email_verified_at = now();
                }
                // Avatar tras aceptar el vínculo.
                if (! $user->avatar) {
                    $user->avatar = $this->saveGoogleAvatar($avatarUrl, $user->id);
                }
                $user->save();
                if ($rotaPassword) {
                    $user->tokens()->update(['revoked' => true]);
                }
            }

            // 6. Creo el token y lo guardo en una cookie de un solo uso:
            // cifrada por el middleware EncryptCookies, TTL de 60 s. El frontend
            // la canjea con POST /api/auth/token-from-cookie, que la borra.
            // No se abre sesión web: la API solo usa tokens (auth:api).
            $token = $user->createToken('AuthToken')->accessToken;

            // Cookie segura: httponly (no accesible por JS), secure (HTTPS), samesite (CSRF protection)
            $cookie = cookie(
                'auth_token',           // name
                $token,                // value
                1,                      // minutes (60 s, un solo uso)
                '/',                   // path
                null,                  // domain
                null,                  // secure (null = auto based on HTTPS)
                true,                   // httpOnly (no JS access)
                false,                  // raw
                'Lax'                   // sameSite
            );

            $frontendUrl = rtrim(config('app.frontend_url'), '/');

            return redirect("{$frontendUrl}/auth/callback")
                ->withCookie($cookie)
                ->withCookie(cookie()->forget('oauth_state'));

        } catch (\Throwable $e) {
            \Log::error('Google OAuth failed: '.get_class($e).': '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine());
            $frontendUrl = rtrim(config('app.frontend_url'), '/');

            return redirect("{$frontendUrl}/auth/err?err=googleAuthFailed")
                ->withCookie(cookie()->forget('oauth_state'));
        }
    }
}
