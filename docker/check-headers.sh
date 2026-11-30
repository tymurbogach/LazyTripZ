#!/usr/bin/env bash
# Comprueba las cabeceras y el proxy del stack de ejemplo (F11).
# Uso: docker/check-headers.sh <base-url>
# Sale con código distinto de cero en el primer fallo e imprime cada chequeo.
# Sincronía: la lista HEADERS replica las cabeceras de
# frontend/nginx/security-headers.conf, frontend/nginx/storage-headers.conf
# y la lista proxy_hide_header de docker/nginx/lazytripz.conf.
set -uo pipefail

BASE="${1:-}"
if [[ -z "${BASE}" ]]; then
  echo "Uso: $0 <base-url>" >&2
  exit 2
fi
BASE="${BASE%/}"

HEADERS=( "Content-Security-Policy" "X-Content-Type-Options" "Referrer-Policy" "Permissions-Policy" )

fail() {
  echo "FAIL: $1" >&2
  exit 1
}

pass() {
  echo "PASS: $1"
}

# Cuenta cuántas veces aparece una cabecera (insensible a mayúsculas).
# Si la URL no responde, falla como error de conexión, no como "0 veces".
header_count() {
  local url="$1" header="$2"
  local headers
  if ! headers="$(curl -sS -D - -o /dev/null --max-time 15 "$url" 2>/dev/null)"; then
    fail "URL inaccesible: ${url}"
  fi
  printf '%s' "$headers" | grep -ci "^${header}:" || true
}

check_exactly_once() {
  local url="$1" header="$2"
  local count
  count="$(header_count "$url" "$header")"
  if [[ "$count" != "1" ]]; then
    fail "${header} aparece ${count} veces (esperada 1) en ${url}"
  fi
  pass "${header} exactamente una vez en ${url}"
}

check_absent() {
  local url="$1" header="$2"
  local count
  count="$(header_count "$url" "$header")"
  if [[ "$count" != "0" ]]; then
    fail "${header} debe estar ausente en ${url} (aparece ${count} veces)"
  fi
  pass "${header} ausente en ${url}"
}

# 1. Cada cabecera de seguridad exactamente una vez en /, API y estático.
for path in "/" "/api/recommendation_types" "/favicon.ico"; do
  for header in "${HEADERS[@]}"; do
    check_exactly_once "${BASE}${path}" "$header"
  done
done

# 2. Sin X-Powered-By en las tres entradas.
for path in "/" "/api/recommendation_types" "/favicon.ico"; do
  check_absent "${BASE}${path}" "X-Powered-By"
done

# 3. Server sin versión en las tres entradas.
for path in "/" "/api/recommendation_types" "/favicon.ico"; do
  server="$(curl -sS -D - -o /dev/null --max-time 15 "${BASE}${path}" 2>/dev/null \
    | grep -i "^Server:" | tr -d '\r' | cut -d: -f2- | xargs || true)"
  if [[ "$server" == *"/"* ]]; then
    fail "Server con versión '${server}' en ${BASE}${path}"
  fi
  pass "Server sin versión ('${server:-ausente}') en ${BASE}${path}"
done

# 4. Origen ajeno no concedido (simple y preflight).
acao="$(curl -sS -D - -o /dev/null --max-time 15 -H "Origin: https://evil.example" "${BASE}/api/recommendation_types" 2>/dev/null \
  | grep -i "^Access-Control-Allow-Origin:" | tr -d '\r' | cut -d: -f2- | xargs || true)"
if [[ "$acao" == "https://evil.example" || "$acao" == "*" ]]; then
  fail "origen ajeno concedido en petición simple (ACAO='${acao}')"
fi
pass "origen ajeno no concedido en petición simple (ACAO='${acao:-ausente}')"

acao_pre="$(curl -sS -D - -o /dev/null --max-time 15 -X OPTIONS -H "Origin: https://evil.example" -H "Access-Control-Request-Method: GET" "${BASE}/api/recommendation_types" 2>/dev/null \
  | grep -i "^Access-Control-Allow-Origin:" | tr -d '\r' | cut -d: -f2- | xargs || true)"
if [[ "$acao_pre" == "https://evil.example" || "$acao_pre" == "*" ]]; then
  fail "origen ajeno concedido en preflight (ACAO='${acao_pre}')"
fi
pass "origen ajeno no concedido en preflight (ACAO='${acao_pre:-ausente}')"

# 5. /api/recommendation_types sin token -> 401 con JSON.
tmp_body="$(mktemp)"
tmp_head="$(mktemp)"
trap 'rm -f "$tmp_body" "$tmp_head"' EXIT
code="$(curl -sS -D "$tmp_head" -o "$tmp_body" --max-time 15 -w "%{http_code}" "${BASE}/api/recommendation_types" 2>/dev/null)"
ctype="$(grep -i "^Content-Type:" "$tmp_head" | tr -d '\r' | cut -d: -f2- | xargs || true)"
if [[ "$code" != "401" ]]; then
  fail "/api/recommendation_types sin token devuelve ${code} (esperado 401)"
fi
if [[ "$ctype" != application/json* ]]; then
  fail "/api/recommendation_types sin token no es JSON (Content-Type='${ctype}')"
fi
pass "/api/recommendation_types sin token -> 401 JSON"

# 6. Ruta y query intactas tras el proxy.
# Sin token Laravel solo devuelve 401 JSON si la ruta llegó intacta.
code_q="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" "${BASE}/api/recommendation_types?origen=check-headers" 2>/dev/null)"
if [[ "$code_q" == "301" || "$code_q" == "302" || "$code_q" == "308" ]]; then
  fail "ruta o query perdida en el proxy (redirección ${code_q} en /api/recommendation_types?origen=...)"
fi
if [[ "$code_q" != "401" ]]; then
  fail "ruta con query devuelve ${code_q} (esperado 401 del backend)"
fi
pass "ruta y query intactas (?origen=check-headers -> 401 del backend, sin redirect)"
# La query llega a Laravel: con ?username= en la URL y solo la contraseña en el
# cuerpo, la validación se completa y el login falla con 401; sin la query
# falta el identificador y Laravel responde 422.
probe_q="check-headers-q-$(date +%s)-$RANDOM"
code_q_login="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" -X POST "${BASE}/api/auth/login?username=${probe_q}" \
  -H "Content-Type: application/json" \
  -d '{"password":"incorrecta-12345"}' 2>/dev/null)"
if [[ "$code_q_login" != "401" ]]; then
  fail "query no llega a Laravel (?username=... con solo password devuelve ${code_q_login}, esperado 401)"
fi
pass "query preservada (?username=... con solo password -> 401)"
code_noq_login="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" -X POST "${BASE}/api/auth/login" \
  -H "Content-Type: application/json" \
  -d '{"password":"incorrecta-12345"}' 2>/dev/null)"
if [[ "$code_noq_login" != "422" ]]; then
  fail "sin query el login devuelve ${code_noq_login} (esperado 422 por identificador ausente)"
fi
pass "sin query el login -> 422 (contraste de la prueba de query)"

# 7. /storage/<inexistente>.png -> 404 con la CSP de /storage.
code_s="$(curl -sS -D "$tmp_head" -o "$tmp_body" --max-time 15 -w "%{http_code}" "${BASE}/storage/noexiste-check-headers.png" 2>/dev/null)"
if [[ "$code_s" != "404" ]]; then
  fail "/storage/noexiste-check-headers.png devuelve ${code_s} (esperado 404)"
fi
for header in "${HEADERS[@]}"; do
  check_exactly_once "${BASE}/storage/noexiste-check-headers.png" "$header"
done
csp_s="$(grep -i "^Content-Security-Policy:" "$tmp_head" | tr -d '\r' | cut -d: -f2- || true)"
if [[ "$csp_s" != *"default-src 'none'"* ]]; then
  fail "/storage no usa su CSP anti script (CSP='${csp_s}')"
fi
pass "/storage/<inexistente>.png -> 404 con CSP anti script"

# 8. /up -> 200.
code_up="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" "${BASE}/up" 2>/dev/null)"
if [[ "$code_up" != "200" ]]; then
  fail "/up devuelve ${code_up} (esperado 200)"
fi
pass "/up -> 200"

# 9. El throttle de login usa la IP saneada por nginx.
# Seis intentos con el mismo identificador y un XFF distinto cada vez: si el
# proxy sanea a un solo valor ($remote_addr), los seis comparten cubo y el
# sexto es 429; si reenviara el XFF, cada intento usaría una IP distinta.
probe="check-headers-$(date +%s)-$RANDOM"
last=""
for i in 1 2 3 4 5 6; do
  last="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" -X POST "${BASE}/api/auth/login" \
    -H "Content-Type: application/json" \
    -H "X-Forwarded-For: 203.0.113.${i}" \
    -d "{\"username\":\"${probe}\",\"password\":\"incorrecta-12345\"}" 2>/dev/null)"
  echo "INFO: intento ${i}/6 con XFF falso -> ${last}"
  if [[ "$i" -lt 6 && "$last" == "429" ]]; then
    fail "intento ${i}/6 con XFF falso ya es 429 (el cubo no debe llenarse antes del sexto)"
  fi
done
if [[ "$last" != "429" ]]; then
  fail "un X-Forwarded-For falsificado evade el throttle (sexto login devuelve ${last}, esperado 429)"
fi
pass "un X-Forwarded-For falsificado no evade el throttle (sexto login -> 429)"
# Sonda informativa: CF-Connecting-IP rotatoria no debe cambiar el resultado.
# Solo imprime, nunca falla: el borde no usa realip y la ignora.
probe_cf="check-headers-cf-$(date +%s)-$RANDOM"
for i in 1 2 3; do
  code_cf="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" -X POST "${BASE}/api/auth/login" \
    -H "Content-Type: application/json" \
    -H "CF-Connecting-IP: 198.51.100.${i}" \
    -d "{\"username\":\"${probe_cf}\",\"password\":\"incorrecta-12345\"}" 2>/dev/null)"
  echo "INFO: sonda CF-Connecting-IP ${i}/3 -> ${code_cf} (informativa, sin veredicto)"
done

echo "OK: todas las comprobaciones pasan contra ${BASE}"
