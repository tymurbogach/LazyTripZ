# LazyTripZ

**AI-powered trip planner.** Build a multi-destination trip, add activities and pets, and get
tailored recommendations generated per destination by Google Gemini — plus weather forecasts,
a shared travel diary, and multi-user trips with role-based permissions.

🇪🇸 [Léeme en español](README.es.md)

```
Laravel 13 API  ·  Angular 21 SPA  ·  MariaDB  ·  Passport OAuth2  ·  Google Gemini
```

---

## What it does

| Feature | Detail |
|---|---|
| **Multi-destination trips** | Each destination has its own date range; activities are validated against it |
| **AI recommendations** | 23 categories, generated per trip and per pet by Gemini |
| **Pet-aware planning** | Pet-friendly lodging, vets, local regulations, transport — per animal |
| **Weather forecast** | OpenWeatherMap, per destination and date |
| **Shared trips** | Invite users with `admin` or `user` roles |
| **Travel diary** | Dated entries with image upload |
| **Auth** | Email/password or Google OAuth, Bearer tokens via Passport |

City search uses **Nominatim** (OpenStreetMap) — no billing account required.

There is no hosted demo: the whole stack runs locally with three commands
(see Quick start below) or with one command via Docker.

---

## Architecture

Monorepo, two independent apps:

```
backend/    Laravel 13 REST API      → :8000
frontend/   Angular 21 SPA           → :4200
docker/     Compose stack + nginx    → :8081 (single origin)
```

The API is stateless: every request carries a Passport Bearer token, injected by an Angular
HTTP interceptor. No server-side sessions.

### AI generation is asynchronous

Recommendations are **not** generated in the request cycle. The controller enqueues a job and
responds immediately; a queue worker calls Gemini in the background and persists the results.

```
POST /api/trip/{id}/recommendations
   └─► GenerateRecommendationsJob        (queue: database)
          └─► RecommendationService::callGemini()
                 └─► Gemini v1beta, responseSchema-constrained JSON
                        └─► recommendations table
```

Each of the 23 recommendation types stores its own `prompt_template` in the database, so
prompts are tunable without touching code. Gemini is called over plain HTTP with a
`responseSchema`, which forces structurally valid JSON back — no SDK, no output parsing
guesswork.

> **The queue worker is mandatory.** Without `php artisan queue:work`, recommendations are
> enqueued and never generated.

### Authorization

Trip-scoped routes go through the `CheckTripPermission` middleware, which verifies the caller
belongs to the trip via the `trip_user` pivot and, where required, holds the `admin` role.
`TripPolicy` covers the `trips` resource itself: membership to read, admin to modify.

---

## Quick start

**Prerequisites:** PHP 8.3+, Composer, Node 24+, MariaDB.

PHP extensions: `xml mysql mbstring curl zip bcmath tokenizer` (`composer.json` requires `"php": "^8.3"`)

### 1. Database

```bash
sudo service mariadb start
sudo mariadb -e "
  CREATE DATABASE projectbackend;
  CREATE USER 'laravel'@'localhost' IDENTIFIED BY 'password';
  GRANT ALL PRIVILEGES ON projectbackend.* TO 'laravel'@'localhost';
  FLUSH PRIVILEGES;"
```

### 2. Backend

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
php artisan passport:keys      # OAuth2 signing keys — required
php artisan migrate --seed
php artisan passport:client --personal --provider=users  # personal access client — login fails without it
```

Add your API keys to `.env` (both are free tiers):

```env
GEMINI_API_KEY=...        # https://aistudio.google.com/apikey
OPENWEATHER_API_KEY=...   # https://openweathermap.org/api
```

Then run **two** processes:

```bash
php artisan serve        # terminal 1 → http://localhost:8000
php artisan queue:work   # terminal 2 → required for AI recommendations
```

### 3. Frontend

```bash
cd frontend
npm install --legacy-peer-deps
npx ng serve             # → http://localhost:4200
```

`ng serve` proxies `/api`, `/auth/google` and `/storage` to port 8000 via `proxy.conf.json`, so the
SPA talks to the API on a single origin — same as in production behind nginx.

---

## Docker

```bash
cp docker/docker-compose.example.yml docker-compose.yml
cp docker/.env.example .env      # fill in real values
./deploy.sh
```

`deploy.sh` builds the images, starts the stack, waits for MariaDB, backs up the database
and the uploaded files (avatars and diary images) to `backups/` (directory with mode 700,
files with mode 600), keeping only the 7 newest backups of each kind. It generates the Passport
keys and the personal access client when missing, runs `migrate --seed` and caches config and
routes, then checks `/up`. Use `./deploy.sh --no-pull` to rebuild without touching git, or drive
`docker compose` directly if you prefer.

nginx fronts everything on one origin (`:8081`), routing `/api`, `/auth/google`,
`/auth/google/callback`, `/up` and `/storage` to Laravel and everything else
to the Angular build. Both nginx configs share one security headers file and
sanitize `X-Forwarded-For` to a single client IP. Existing installs of the
example stack must refresh `./docker-compose.yml` from
`docker/docker-compose.example.yml` after pulling (the outer nginx now mounts
the snippets).

---

## Tests

```bash
cd backend && php artisan test      # 143 tests, 554 assertions (SQLite in memory)
cd frontend && npx ng test --watch=false --browsers=ChromeHeadless   # 46 specs
```

No database setup needed for the backend suite (in-memory SQLite; `APP_LOCALE=es` is
pinned in `phpunit.xml` so results don't depend on your local `.env`).

Coverage is **partial and honest about it**: the backend suite locks down object-level
authorization (`TripAuthorizationTest`), account/credential security, weather/quotas,
diary validation and files, OAuth/session and full account deletion — but there is no
broad unit coverage of every model. The frontend specs (13 files) cover the auth guard,
the HTTP interceptor, accessibility names, the wizard rollback, dialogs and the privacy
copy. In short: the security-critical paths are tested; the rest is still growing.

---

## Tech stack

| Layer | Choice | Why |
|---|---|---|
| API | Laravel 13 + Passport | OAuth2 tokens without hand-rolling auth |
| SPA | Angular 21, standalone components | No NgModules; `@if`/`@for` block control flow |
| DB | MariaDB | — |
| AI | Gemini 2.5 Flash over raw HTTP | `responseSchema` guarantees parseable JSON; no SDK dependency |
| Queue | Laravel Queue, `database` driver | No Redis needed for a single-host deployment |
| Geocoding | Nominatim (OSM) | Free, no billing account |
| Weather | OpenWeatherMap | Free tier, 1000 calls/day |

Exact versions verified against the lockfiles (2026-12-01): Laravel 13.43 +
Passport 13.12 + Socialite 5.33 (PHP `^8.3`), Angular 21.2 + Material 21.2
(TypeScript 5.9), MariaDB 11, Node 24 for the frontend build, Gemini model
`gemini-2.5-flash` by default.

---

## Data model

```
User ──many-to-many──► Trip          (trip_user pivot: permission = admin | user)
                         ├──► Location          (many-to-many, with per-destination dates)
                         ├──► Pet
                         ├──► Activity          (bound to a Location)
                         ├──► WeatherForecast   (via LocationTrip)
                         ├──► Recommendation    (AI-generated)
                         ├──► PetRecommendation (AI-generated, per pet)
                         └──► Diary             (optional image)
```

---

## License

MIT — see [LICENSE](LICENSE).
