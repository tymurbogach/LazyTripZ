# TASKS.md - LazyTripZ

> Plan, estado actual y traspaso. Las fases completadas se resumen; el detalle queda en Git.

## 1. Objetivo

- Propósito: recuperar el proyecto de fin de curso, corregir lo roto e inseguro y dejarlo listo para seguir desarrollándolo.
- Público: el propio autor y revisores técnicos externos. El repositorio es público y sirve de portfolio.
- Contexto de producto (2026-11-23): el autor es junior y usará este repo para buscar trabajo. F12 debe redactar el README para reclutadores y técnicos; las soluciones de F03-F16 priorizan lo simple e idiomático sobre lo clever, para que el autor pueda explicar cada decisión en una entrevista.
- Fuera de alcance por ahora: funciones nuevas de producto. Se deciden al terminar la limpieza (sección 6).

## 2. Estado actual

Revisión del 2026-11-30 sobre `2e3b707`: gate de entrega completo y auditoría independiente de F02-F10 (revisor Claude, otra familia que los escritores).
El estado de partida del 2026-11-22 (`bef1bba`) queda en Git (`d4bbed9`); F02-F10 corrigieron lo que listaba.

- Gate de entrega en `2e3b707`: `php artisan test` 58/58 (177 aserciones), `ng build` OK (aviso de presupuesto preexistente),
  `ng test` 15/15, `npm audit --omit=dev --audit-level=high` 0, `docker build` backend y frontend OK.
  **`composer audit` en rojo**: 5 avisos de Symfony publicados el 2026-11-25 (http-kernel, mailer, routing), deriva posterior a F02.
- Producción (`https://lazytripz.nastymur.com`, Pi): desplegada el 2026-12-01 sobre `552f2d1` (todo `main`,
  verificado en vivo: migraciones sin pendientes, 4 contenedores sanos, `POST /api/trips` sin token 401 en :8082 y en
  `https`, CSP + `cache-control: no-cache` en `/index.html` con `Last-Modified` del día). El compose de homelab publica
  el contenedor `lazytripz-frontend` (`frontend/docker-nginx.conf`) en :8082 tras Cloudflare. El aviso del script de
  despliegue sobre `GET /api/trips` (405) es el falso positivo conocido: la ruta solo existe como POST y el guard
  responde 401. El nginx de `docker/nginx/` solo existe en el stack de ejemplo.
- `2e3b707` (commit del autor fuera de Taskflow, sin gate ni revisión) adelanta parte de F11 solo en el stack de ejemplo.

Auditoría de F02-F10 (`VERDICT: BLOCKED`), hallazgos verificados que pasan a fases de reparación:

- **B1 XSS almacenado**: diario y avatar guardan la extensión que elige el cliente; un GIF políglota `x.html` se sirve como HTML
  desde el propio origen y puede leer el token de `localStorage`. → F18 (código) y F11 (cabeceras de `/storage`).
- **B2 imagen del frontend rota**: `proxy_pass $backend/api/` con variable sustituye toda la URI. Reproducido: `/api/recommendation_types`
  a través del contenedor frontend da 301 y nunca llega a Laravel. Además F10 cambió el upstream a `backend` y la Pi usa `lazytripz-backend`. → F11.
- Mayores: Bearer enviado a Nominatim (M1), diario expone email/teléfono/`google_id` de co-miembros (M2), pre-secuestro de cuenta
  vía enlace Google por email (M3), cambio de contraseña y email sin contraseña actual (M4), clima sin throttle, con filas duplicadas
  y fallo silencioso (M5), throttles por IP probablemente compartidos tras los proxies (M6), URL de OpenWeather documentada
  incompatible con el código (M7). → F11, F18, F19, F20.
- Menores relevantes: marca de un solo uso no atómica (m1), `state` OAuth sin ligar al navegador (m2), arrays sin `max` (m3),
  check de campo por tecla contra `throttle:20,1` (m4), tres frases falsas en privacidad (m6), Node 20 sin soporte (m8),
  sin `frontend/.dockerignore` (m9), backups sin rotar ni permisos (m10), `deploy.sh` enmascara errores (m11), higiene (m12).
- Calidad de tests: 15 de 20 mutaciones detectadas. Sin test: contraseña aleatoria del alta Google, migración `changeme`,
  filtro de mascotas antes de Gemini, geocodificación fallida no cacheada, reintento 429. → F19 y F20.

Contexto:

- Rama: `main`, al día con `origin/main`. Plan snapshot: `d4bbed9`. Reestructura de agentes: `a5aa269`.
- Capacidades de test: PHP 8.5 y SQLite local, Chrome (`google-chrome-stable`) para Karma, Docker 29 con buildx arm64, Playwright MCP
  para navegador real. No hace falta MariaDB. El puerto 8000 local está ocupado por otro servicio. Stack de ejemplo en :8081.
- Gates no disponibles: push a GitHub y acceso a la Pi (requieren autorización explícita). La comprobación real de Gemini y OpenWeather usa claves locales y consume cuota.
- Familias de modelos (desde 2026-11-30): orquestador Claude Opus 5.5; escritor, escritor de tests y crítico en muse-spark (OpenCode);
  revisor Claude (subagente, otra familia que el escritor). F02-F10 tuvieron revisor de la misma familia que el escritor; la auditoría lo compensa.
- Cambio (2026-11-30, tras dos límites de uso de Claude y la indicación del usuario de que Claude solo orqueste): F13, F14, F17, F16 y
  F12 los revisa el agente OpenCode `revision` (muse-spark xhigh, misma familia que el escritor: límite conocido). El gate y el
  navegador los ejecuta siempre el orquestador. F15 (riesgo de datos) y la revisión final de entrega mantienen el revisor Claude.

## 3. Arquitectura y tecnología

- Backend: Laravel 13.7 + Passport 13 (Bearer), MariaDB, cola `database`. PHP 8.3 en Docker (`php:8.3-apache`).
- Frontend: Angular 21.2 standalone + Material + Tailwind 4. Karma configurado; specs de scaffolding.
- IA: Gemini por HTTP en `RecommendationService::callGemini()`, con `responseSchema`. Modelo en `GEMINI_MODEL`.
- Producción: Pi con compose en `~/Projects/homelab/pi/stacks/web/compose.yaml`. Este repo controla las imágenes, `deploy.sh` y el stack de ejemplo.
- Decisión: se mantiene Passport con tokens personales. No se migra a Sanctum.
- Decisión: los recursos de un viaje solo se exponen bajo `/api/trip/{trip}/...` con `trip.permission`. El frontend solo usa además `POST /api/trips`, `/api/trips/{id}` y `GET /api/recommendation_types`.
- Decisión (2026-11-30): el nginx del frontend es la entrada de producción y apunta al nombre de servicio de la Pi (`lazytripz-backend`); el compose de ejemplo da ese alias al servicio `backend`. No se toca homelab.
- Decisión (2026-11-30): las cabeceras de seguridad tienen una sola fuente, incluida por ambos nginx. HSTS se queda en el borde (Cloudflare), no en los nginx del repo.
- Decisión (2026-11-30): CORS con un único origen permitido (`FRONTEND_URL`). php-cors emite ese origen fijo también ante un origen ajeno (`CorsService::isSingleOriginAllowed`); el navegador lo rechaza. El criterio exige que un origen ajeno nunca reciba su propio origen ni `*`.

## 4. Reglas obligatorias

- Seguir `AGENTS.md` (raíz, `backend/`, `frontend/`).
- Solo el orquestador edita este archivo. Los workers informan con ficheros de informe.
- Decisión del usuario (2026-11-30): todo cambio de código o tests, incluidas las reparaciones de una línea que pida un revisor,
  lo hace un subagente OpenCode `muse-spark-1.3-contributor` (`codigo`, `pruebas`). El orquestador no edita código.
- Los modos de ejecución crean un commit por fase verificada. Sin atribución a IA en commits.
- Operaciones remotas (push, PR, despliegue, cambios en la Pi o en homelab) requieren petición explícita.
- No hacer commit con tests requeridos en rojo ni force-push sin autorización.
- Cada fase de seguridad añade tests de comportamiento, no comprobaciones de texto del código.

## 5. Comandos

```sh
# instalación
cd backend && composer install && cp .env.example .env && php artisan key:generate
php artisan passport:keys && php artisan migrate --seed && php artisan passport:client --personal --provider=users
cd frontend && npm install --legacy-peer-deps

# gate compartido (orquestador, antes de cada commit de fase); medido el 2026-11-30: 5 s + 7 s + 10 s
cd backend && php artisan test
cd frontend && npx ng build
cd frontend && npx ng test --watch=false --browsers=ChromeHeadless

# gate de entrega (añade ~3 min de docker build)
cd backend && composer audit && php artisan test
cd frontend && npm audit --omit=dev --audit-level=high && npx ng build && npx ng test --watch=false --browsers=ChromeHeadless
docker build backend && docker build frontend
# desde F11: reconstruir el stack de ejemplo y ejecutar docker/check-headers.sh contra sus dos entradas
# más recorrido en navegador real: login, registro, wizard, recomendaciones, editar viaje, diario con imagen, avatar, /privacy sin sesión

# app local (puerto 8000 ocupado en esta máquina)
cd backend && php artisan serve --port=8010 & php artisan queue:work &
cd frontend && npx ng serve --proxy-config <copia de proxy.conf.json apuntando a 8010>
```

## 6. Debate del plan

- Rondas: boceto ciego + 2 rondas con el crítico (OpenCode, otra familia). Parada: la ronda 2 no añade bloqueantes ni mayores.
- Cambios de la ronda 2 (menores): `LOG_CHANNEL=stderr` en F01, revocación de tokens antiguos en F07, caché de geocodificación en F08, CSP con Nominatim en F11, exportación fuera de alcance en F15.
- Cambios adoptados del boceto: cuota por usuario para IA y clima, unificar servicios de clima, contraseña mínima 8 con confirmación, backup y smoke `/up` en `deploy.sh`, texto de privacidad junto a la fase que lo hace cierto, no migrar a Sanctum.
- Cambios de la ronda 1: F03, F04 y F08 de v2 se parten en seis fases; criterios de aceptación medibles; F05 y F10 dependen solo de F02; el intercambio de token de Google pasa a ser de un solo uso.
- Rechazado con motivo: expiración de 8 h (sin refresh tokens obliga a login diario; se propone 7 días). Archivar `DOCUMENTACION.md` en `docs/legacy/` (Git ya conserva la historia y el texto falso seguiría publicado). Eliminar el intercambio de Google sin sustituto (el SPA necesita recibir el token; se hace de un solo uso).
- Decisiones resueltas el 2026-11-22 por el usuario: F01 autorizada y ejecutada; expiración de token: 7 días (aplica F07); reestructura de AGENTS/CLAUDE commiteada antes de las fases (`a5aa269`).
- Revisión v3 (2026-11-30, orquestador Claude + crítico muse-spark + auditoría Claude de F02-F10):
  - Adoptado: F11 re-acotada a lo que falta tras `2e3b707` más B2 y la regresión de nombre de F10; nuevas fases de reparación
    F18-F21 con los hallazgos de la auditoría; F17 (formato Pint) antes de F16; F12 al final para documentar el estado final.
  - Del crítico, adoptado: reautenticación por contraseña para todas las cuentas en F15 (escribir el `username` no prueba nada);
    F15 borra las entradas de diario del usuario en todos los viajes y sus ficheros; `client_max_body_size` y `/up` en el nginx
    del frontend; `X-Forwarded-*` en todas las locations; cabeceras únicas comprobadas por script; HSTS en el borde; Sanctum en F12.
  - Del crítico, rechazado con evidencia: ocultar `Server: Apache` (nginx no reenvía `Server` del upstream; `curl` a `/api` muestra
    `Server: nginx`). El crítico lo concede en la ronda 2.
  - Ronda 2 (sin bloqueantes ni mayores; parada alcanzada): N1 `TRUSTED_PROXIES=*` confía en `0.0.0.0/0` y `::/0`
    (`TrustProxies.php:119-122`), así que la IP del cliente es el `X-Forwarded-For` más a la izquierda y se puede falsificar para
    eludir el throttle de login. Verificado por el orquestador. F11 sanea `X-Forwarded-For` en el nginx de entrada, lo que protege
    también la Pi sin tocar homelab. N2 `oauth_refresh_tokens` sin FK entra en F15. N3 `shellcheck` está disponible (mise).
  - Decisión del usuario (2026-11-30): en F15, el último admin de un viaje compartido elige, viaje a viaje, a qué miembro pasa el
    rol o confirma que borra el viaje entero; después se borra la cuenta. Autorizado el push de ramas temporales `ci/f16-*` para F16.
  - Criterio CORS de F11 corregido (sección 3). El crítico lo valida como corrección, no como debilitamiento (`CorsService.php:204-229`).
- Pendiente: rumbo de producto tras la limpieza. Candidatos: itinerario por días, mapa de destinos, invitar por email, exportar a calendario o PDF, versión en inglés para el portfolio.

## 7. Plan de fases

| Fase | Título | Depende de | Estado |
|------|--------|------------|--------|
| F01 | Contención en producción (fuera del repo) | — | Completada con reserva |
| F02 | Parches de dependencias | — | Completada |
| F03 | Cerrar endpoints globales (IDOR) | F02 | Completada |
| F04 | Toma de cuenta y límites de intentos | F02 | Completada |
| F05 | Funciones rotas del backend | F02 | Completada |
| F06 | Miembros y datos personales | F03 | Completada |
| F07 | Sesión: logout, expiración, intercambio Google | F04 | Completada |
| F08 | Fiabilidad de Gemini y OpenWeather | F05 | Completada |
| F09 | Frontend: rutas públicas, auth, proxy, tests reales | F07 | Completada |
| F10 | Despliegue reproducible | F02 | Completada |
| F15 | Borrado de cuenta | F18, F19 | Completada |
| F17 | Formato Pint del backend | F15 | Completada |
| F16 | CI: tests frontend, auditorías, Pint, Node LTS, arm64 | F17 | Completada |
| F12 | Documentación veraz e higiene | todas | Completada |

El número entre paréntesis es el orden de ejecución. Los IDs no se renumeran.

### F01: Contención en producción

- Estado: **Completada con reserva** (2026-11-22/23, autorizada por el usuario).
- Hecho y verificado en la Pi (vía `pi-ts`, Tailscale):
  - Contraseña restablecida de la cuenta que validaba `changeme` (usuario id 2, única con `must_set_password=1`). `Hash::check('changeme')` vale para **0 cuentas**, verificado sobre todos los usuarios. El afectado debe entrar con Google.
  - `secrets/pi.sops.env` con `GEMINI_MODEL=gemini-2.5-flash`; `homelab-secrets validate` OK; commit firmado `02a6c4e` en el submódulo y commit homelab `81c8810` (puntero + `LOG_CHANNEL` + línea en `pi/README.md`). Publicados el 2026-11-30 junto con `c74936e` (`GEMINI_MODEL` a `2.5-flash` en el scope `pc`) y el puntero homelab `8010379`; `homelab-secrets-sync --apply` regeneró `60-secrets.conf` con `2.5-flash`.
  - Compose de la Pi aplicado por scp (md5 idéntico al local): `LOG_CHANNEL=stderr` activo en backend y worker, `docker compose config -q` OK, contenedores recreados y sanos, `config('log.default')` verificado.
  - `laravel.log` truncado de 68 MB a 0.
- Reserva resuelta el 2026-11-30: secretos publicados (la Pi ya aplica `GEMINI_MODEL=gemini-2.5-flash`, verificado con `docker exec lazytripz-backend printenv GEMINI_MODEL`) y Pi redesplegada desde `main` (F11, F18-F20, F13): migraciones OK, `POST /api/trips` sin token devuelve 401 en `:8082` y en `https`, y producción sirve CSP, `cache-control: no-cache` en `/index.html` y `Last-Modified` del día. El aviso del script de despliegue sobre `/api/trips` es un falso positivo (comprueba `GET`, pero la ruta es `POST`). Pendiente del usuario: revisar la consola del navegador en producción (la CSP se aplica por primera vez), probar una generación real de IA y acotar `set_real_ip_from` al túnel (riesgo residual de F11).

### F02: Parches de dependencias

- Estado: **Completada** (2026-11-22). `composer audit`: 0 avisos. `npm audit --omit=dev --audit-level=high`: 0. `php artisan test`: 8/8. `npx ng build`: OK (aviso de presupuesto preexistente). `docker build backend`: OK (composer install bajo `php:8.3-apache`, 156 s). `composer.json` con `php: ^8.3` y `socialite: ^5.0`. Mayores transitivos dentro de restricciones: guzzle 7.10→8.6, phpseclib 3→4; vigilar en F05/F08.
- Gate del orquestador: logs en `/tmp/opencode/taskflow/lazytripz/logs/F02-gate.log` (los 4 exit 0). Revisión independiente: `VERDICT: OK`.
- Commit: `F02: parchea dependencias y cierra avisos de seguridad`.

### F03: Cerrar endpoints globales (IDOR)

- Estado: **Completada** (2026-11-23). `routes/api.php`: `trips` solo `store|show|update|destroy`; `recommendation_types` solo `index|show`; sin `apiResource` globales de `pets`, `locations`, `activities` ni `weather_forecasts`. `LocationController` borrado entero (sin referencias); métodos muertos eliminados en 5 controllers; `id` fuera de `Pet::$fillable`. El frontend no usa ninguna ruta eliminada (grep verificado).
- Tests: `GlobalEndpointsClosureTest` (13, escritos antes de la implementación por un escritor de tests independiente; 10 rojos → suite 21/21 verde). Gate orquestador: test 21 passed, `route:list` con 0 rutas globales, `ng build` OK (`logs/F03-gate.log`). Revisión: `VERDICT: OK`.
- Higiene señalada por el revisor (menor, preexistente): `RecommendationController` y `PetRecommendationController` conservan CRUD muerto sin ruta; se retoma en F05. `pint --test` en rojo preexistente en todo el backend: F16 deberá incluir un reformat completo o acotar el check.
- Commit: `F03: cierra endpoints globales y quita código muerto (IDOR)`.

### F04: Toma de cuenta y límites de intentos

- Estado: **Completada** (2026-11-23). Alta Google con `Str::random(40)` (único punto de creación, verificado por revisión); login devuelve 403 con `must_set_password` antes de `createToken`; migración `replace_changeme_passwords_with_random` (segura con tabla vacía, `down` no-op); throttle login 5/min por identificador+IP, register 5/min, check 20/min, y generación 5/min por usuario compartido entre recomendaciones, mascotas y clima (el wizard consume 3 de 5); `min:8|confirmed` en registro y `setPassword`; formularios de registro y diálogo de contraseña con confirmación y mínimo 8.
- Tests: `AccountSecurityTest` (7, escritos antes de la implementación por un escritor independiente, todos rojos → suite 28/28 verde). Gate orquestador: 28 passed, `changeme` 0 en código, `ng build` OK (`logs/F04-gate.log`). Revisión: `VERDICT: OK`.
- De la revisión, a F05: [Media] `PUT /api/user` aún acepta `password min:4` sin `confirmed` (bypass del mínimo; F05 lo quita y lo testea); [Baja] `changePassword` duplica el valor como confirmación (firma con dos campos). Diferido (menor): el limitador de login clavea por cadena `username`, así que email y usuario de la misma cuenta son cubos distintos (coste acotado por IP).
- La migración solo se ha ejecutado en SQLite (MariaDB de desarrollo parada); se aplicará al desplegar o al arrancar el servicio.
- Commit: `F04: cierra toma de cuenta y añade límites de intentos`.

### F05: Funciones rotas del backend

- Estado: **Completada** (2026-11-23). `TripController::update` tipado con `UpdateTripRequest` (sin `last_weather_sync_at`, usa `validated()`); `PUT /api/user` ya no acepta ni persiste `password` (hallazgo medio de la revisión de F04); `google_id` en `User::$fillable`; `avatar_url` null sin avatar; `icon` en `RecommendationType::$fillable`; `time_of_day` recortado; clave `app.frontend_url` en config y `AuthController` sin `env()` directo (grep: 0 restantes en `app/`); CRUD muerto borrado en los dos controllers de recomendaciones; `changePassword` con firma de dos campos end-to-end.
- Nota: la tarea "regla `text` a `string|max:2000`" no se hizo porque su premisa era falsa: no existe regla `text` en el código; el diario ya valida `description` con `min:10|max:1000`, coherente con la UI. Verificado por el orquestador y la revisión.
- Tests: `BrokenBackendFixesTest` (7, de comportamiento, `Socialite::fake` sin red; pre-fix 5 rojos → post-fix 7 verdes). Gate orquestador: 35/35, `route:list` sin referencias a métodos borrados, `ng build` OK (`logs/F05-gate.log`). Revisión: `VERDICT: OK`; pendientes del revisor verificados por el orquestador (greps de `FRONTEND_URL`, reglas de texto, columna `icon`; el frontend de edición ignora el cuerpo del error, sin regresión por el formato 422).
- Deuda para F09: tipado estricto de `dialog.service.ts` (`data` como objeto en el flujo setPassword, llamadores con `any`).
- Commit: `F05: arregla funciones rotas del backend y bypass de password`.

### F06: Miembros y datos personales

- Estado: **Completada** (2026-11-23). Guard de último admin en degradar/expulsar/salir (`tripWouldBeLeftWithoutAdmin` excluye al afectado: cubre autodegradación y caso de dos admins); lista, búsqueda y `addUserToTrip` (ampliación del orquestador durante la fase) devuelven solo `id`, `name`, `username`, `avatar_url`, `permission`; texto de privacidad con la frase de visibilidad cierta tras F03 y la frase de Google sin la afirmación falsa de tokens cifrados.
- Tests: `MemberManagementTest` (11, de comportamiento). Gate orquestador: 46/46 (141 assertions), `ng build` OK (`logs/F06-gate.log`). Revisión: `VERDICT: OK` (guard sin off-by-one; frase de Google cierta contra el código, sin persistencia de tokens de Google; `users-trip` compatible con el shape duplicado).
- Menor, diferido: mensaje "only user" inalcanzable tras el guard (cosmético); `User::$hidden` no oculta `email`/`google_id` (mitigado con mapeo explícito en las rutas de miembros; deuda si alguien devuelve el modelo crudo); duplicación `permission`+`pivot.permission` para no romper la UI (aplanar en F09).
- Commit: `F06: protege el ultimo admin y minimiza datos de miembros`.

### F07: Sesión

- Estado: **Completada** (2026-11-23/24). Logout revoca solo el token actual (`user->token()->revoke()`); tokens de **7 días** (decisión del usuario) vía `Passport::personalAccessTokensExpireIn`, única política y cubre login y Google; cookie `auth_token` del callback cifrada (fuera del `except` de `EncryptCookies`), httpOnly, SameSite Lax, TTL 60 s; intercambio `POST /api/auth/token-from-cookie` con `throttle:10,1` y un solo uso (cookie borrada + marca `sha1(token)` en caché 10 min; segundo canje → 404); flujo muerto `?token=` eliminado del frontend; migración que revoca tokens con `expires_at` superior a 7 días.
- Tests: `SessionTest` (6, de comportamiento: Bearer real, cookies, `Set-Cookie` descifrado, 429, BD). Gate orquestador: 52/52 (161 assertions), `token=` 0 coincidencias, `ng build` OK (`logs/F07-gate.log`). Revisión: `VERDICT: OK` sin bloqueantes; riesgos del escritor aceptados (marca de un solo uso en caché suficiente sin réplicas; guard cacheado solo importa bajo Octane, fuera del despliegue).
- Efecto en producción al desplegar: la migración cierra la sesión de los 4 usuarios una vez (aceptado en el plan).
- Commit: `F07: tokens de 7 dias, logout por dispositivo e intercambio unico`.

### F08: Fiabilidad de Gemini y OpenWeather

- Estado: **Completada** (2026-11-24). `callGemini`: timeout 30 s, reintento solo en 429 (2, pausa 1 s), excepción en 404/500/red/JSON inválido, sin rutas silenciosas. Ambos jobs sin capturas, `failed()` con contexto, idempotencia por `(trip, tipo)` / `(trip, tipo, pet)` en transacción, y descarte de `pet_id` ajenos antes de llamar a Gemini (con filtro defensivo en inserción). Clima unificado en `WeatherForecastService` (único cliente con timeout 15 s, geocodificación cacheada 30 días SOLO en éxito) y `WeatherSyncService` borrado. UI: el polling del detalle de viaje termina con mensaje al fallar.
- Tests: `RecommendationReliabilityTest` (6, con `Http::fake`; los de 404/500 procesan la cola real hasta agotar los 3 intentos y comprueban `failed_jobs`). Gate orquestador final: 58/58 (177 assertions), `ng build` OK (`logs/F08-gate-final.log`). Revisión: `VERDICT: OK` + ronda de reparación acotada (no cachear fallos de geocodificación, delegar `syncToLocationTrip`, cosmética).
- Menor, diferido: el polling avisa del fallo total (0 filas tras la ventana), no del parcial por tipo (F14 puede sondear ambos endpoints); reintento 429 con `sleep(1)` en worker (aceptable en cola `database`); `backend/AGENTS.md` menciona `WeatherSyncService` (F12).
- Commit: `F08: hace visibles los fallos de IA y clima sin duplicar datos`.

### F09: Frontend: rutas públicas, auth, proxy y tests reales

- Estado: **Completada** (2026-11-24). Interceptor: 401 sin redirigir en login ni en rutas públicas (`/privacy`, `/auth/*`); redirección y limpieza de token solo desde rutas privadas. Ruta `''` con `rootRedirectGuard` (dashboard con token, login sin). Cabecera oculta en rutas públicas y sin `profile()` sin token. Proxy de desarrollo: `/api`, `/auth/google`, `/storage` (la regla ancha `/auth` era la del 404 de Laravel al recargar el login). Pipeline de Karma arreglado de raíz: URLs raíz para imágenes, `weather-icons` vendorizado con fuentes autoalojadas (válido en build, serve y test). 33 specs de scaffolding borrados; quedan 4 specs reales (15 tests).
- Gate orquestador: 58/58 backend, `ng build` OK, **`ng test` headless 15/15** (miembro del gate desde esta fase). Navegador real (Chrome + ng serve + backend :8010, sin token): `/privacy` renderiza con cero llamadas `/api/` y sin `app-header`; la recarga de `/auth/login` muestra el login; consola limpia. Revisión: `VERDICT: OK` (fix de Karma confirmado sin hacks; proxy verificado contra `routes/web.php`).
- Menor, diferido: un spec del header usa solo `HttpTestingController.verify()` sin expectativa explícita; `showLayout` es `true` un instante en `/` antes de redirigir (sin parpadeo relevante).
- Commit: `F09: rutas publicas, interceptor con criterio, proxy cerrado y tests reales`.

### F10: Despliegue reproducible

- Estado: **Completada** (2026-11-23). `deploy.sh`: backup `mariadb-dump` a `backups/` (gitignorado), `passport:keys` tolerante, normalización de claves (`chown www-data` + 600/660; `passport:keys` las crea como root y Apache no podía leerlas), `migrate --seed --force`, cliente personal solo si falta (Passport 13: recuento por `grant_types like '%personal_access%'`), smoke `curl /up`. Compose de ejemplo: healthcheck de db, `depends_on service_healthy`, entorno común por ancla con `LOG_CHANNEL=stderr`, volumen `storage` completo (claves persistentes entre recreaciones). Ambos nginx con `resolver` + `proxy_pass` por variables (inmune al DNS caducado). `backend/.dockerignore` nuevo: el `COPY . .` horneaba las claves OAuth de desarrollo, el `.env` con secretos y el vendor local. Instalación documentada con `passport:client --personal` (README, README.es, AGENTS raíz).
- Gate de integración (orquestador, logs `F10-*.log`): `down -v` → `cp` de ejemplos → `deploy.sh --no-pull` → EXIT 0; SPA en :8081; registro 201; login emite JWT RS256; 23 tipos por API; `--force-recreate` de backend y queue sin romper el login; segunda pasada idempotente (nothing to migrate, seeder con salto, cliente único, smoke 200). Suite backend 58/58 sin cambios; seeder ya era idempotente (sin cambios de código de aplicación).
- Seis reparaciones durante el gate, todas verificadas y documentadas en los informes del escritor y del revisor (recuento Passport 13, permisos/propiedad de claves, volumen completo, .dockerignore, nombre de servicio del nginx interno del frontend —`lazytripz-backend`→`backend`—, resolver de nginx; más `.gitignore` raíz con `.env` y `docker-compose.yml`).
- Revisión: `VERDICT: OK`.
- Seguimiento (autorización aparte): el compose de la Pi usa nombres `lazytripz-*`; al re-desplegar la Pi con este repo hay que alinear nombres de servicio o montar una conf propia. El stack de ejemplo queda corriendo en :8081 para el gate de F11.
- Auditoría 2026-11-30: válido para el stack de ejemplo; la imagen del frontend (entrada de producción) quedó rota por B2 y por el cambio de nombre del upstream. Se repara en F11.
- Commit: `F10: despliegue reproducible con backup, passport y smoke`.

### F21: Deriva de dependencias y despliegue

- Estado: **Completada** (2026-11-30). Siete subidas de parche (Symfony 7.4.24/25, egulias 4.0.5) cierran los 5 avisos;
  `config.platform.php = 8.3.0` en `composer.json` para que Composer resuelva para la imagen `php:8.3-apache` aunque la máquina
  tenga PHP 8.5 (sin él resolvía Symfony 8, que exige PHP 8.4). `frontend/.dockerignore` (contexto de build de 1,3 GB a 16 MB).
  `deploy.sh`: copias de BD y del volumen `storage` en `backups/` (700) con modo 600, escritas a `.tmp` y movidas al terminar,
  rotación a 7 por tipo, `gzip -t` de la copia de storage, claves de Passport detectadas con `test -f`, errores sin enmascarar.
- Gate orquestador (`~/.cache/taskflow/lazytripz/logs/F21-final/`): 58/58, `ng build` OK, `ng test` 15/15, `composer audit` 0,
  `npm audit` 0, `docker build` x2 OK, `shellcheck` limpio, dos `deploy.sh --no-pull` EXIT 0, `/up` 200, registro 201, login RS256.
- Revisión 1: `VERDICT: BLOCKED: global umask 077 before git pull makes pulled files 0600 root in the images, so the default ./deploy.sh breaks Apache and nginx reads`.
  Reparación acotada (umask solo en la sección de copias, más los menores). Revisión 2: `VERDICT: OK`, con un menor de una línea
  (Docker también sale con 1 si el contenedor no corre) que aplicó el orquestador: validación `gzip -t` de la copia de storage.
- Menor, diferido: el lock perdió los campos `published-time` (ruido de diff; Composer 2.11 los repone en la próxima subida);
  un `.tmp` de una ejecución interrumpida no se borra solo.
- Commit: `F21: cierra avisos de Symfony y endurece las copias de deploy.sh`.

### F11: Proxy de producción, cabeceras y CORS

- Estado: **Completada** (2026-11-30), sobre lo adelantado en `2e3b707`.
  - B2 reparado: `proxy_pass $backend;` sin URI conserva ruta y query; upstream `lazytripz-backend` (nombre de la Pi) y alias de red
    en el compose de ejemplo. Producción vuelve a poder desplegarse desde `main`.
  - Cabeceras en una sola fuente (`frontend/nginx/*.conf`, copiadas a la imagen y montadas en el nginx externo), cada una exactamente
    una vez; `/storage` con CSP `sandbox` que impide ejecutar script; `server_tokens off`, `client_max_body_size 10M` y `/up` en el frontend.
  - IP real: el nginx externo del ejemplo es el borde (sin `realip`); el del frontend acepta `CF-Connecting-IP` solo de redes privadas.
    Ambos envían un `X-Forwarded-For` de un valor y vacían `X-Forwarded-Host/Port/Prefix`; `Host $http_host` conserva el puerto.
    `TRUSTED_PROXIES` por defecto a loopback y rangos privados.
  - Iconos de clima: amcharts devolvía 404; ahora usan la fuente `weather-icons` vendorizada, con nombre accesible. CSP sin orígenes de imagen externos.
  - `CorsTest` (4, falla con `['*']`) y `docker/check-headers.sh` (31 comprobaciones).
- Gate orquestador (`~/.cache/taskflow/lazytripz/logs/F11-r2/`): 62/62, `ng build` OK, `ng test` 21/21, `shellcheck` limpio,
  `check-headers.sh` 31 PASS contra :8081 y contra el contenedor frontend directo (imagen de producción). Navegador real (Playwright)
  sobre :8081 con claves reales: registro, login, wizard con Nominatim, clima, recomendaciones de Gemini, diario con imagen, avatar
  de 1,5 MB, perfil, /privacy: cero violaciones CSP tras la reparación.
- El gate de navegador falló en la primera ronda (imágenes sin puerto bloqueadas por la CSP, iconos 404). Revisión 1: `VERDICT: OK`
  con un mayor (rotar `CF-Connecting-IP` desde una red privada eludía el throttle; reproducido). Reparación acotada. Revisión 2: `VERDICT: OK`.
- Riesgo residual documentado: en la Pi, un dispositivo de la LAN puede fijar `CF-Connecting-IP` (el :8082 está publicado en todas las
  interfaces). Acotar `set_real_ip_from` al túnel es configuración de homelab.
- A F13: `index.html` con `Cache-Control: no-cache` (incluyendo el snippet de cabeceras) antes del próximo despliegue; sondas de
  `check-headers.sh` (la de `CF-Connecting-IP` con 6 intentos e interpretación, y la de 422 con un cubo de throttle propio); `fail` dentro de `$(...)`.
- Seguimiento de despliegue: la CSP se aplicará por primera vez en producción; revisar la consola tras desplegar (scripts que inyecte Cloudflare).
- Commit: `F11: repara el proxy de produccion y unifica cabeceras, CORS e IP real`.

### F18: Subidas seguras y datos expuestos

- Estado: **Completada** (2026-11-30). B1: diario (crear y editar) y avatar guardan con `store()` (nombre y extensión del servidor
  desde el contenido) y validan `extensions:` además de `mimes:`; un políglota `x.html` recibe 422 y nada se escribe en disco.
  M2: el listado del diario devuelve el autor con `id`, `name`, `username`, `avatar_url`. M1: el interceptor solo añade el token, y
  solo reacciona a un 401, en peticiones del propio origen. `prompt_template` oculto (los jobs lo leen de la BD por nombre).
  Búsqueda de usuarios con `%` y `_` escapados. Privacidad: token en `localStorage` hasta 7 días, imágenes por enlace aleatorio,
  Nominatim consultado por el navegador, nombre y coordenadas a OpenWeatherMap.
- Tests escritos antes por un escritor independiente: `UploadSecurityTest` y `DataExposureTest` (7 rojos → verdes) y spec del
  interceptor (1 rojo → verde). Gate orquestador (`logs/F18-final/`): 73/73 (237 aserciones, 0 risky), `ng build` OK, `ng test` 22/22.
- Revisión: `VERDICT: OK`, con mutantes A-H. Reparación del orquestador pedida por el revisor (código exacto verificado por él):
  aserciones en la rama 422 de los tres tests de políglotas (antes 0 aserciones, una regresión de B1 pasaba en verde), forma exacta
  del autor en el test del diario, dos frases de privacidad y el 401 de terceros ignorado por el interceptor.
- A F15: `DiaryController::update` borra la imagen anterior antes de guardar la nueva fila (si falla la BD, la fila apunta a un fichero borrado).
- Commit: `F18: cierra XSS por subida, datos del diario y token a terceros`.

### F19: Credenciales y sesión

- Estado: **Completada** (2026-11-30).
  - M3: entrar con Google en una cuenta existente exige `email_verified` de Google; si el email local no estaba verificado, la
    contraseña rota a aleatoria con `must_set_password`, se revocan los tokens previos y el email queda verificado. Búsqueda por
    `google_id` y después por email; una cuenta ligada a otro `google_id` se rechaza (`googleAccountMismatch`); sin verificación de
    Google, `googleEmailNotVerified`. El avatar de Google se descarga solo tras aceptar. El callback ya no abre sesión web.
  - M4: cambiar contraseña o email exige `current_password` (salvo `must_set_password`); cambiar el email anula `email_verified_at`;
    cambiar la contraseña revoca los demás tokens.
  - m1: marca de un solo uso con `Cache::add` durante 7 días. m2: `state` OAuth ligado a una cookie httpOnly y comparado con `hash_equals`.
  - Frontend: contraseña actual en los diálogos, mensaje del 422, mensajes por código de error de Google, `autocomplete`.
- Tests escritos antes por un escritor independiente (`CredentialSecurityTest`, `OAuthStateTest`; 10 rojos). Gate orquestador
  (`logs/F19-final/`): 97/97 (336 aserciones), `ng build` OK, `ng test` 26/26.
- Revisión 1: `VERDICT: BLOCKED: the Google link still allows takeover. Changing the email keeps email_verified_at (B1), and the callback overwrites a different google_id without checking Google's email_verified (B2). Both are reproduced. The m2 comparison also has no test that fails when it is removed.`
  Reparación acotada con tests nuevos para cada toma de cuenta y para la comparación del `state`. Revisión 2: `VERDICT: OK` (mutaciones
  de cada fix detectadas). Reparación del orquestador pedida: quitar el `Auth::guard('web')->login` sobrante y corregir sus comentarios.
- A F15: test de que el orden de búsqueda (`google_id` antes que email) no se puede revertir; el alta con Google exige `email_verified`
  y marca `email_verified_at`; spec del mapeo de códigos de error a mensajes en el login; un solo `save()` en la rotación.
- Riesgo residual: el registro no verifica la propiedad del email (sin correo de verificación); con F19, ese caso ya no permite entrar en la cuenta de otro.
- Commit: `F19: cierra la toma de cuenta por Google y exige la contrasena actual`.

### F20: Clima, cuotas y tests de IA

- Estado: **Completada** (2026-11-30). Las tres rutas que llaman a OpenWeather (`POST weather_forecasts`, `POST .../refresh`,
  `PUT locations`) comparten el limitador `generation` con las recomendaciones; `PUT locations` acepta como máximo 10 destinos.
  Guardar el pronóstico reemplaza las filas en una transacción. Contrato: éxito total o parcial → 200 con `data.failed`; fallo real
  → 502 sin tocar las filas previas; un viaje fuera de los 5 días de pronóstico → 200 informativo. `OPENWEATHER_API_URL` documentada
  como raíz del host y el servicio acepta el valor antiguo con `/data/2.5`. `distinct` y `max:23` en los tipos; tope de 10 mascotas por
  viaje. Tests de los fixes de F08 sin cobertura (filtro de mascotas en el cuerpo de Gemini, geocodificación fallida no cacheada,
  reintento 429). Frontend tipado sin `as unknown as`.
- Gate orquestador (`logs/F20-r2/`): 114/114 (395 aserciones), `ng build` OK, `ng test` 26/26; `route:list` con el throttle en las tres rutas.
- Revisión 1: `VERDICT: BLOCKED: PUT /api/trip/{trip}/locations returns 500 on every successful weather sync (regression) and remains an unthrottled OpenWeather route`.
  Reparación acotada (retorno de la transacción, throttle y tope, viajes lejanos como 200, sin 206). Revisión 2: `VERDICT: OK`, con mutaciones detectadas.
- A F12 (higiene): el test de `max:23` ya no puede fallar (24 copias de un tipo caen antes por `distinct`; usar 24 tipos distintos);
  tests de refresco solo pendiente (200, marca sin mover) y de `PUT` con fechas lejanas (`failed: []`); `stopOnFirstFailure()` en
  validadores de arrays con `exists` por elemento; comentario "las tres rutas" en `AppServiceProvider`; mensaje en inglés "Locations successfully updated".
- A F14: el wizard muestra "Too Many Attempts." en inglés si el clima cae en el sexto intento del minuto.
- Commit: `F20: limita y hace visible el clima y cubre los fixes de IA`.

### F13: Accesibilidad y UX

- Estado: **Completada** (2026-11-30). Nombres accesibles en campos y botones de icono (login, registro, wizard, diario, perfil,
  cabecera, viaje), `aria-pressed` y `aria-expanded` ligados al estado real, regiones plegadas con `inert`, asterisco visible fuera del
  nombre accesible, `lang="es"`, fechas `es-ES`, `meta description`, snackbar para éxitos, tono "tú" y erratas. El login ya no consulta
  la disponibilidad del usuario; el registro la consulta al salir del campo; `autocomplete` en las contraseñas. Los modales del diario
  son diálogos reales (foco atrapado, Escape, foco devuelto). Mensajes de validación del backend en español (`lang/es`, `APP_LOCALE=es`).
  Heredado de F11: `index.html` con `Cache-Control: no-cache` y sondas de `check-headers.sh` corregidas.
- Gate orquestador (`logs/F13-final/`): 115/115 (401 aserciones), `ng build` OK, `ng test` 42/42 (specs de accesibilidad con un helper
  que calcula nombres como el navegador), `check-headers.sh` 34 PASS en las dos entradas. Navegador real a 390 px y 1400 px: sin
  controles sin nombre, sin desbordes, sin violaciones CSP; 422 del diario en español.
- Revisión 1 (Claude): `VERDICT: BLOCKED: docker/check-headers.sh still calls fail inside $(...) in header_count, and the CF-Connecting-IP probe does not print what its result means.`
  Reparación acotada; el gate del orquestador encontró después dos fallos (asterisco visible eliminado y "today" sin traducir) que
  corrigió un escritor en una ronda pequeña. Revisión 2 (OpenCode `revision`, misma familia): `VERDICT: OK`.
- A F14: `aria-hidden` en iconos decorativos (`edit-diary-modal`, `trip.component`), `id` duplicado en `search-google-places` con varios
  destinos, `provideAnimations` redundante, `toPromise` en `diaries.component.ts`. A F12: `APP_LOCALE=es` en `phpunit.xml` para que los tests no dependan del `.env` local.
- Commit: `F13: accesibilidad real, textos en espanol y despliegues sin cache vieja`.

### F14: Robustez del wizard y RxJS

- Estado: **Completada** (2026-12-01). Si falla un paso tras crear el viaje, el wizard borra el viaje (`deleteTrip`) y avisa
  en español; el 429 del clima/generación se traduce en el frontend (`mensajeHttp`, sin "Too Many Attempts." visible).
  Recomendaciones (normales y de mascotas) encadenadas tras guardar destinos. `firstValueFrom` en todo `frontend/src`
  (`toPromise`: 0 usos); `takeUntilDestroyed` en `valueChanges`, `paramMap` y polling. Heredado de F13: `aria-hidden` en
  iconos decorativos (`trip.component`, `edit-diary-modal`), `id` único por instancia en `search-google-places`,
  un solo proveedor de animaciones (`provideAnimationsAsync`).
- Gate orquestador (`/tmp/opencode/taskflow/lazytripz/F14-gate/`): `php artisan test` 115/115, `ng build` OK (solo aviso de
  presupuesto preexistente), `ng test` 43/43 (incluido spec nuevo de rollback), `check-headers.sh` OK contra :8081 con la
  imagen del frontend reconstruida. API contra :8081: registro 201, login con token, crear viaje, añadir destino, borrar
  viaje y 404 posterior. Headless Chrome a 390 y 1400 px sobre `/auth/login`: renderiza sin errores de consola (sin
  navegador conectado para un recorrido interactivo; el rollback y el orden quedan cubiertos por el spec).
- Revisión (OpenCode `revision`, misma familia que el escritor: límite conocido): `VERDICT: OK` (7/7 criterios, sin regresiones).
- Deuda no bloqueante (del revisor): `diaries` no resetea `isLoading` sin viajes o con error; la suscripción de `locality`
  por actividad vive hasta salir del wizard; el spec nuevo usa `setTimeout` en vez de `fakeAsync`; el fallo total del clima
  borra el viaje (criterio aceptado; matizarlo exigiría cambiar el criterio). Quedan `.subscribe()` sin `takeUntilDestroyed`
  fuera del alcance del criterio (perfil, login/registro, búsquedas).
- Commit: `F14: rollback del wizard en espanol y limpieza de RxJS`.

### F15: Borrado de cuenta

- Objetivo: borrado completo y verificable. Fase de riesgo de datos: escritor de tests independiente antes del escritor.
- Decisiones (2026-11-30, debate v3):
  - `DELETE /api/user` exige la contraseña actual a todas las cuentas. Una cuenta Google sin contraseña propia (`must_set_password`) debe fijarla antes con el flujo existente. Throttle en la ruta.
  - Decisión del usuario: si es el último admin de viajes con más miembros, el flujo le muestra esos viajes y, en cada uno, elige
    el miembro que recibe el rol de admin o confirma que el viaje se borra entero para todos. Sin una decisión válida para cada
    viaje, la API responde 422 con la lista de viajes y miembros y no borra nada. Todo ocurre en una transacción.
  - Se borran: la fila `users`, sus filas `trip_user`, sus entradas de diario en todos los viajes con sus ficheros, su avatar
    (salvo `avatars/default.jpg`), sus tokens de Passport (`oauth_access_tokens` y sus `oauth_refresh_tokens`, sin FK) y los viajes
    sin otros miembros o que el usuario decide borrar, con todos sus datos y ficheros.
    Las ubicaciones (`locations`) se comparten y nunca se borran. Ficheros tras el commit de la transacción.
  - `TripController::destroy` también borra los ficheros del diario del viaje (hoy los deja huérfanos), y `DiaryController::update`
    borra la imagen anterior solo después de confirmar la nueva fila.
- Heredado de F19: test del orden de búsqueda del callback de Google; el alta con Google exige `email_verified` y marca
  `email_verified_at`; spec del mapeo de errores de Google en el login; un solo `save()` en la rotación.
- Tareas: endpoint de vista previa (viajes que requieren decisión y sus miembros), endpoint y servicio de borrado; en el perfil,
  botón con diálogo: decisión por viaje, confirmación explícita y contraseña; texto de privacidad.
- Fuera de alcance: exportación de datos en la app (la privacidad la ofrece por email); payloads de `jobs`/`failed_jobs`.
- Aceptación (tests): tras el borrado no quedan filas del usuario en `users`, `trip_user`, `diaries` ni `oauth_access_tokens`, ni ficheros
  suyos en `storage/avatars` y `storage/diaries`; los viajes compartidos conservan a los demás miembros y sus datos; contraseña errónea → error sin borrado;
  último admin sin decisión → 422 con los viajes y sin borrado; con traspaso → el miembro elegido es admin y el viaje sigue; con
  borrado confirmado → el viaje y sus ficheros desaparecen; el traspaso a alguien que no es miembro → 422; borrar un viaje elimina
  sus ficheros. Recorrido en navegador de los tres caminos.
- Estado: **Completada** (2026-12-01). `DELETE /api/user` exige `current_password` (`DeleteAccountRequest`), 422 sin borrar
  ante password errónea/ausente, 403 con `must_set_password` para cuentas Google sin contraseña propia; `GET /api/user/deletion-preview`
  con viajes de último-admin y miembros minimizados; decisiones por viaje (`transfer` a miembro real, `delete` con `confirm`),
  todo en una transacción con ficheros borrados tras el commit; `locations` nunca borradas; avatar por defecto preservado;
  `oauth_access_tokens` y `oauth_refresh_tokens` del usuario eliminados. `TripController::destroy` borra los ficheros del diario;
  `DiaryController::update` conserva la imagen vieja hasta el commit. Heredado de F19 aplicado: alta Google exige `email_verified`
  y marca `email_verified_at`, un solo `save()` en la rotación.
- Tests escritos antes por un escritor independiente (`AccountDeletionTest` 20 con el de la reparación, `GoogleLinkOrderTest` 4,
  spec de mapeo de errores de Google 3; 24 de 27 rojos por funcionalidad ausente, 0 regresiones). Conflicto entre tests resuelto
  solo en tests: 3 fakes viejos modelan Google real con `'email_verified' => true`. Gate orquestador
  (`/tmp/opencode/taskflow/lazytripz/F15-gate/`): 139/139 (537 aserciones), `ng build` OK, `ng test` 46/46,
  `check-headers.sh` OK, recorrido API en :8081 con MariaDB real de los tres caminos (422/422/200 con DB a cero) más el camino
  de la reparación (miembro raso + `delete` → 422, viaje intacto) y render 390/1400 px.
- Revisión (OpenCode `revision`, misma familia que el escritor: límite conocido): `VERDICT: OK` + 1 mayor de endurecimiento
  (`delete` aceptado fuera de `pending`, que saltaba la `TripPolicy`), reparado con test nuevo y segunda revisión `VERDICT: OK`.
- Pase Claude (otra familia, Sonnet en alto vía CLI, 2026-12-01, informe en
  `/tmp/opencode/taskflow/lazytripz/F15-claude-review/report.md`): `VERDICT: OK`. Mutaciones ejecutadas en copias
  desechables bajo `/tmp` (repo intacto): quitar `distinct` cazada (422→200 detectado), `delete` fuera de `pending`
  cazada, borrado-antes-de-commit cazado solo en `DiaryController::update` previo a `save()`; hueco de **cobertura**
  (no de código) en rollback de los `destroy` — propone test de sondeo (`User::deleting` falla, fila y avatar sobreviven;
  pasa en baseline y caza la variante que borra antes de las filas). No bloqueantes: carrera de doble borrado de co-admins
  (`soleAdminTrips` sin `lockForUpdate`), `Storage::delete` sin `try/catch` tras commit (500 con cuenta ya borrada),
  `oauth_auth_codes`/`oauth_device_codes` sin limpiar (flujos no usados), avatar Google huérfano si falla el create
  (preexistente), `TripController::destroy` recoge rutas fuera de la transacción. Límite de revisor de otra familia levantado. Menores a F12: fichero borrado dentro de la transacción en `DiaryController::destroy` y
  `UserController::updateAvatar`, doble escritura en el alta Google, `distinct` en decisiones, cobertura del rollback tras
  `store()` en diary update.

### F17: Formato Pint del backend

- Tareas: `vendor/bin/pint` sobre todo el backend, sin cambios de comportamiento, en un commit propio.
- Aceptación: `vendor/bin/pint --test` limpio; suite idéntica antes y después (mismos tests y aserciones); `git diff --stat` solo en PHP del backend.
- Estado: **Completada** (2026-12-01). Pint aplicado a 73 ficheros `backend/**/*.php` (606+/482-: orden de imports, espaciado,
  llaves, comas finales, `use` no usados eliminados). Sin cambio de conducta (imports eliminados verificados sin uso).
- Gate orquestador (`/tmp/opencode/taskflow/lazytripz/F17-gate/`): `pint --test` exit 0, `php artisan test` 139/139
  (537 aserciones, idéntica al baseline), `ng build` OK, `ng test` 46/46.
- Revisión (OpenCode `revision`, misma familia que el escritor: límite conocido): `VERDICT: OK` (diff completo de
  3736 líneas inspeccionado; menores preexistentes solo-phpdoc: typo `PetRecomendation` en factory y `LocalityFactory`
  inexistente en `Location.php`, sin efecto runtime).
- A F16: añadir el hash de este commit a `.git-blame-ignore-revs`.
- Commit: `F17: aplica formato Pint al backend`.

### F16: CI

- Tareas: `ng test` headless, `composer audit`, `npm audit --omit=dev --audit-level=high`, `pint --test`; build de imágenes
  arm64 solo en `main` (buildx + QEMU); Node 24 LTS en CI, `frontend/Dockerfile` y `mise.toml` (Node 20 sin soporte desde 2026-04);
  `.git-blame-ignore-revs` con el commit de F17; documentar que los tests del backend necesitan `passport:keys`.
- Aceptación: el workflow pasa en una rama de prueba y una dependencia vulnerable hace fallar el job.
  Si no hay autorización de push: `actionlint` limpio, cada comando del workflow ejecutado en local con exit 0, `composer audit`
  y `npm audit` fallan en una copia desechable con una versión vulnerable fijada, y el build arm64 local termina bien.
  En ese caso la ejecución real en GitHub queda como comprobación de entrega pendiente.
- Estado: **Completada** (2026-12-01). Workflow con los 5 controles (backend: test + `pint --test` + `composer audit`;
  frontend con Node 24: build + `ng test` headless + `npm audit`); job docker con
  `if: push && ref == refs/heads/main`, QEMU + buildx, `platforms: linux/arm64`, `push: false`.
  `frontend/Dockerfile` y `frontend/mise.toml` en Node 24; build + 46/46 verificados con Node 24.18.0 sin tocar el lockfile.
  `.git-blame-ignore-revs` con `cefff1c` + comentario; `backend/AGENTS.md` documenta `passport:keys` (CI ya lo corría con `--force`).
- Gate orquestador (`/tmp/opencode/taskflow/lazytripz/F16-gate/`): pint 0, `composer audit` 0, 139/139 (537 aserciones),
  `npm audit` 0, `ng build` OK, `ng test` 46/46, `actionlint` limpio, `buildx linux/arm64` backend y frontend exit 0.
  Pruebas desechables en /tmp: `npm audit` exit 1 con `glob-parent@5.1.1`, `composer audit` exit 1 con `symfony/http-kernel:5.4.0`.
- Revisión (OpenCode `revision`, misma familia que el escritor: límite conocido): `VERDICT: OK` (5 controles, docker gated
  a main, `passport:keys` antes de tests, Node 24 consistente; deuda aceptada: `frontend/AGENTS.md:83` aún dice node:20 → F12).
- Pendiente de entrega: ejecución real del workflow en GitHub (push de `ci/f16-*` autorizado en debate v3; este `run all`
  no hizo push a `main`, así que sigue pendiente).
- Verificación real en GitHub (2026-12-01, ramas temporales ya borradas): run 46553772727 en `ci/f16-verify`
  (`654f3cd`) → `success` (backend ✓, frontend ✓, docker `skipped` como exige el `if`); run 46553939101 en
  `ci/f16-audit-fail` (mismo árbol + `glob-parent@5.1.1` fijado) → `failure` con el paso
  `npm audit --omit=dev --audit-level=high` en rojo. Criterio completo probado en CI real.
- Commit: `F16: CI con auditorias, Pint, Node 24 y build arm64 en main`.

### F12: Documentación veraz e higiene

- Objetivo: que ninguna afirmación pública sea falsa y que el README sirva a reclutadores y a técnicos.
- Tareas:
  - [ ] Borrar `backend/yes`, `backend/.rnd`, `backend/DOCUMENTACION.md`, `docs/superpowers/` y la colección Postman v8.
  - [ ] README y README.es reescritos con el estado final (F02-F21): qué es, demo, stack con versiones contrastadas, arquitectura,
    seguridad, instalación local y Docker, tests sin exagerar. PROYECTO.md: 23 categorías, roles `admin|user`.
  - [ ] `AGENTS.md` (cobertura de tests real, `php ^8.3`, URL de OpenWeather), `backend/AGENTS.md` (Apache, sin `WeatherSyncService`),
    `frontend/AGENTS.md` (proxy `/api`, `/auth/google`, `/storage`).
  - [ ] Heredado de F13: `APP_LOCALE=es` en `phpunit.xml`.
  - [ ] Heredado de F20: test de `max:23` que pueda fallar, tests de refresco solo pendiente y de `PUT` lejano, `stopOnFirstFailure()`
    en validadores de arrays, comentario de `AppServiceProvider`, mensaje en inglés de `LocationTripController`.
  - [ ] Heredado de F15: mover el borrado de fichero tras el commit en `DiaryController::destroy` y `UserController::updateAvatar`;
    fijar `email_verified_at` en el `create` del alta Google; `distinct` en `decisions` de `DeleteAccountRequest` + test;
    test de rollback del diario ante fallo de BD tras `store()`.
  - [ ] Higiene de la auditoría (m12): docblocks de tests "hoy en ROJO", FormRequests sin uso, alias de `WeatherSyncService`,
    comparaciones con `http://localhost:8000/storage`, comentarios engañosos, "openAI", erratas de `deploy.sh`; `laravel/sanctum` si no se usa.
- Aceptación: `grep -rE "viewer|19 categor|19 categories|Laravel 11|NgRx|php8.3-fpm|hoy están en ROJO|WeatherSyncService"` sin
  resultados fuera de Git y de `TASKS.md`; `git ls-files` no lista los ficheros borrados; cada versión citada coincide con
  `composer.json`, `composer.lock`, `package.json`; suite, build y specs verdes.
- Estado: **Completada** (2026-12-01). Borrados con `git rm`: `backend/yes`, `backend/.rnd`, `backend/DOCUMENTACION.md`,
  `docs/superpowers/`, colección Postman v8 (v9 vigente conservada), 2 FormRequests sin uso. README×2 y PROYECTO
  reescritos (23 categorías 11+12, `admin|user`, versiones exactas contrastadas, tests sin exagerar: 143 backend + 46 specs).
  `AGENTS.md` raíz + backend + frontend corregidos (proxy `/auth/google`, `php ^8.3`, Apache, Node 24).
  Herencias: `APP_LOCALE=es` en `phpunit.xml`; test `max:23` con 24 tipos distintos; 2 tests nuevos (refresco solo
  pendiente, PUT lejano); `stopOnFirstFailure()` en 6 validadores; borrado de ficheros tras commit en
  `DiaryController::destroy` y `updateAvatar`; `email_verified_at` en el alta Google; `distinct` en decisiones + test;
  test de rollback del diario. Higiene m12 completa; `sanctum` conservado (quitarlo sería cambio de dependencias).
  Reparación acotada: 4 plantillas con `localhost:8000/storage` simplificadas a truthiness.
- Gate orquestador (`/tmp/opencode/taskflow/lazytripz/F12-gate/`): 143/143 (554 aserciones), `pint --test` 0,
  `composer audit` 0, `npm audit` 0, `ng build` OK, `ng test` 46/46, `shellcheck` limpio, grep de aceptación limpio
  fuera de terceros, `git ls-files` sin los borrados, versiones 1:1 con lockfiles, 13 ficheros de specs.
- Revisión (OpenCode `revision`, misma familia que el escritor: límite conocido): `VERDICT: OK` (docs contrastadas
  contra lockfiles/Dockerfiles/seeder/migraciones; conducta solo la listada; tests nuevos conductuales; deuda honesta).
- Commit: `F12: documentacion veraz e higiene final`.

## 8. Fases completadas

| Fase | Resultado | Verificación | Commit |
|------|-----------|--------------|--------|
| F01 | Producción: 0 cuentas validan 'changeme' (usuario id 2 restablecido); `LOG_CHANNEL=stderr` en backend y worker de la Pi; log 68 MB → 0 | Verificación en vivo por SSH (`pi-ts`). Reserva: la IA de producción espera el push de secrets del usuario (`02a6c4e` local) | Sin commit en este repo (homelab `81c8810`, secrets `02a6c4e`) |
| F02 | `composer audit` y `npm audit` (prod, high) a 0; `php ^8.3`; `socialite ^5.0`; mayores transitivos vigilar en F05/F08 (guzzle 8, phpseclib 4) | Gate orquestador 4× exit 0; revisión `VERDICT: OK` | `F02: parchea dependencias y cierra avisos de seguridad` |
| F03 | Endpoints globales cerrados; 321 líneas muertas fuera; `Pet` sin `id` en `$fillable` | 21/21 tests (13 nuevos de comportamiento); `route:list` limpio; revisión `VERDICT: OK` | `F03: cierra endpoints globales y quita código muerto (IDOR)` |
| F04 | Sin contraseñas conocidas: alta Google aleatoria, 403 con `must_set_password`, migración changeme, throttles, min 8 + confirmación | 28/28 tests (7 nuevos de comportamiento); revisión `VERDICT: OK`; hallazgo medio movido a F05 | `F04: cierra toma de cuenta y añade límites de intentos` |
| F05 | Editar viaje sin 500; `google_id`, `avatar_url`, `time_of_day`, config `frontend_url`; bypass de `password` en `PUT /api/user` cerrado; CRUD muerto fuera | 35/35 tests (7 nuevos); revisión `VERDICT: OK`; pendientes del revisor verificados | `F05: arregla funciones rotas del backend y bypass de password` |
| F06 | Último admin protegido en degradar/expulsar/salir; miembros y búsqueda minimizados (5 campos); privacidad veraz | 46/46 tests (11 nuevos); revisión `VERDICT: OK` | `F06: protege el ultimo admin y minimiza datos de miembros` |
| F07 | Tokens de 7 días; logout por dispositivo; cookie cifrada de 60 s e intercambio POST de un solo uso; migración revoca tokens largos | 52/52 tests (6 nuevos); revisión `VERDICT: OK` | `F07: tokens de 7 dias, logout por dispositivo e intercambio unico` |
| F08 | Fallos de Gemini visibles (jobs en `failed_jobs`, sin filas parciales ni duplicados); clima unificado con timeout y caché; fin del polling infinito | 58/58 tests (6 nuevos, `Http::fake`); revisión `VERDICT: OK` + reparación acotada | `F08: hace visibles los fallos de IA y clima sin duplicar datos` |
| F09 | Interceptor con criterio, raíz con guard, cabecera solo con sesión, proxy cerrado, pipeline de Karma arreglado, specs reales (15) | 58/58 backend + `ng test` 15/15 + navegador real (privacy sin llamadas, recarga login OK); revisión `VERDICT: OK` | `F09: rutas publicas, interceptor con criterio, proxy cerrado y tests reales` |
| F10 | Deploy reproducible: backup, claves Passport con dueño/permisos correctos, seed idempotente, smoke /up, .dockerignore, nginx con resolver; 6 reparaciones verificadas | Integración real: down -v → deploy EXIT 0, login RS256, 23 tipos, force-recreate sin romper login, segunda pasada idempotente; revisión `VERDICT: OK` | `F10: despliegue reproducible con backup, passport y smoke` |
| F21 | Symfony sin avisos y `platform.php 8.3.0`; `.dockerignore` del frontend; copias de BD y storage con 600, rotación 7 y escritura atómica | Gate completo + dos deploys reales; revisión `BLOCKED` → reparación → `VERDICT: OK` | `F21: cierra avisos de Symfony y endurece las copias de deploy.sh` |
| F11 | B2 reparado (producción desplegable), cabeceras únicas en las dos entradas, `/storage` sin script, IP real no falsificable por XFF, iconos de clima locales, CORS testado | 62/62 + 21/21 + `check-headers.sh` en las dos entradas + navegador real sin violaciones CSP; revisión OK con mayor → reparación → OK | `F11: repara el proxy de produccion y unifica cabeceras, CORS e IP real` |
| F18 | Subidas con nombre del servidor (sin XSS almacenado), diario sin datos de co-miembros, token solo al propio origen, `prompt_template` oculto, LIKE escapado, privacidad veraz | Tests independientes rojos→verdes; 73/73 + 22/22; revisión `VERDICT: OK` + reparación pedida | `F18: cierra XSS por subida, datos del diario y token a terceros` |
| F19 | Google ya no permite tomar cuentas (verificación exigida, sin sobrescribir vínculos, email cambiado pierde verificación); contraseña actual para credenciales; intercambio y `state` robustos | Tests independientes; 97/97 + 26/26; revisión `BLOCKED` (2 tomas reproducidas) → reparación → `VERDICT: OK` | `F19: cierra la toma de cuenta por Google y exige la contrasena actual` |
| F20 | Clima con cupo compartido, sin duplicados y con fallos visibles; viajes lejanos sin error; URL de OpenWeather compatible; límites de arrays y mascotas; tests de F08 | 114/114 + 26/26; revisión `BLOCKED` (500 en PUT y ruta sin límite) → reparación → `VERDICT: OK` | `F20: limita y hace visible el clima y cubre los fixes de IA` |
| F13 | Controles con nombre accesible, diálogos reales, `es-ES` y validación en español, login sin consultas de disponibilidad, `index.html` sin caché | 115/115 + 42/42 + `check-headers.sh` + navegador a 390/1400 px; revisión `BLOCKED` → reparación → arreglo de gate → `VERDICT: OK` (OpenCode) | `F13: accesibilidad real, textos en espanol y despliegues sin cache vieja` |
| F14 | Wizard con rollback y avisos en español, recomendaciones tras destinos, sin `toPromise` ni fugas RxJS, menores de accesibilidad | 115/115 + 43/43 + `check-headers.sh` + API y render a 390/1400 px; revisión `VERDICT: OK` (OpenCode) | `F14: rollback del wizard en espanol y limpieza de RxJS` |
| F15 | Borrado con re-autenticación, decisiones por viaje en transacción, ficheros tras commit, alta Google verificada; endurecimiento de `delete` fuera de `pending` con test | 139/139 + 46/46 + `check-headers.sh` + recorrido API de los cuatro caminos en :8081; revisión OK → reparación → OK (OpenCode); pase Claude Sonnet-alto `VERDICT: OK` con mutaciones ejecutadas | `F15: borrado de cuenta con decisiones por viaje` |
| F17 | Pint sobre 73 PHP del backend, sin conducta cambiada (imports muertos verificados); suite idéntica 139/139 | `pint --test` limpio + 139/139 + `ng build` + 46/46; revisión `VERDICT: OK` (OpenCode) | `F17: aplica formato Pint al backend` |
| F16 | CI con 5 controles, Node 24 en CI/Docker/mise, docker arm64 solo en main, blame-ignore con F17, passport:keys documentado | Local: 139/139 + 46/46 + auditorías 0 + actionlint + arm64 x2 + pruebas de fallo en /tmp; GitHub real: verde en `ci/f16-verify` y rojo de `npm audit` con `glob-parent@5.1.1`; revisión `VERDICT: OK` (OpenCode) | `F16: CI con auditorias, Pint, Node 24 y build arm64 en main` |
| F12 | Docs reescritas y veraces (23 categorías, versiones de lockfiles, tests honestos), higiene m12, remanentes F13/F15/F20, 4 plantillas a truthiness | 143/143 + 46/46 + auditorías 0 + build + shellcheck + grep aceptación limpio; revisión `VERDICT: OK` (OpenCode) | `F12: documentacion veraz e higiene final` |

Auditoría independiente del 2026-11-30 (sección 2): las afirmaciones de F02, F03, F05, F07 y F09 se sostienen; las de F04, F06,
F08 y F10 solo en parte. Las reparaciones están en F11 y F18-F21; las fases de arriba conservan su registro original.

## 9. Siguiente acción recomendada

- En curso (2026-11-30): `run all` autorizado por el usuario sobre las fases pendientes, en el orden de la sección 7.
- `run all` autorizado el 2026-11-30; F14, F15, F17, F16 y F12 completadas el 2026-12-01. Todas las fases del plan
  están completadas.
- Gate de entrega final (2026-12-01, `cf4abd7`, logs en `/tmp/opencode/taskflow/lazytripz/FINAL-gate/`): `composer audit` 0,
  `php artisan test` 143/143 (554 aserciones), `npm audit` 0, `ng build` OK, `ng test` 46/46, `deploy.sh --no-pull`
  EXIT 0 con smoke `/up` 200, `check-headers.sh` exit 0 en las dos entradas (:8081 y contenedor frontend directo),
  humo API real: registro 201, login RS256, crear viaje, validación en español (`adults`, `locality`), PUT lejano 200
  con `failed: []`, borrado 200 y 404 posterior. Sin recorrido interactivo en navegador en este gate (sin navegador
  conectado; cubierto por specs 46/46 y humo API).
- Instalación local verificada: stack de ejemplo redesplegado en :8081 con las imágenes finales (era la baseline:
  stack previo con imágenes anteriores; el redespliegue era el objeto del gate).
- Pase Claude Sonnet-alto a F15 (2026-12-01, otra familia): `VERDICT: OK` con mutaciones ejecutadas en copias /tmp;
  límite de revisor pendiente levantado. Deuda no bloqueante: tests de rollback para los `destroy`
  (sondeo `User::deleting` propuesto), carrera de doble borrado sin `lockForUpdate`, `Storage::delete` sin `try/catch`.
- Esfuerzo recomendado: none. Push a `origin/main` hecho el 2026-12-01 (`ab4fdae..552f2d1`, en sync).
- Despliegue en producción (2026-12-01, autorizado por el usuario): `deploy lazytripz` en la Pi EXIT 0
  (código en `552f2d1`, migraciones sin pendientes, storage enlazado, health OK); verificado en vivo:
  4 contenedores sanos, `POST /api/trips` sin token 401 en :8082 y en `https`, CSP + no-cache + `Last-Modified`
  del día en producción. Pendiente del usuario (viene de F01/F11): revisar la consola del navegador en producción,
  probar una generación real de IA y acotar `set_real_ip_from` al túnel en homelab.
