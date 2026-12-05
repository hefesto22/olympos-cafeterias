#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════════════
#  Servidor de ACTUALIZACIONES de Olympo POS en el VPS (5-dic-2026).
#
#  De aquí bajan las tiendas las versiones que publica instalacion/publicar.sh.
#  Como root, una vez por tienda:
#
#      bash servidor-actualizaciones.sh cololaca
#      bash servidor-actualizaciones.sh cololaca --nueva-clave   ← cambiarla
#
#  Toca SOLO esto (nada de Hozana, Altoque ni otros sitios):
#      /var/www/olympo-actualizaciones                (los zips firmados)
#      /etc/nginx/olympo-actualizaciones.htpasswd     (una clave por tienda)
#      /etc/nginx/sites-available/olympo-actualizaciones  (+ su enlace)
#  Si nginx -t falla con el vhost nuevo, lo quita y no recarga: el Nginx que
#  usan los demás sitios no se queda con una configuración rota.
#
#  Correrlo otra vez no cambia la clave de una tienda que ya la tiene: sirve
#  para sacar el HTTPS cuando el DNS ya responde.
# ═══════════════════════════════════════════════════════════════════════════
set -euo pipefail

DOMINIO="${DOMINIO:-actualizaciones.olympohn.com}"
CARPETA='/var/www/olympo-actualizaciones'
CLAVES='/etc/nginx/olympo-actualizaciones.htpasswd'
VHOST='/etc/nginx/sites-available/olympo-actualizaciones'
ENLACE='/etc/nginx/sites-enabled/olympo-actualizaciones'

paso()  { printf '\n\033[36m==> %s\033[0m\n' "$1"; }
ok()    { printf '    \033[32mOK\033[0m  %s\n' "$1"; }
aviso() { printf '    \033[33m!!\033[0m  %s\n' "$1"; }
falla() { printf '\n\033[31mXX  %s\033[0m\n\n' "$1"; exit 1; }

TIENDA="${1:-}"
NUEVA_CLAVE="${2:-}"
[ "$(id -u)" = 0 ] || falla 'Correlo como root.'
[[ "$TIENDA" =~ ^[a-z0-9-]{3,40}$ ]] || falla 'Uso: bash servidor-actualizaciones.sh NOMBRE-DE-LA-TIENDA  (minúsculas, números y guiones)'

paso "Carpeta $CARPETA"
mkdir -p "$CARPETA"
chmod 755 "$CARPETA"
ok 'Lista'

# El usuario con que corre Nginx tiene que poder leer las claves (y nadie más).
NGINX_USUARIO="$(awk '$1 == "user" { gsub(";", "", $2); print $2; exit }' /etc/nginx/nginx.conf 2>/dev/null || true)"
NGINX_USUARIO="${NGINX_USUARIO:-www-data}"

paso "Clave de la tienda '$TIENDA'"
touch "$CLAVES"
chown "root:$NGINX_USUARIO" "$CLAVES"
chmod 640 "$CLAVES"
CLAVE=''
if grep -q "^$TIENDA:" "$CLAVES" && [ "$NUEVA_CLAVE" != '--nueva-clave' ]; then
    ok 'Ya tiene clave (no se cambia; para cambiarla: --nueva-clave)'
else
    CLAVE="$(openssl rand -hex 16)"
    HASH="$(openssl passwd -apr1 "$CLAVE")"
    { grep -v "^$TIENDA:" "$CLAVES" || true; printf '%s:%s\n' "$TIENDA" "$HASH"; } > "$CLAVES.nuevo"
    chown "root:$NGINX_USUARIO" "$CLAVES.nuevo"
    chmod 640 "$CLAVES.nuevo"
    mv "$CLAVES.nuevo" "$CLAVES"
    ok 'Creada'
fi

paso "Sitio $DOMINIO"
if [ ! -f "$VHOST" ]; then
    cat > "$VHOST" <<EOF
# Olympo POS — actualizaciones (instalacion/nube/servidor-actualizaciones.sh)
server {
    listen 80;
    server_name $DOMINIO;
    root $CARPETA;
    autoindex off;
    access_log /var/log/nginx/olympo-actualizaciones.access.log;
    error_log /var/log/nginx/olympo-actualizaciones.error.log;

    location / {
        auth_basic "Olympo POS";
        auth_basic_user_file $CLAVES;
        try_files \$uri =404;
    }
    # Lo que se está subiendo y los archivos ocultos no se sirven nunca.
    location ~ (\.parcial$|/\.) {
        deny all;
    }
}
EOF
    ln -sf "$VHOST" "$ENLACE"
    if ! nginx -t 2>/dev/null; then
        rm -f "$ENLACE" "$VHOST"
        nginx -t || true
        falla 'nginx -t falló con el sitio nuevo: lo quité y NO recargué Nginx. Mandame esta pantalla.'
    fi
    systemctl reload nginx
    ok 'Creado y Nginx recargado'
else
    ok 'Ya existía'
fi

paso 'HTTPS'
if [ -d "/etc/letsencrypt/live/$DOMINIO" ]; then
    ok 'Ya tiene certificado'
elif getent hosts "$DOMINIO" > /dev/null; then
    if certbot --nginx -d "$DOMINIO" --redirect --non-interactive; then
        ok 'Certificado listo'
    else
        aviso "certbot falló. Probalo a mano: certbot --nginx -d $DOMINIO"
    fi
else
    aviso "El DNS de $DOMINIO todavía no responde. Cuando responda, corré este script otra vez."
fi

printf '\n\033[32m════════════════════════════════════════════════════════════\033[0m\n'
printf '\033[32m LISTO:\033[0m https://%s\n' "$DOMINIO"
if [ -n "$CLAVE" ]; then
    printf ' Usuario: %s\n' "$TIENDA"
    printf ' Clave:   %s\n' "$CLAVE"
    printf ' \033[33mAnotala en tu gestor de contraseñas: no se vuelve a mostrar.\033[0m\n'
    printf ' Se pone en la PC de la tienda (actualizador.ps1 -Configurar, o el paso 2).\n'
fi
printf '\n'
