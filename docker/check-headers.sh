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
# No falla dentro de la función: devuelve 1 si la URL no responde y el
# llamador imprime el FAIL fuera de $(...), para que el mensaje llegue al log.
header_count() {
  local url="$1" header="$2"
  local headers
  if ! headers="$(curl -sS -D - -o /dev/null --max-time 15 "$url" 2>/dev/null)"; then
    return 1
  fi
  printf '%s' "$headers" | grep -ci "^${header}:" || true
}

check_exactly_once() {
  local url="$1" header="$2"
  local count
  if ! count="$(header_count "$url" "$header")"; then
    fail "URL inaccesible: ${url}"
  fi
  if [[ "$count" != "1" ]]; then
    fail "${header} aparece ${count} veces (esperada 1) en ${url}"
  fi
  pass "${header} exactamente una vez en ${url}"
}

check_absent() {
  local url="$1" header="$2"
  local count
  if ! count="$(header_count "$url" "$header")"; then
    fail "URL inaccesible: ${url}"
  fi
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

# Devuelve el valor de una cabecera de respuesta (vacío si falta).
# No falla dentro de $(...): el llamador decide con fail fuera de la
# sustitución, para que el mensaje de error llegue al log.
header_value() {
  local url="$1" header="$2"
  curl -sS -D - -o /dev/null --max-time 15 "$url" 2>/dev/null \
    | grep -i "^${header}:" | tr -d '\r' | cut -d: -f2- | xargs || true
}

# 1b. index.html con Cache-Control: no-cache, también en una ruta SPA
# (cae al index.html vía try_files). Los recursos con hash mantienen
# su caché por defecto (sin no-cache).
for path in "/" "/dashboard"; do
  cc="$(header_value "${BASE}${path}" "Cache-Control")"
  if [[ "$cc" != *"no-cache"* ]]; then
    fail "Cache-Control sin no-cache en ${BASE}${path} (valor='${cc:-ausente}')"
  fi
  pass "Cache-Control no-cache en ${BASE}${path} (valor='${cc}')"
done
cc_favicon="$(header_value "${BASE}/favicon.ico" "Cache-Control")"
if [[ "$cc_favicon" == *"no-cache"* ]]; then
  fail "favicon.ico no debería llevar no-cache (valor='${cc_favicon}')"
fi
pass "favicon.ico sin no-cache (valor='${cc_favicon:-ausente}')"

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
# La query llega a Laravel: con el identificador en el cuerpo y la contraseña
# en la query, la validación se completa y el login falla con 401; sin la
# contraseña falta un campo y Laravel responde 422. Cada sonda usa un cubo
# de throttle propio gracias a su identificador único.
probe_q="check-headers-q-$(date +%s)-$RANDOM"
code_q_login="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" -X POST "${BASE}/api/auth/login?password=incorrecta-12345" \
  -H "Content-Type: application/json" \
  -d "{\"username\":\"${probe_q}\"}" 2>/dev/null)"
if [[ "$code_q_login" != "401" ]]; then
  fail "query no llega a Laravel (?password=... con username en el cuerpo devuelve ${code_q_login}, esperado 401)"
fi
pass "query preservada (?password=... con username en el cuerpo -> 401)"
probe_noq="check-headers-noq-$(date +%s)-$RANDOM"
code_noq_login="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" -X POST "${BASE}/api/auth/login" \
  -H "Content-Type: application/json" \
  -d "{\"username\":\"${probe_noq}\"}" 2>/dev/null)"
if [[ "$code_noq_login" != "422" ]]; then
  fail "sin query el login devuelve ${code_noq_login} (esperado 422 por contraseña ausente)"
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
# Sonda informativa: CF-Connecting-IP rotatoria no debe cambiar el veredicto.
# Solo imprime, nunca falla. Cómo leer el resultado:
# - Si el sexto intento es 429, la entrada ignora la cabecera y todos los
#   intentos comparten cubo (borde exterior): es lo esperado en :8081.
# - Si todos son 401, la entrada aplica la cabecera de un salto privado de
#   confianza y cada intento usa un cubo distinto (contenedor frontend
#   directo): también es informativo, sin veredicto.
probe_cf="check-headers-cf-$(date +%s)-$RANDOM"
for i in 1 2 3 4 5 6; do
  code_cf="$(curl -sS -o /dev/null --max-time 15 -w "%{http_code}" -X POST "${BASE}/api/auth/login" \
    -H "Content-Type: application/json" \
    -H "CF-Connecting-IP: 198.51.100.${i}" \
    -d "{\"username\":\"${probe_cf}\",\"password\":\"incorrecta-12345\"}" 2>/dev/null)"
  echo "INFO: sonda CF-Connecting-IP ${i}/6 -> ${code_cf} (informativa, sin veredicto)"
done
# La sonda CF-Connecting-IP queda documentada con una sola línea final:
# un 429 final indica que la entrada ignora la cabecera (un solo cubo
# compartido); seis 401 indican que un salto privado de confianza aplicó la
# cabecera (riesgo residual documentado, sin veredicto).
if [[ "${code_cf}" == "429" ]]; then
  echo "INFO: CF-Connecting-IP ignorada (final 429: un solo cubo compartido)"
else
  echo "INFO: CF-Connecting-IP aplicada por un salto privado de confianza (seis 401: riesgo residual documentado)"
fi

echo "OK: todas las comprobaciones pasan contra ${BASE}"
