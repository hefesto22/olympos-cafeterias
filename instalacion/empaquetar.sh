#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════════════
#  Arma el KIT DE INSTALACIÓN para la PC Windows de una tienda (3-dic-2026).
#  Se corre en la Mac, desde la raíz del proyecto:
#
#      bash instalacion/empaquetar.sh
#
#  Deja todo en instalacion/dist/olympo-kit/ — esa carpeta va COMPLETA a la
#  memoria USB:
#
#      olympo-kit/
#        LEEME.md                     ← la guía paso a paso
#        1-preparar.ps1 ...           ← los scripts (UTF-8 con BOM, CRLF)
#        olympo-pos-AAAA-MM-DD_HHMM.zip  ← el sistema, con vendor y assets
#        descargas/                   ← PHP, Apache, PostgreSQL, VC++, WinSW, Chrome
#
#  El zip del sistema se arma en una carpeta temporal: el proyecto de la Mac
#  no se toca (salvo `npm run build`, que regenera public/build).
#  Las descargas se bajan una sola vez; si ya están, no se vuelven a bajar.
# ═══════════════════════════════════════════════════════════════════════════
set -euo pipefail

RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
KIT="$RAIZ/instalacion/dist/olympo-kit"
DESCARGAS="$KIT/descargas"
SELLO="$(date +%Y-%m-%d_%H%M)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Versiones verificadas el 3-dic-2026. Los scripts de Windows buscan por
# patrón (php-8.5*, httpd-2.4*, postgresql-18*): otra versión menor sirve igual.
PHP_ZIP="php-8.5.13-Win32-vs17-x64.zip"                      # Thread Safe: el que va con Apache
APACHE_ZIP="httpd-2.4.71-261112-Win64-VS18.zip"
APACHE_URL="https://www.apachelounge.com/download/VS18/binaries/$APACHE_ZIP"
PG_EXE="postgresql-18.7-1-windows-x64.exe"
PG_URL="https://get.enterprisedb.com/postgresql/$PG_EXE"
VC_URL="https://aka.ms/vc14/vc_redist.x64.exe"
WINSW_URL="https://github.com/winsw/winsw/releases/download/v2.12.0/WinSW-x64.exe"
CHROME_URL="https://dl.google.com/chrome/install/googlechromestandaloneenterprise64.msi"

paso() { printf '\n\033[36m==> %s\033[0m\n' "$1"; }
ok()   { printf '    \033[32mOK\033[0m  %s\n' "$1"; }

bajar() {   # bajar <archivo> <página para bajarlo a mano> <url> [url alterna...]
    local nombre="$1" pagina="$2" destino="$DESCARGAS/$1" url
    shift 2
    if [ -s "$destino" ]; then
        ok "$nombre (ya estaba)"
        return
    fi
    for url in "$@"; do
        if curl -fsSL --retry 2 -A "Mozilla/5.0 (Macintosh)" -o "$destino.parcial" "$url"; then
            mv "$destino.parcial" "$destino"
            ok "$nombre"
            return
        fi
    done
    rm -f "$destino.parcial"
    printf '    \033[33m!!\033[0m  No pude bajar %s. Bajalo a mano de:\n        %s\n        y ponelo en %s\n' "$nombre" "$pagina" "$DESCARGAS"
    FALTAN=1
}

cd "$RAIZ"
mkdir -p "$DESCARGAS"

# ── 1. Lo que se instala en Windows ───────────────────────────────────────
paso 'Descargas para Windows'
FALTAN=0
bajar "$PHP_ZIP" "https://windows.php.net/download/  (8.5 · VS17 x64 Thread Safe · zip)" \
    "https://downloads.php.net/~windows/releases/$PHP_ZIP" \
    "https://downloads.php.net/~windows/releases/archives/$PHP_ZIP" \
    "https://windows.php.net/downloads/releases/$PHP_ZIP" \
    "https://windows.php.net/downloads/releases/archives/$PHP_ZIP"
bajar "$APACHE_ZIP" "https://www.apachelounge.com/download/  (Win64 zip)" "$APACHE_URL"
bajar "$PG_EXE" "https://www.enterprisedb.com/downloads/postgres-postgresql-downloads  (18.x · Windows x86-64)" "$PG_URL"
bajar "vc_redist.x64.exe" "https://learn.microsoft.com/cpp/windows/latest-supported-vc-redist" "$VC_URL"
bajar "WinSW-x64.exe" "https://github.com/winsw/winsw/releases/tag/v2.12.0" "$WINSW_URL"
bajar "GoogleChromeStandaloneEnterprise64.msi" "https://chromeenterprise.google/download/" "$CHROME_URL"

# ── 2. El sistema ─────────────────────────────────────────────────────────
paso 'Assets (npm run build)'
npm run build --silent
ok 'public/build'

paso 'Copia limpia del proyecto'
APP="$TMP/app"
mkdir -p "$APP"
# Exactamente los archivos del proyecto (los de git, también los nuevos sin
# commitear), sin lo que no viaja a la tienda. public/build lo ignora git y
# hay que sumarlo. Con git + tar porque funciona igual en cualquier Mac.
(
    cd "$RAIZ"
    {
        git ls-files --cached --others --exclude-standard
        find public/build -type f
    } \
        | grep -Ev '^(tests|docs|docker|instalacion|\.github)/' \
        | grep -Ev '^(phpunit\.xml|phpstan\.neon|rector\.php|pint\.json|docker-compose\.yml|\.env.*)$' \
        | grep -Ev '(^|/)\.DS_Store$' \
        | while IFS= read -r archivo; do if [ -f "$archivo" ]; then printf '%s\n' "$archivo"; fi; done \
        | sort -u \
        | tar -cf - -T -
) | ( cd "$APP" && tar -xf - )

# storage vacío: el logo y las fotos de la Mac NO viajan a la tienda.
for carpeta in app/public app/private framework/cache/data framework/sessions framework/views logs; do
    mkdir -p "$APP/storage/$carpeta"
done
printf '*\n!.gitignore\n' > "$APP/storage/logs/.gitignore"
ok "$APP"

paso 'Dependencias de producción (composer install --no-dev)'
# pcntl y posix son de Horizon, que en la tienda no corre (Windows no los tiene).
# Las variables de entorno evitan que los scripts de composer toquen el
# Redis o la base de la Mac.
(
    cd "$APP"
    CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync DB_CONNECTION=pgsql \
    APP_ENV=production \
    composer install --no-dev --optimize-autoloader --no-interaction --no-progress \
        --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix
)
ok 'vendor'

# ── 3. Los scripts ────────────────────────────────────────────────────────
paso 'Scripts de Windows'
# PowerShell 5.1 lee un .ps1 sin BOM como Windows-1252 (las tildes salen
# rotas) y cmd.exe se confunde con finales de línea LF: se convierten aquí.
# Van al kit Y dentro del zip (kit/): las actualizaciones automáticas
# (5-dic-2026) también ponen al día los scripts de la tienda.
mkdir -p "$APP/kit"
for archivo in "$RAIZ"/instalacion/windows/*; do
    nombre="$(basename "$archivo")"
    case "$nombre" in
        *.ps1)
            { printf '\xEF\xBB\xBF'; perl -pe 's/\r?\n/\r\n/' "$archivo"; } > "$KIT/$nombre" ;;
        *.cmd|*.xml|*.plantilla)
            perl -pe 's/\r?\n/\r\n/' "$archivo" > "$KIT/$nombre" ;;
        *)
            cp "$archivo" "$KIT/$nombre" ;;
    esac
    cp "$KIT/$nombre" "$APP/kit/$nombre"
done
ok "$(ls "$RAIZ"/instalacion/windows | wc -l | tr -d ' ') archivos"
if [ ! -f "$RAIZ/instalacion/windows/llave-actualizaciones.txt" ]; then
    printf '    \033[33m!!\033[0m  Sin llave de actualizaciones: esta versión no se va a poder actualizar sola.\n'
    printf '        Una vez: bash instalacion/publicar.sh --llave  (y volvé a empaquetar)\n'
fi

paso "Zip del sistema"
# La versión instalada la lee el actualizador de la tienda (5-dic-2026).
printf '%s\n' "$SELLO" > "$APP/VERSION"
rm -f "$KIT"/olympo-pos-*.zip
( cd "$APP" && zip -qr -X "$KIT/olympo-pos-$SELLO.zip" . -x '*.DS_Store' )
ok "olympo-pos-$SELLO.zip ($(du -h "$KIT/olympo-pos-$SELLO.zip" | cut -f1))"

# ── 4. La copia en la nube (VPS) ──────────────────────────────────────────
paso 'Kit del VPS (copia en la nube)'
NUBE="$RAIZ/instalacion/dist/olympo-nube"
rm -rf "$NUBE"
mkdir -p "$NUBE"
cp "$RAIZ"/instalacion/nube/* "$NUBE/"
cp "$KIT/olympo-pos-$SELLO.zip" "$NUBE/olympo-pos.zip"
chmod +x "$NUBE/espejo.sh"
ok "$NUBE (el mismo zip que la tienda, como olympo-pos.zip)"

printf '\n\033[32m════════════════════════════════════════════════════════════\033[0m\n'
printf '\033[32m KIT LISTO:\033[0m %s\n' "$KIT"
printf ' Copiá la carpeta olympo-kit COMPLETA a la memoria USB.\n'
printf ' La carpeta olympo-nube va al VPS (instalacion/nube/LEEME.md).\n'
if [ "$FALTAN" = 1 ]; then
    printf '\033[33m Ojo: faltan descargas (ver arriba). Sin ellas el paso 1 no corre.\033[0m\n'
fi
printf '\n'
