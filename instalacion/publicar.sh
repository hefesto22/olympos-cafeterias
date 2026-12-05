#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════════════
#  Publica una versión de Olympo POS para que las tiendas se actualicen solas
#  (5-dic-2026). Se corre en la Mac, desde la raíz del proyecto.
#
#  Una sola vez, la llave de firma:
#      bash instalacion/publicar.sh --llave
#  (deja la secreta en ~/.olympo y la pública en el kit: commitearla y volver
#  a empaquetar, para que las tiendas la tengan antes de la primera versión)
#
#  Cada versión:
#      bash instalacion/empaquetar.sh && bash instalacion/publicar.sh
#
#  Firma el zip más nuevo de instalacion/dist/olympo-kit y lo sube al VPS
#  (/var/www/olympo-actualizaciones). Cada tienda lo baja sola y lo instala
#  de noche o al prender la PC, nunca con un turno de caja abierto.
#
#  Publicar ES aprobar (§17): pregunta antes de subir. Lo que no pasó la
#  puerta (pint, phpstan, tests) no se publica.
#
#  VPS distinto:  OLYMPO_VPS=usuario@host bash instalacion/publicar.sh
# ═══════════════════════════════════════════════════════════════════════════
set -euo pipefail

RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
FIRMA="$RAIZ/instalacion/windows/firma.php"
PUBLICA="$RAIZ/instalacion/windows/llave-actualizaciones.txt"
SECRETA="$HOME/.olympo/firma-actualizaciones.key"
KIT="$RAIZ/instalacion/dist/olympo-kit"
VPS="${OLYMPO_VPS:-root@148.230.90.58}"
DESTINO='/var/www/olympo-actualizaciones'

paso()  { printf '\n\033[36m==> %s\033[0m\n' "$1"; }
ok()    { printf '    \033[32mOK\033[0m  %s\n' "$1"; }
falla() { printf '\n\033[31mXX  %s\033[0m\n\n' "$1"; exit 1; }

# ── La llave (una sola vez) ───────────────────────────────────────────────
if [ "${1:-}" = '--llave' ]; then
    mkdir -p "$(dirname "$SECRETA")"
    chmod 700 "$(dirname "$SECRETA")"
    php "$FIRMA" generar "$SECRETA" "$PUBLICA"
    printf '\n  ⚠  Respaldá %s en tu gestor de contraseñas.\n' "$SECRETA"
    printf '     Sin ella no se puede publicar; si se filtra, cualquiera firma versiones.\n'
    printf '  Siguiente: commitear instalacion/windows/llave-actualizaciones.txt y empaquetar.\n\n'
    exit 0
fi

# ── Revisiones ────────────────────────────────────────────────────────────
paso 'Llave de firma'
[ -f "$SECRETA" ] || falla "No existe $SECRETA. Corré primero: bash instalacion/publicar.sh --llave"
[ -f "$PUBLICA" ] || falla "No existe $PUBLICA."
if [ "$(php "$FIRMA" publica "$SECRETA")" != "$(tr -d '[:space:]' < "$PUBLICA")" ]; then
    falla 'La llave pública del kit no corresponde a tu llave secreta.'
fi
ok 'La pública del kit corresponde a tu llave'

paso 'Paquete'
ZIP="$(find "$KIT" -maxdepth 1 -name 'olympo-pos-*.zip' -type f | sort | tail -n 1)"
[ -n "$ZIP" ] || falla "No hay olympo-pos-*.zip en $KIT. Corré primero: bash instalacion/empaquetar.sh"
ARCHIVO="$(basename "$ZIP")"
VERSION="${ARCHIVO#olympo-pos-}"
VERSION="${VERSION%.zip}"
[[ "$VERSION" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}$ ]] || falla "No entiendo la versión de $ARCHIVO."

# El zip tiene que traer su VERSION y la llave pública: si no, la tienda se
# actualiza una vez y ya no puede verificar la siguiente.
[ "$(unzip -p "$ZIP" VERSION | tr -d '[:space:]')" = "$VERSION" ] \
    || falla "$ARCHIVO no trae VERSION=$VERSION. Volvé a empaquetar."
[ "$(unzip -p "$ZIP" kit/llave-actualizaciones.txt | tr -d '[:space:]')" = "$(tr -d '[:space:]' < "$PUBLICA")" ] \
    || falla "$ARCHIVO no trae la llave pública actual en kit/. Volvé a empaquetar."

SHA256="$(shasum -a 256 "$ZIP" | cut -d' ' -f1)"
FIRMA_B64="$(php "$FIRMA" firmar "$SECRETA" "$VERSION" "$SHA256")"
php "$FIRMA" verificar "$PUBLICA" "$VERSION" "$SHA256" "$FIRMA_B64" > /dev/null \
    || falla 'La firma recién hecha no verifica.'
ok "$ARCHIVO ($(du -h "$ZIP" | cut -f1)) firmado"

COMMIT="$(git -C "$RAIZ" rev-parse --short HEAD 2>/dev/null || echo '?')"
if [ -n "$(git -C "$RAIZ" status --porcelain 2>/dev/null)" ]; then
    printf '    \033[33m!!\033[0m  Hay cambios sin commitear: la versión no va a corresponder a un commit.\n'
fi

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
cat > "$TMP/ultima.json" <<JSON
{
    "version": "$VERSION",
    "archivo": "$ARCHIVO",
    "sha256": "$SHA256",
    "firma": "$FIRMA_B64",
    "commit": "$COMMIT",
    "publicada": "$(date '+%Y-%m-%d %H:%M')"
}
JSON

# ── Confirmación ──────────────────────────────────────────────────────────
printf '\n  Versión %s (commit %s) → %s\n' "$VERSION" "$COMMIT" "$VPS"
printf '  Las tiendas la instalan solas de noche o al prender la PC.\n'
read -r -p '  ¿Publicar? [s/N] ' respuesta
case "$respuesta" in
    s|S|si|sí|SI) ;;
    *) printf '  No se publicó nada.\n\n'; exit 0 ;;
esac

# ── Subida ────────────────────────────────────────────────────────────────
# Primero el zip y después ultima.json, cada uno con nombre temporal y mv:
# una tienda nunca ve un ultima.json que apunte a un zip a medio subir.
paso "Subiendo a $VPS"
ssh "$VPS" "mkdir -p '$DESTINO' && chmod 755 '$DESTINO'"
scp -q "$ZIP" "$VPS:$DESTINO/$ARCHIVO.parcial"
scp -q "$TMP/ultima.json" "$VPS:$DESTINO/ultima.json.parcial"
ssh "$VPS" "cd '$DESTINO' \
    && chmod 644 '$ARCHIVO.parcial' ultima.json.parcial \
    && mv '$ARCHIVO.parcial' '$ARCHIVO' \
    && mv ultima.json.parcial ultima.json \
    && ls -1 olympo-pos-*.zip | sort | head -n -3 | xargs -r rm -f"
ok 'Subido (en el VPS quedan las 3 versiones más nuevas)'

printf '\n\033[32m════════════════════════════════════════════════════════════\033[0m\n'
printf '\033[32m PUBLICADA:\033[0m %s\n' "$VERSION"
printf ' Cada tienda la baja en menos de 30 minutos y la instala de noche\n'
printf ' (9 p. m. a 6 a. m.) o al prender la PC, sin turno de caja abierto.\n'
printf ' Para instalarla ya en una tienda (sin turno abierto), en esa PC:\n'
printf '   powershell -ExecutionPolicy Bypass -File C:\\olympo\\kit\\actualizador.ps1 -Ahora\n\n'
