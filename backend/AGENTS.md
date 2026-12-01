# Backend — Laravel 13 API

Solo lo específico del backend. Setup, stack, variables de entorno y reglas de autorización
están en [`../AGENTS.md`](../AGENTS.md) — no se repiten aquí.

## Estructura

```
app/
├── Http/
│   ├── Controllers/   — un controller por recurso (REST)
│   ├── Middleware/    — CheckTripPermission
│   └── Requests/      — validación de entrada (FormRequests)
├── Jobs/              — GenerateRecommendationsJob, GeneratePetRecommendationsJob
├── Models/            — Eloquent con relaciones definidas
├── Policies/          — solo TripPolicy
├── Providers/         — AppServiceProvider, AuthServiceProvider
└── Services/          — RecommendationService, WeatherForecastService
```

## Convenciones

- Respuestas siempre en JSON vía el helper `sendResponse()` de `Controller`
  (fan-in alto: lo usan casi todos los controllers)
- Validación via FormRequests en `app/Http/Requests/`
- Migraciones con nombre descriptivo y timestamp

## Autorización

`AuthServiceProvider` registra **solo** `Trip => TripPolicy`. No añadir policies nuevas para
recursos de viaje: la autorización de todo lo que cuelga de un viaje se hace con el middleware
`trip.permission` aplicado a nivel de grupo en `routes/api.php`.

Contexto: existían 7 policies más generadas con `make:policy` que devolvían `false` en todos
los métodos y referenciaban modelos inexistentes (`Pet_Recomendation`, `Recommendation_Type`).
Se borraron. Si vuelves a crear una con `make:policy`, Laravel la autodetectará por nombre y
denegará todo silenciosamente.

## Servicios

- `RecommendationService::callGemini()` — **único** punto de integración con Gemini. Llama a
  `v1beta` por HTTP con `responseSchema`, que fuerza JSON válido en la respuesta
- `WeatherForecastService` — OpenWeatherMap por coordenadas (geocodificación con caché,
  pronóstico con timeout y reemplazo atómico de filas)

## Base de datos

- Motor: MariaDB en desarrollo y producción
- Los **tests** usan SQLite en memoria (configurado en `phpunit.xml`), así que
  `php artisan test` no necesita MariaDB arrancada ni toca tu BD de desarrollo
- Esquema de referencia en `schema.sql`
- Seeders para todos los modelos; `DatabaseSeeder` solo invoca `RecommendationTypeSeeder`

## Tests

143 tests (554 aserciones) sobre SQLite en memoria. `TripAuthorizationTest` cubre la
regresión de autorización a nivel de objeto; el resto cubre seguridad de cuentas y
credenciales (F04/F19), funciones del backend (F05), clima/cuotas de IA (F08/F20),
diario (fechas y ficheros), OAuth/sesión y borrado de cuenta (F15). Usa
`Passport::actingAs()` — no `actingAs($user, 'api')`, que requiere claves de firma
reales y falla con `Invalid key supplied`.

Los tests necesitan las claves de Passport generadas (`php artisan passport:keys`);
en CI se generan con `--force` antes de `php artisan test`.

## Docker

El stack está en `../docker/`: imagen `php:8.3-apache` para el backend (mod_php con
`rewrite`, raíz en `public/`), MariaDB como servicio aparte y el queue worker como
servicio propio (misma imagen, comando distinto). Volúmenes para `storage/` completo
(las claves `oauth-*.key` viven en `storage/`, no solo en `public/avatars`).
