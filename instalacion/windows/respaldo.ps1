# ═══════════════════════════════════════════════════════════════════════════
#  Respaldo de Olympo POS: la base completa + las imágenes (logo, productos).
#
#  · Guarda en C:\olympo\respaldos los últimos 30 respaldos de la base y los
#    últimos 5 de imágenes.
#  · Si existe C:\olympo\respaldos\vps.txt, sube el respaldo al VPS por scp.
#    Sin internet no pasa nada: queda local y se sube el próximo.
#
#  Lo corre la tarea "Olympo - Respaldo" a la 1:00 p. m. y a las 7:30 p. m.
#  (como SYSTEM). A mano:
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\respaldo.ps1
#
#  Restaurar (con el sistema detenido; ver LEEME.md):
#      pg_restore -h 127.0.0.1 -U olympo -d olympo_pos --clean --if-exists ARCHIVO.dump
# ═══════════════════════════════════════════════════════════════════════════

param(
    [switch]$SinSubir
)

. "$PSScriptRoot\comun.ps1"

New-Item -ItemType Directory -Path $RespaldosDir -Force | Out-Null
$sello = Get-Date -Format 'yyyy-MM-dd_HHmm'
$dump = "$RespaldosDir\olympo_pos_$sello.dump"

try {
    # ── La base ─────────────────────────────────────────────────────────────
    $env:PGPASSWORD = Leer-Clave 'DB_PASSWORD'
    try {
        Ejecutar "$PgBin\pg_dump.exe" @('-h', '127.0.0.1', '-p', "$PgPuerto", '-U', $DbUsuario, '-Fc', '-f', $dump, $DbNombre) 'pg_dump'

        # Un respaldo que no se puede leer no es un respaldo (§13.10).
        $antes = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        & "$PgBin\pg_restore.exe" --list $dump | Out-Null
        $legible = $LASTEXITCODE -eq 0
        $ErrorActionPreference = $antes
        if (-not $legible) {
            Falla "El respaldo $dump salió dañado (pg_restore --list falló)."
        }
    }
    finally {
        Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
    }

    $tamano = [math]::Round((Get-Item $dump).Length / 1024)
    Escribir-Log 'respaldos.log' "OK base $dump ($tamano KB)"
    Ok "Base: $dump ($tamano KB)"

    # ── Las imágenes (una vez al día alcanza: cambian poco) ─────────────────
    $imagenes = "$AppDir\storage\app\public"
    $hoy = Get-Date -Format 'yyyy-MM-dd'
    $zipImagenes = "$RespaldosDir\imagenes_$hoy.zip"
    if ((Test-Path $imagenes) -and -not (Test-Path $zipImagenes)) {
        if ((Get-ChildItem $imagenes -Recurse -File -ErrorAction SilentlyContinue | Measure-Object).Count -gt 0) {
            Compress-Archive -Path "$imagenes\*" -DestinationPath $zipImagenes -Force
            Ok "Imágenes: $zipImagenes"
        }
    }

    # ── Limpieza ────────────────────────────────────────────────────────────
    Get-ChildItem $RespaldosDir -Filter 'olympo_pos_*.dump' -File | Where-Object { $_.Extension -eq '.dump' } | Sort-Object Name -Descending | Select-Object -Skip 30 | Remove-Item -Force
    Get-ChildItem $RespaldosDir -Filter 'imagenes_*.zip' -File | Sort-Object Name -Descending | Select-Object -Skip 5 | Remove-Item -Force
}
catch {
    Escribir-Log 'respaldos.log' "ERROR $($_.Exception.Message)"
    throw
}

# ── Al VPS ──────────────────────────────────────────────────────────────────
# vps.txt (lo arma LEEME.md, sección "Respaldo al VPS"):
#     HOST=vps.ejemplo.com
#     PUERTO=22
#     USUARIO=tienda-cololaca
#     CARPETA=/home/tienda-cololaca/respaldos
#     PUERTO_TUNEL=15432
$configVps = "$RespaldosDir\vps.txt"
if ($SinSubir -or -not (Test-Path $configVps)) {
    return
}

$vps = Leer-Vps
$llave = "$RespaldosDir\llave_vps"
$conocidos = "$RespaldosDir\known_hosts"
$scp = "$env:SystemRoot\System32\OpenSSH\scp.exe"

if (-not (Test-Path $scp) -or -not (Test-Path $llave) -or -not $vps.ContainsKey('HOST')) {
    Escribir-Log 'respaldos.log' 'AVISO no se sube al VPS: falta scp, la llave o HOST en vps.txt'
    Aviso 'No se sube al VPS (revisá vps.txt y la llave).'
    return
}

$destino = '{0}@{1}:{2}/' -f $vps['USUARIO'], $vps['HOST'], $vps['CARPETA']
$opciones = @('-P', $vps['PUERTO'], '-i', $llave,
    '-o', 'BatchMode=yes',
    '-o', 'ConnectTimeout=20',
    '-o', 'StrictHostKeyChecking=accept-new',
    '-o', "UserKnownHostsFile=$conocidos")

# Se sube lo que falte de los últimos 3 (por si estuvo sin internet).
$pendientes = Get-ChildItem $RespaldosDir -Filter 'olympo_pos_*.dump' -File | Where-Object { $_.Extension -eq '.dump' } |
    Sort-Object Name -Descending | Select-Object -First 3 |
    Where-Object { -not (Test-Path "$($_.FullName).subido") }

foreach ($archivo in $pendientes) {
    $antes = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    & $scp @opciones $archivo.FullName $destino 2>&1 | Out-Null
    $codigo = $LASTEXITCODE
    $ErrorActionPreference = $antes

    if ($codigo -eq 0) {
        New-Item -ItemType File -Path "$($archivo.FullName).subido" -Force | Out-Null
        Escribir-Log 'respaldos.log' "OK subido al VPS $($archivo.Name)"
        Ok "Subido al VPS: $($archivo.Name)"
    }
    else {
        Escribir-Log 'respaldos.log' "AVISO no se pudo subir $($archivo.Name) (scp código $codigo; ¿sin internet?)"
        Aviso "No se pudo subir $($archivo.Name) (¿sin internet?). Se reintenta en el próximo respaldo."
        break
    }
}

# Las marcas .subido de respaldos que ya se borraron.
Get-ChildItem $RespaldosDir -Filter '*.dump.subido' -File |
    Where-Object { -not (Test-Path ($_.FullName -replace '\.subido$', '')) } |
    Remove-Item -Force
