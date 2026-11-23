<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Storage;

class AuthController extends Controller
{
    // Función para comprobar si ya existe el nombre de usuario o email a la hora de un nuevo registro
    public function checkField(Request $request, $field) {
        if (!in_array($field, ['username', 'email'])) {
            return $this->sendResponse(false, 'Campo no válido', null, 400);
        }

        $value = $request->$field;
        $exists = User::where($field, $value)->exists();

        if (!$exists) {
            return $this->sendResponse(true, ucfirst($field) . ' disponible');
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
    private function generateUniqueUsername($base) {
        $username = $base;
        $counter = 1;

        // Me aseguro de que sea único en la tabla users
        while (User::where('username', $username)->exists()) {
            $username = $base . $counter;
            $counter++;
        }

        return $username;
    }

    // Guardo el avatar de Google en local solo si no existe ya uno para el usuario
    private function saveGoogleAvatar($url, $userId = null) {
        if (!$url) {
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

        $avatarName = 'avatar_' . uniqid() . '.jpg';
        $avatarPath = 'avatars/' . $avatarName;
        Storage::disk('public')->put($avatarPath, $avatarContents);

        return $avatarPath;
    }

    /**
    * Store a newly created resource in storage.
    */
    public function register(Request $request) {
        try {
            $params = $request->validate([
                'name' => 'required|string|max:32',
                'email' => 'required|email|max:32|unique:users',
                'password' => 'required|string|min:8|confirmed',
                'number_phone' => 'nullable|string|max:16|unique:users',
                'username' => 'required|string|max:32|unique:users',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $user = User::create($params);
        return $this->sendResponse(true, 'User successfully created', $user, 201);
    }

    /**
    * Authenticate a user and return a token.
    */
    public function login(Request $request) {
        try {
            $credentials = $request->validate([
                'username' => 'required|string',
                'password' => 'required|string',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $login = $credentials['username'];

        // 1.Compruebo si es username o email lo que recibo en el input del login
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        // 2.Intento autenticarme
        if (!Auth::attempt([$field => $login, 'password' => $credentials['password']])) {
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
    public function logout(Request $request) {
        $user = $request->user();

        if (!$user) {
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
    public function exchangeTokenFromCookie(Request $request) {
        $token = $request->cookie('auth_token');

        if (!$token) {
            return $this->sendResponse(false, 'No token found', null, 404);
        }

        $key = 'google_token_exchange_' . sha1((string) $token);
        if (cache()->has($key)) {
            return $this->sendResponse(false, 'No token found', null, 404);
        }
        cache()->put($key, true, now()->addMinutes(10));

        return $this->sendResponse(true, 'Token retrieved', $token)
            ->withoutCookie(cookie()->forget('auth_token'));
    }

    public function redirectToGoogle() {
        $state = bin2hex(random_bytes(16));
        cache()->put('oauth_state_' . $state, true, now()->addMinutes(10));
        return Socialite::driver('google')->stateless()->with(['state' => $state])->redirect();
    }

    public function googleCallback() {
        try {
            $state = request('state', '');
            if (!$state || !cache()->pull('oauth_state_' . $state)) {
                throw new \RuntimeException('Invalid or expired OAuth state');
            }
            $googleUser = Socialite::driver('google')->stateless()->user();

            // 1.Obtengo la URL del avatar de Google
            $avatarUrl = $googleUser->getAvatar();

            // 2.Busco si ya existe un usuario con el mismo id de google o email
            $user = User::where('google_id', $googleUser->id)
                        ->orWhere('email', $googleUser->email)
                        ->first();

            // 3.Si el usuario no existe, creo uno nuevo con una contraseña temporal
            if (!$user) {
                // Uso la parte local del email como nombre de usuario base
                $baseUsername = explode('@', $googleUser->email)[0];
                $username = $this->generateUniqueUsername($baseUsername);

                $avatarFilePath = $this->saveGoogleAvatar($avatarUrl, null);

                $user = User::create([
                    'google_id' => $googleUser->id,
                    'name' => $googleUser->name,
                    'username' => $username,
                    'avatar' => $avatarFilePath,
                    'email' => $googleUser->email,
                    'password' => Str::random(40),
                    'must_set_password' => true,
                ]);
            } else {
                // 4. Si el usuario existe y no tiene avatar, lo guardo
                $avatarFilePath = $this->saveGoogleAvatar($avatarUrl, $user->id);

                if (!$user->avatar) {
                    $user->avatar = $avatarFilePath;
                    $user->save();
                }
            
                // 5.Si el usuario existe pero no tiene id de google o es distinto, lo actualizo
                if ($user->google_id !== $googleUser->id) {
                    $user->google_id = $googleUser->id;
                    $user->save();
                }
            }

            // 6.Login y Creo el token y lo guardo en cookie segura de un solo uso:
            // cifrada por el middleware EncryptCookies, TTL de 60 s. El frontend
            // la canjea con POST /api/auth/token-from-cookie, que la borra.
            Auth::login($user);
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
                ->withCookie($cookie);

        } catch (\Throwable $e) {
            \Log::error('Google OAuth failed: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $frontendUrl = rtrim(config('app.frontend_url'), '/');
            return redirect("{$frontendUrl}/auth/err?err=googleAuthFailed");
        }
    }
}
