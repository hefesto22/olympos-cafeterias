# ═══════════════════════════════════════════════════════════════════════════
#  Pone una versión nueva de Olympo POS sin perder nada.
#
#  1. Respaldo de la base (siempre, antes de tocar nada).
#  2. Descomprime la versión nueva aparte, le copia el .env y las imágenes.
#  3. Detiene el sistema un momento, cambia las carpetas y corre las
#     migraciones. La versión anterior queda en C:\olympo\app-anterior.
#  4. Si algo falla después de detener el sistema (5-dic-2026): deshace las
#     migraciones de esta versión, vuelve a la carpeta anterior y arranca.
#     La tienda sigue vendiendo con la versión de antes.
#
#  ⚠  NUNCA con la tienda abierta (§17): ~2 minutos sin sistema.
#
#  A mano (PowerShell como administrador), desde la carpeta del kit NUEVO:
#      powershell -ExecutionPolicy Bypass -File C:\olympo-kit\actualizar.ps1
#  (toma el olympo-pos-*.zip más nuevo de esa carpeta; o -Zip RUTA)
#
#  Lo llama solo actualizador.ps1 (actualizaciones automáticas) con
#  -Zip RUTA -Desatendido: sin preguntar nada y con código de salida.
# ═══════════════════════════════════════════════════════════════════════════

param(
    [string]$Zip = '',
    [switch]$Desatendido
)

. "$PSScriptRoot\comun.ps1"

Exigir-Administrador

if ($Zip -eq '') {
    $masNuevo = Get-ChildItem -Path $PSScriptRoot -Filter 'olympo-pos-*.zip' -File | Sort-Object Name -Descending | Select-Object -First 1
    if ($null -eq $masNuevo) {
        Falla "No hay olympo-pos-*.zip en $PSScriptRoot. Pasalo con -Zip RUTA."
    }
    $Zip = $masNuevo.FullName
}
if (-not (Test-Path $Zip)) {
    Falla "No existe $Zip"
}
Ok "Versión nueva: $(Split-Path $Zip -Leaf)"
if (-not (Test-Path "$AppDir\artisan")) {
    Falla "No hay sistema instalado en $AppDir. Para la primera vez es 2-instalar-sistema.ps1."
}

$nueva = "$Olympo\app-nueva"
$anterior = "$Olympo\app-anterior"
$fallida = "$Olympo\app-fallida"
$bandera = "$Olympo\actualizando.txt"
$ExtensionesDelKit = @('.ps1', '.cmd', '.xml', '.plantilla', '.md', '.php', '.txt')

# Los scripts del kit nuevo reemplazan a los de C:\olympo\kit (respaldo,
# vigilante, actualizador...), salvo que ya vengan de ahí.
function Copiar-Kit([string]$desde) {
    if (-not (Test-Path $desde)) {
        return
    }
    if ((Resolve-Path $desde).Path -eq (Resolve-Path $KitDir).Path) {
        return
    }
    Get-ChildItem -Path $desde -File |
        Where-Object { $_.Extension -in $ExtensionesDelKit } |
        Copy-Item -Destination $KitDir -Force
    Ok "Scripts del kit actualizados en $KitDir"
}

function Lote-De-Migraciones {
    $valor = Psql-Valor 'SELECT COALESCE(MAX(batch), 0) FROM migrations' $DbNombre
    $numero = 0
    if (-not [int]::TryParse($valor, [ref]$numero)) {
        Falla "No pude leer el lote de migraciones (psql respondió: '$valor')."
    }
    return $numero
}

function Arrancar-Todo {
    Start-Service $ApacheServicio
    Start-Service $ColaServicio
    Remove-Item $bandera -Force -ErrorAction SilentlyContinue
    foreach ($tarea in @($TareaProgramador, $TareaVigilante)) {
        Enable-ScheduledTask -TaskName $tarea -ErrorAction SilentlyContinue | Out-Null
    }
}

# Deja la tienda con la versión de antes. Devuelve $true si quedó vendiendo.
function Volver-A-La-Anterior([int]$loteAntes) {
    Paso 'Volviendo a la versión anterior'
    try {
        Stop-Service $ColaServicio -ErrorAction SilentlyContinue
        Stop-Service $ApacheServicio -ErrorAction SilentlyContinue
        Get-Process -Name php -ErrorAction SilentlyContinue | Wait-Process -Timeout 90 -ErrorAction SilentlyContinue

        # Solo si esta versión llegó a correr migraciones: con el lote igual,
        # un rollback desharía las de la versión ANTERIOR.
        if ($loteAntes -ge 0 -and (Test-Path "$AppDir\artisan") -and (Lote-De-Migraciones) -gt $loteAntes) {
            Artisan @('migrate:rollback', '--force')
            Ok 'Migraciones de esta versión deshechas'
        }

        if ((Test-Path $anterior) -and -not (Test-Path "$anterior\artisan")) {
            Falla "La carpeta $anterior no tiene el sistema."
        }
        if (Test-Path $anterior) {
            Remove-Item $fallida -Recurse -Force -ErrorAction SilentlyContinue
            if (Test-Path $AppDir) {
                Rename-Item $AppDir $fallida
            }
            Rename-Item $anterior $AppDir
            Ok "La versión que falló quedó en $fallida"
        }

        Artisan @('up')
        Arrancar-Todo
        if (-not (Esperar-Http 'http://127.0.0.1/up' 60)) {
            Falla 'La versión anterior tampoco responde.'
        }
        Ok 'La tienda sigue con la versión anterior'
        return $true
    }
    catch {
        Write-Host "No pude volver a la anterior: $($_.Exception.Message)" -ForegroundColor Red
        return $false
    }
}

Copiar-Kit $PSScriptRoot

Paso 'Respaldo antes de actualizar'
& "$KitDir\respaldo.ps1" -SinSubir

Paso 'Preparando la versión nueva aparte (el sistema sigue funcionando)'
Remove-Item $nueva -Recurse -Force -ErrorAction SilentlyContinue
Extraer-Zip $Zip $nueva
if (-not (Test-Path "$nueva\artisan")) {
    Remove-Item $nueva -Recurse -Force
    Falla 'El zip no trae el sistema en la raíz.'
}
Copy-Item "$AppDir\.env" "$nueva\.env" -Force
Proteger-Archivo "$nueva\.env"
$loteAntes = Lote-De-Migraciones
Ok "Lista (migraciones hasta el lote $loteAntes)"

$cambiada = $false
$responde = $false
try {
    Paso 'Deteniendo el sistema'
    Set-Content -Path $bandera -Value "Actualizando desde $(Split-Path $Zip -Leaf) — $(Get-Date)" -Encoding UTF8
    foreach ($tarea in @($TareaProgramador, $TareaVigilante)) {
        Disable-ScheduledTask -TaskName $tarea -ErrorAction SilentlyContinue | Out-Null
    }
    Stop-Service $ColaServicio -ErrorAction SilentlyContinue
    Stop-Service $ApacheServicio
    # Un schedule:run que haya arrancado justo antes tiene la carpeta abierta y
    # Windows no deja renombrarla.
    Get-Process -Name php -ErrorAction SilentlyContinue | Wait-Process -Timeout 90 -ErrorAction SilentlyContinue
    Start-Sleep -Seconds 2
    Ok 'Detenido'

    Paso 'Cambiando de versión'
    # Las imágenes y los registros son de la tienda, no de la versión.
    foreach ($carpeta in @('storage\app', 'storage\logs')) {
        & "$env:SystemRoot\System32\robocopy.exe" "$AppDir\$carpeta" "$nueva\$carpeta" /E /NFL /NDL /NJH /NJS /NP | Out-Null
        if ($LASTEXITCODE -ge 8) {
            Falla "No pude copiar $carpeta (robocopy $LASTEXITCODE)."
        }
    }
    # public\storage es un enlace: el de la versión vieja apunta a la carpeta vieja.
    if (Test-Path "$nueva\public\storage") {
        (Get-Item "$nueva\public\storage").Delete()
    }

    Remove-Item $anterior -Recurse -Force -ErrorAction SilentlyContinue
    Rename-Item $AppDir $anterior
    Rename-Item $nueva $AppDir
    $cambiada = $true
    Ok "La anterior quedó en $anterior"

    Paso 'Migraciones y permisos'
    Artisan @('down', '--retry=15')
    # Sin cache de config: los seeders leen env() directo.
    Artisan @('optimize:clear')
    Artisan @('migrate', '--force')
    Artisan @('shield:generate', '--all', '--option=permissions', '--panel=admin')
    Artisan @('db:seed', '--class=RolesDeCafeteriaSeeder', '--force')
    Artisan @('storage:link')
    Artisan @('optimize')
    Artisan @('filament:optimize')
    Artisan @('up')
    Ok 'Listo'

    Paso 'Arrancando'
    Arrancar-Todo
    $responde = Esperar-Http 'http://127.0.0.1/up' 60
    if (-not $responde) {
        Falla "La versión nueva no responde en http://127.0.0.1/up."
    }
    Ok 'El sistema responde'
}
catch {
    $motivo = $_.Exception.Message
    Escribir-Log 'actualizaciones.log' "FALLO $(Split-Path $Zip -Leaf): $motivo"
    Write-Host ''
    Write-Host "La actualización falló: $motivo" -ForegroundColor Red

    if ($cambiada) {
        $volvio = Volver-A-La-Anterior $loteAntes
    }
    else {
        # Todavía no se había cambiado la carpeta: basta con arrancar.
        Arrancar-Todo
        $volvio = Esperar-Http 'http://127.0.0.1/up' 60
    }

    if ($volvio) {
        Escribir-Log 'actualizaciones.log' "VOLVIO a la versión anterior tras fallar $(Split-Path $Zip -Leaf)"
        Write-Host 'La tienda quedó con la versión ANTERIOR, funcionando.' -ForegroundColor Yellow
        Write-Host 'Mandá una foto de esta pantalla a Mauricio.' -ForegroundColor Yellow
    }
    else {
        Escribir-Log 'actualizaciones.log' "DETENIDO: no se pudo volver a la anterior tras fallar $(Split-Path $Zip -Leaf)"
        Write-Host 'El sistema quedó DETENIDO.' -ForegroundColor Red
        Write-Host "Respaldo de antes: el último de $RespaldosDir" -ForegroundColor Red
        Write-Host 'Mandá una foto de esta pantalla a Mauricio.' -ForegroundColor Red
    }

    if ($Desatendido) {
        exit 1
    }
    throw
}

# La versión nueva trae sus propios scripts (actualizaciones automáticas).
Copiar-Kit "$AppDir\kit"
Remove-Item $fallida -Recurse -Force -ErrorAction SilentlyContinue

# Copia en la nube (4-dic-2026): las tablas nuevas de esta versión
# también se publican. En el VPS falta después actualizar-espejo.sh.
if (Servicio-Existe $NubeServicio) {
    & "$KitDir\nube.ps1" -SoloPublicacion
}

$version = 'sin VERSION'
if (Test-Path "$AppDir\VERSION") {
    $version = (Get-Content "$AppDir\VERSION" -Raw).Trim()
}
Escribir-Log 'actualizaciones.log' "OK instalada $version ($(Split-Path $Zip -Leaf))"

Write-Host ''
Write-Host " ACTUALIZADO a $version. Hacé una venta de prueba y anulala (§18)." -ForegroundColor Green
Write-Host ''

if ($Desatendido) {
    exit 0
}
