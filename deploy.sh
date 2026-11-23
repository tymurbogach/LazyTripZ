#!/usr/bin/env bash
#
# Despliega LazyTripZ con Docker Compose.
#
# Uso:
#   ./deploy.sh              # pull + build + up + backup + migrate --seed + smoke /up
#   ./deploy.sh --no-pull    # no toca git, solo reconstruye y arranca
#
# Requisitos previos (una sola vez):
#   cp docker/docker-compose.example.yml docker-compose.yml
#   cp docker/.env.example .env      # y rellenar los valores reales
#
set -euo pipefail

cd "$(dirname "$0")"

COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.yml}"
ENV_FILE="${ENV_FILE:-.env}"
PULL=true
[ "${1:-}" = "--no-pull" ] && PULL=false

log()  { printf '\033[0;34m→\033[0m %s\n' "$*"; }
ok()   { printf '\033[0;32m✓\033[0m %s\n' "$*"; }
die()  { printf '\033[0;31m✗\033[0m %s\n' "$*" >&2; exit 1; }

command -v docker >/dev/null || die "docker no está instalado"
docker compose version >/dev/null 2>&1 || die "se necesita el plugin 'docker compose'"
[ -f "$COMPOSE_FILE" ] || die "falta $COMPOSE_FILE — copia docker/docker-compose.example.yml"
[ -f "$ENV_FILE" ]     || die "falta $ENV_FILE — copia docker/.env.example"

compose() { docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"; }

if [ "$PULL" = true ] && [ -d .git ]; then
    log "Actualizando código..."
    git pull --ff-only
    ok "En $(git rev-parse --short HEAD)"
fi

log "Construyendo imágenes..."
compose build

log "Levantando servicios..."
compose up -d

log "Esperando a la base de datos..."
for i in $(seq 1 40); do
    if compose exec -T db mariadb-admin ping -h localhost --silent >/dev/null 2>&1; then
        ok "Base de datos lista"; break
    fi
    [ "$i" -eq 40 ] && die "timeout esperando a la base de datos"
    sleep 3
done

log "Copiando seguridad de la base de datos..."
mkdir -p backups
BACKUP_FILE="backups/lazytripz-$(date +%Y%m%d-%H%M%S).sql.gz"
compose exec -T db sh -c 'mariadb-dump -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' | gzip > "$BACKUP_FILE"
ok "Backup en $BACKUP_FILE"

log "Generando claves de Passport (si faltan)..."
compose exec -T backend php artisan passport:keys || log "Claves ya existentes, se conservan"

# league/oauth2-server rechaza claves con permisos más laxos que 660 y Apache (www-data)
# debe poder leerlas: passport:keys las crea como root dentro del exec. Idempotente.
log "Normalizando propiedad y permisos de las claves de Passport..."
compose exec -T backend sh -c 'chown www-data:www-data storage/oauth-private.key storage/oauth-public.key 2>/dev/null; chmod 600 storage/oauth-private.key 2>/dev/null; chmod 660 storage/oauth-public.key 2>/dev/null; true'
ok "Permisos de claves normalizados (600 privada / 660 pública)"

log "Ejecutando migraciones..."
compose exec -T backend php artisan migrate --seed --force

log "Creando cliente personal de Passport (si falta)..."
PERSONAL_COUNT=$(compose exec -T backend php artisan tinker --execute="echo Laravel\Passport\Client::where('grant_types', 'like', '%personal_access%')->count();" | tr -d '[:space:]')
if [ "$PERSONAL_COUNT" = "0" ]; then
    compose exec -T backend php artisan passport:client --personal --no-interaction --name="LazyTripZ Personal Access" --provider=users
    ok "Cliente personal creado"
else
    ok "Cliente personal ya existe ($PERSONAL_COUNT), no se crea otro"
fi

# --force lo hace idempotente: sin él falla cuando el enlace ya existe
compose exec -T backend php artisan storage:link --force >/dev/null 2>&1 || true

log "Cacheando configuración y rutas..."
compose exec -T backend php artisan config:cache >/dev/null
compose exec -T backend php artisan route:cache  >/dev/null

ok "LazyTripZ desplegado — http://localhost:8081"

log "Comprobando salud del despliegue..."
curl -fsS http://localhost:8081/up >/dev/null || die "smoke test fallido: http://localhost:8081/up no responde — revisa 'docker compose logs nginx backend'"
ok "Smoke OK: /up responde 200"
