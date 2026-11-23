<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Login: 5 intentos por minuto por identificador intentado + IP.
        RateLimiter::for('login', function (Request $request) {
            $identifier = strtolower((string) $request->input('username', ''));
            return Limit::perMinute(5)->by($identifier . '|' . $request->ip());
        });

        // Generación IA + clima: 5 peticiones por minuto y usuario, con
        // contador COMPARTIDO entre las tres rutas (mismo nombre = mismo cubo).
        RateLimiter::for('generation', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?? $request->ip());
        });

        // Sesiones acotadas a 7 días (decisión F07). Aplica a todos los
        // createToken (login con contraseña y callback de Google).
        Passport::personalAccessTokensExpireIn(now()->addDays(7));
    }
}
