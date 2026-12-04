#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════════════
#  COPIA EN LA NUBE — lado del VPS (4-dic-2026)
#
#  Arma (o REHACE) la copia de consulta de una tienda:
#    1. Postgres 18 propio en 127.0.0.1:5450 y la app en 127.0.0.1:8450,
#       en contenedores. No toca el Postgres, el Redis ni el Nginx de nadie.
#    2. Crea el esquema con las migraciones del MISMO zip que tiene la tienda.
#    3. Se suscribe a la publicación de la tienda por el túnel SSH
#       (127.0.0.1:PUERTO_TUNEL) y copia todo. Desde ahí, cada venta llega
#       en segundos.
#
#  Se corre la primera vez y CADA VEZ que se actualiza la tienda: rehace la
#  copia desde cero (unos segundos a un par de minutos). Así nunca hay dos
#  esquemas distintos peleando, que es como se rompe una replicación.
#
#  Requisitos: Docker con compose, la PC de la tienda prendida con el
#  servicio OlympoNube corriendo, y espejo.conf completo.
#
#  Uso (en la carpeta del espejo, p. ej. /opt/olympo-espejo-cololaca):
#      sudo bash espejo.sh
# ═══════════════════════════════════════════════════════════════════════════
set -euo pipefail
cd "$(dirname "$0")"

paso() { printf '\n\033[36m==> %s\033[0m\n' "$1"; }
ok()   { printf '    \033[32mOK\033[0m  %s\n' "$1"; }
falla() { printf '\n\033[31mXX  %s\033[0m\n\n' "$1"; exit 1; }

[ -f espejo.conf ] || falla "Falta espejo.conf (copiá espejo.conf.ejemplo y completalo)."
# shellcheck disable=SC1091
source ./espejo.conf
: "${PROYECTO:?}" "${DOMINIO:?}" "${PUERTO_TUNEL:?}" "${REPLICADOR_PASSWORD:?falta REPLICADOR_PASSWORD (lo imprime nube.ps1)}" "${ZIP:?}" "${NEGOCIO:=abarroteria}"
export PROYECTO

command -v docker >/dev/null || falla "No está Docker."
command -v unzip >/dev/null || falla "No está unzip (apt install unzip)."
docker compose version >/dev/null 2>&1 || falla "No está docker compose."
[ -f "$ZIP" ] || falla "No encuentro el zip del sistema: $ZIP"

# Tablas que no viajan (las mismas que excluye nube.ps1 en la tienda).
NO_VIAJAN="'migrations','cache','cache_locks','sessions','jobs','job_batches','failed_jobs','password_reset_tokens'"

# ── Claves: se generan una vez y quedan en .claves (solo root) ─────────────
paso 'Claves'
if [ ! -f .claves ]; then
    umask 077
    {
        echo "PG_SUPER_PASSWORD=$(openssl rand -hex 16)"
        echo "OWNER_PASSWORD=$(openssl rand -hex 16)"
        echo "APP_DB_PASSWORD=$(openssl rand -hex 16)"
        echo "APP_KEY=base64:$(openssl rand -base64 32)"
    } > .claves
fi
# shellcheck disable=SC1091
source ./.claves
export PG_SUPER_PASSWORD
ok '.claves'

sql() {   # sql <base> <sentencia>
    docker compose exec -T db psql -U postgres -p 5450 -d "$1" -v ON_ERROR_STOP=1 -qAt -c "$2"
}

# ── El código ──────────────────────────────────────────────────────────────
paso "Sistema desde $ZIP"
rm -rf app
mkdir app
unzip -q "$ZIP" -d app
[ -f app/artisan ] || falla "El zip no trae el sistema en la raíz."

sed -e "s#{{APP_KEY}}#${APP_KEY}#" \
    -e "s#{{DOMINIO}}#${DOMINIO}#" \
    -e "s#{{APP_DB_PASSWORD}}#${APP_DB_PASSWORD}#" \
    -e "s#{{NEGOCIO}}#${NEGOCIO}#" \
    env.espejo.plantilla > .env.espejo
chmod 644 .env.espejo
ok 'app/ y .env.espejo'

paso 'Imagen de la app'
docker compose build app
ok 'construida'

paso 'Base de la copia'
docker compose stop app >/dev/null 2>&1 || true
docker compose up -d --wait db
ok 'Postgres 18 en 127.0.0.1:5450'

paso "Túnel de la tienda (127.0.0.1:${PUERTO_TUNEL})"
docker compose exec -T db pg_isready -h 127.0.0.1 -p "$PUERTO_TUNEL" -t 10 >/dev/null \
    || falla "No llega la tienda por el túnel. ¿Está prendida la PC y corriendo el servicio OlympoNube?"
ok 'la tienda responde'

# ── Rehacer la base desde cero ─────────────────────────────────────────────
paso 'Rehaciendo la copia'
if [ "$(sql postgres "SELECT 1 FROM pg_database WHERE datname = 'olympo_espejo'")" = "1" ] \
    && [ "$(sql olympo_espejo "SELECT 1 FROM pg_subscription WHERE subname = 'olympo_nube'")" = "1" ]; then
    # Si la tienda no responde, DROP SUBSCRIPTION no puede borrar el slot de
    # allá: se suelta primero (y la tienda lo limpia sola al llegar a 2 GB).
    sql olympo_espejo "DROP SUBSCRIPTION olympo_nube" 2>/dev/null || {
        sql olympo_espejo "ALTER SUBSCRIPTION olympo_nube DISABLE"
        sql olympo_espejo "ALTER SUBSCRIPTION olympo_nube SET (slot_name = NONE)"
        sql olympo_espejo "DROP SUBSCRIPTION olympo_nube"
    }
fi

sql postgres "DROP DATABASE IF EXISTS olympo_espejo WITH (FORCE)"
sql postgres "DO \$\$ BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'olympo') THEN CREATE ROLE olympo LOGIN; END IF;
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'espejo_app') THEN CREATE ROLE espejo_app LOGIN; END IF;
END \$\$"
sql postgres "ALTER ROLE olympo PASSWORD '${OWNER_PASSWORD}'"
sql postgres "ALTER ROLE espejo_app PASSWORD '${APP_DB_PASSWORD}'"
sql postgres "CREATE DATABASE olympo_espejo OWNER olympo ENCODING 'UTF8' TEMPLATE template0"
ok 'base nueva'

paso 'Esquema (migraciones del mismo zip)'
docker compose run --rm --no-deps -T \
    -e DB_USERNAME=olympo -e DB_PASSWORD="$OWNER_PASSWORD" \
    app php artisan migrate --force --no-interaction
ok 'migrada'

paso 'Vaciando lo que llega de la tienda'
TABLAS="$(sql olympo_espejo "SELECT string_agg(format('%I', tablename), ', ') FROM pg_tables WHERE schemaname = 'public' AND tablename NOT IN (${NO_VIAJAN})")"
sql olympo_espejo "TRUNCATE ${TABLAS} RESTART IDENTITY CASCADE"
ok 'vacía'

paso 'Permisos de la app: SOLO lectura'
sql olympo_espejo "GRANT CONNECT ON DATABASE olympo_espejo TO espejo_app"
sql olympo_espejo "GRANT USAGE ON SCHEMA public TO espejo_app"
sql olympo_espejo "GRANT SELECT ON ALL TABLES IN SCHEMA public TO espejo_app"
# El "recordarme" del login es lo único que escribe.
sql olympo_espejo "GRANT UPDATE (remember_token) ON users TO espejo_app"
ok 'espejo_app'

paso 'Suscripción a la tienda'
sql olympo_espejo "CREATE SUBSCRIPTION olympo_nube
    CONNECTION 'host=127.0.0.1 port=${PUERTO_TUNEL} dbname=olympo_pos user=replicador password=${REPLICADOR_PASSWORD} connect_timeout=15'
    PUBLICATION olympo_nube
    WITH (copy_data = true)"

printf '    Copiando'
for _ in $(seq 1 120); do
    pendientes="$(sql olympo_espejo "SELECT count(*) FROM pg_subscription_rel WHERE srsubstate <> 'r'")"
    [ "$pendientes" = "0" ] && break
    printf '.'
    sleep 5
done
echo
[ "$pendientes" = "0" ] || falla "La copia inicial no terminó en 10 minutos ($pendientes tablas pendientes). Revisá: docker compose logs db"
ok "$(sql olympo_espejo "SELECT count(*) FROM ventas") ventas copiadas"

paso 'App'
docker compose up -d app
docker compose exec -T -u www-data app php artisan optimize --no-interaction
docker compose exec -T -u www-data app php artisan filament:optimize --no-interaction
ok "corriendo en 127.0.0.1:8450"

printf '\n\033[32m════════════════════════════════════════════════════════════\033[0m\n'
printf '\033[32m COPIA LISTA\033[0m — https://%s (con el vhost de LEEME.md)\n' "$DOMINIO"
printf ' Cada venta de la tienda llega en segundos mientras haya internet.\n\n'
