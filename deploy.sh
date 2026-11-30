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

# Conserva solo las $2 copias más nuevas que coinciden con el patrón $1.
# Los nombres llevan fecha (%Y%m%d-%H%M%S), así que el orden alfabético
# inverso deja las más nuevas primero.
rotate_backups() {
    local pattern=$1
    local keep=${2:-7}
    local -a files=()
    shopt -s nullglob
    # El patrón necesita expandirse sin comillas para que el glob funcione.
    # shellcheck disable=SC2206
    files=($pattern)
    shopt -u nullglob
    if ((${#files[@]} <= keep)); then
        return 0
    fi
    local -a ordered=()
    mapfile -t ordered < <(printf '%s\n' "${files[@]}" | LC_ALL=C sort -r)
    local i
    for ((i = keep; i < ${#ordered[@]}; i++)); do
        rm -f -- "${ordered[$i]}"
    done
}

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

log "Copia de seguridad de la base de datos..."
# La umask se limita a las copias (después del pull y del build) para no
# cambiar los permisos de los ficheros del código.
umask 077
mkdir -p backups
chmod 700 backups
BACKUP_FILE="backups/lazytripz-$(date +%Y%m%d-%H%M%S).sql.gz"
BACKUP_TMP="$BACKUP_FILE.tmp"
# Las variables $MYSQL_* se expanden dentro del contenedor, no en local.
# shellcheck disable=SC2016
# Se escribe a un .tmp y se mueve al final para no dejar copias a medias.
if ! compose exec -T db sh -c 'mariadb-dump -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' | gzip > "$BACKUP_TMP"; then
    rm -f -- "$BACKUP_TMP"
    die "falló la copia de la base de datos — revisa 'docker compose logs db'"
fi
chmod 600 "$BACKUP_TMP"
mv -- "$BACKUP_TMP" "$BACKUP_FILE"
rotate_backups "backups/lazytripz-*.sql.gz" 7
ok "Copia de BD en $BACKUP_FILE (se conservan las 7 más nuevas)"

log "Copia de seguridad de los ficheros subidos (avatares e imágenes del diario)..."
STORAGE_BACKUP="backups/lazytripz-storage-$(date +%Y%m%d-%H%M%S).tar.gz"
STORAGE_TMP="$STORAGE_BACKUP.tmp"
# tar sale con 1 si un fichero cambió durante la copia: se avisa y se
# conserva la copia. A partir de 2 es un fallo real y se aborta. Docker
# también sale con 1 si el contenedor no corre; por eso se valida el gzip.
set +e
compose exec -T backend tar -czf - -C /var/www/html/storage app/public > "$STORAGE_TMP"
TAR_STATUS=$?
set -e
if [ "$TAR_STATUS" -ge 2 ] || ! gzip -t "$STORAGE_TMP" 2>/dev/null; then
    rm -f -- "$STORAGE_TMP"
    die "falló la copia del volumen storage — revisa 'docker compose logs backend'"
elif [ "$TAR_STATUS" -eq 1 ]; then
    log "Aviso: algún fichero cambió durante la copia de storage; se conserva la copia"
fi
chmod 600 "$STORAGE_TMP"
mv -- "$STORAGE_TMP" "$STORAGE_BACKUP"
rotate_backups "backups/lazytripz-storage-*.tar.gz" 7
ok "Copia de storage en $STORAGE_BACKUP (se conservan las 7 más nuevas)"

log "Generando claves de Passport (si faltan)..."
# Se comprueba el fichero dentro del contenedor, sin depender del texto del error.
if compose exec -T backend sh -c 'test -f storage/oauth-private.key && test -f storage/oauth-public.key' >/dev/null 2>&1; then
    log "Claves ya existentes, se conservan"
elif KEYS_OUT=$(compose exec -T backend php artisan passport:keys 2>&1); then
    ok "Claves de Passport generadas"
else
    die "passport:keys falló: $KEYS_OUT"
fi

# league/oauth2-server rechaza claves con permisos más laxos que 660 y Apache (www-data)
# debe poder leerlas: passport:keys las crea como root dentro del exec. Si este paso
# falla, el despliegue se detiene en vez de fingir que todo está bien.
log "Normalizando propiedad y permisos de las claves de Passport..."
compose exec -T backend sh -c 'chown www-data:www-data storage/oauth-private.key storage/oauth-public.key && chmod 600 storage/oauth-private.key && chmod 660 storage/oauth-public.key' \
    || die "no se pudieron normalizar las claves de Passport — revisa 'docker compose logs backend'"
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
