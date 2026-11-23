# TASKS.md - LazyTripZ

> Plan, estado actual y traspaso. Las fases completadas se resumen; el detalle queda en Git.

## 1. Objetivo

- Propósito: recuperar el proyecto de fin de curso, corregir lo roto e inseguro y dejarlo listo para seguir desarrollándolo.
- Público: el propio autor y revisores técnicos externos. El repositorio es público y sirve de portfolio.
- Contexto de producto (2026-11-23): el autor es junior y usará este repo para buscar trabajo. F12 debe redactar el README para reclutadores y técnicos; las soluciones de F03-F16 priorizan lo simple e idiomático sobre lo clever, para que el autor pueda explicar cada decisión en una entrevista.
- Fuera de alcance por ahora: funciones nuevas de producto. Se deciden al terminar la limpieza (sección 6).

## 2. Estado actual

Revisión del 2026-11-22 sobre `bef1bba`, con ejecución local y lectura en producción.

- Qué funciona: registro y login por contraseña, wizard de viaje (destinos con Nominatim, clima), dashboard, recomendaciones con `gemini-2.5-flash`, diario. Build del frontend y los 8 tests del backend pasan.
- Producción (`https://lazytripz.nastymur.com`, Raspberry Pi): desplegado `bef1bba` con el compose del repo homelab, no con `docker/docker-compose.example.yml`.

Roto o inseguro (verificado):

- **Toma de cuenta**: las altas con Google reciben la contraseña `changeme`. En producción 1 cuenta aún la acepta.
- **IDOR**: un usuario ajeno lista todos los viajes, y lista, crea y borra mascotas de otro viaje. También lista destinos. Los `apiResource` globales de `routes/api.php:42-107` no llevan `trip.permission`.
- **Tipos de recomendación** escribibles por cualquier usuario; hoy solo lo frenan dos bugs (500).
- **Editar viaje** da 500: `TripController::update` usa `Request` sin importarlo.
- **IA en producción**: el modelo configurado es `gemini-2.0-flash`, que hoy devuelve 404. No hay recomendaciones nuevas desde 2026-05-30. Un job con error termina `DONE` sin filas ni aviso.
- **`/privacy` inaccesible sin sesión**: la cabecera pide `/api/user`, recibe 401 y el interceptor redirige al login.
- Login sin límite de intentos. Token de 1 año en `localStorage`. Logout borra todos los tokens del usuario.
- La instalación documentada falla en el login (500) sin `passport:client --personal`; `deploy.sh` tampoco lo crea.
- `composer audit`: avisos críticos y altos (laravel/framework 13.7.0, guzzle, commonmark, symfony). `npm audit --omit=dev`: 1 crítico, 7 altos. Todo se corrige dentro de las restricciones actuales.
- Sin cabeceras de seguridad. API con `Access-Control-Allow-Origin: *` y `X-Powered-By`. `laravel.log` de 71 MB sin rotación en la Pi.
- Proxy de desarrollo: recargar `/auth/login` con `ng serve` da 404 de Laravel.
- Accesibilidad: campos del login y del wizard sin nombre accesible; botones de icono sin nombre ni estado; `lang="en"` con UI en español.
- Documentación falsa: `backend/DOCUMENTACION.md` (Laravel 11, Redis, NgRx...), README "19 categorías" (el seeder tiene 23), `PROYECTO.md` rol `viewer`, `backend/AGENTS.md` dice php-fpm (es Apache). `composer.json` declara `php ^8.2`; Laravel 13 exige 8.3.
- Basura versionada: `backend/yes`, `backend/.rnd`, dos colecciones Postman, `docs/superpowers/plans/`.

Contexto:

- Rama: `main`, al día con `origin/main`.
- Rama: `main`, al día con `origin/main`. Plan snapshot: `d4bbed9`. Reestructura de agentes: `a5aa269`.
- Capacidades de test: PHP 8.5 y SQLite local, Chrome (`google-chrome-stable`) para Karma, Docker 29 con buildx arm64. No hace falta MariaDB. El puerto 8000 local está ocupado por otro servicio.
- Gates no disponibles: ninguno. La comprobación real de Gemini usa la clave local y consume cuota.
- Familias de modelos (ejecución): orquestador en GLM-5.3; escritor, crítico y revisor en muse-spark (OpenCode). El revisor (xhigh) es de la misma familia que el escritor (high): límite conocido; el gate lo ejecuta siempre el orquestador, de otra familia.

## 3. Arquitectura y tecnología

- Backend: Laravel 13.7 + Passport 13 (Bearer), MariaDB, cola `database`. PHP 8.3 en Docker (`php:8.3-apache`).
- Frontend: Angular 21.2 standalone + Material + Tailwind 4. Karma configurado; specs de scaffolding.
- IA: Gemini por HTTP en `RecommendationService::callGemini()`, con `responseSchema`. Modelo en `GEMINI_MODEL`.
- Producción: Pi con compose en `~/Projects/homelab/pi/stacks/web/compose.yaml`. Este repo controla las imágenes, `deploy.sh` y el stack de ejemplo.
- Decisión: se mantiene Passport con tokens personales. No se migra a Sanctum.
- Decisión: los recursos de un viaje solo se exponen bajo `/api/trip/{trip}/...` con `trip.permission`. El frontend solo usa además `POST /api/trips`, `/api/trips/{id}` y `GET /api/recommendation_types`.

## 4. Reglas obligatorias

- Seguir `AGENTS.md` (raíz, `backend/`, `frontend/`).
- Solo el orquestador edita este archivo. Los workers informan con ficheros de informe.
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

# gate compartido (orquestador, antes de cada commit de fase); medido: ~2 s + ~20 s
cd backend && php artisan test
cd frontend && npx ng build
# desde F09, también:
cd frontend && npx ng test --watch=false --browsers=ChromeHeadless

# gate de entrega
cd backend && composer audit && php artisan test
cd frontend && npm audit --omit=dev --audit-level=high && npx ng build && npx ng test --watch=false --browsers=ChromeHeadless
docker build backend && docker build frontend
# más recorrido en navegador: login, wizard, recomendaciones, editar viaje, /privacy sin sesión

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
| F11 | Cabeceras, CORS y proxy | F10 | Pendiente |
| F12 | Documentación veraz e higiene | F03-F11 | Pendiente |
| F13 | Accesibilidad y UX | F09 | Pendiente |
| F14 | Robustez del wizard y RxJS | F09 | Pendiente |
| F15 | Borrado de cuenta | F07 | Pendiente |
| F16 | CI: tests frontend, auditorías, Pint, arm64 | F09 | Pendiente |

### F01: Contención en producción

- Estado: **Completada con reserva** (2026-11-22/23, autorizada por el usuario).
- Hecho y verificado en la Pi (vía `pi-ts`, Tailscale):
  - Contraseña restablecida de la cuenta que validaba `changeme` (usuario id 2, única con `must_set_password=1`). `Hash::check('changeme')` vale para **0 cuentas**, verificado sobre todos los usuarios. El afectado debe entrar con Google.
  - `secrets/pi.sops.env` con `GEMINI_MODEL=gemini-2.5-flash`; `homelab-secrets validate` OK; commit firmado `02a6c4e` en el submódulo **sin push** (decisión del usuario) y commit homelab `81c8810` (puntero + `LOG_CHANNEL` + línea en `pi/README.md`).
  - Compose de la Pi aplicado por scp (md5 idéntico al local): `LOG_CHANNEL=stderr` activo en backend y worker, `docker compose config -q` OK, contenedores recreados y sanos, `config('log.default')` verificado.
  - `laravel.log` truncado de 68 MB a 0.
- Reserva: la Pi mantiene `gemini-2.0-flash` en `stacks/.env` porque el timer `homelab-secrets-sync` lo regenera desde GitHub cada ~5 min y el usuario decidió no publicar. Para activar la IA en producción: `git push origin main` dentro de `~/Projects/homelab/secrets`; la Pi aplica sola en ~5 min. Después verificar `config('services.gemini.model')` y que una generación real crea filas.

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
- Commit: `F10: despliegue reproducible con backup, passport y smoke`.

### F11: Cabeceras, CORS y proxy

- Objetivo: superficie HTTP mínima.
- Tareas:
  - [ ] Ambos nginx: CSP, `X-Content-Type-Options`, `Referrer-Policy`, `frame-ancestors`; `X-Forwarded-Proto` en todas las locations.
  - [ ] La CSP permite `connect-src https://nominatim.openstreetmap.org` (búsqueda de ciudades desde el navegador) y los orígenes de fuentes que use la app.
  - [ ] `expose_php=Off`; CORS limitado a `FRONTEND_URL`.
- Aceptación: `curl -I` del stack local muestra las cabeceras y no muestra `X-Powered-By`; una petición con `Origin` ajeno no recibe `Access-Control-Allow-Origin`; la app funciona con la CSP (recorrido en navegador sin errores de consola).
- Estado: Pendiente.

### F12: Documentación veraz e higiene

- Objetivo: que ninguna afirmación pública sea falsa.
- Tareas:
  - [ ] Borrar `backend/yes`, `backend/.rnd`, `backend/DOCUMENTACION.md`, `docs/superpowers/` y la colección Postman v8.
  - [ ] README, README.es y PROYECTO: 23 categorías, roles `admin|user`, Docker. `backend/AGENTS.md`: Apache.
  - [ ] Reflejar los cambios de F03-F11 en la documentación.
- Aceptación: `grep -rE "viewer|19 categor|19 categories|Laravel 11|NgRx|php8.3-fpm"` sin resultados fuera de Git; `git ls-files` no lista los ficheros borrados.
- Estado: Pendiente.

### F13: Accesibilidad y UX

- Tareas: nombres accesibles en todos los campos y botones de icono; `aria-pressed` en selectores; `lang="es"` y fechas `es-ES`; recorte del paso de destinos; erratas y tono "tú"; snackbar para éxitos; `meta description`; chevrons del acordeón.
- Aceptación: el árbol de accesibilidad del login y del wizard no tiene controles sin nombre; recorrido en navegador a 390 px y 1400 px sin recortes.
- Estado: Pendiente.

### F14: Robustez del wizard y RxJS

- Tareas: si falla un paso tras crear el viaje, borrarlo y avisar; pedir recomendaciones después de guardar destinos; `takeUntilDestroyed` en `valueChanges`, `paramMap`, `queryParams` y en el polling; `firstValueFrom` en lugar de `toPromise`.
- Aceptación: spec que simula fallo en destinos y comprueba la llamada de borrado; 0 usos de `toPromise`.
- Estado: Pendiente.

### F15: Borrado de cuenta

- Tareas: `DELETE /api/user` revoca tokens, borra avatar y ficheros de diario, borra viajes sin otros miembros y sale del resto; botón en perfil con confirmación; texto de privacidad.
- Fuera de alcance: exportación de datos en la app. La página de privacidad la ofrece por email.
- Aceptación (test): tras el borrado no quedan filas del usuario ni ficheros suyos, y los viajes compartidos conservan a los demás miembros.
- Estado: Pendiente.

### F16: CI

- Tareas: `ng test` headless, `composer audit`, `npm audit --audit-level=high`, `pint --test` y build de imágenes arm64 solo en `main`.
- Aceptación: el workflow pasa en una rama de prueba; una dependencia vulnerable hace fallar el job.
- Estado: Pendiente.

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

## 9. Siguiente acción recomendada

- Siguiente fase: F01 si autorizas producción; si no, F02.
- Comando: `/taskflow run F02` (o `run all` para encadenar F02-F16).
- Esfuerzo recomendado: medium.
