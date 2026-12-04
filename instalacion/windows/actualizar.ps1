# ═══════════════════════════════════════════════════════════════════════════
#  Pone una versión nueva de Olympo POS sin perder nada.
#
#  1. Respaldo de la base (siempre, antes de tocar nada).
#  2. Descomprime la versión nueva aparte, le copia el .env y las imágenes.
#  3. Detiene el sistema un momento, cambia las carpetas y corre las
#     migraciones. La versión anterior queda en C:\olympo\app-anterior.
#
#  ⚠  NUNCA con la tienda abierta (§17): ~2 minutos sin sistema.
#
#  Uso (PowerShell como administrador), desde la carpeta del kit NUEVO:
#      powershell -ExecutionPolicy Bypass -File C:\olympo-kit\actualizar.ps1
#  (toma el olympo-pos-*.zip más nuevo de esa carpeta; o -Zip RUTA)
#
#  Volver a la versión anterior (si la nueva falla y las migraciones NO
#  corrieron): ver LEEME.md, "Volver atrás".
# ═══════════════════════════════════════════════════════════════════════════

param(
    [string]$Zip = ''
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
$bandera = "$Olympo\actualizando.txt"

# Los scripts del kit nuevo reemplazan a los de C:\olympo\kit (respaldo,
# vigilante...), salvo que ya se esté corriendo desde ahí.
if ((Resolve-Path $PSScriptRoot).Path -ne (Resolve-Path $KitDir).Path) {
    Get-ChildItem -Path $PSScriptRoot -File |
        Where-Object { $_.Extension -in @('.ps1', '.cmd', '.xml', '.plantilla', '.md') } |
        Copy-Item -Destination $KitDir -Force
    Ok "Scripts del kit actualizados en $KitDir"
}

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
Ok 'Lista'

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

try {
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

    # Copia en la nube (4-dic-2026): las tablas nuevas de esta versión
    # también se publican. En el VPS falta después actualizar-espejo.sh.
    if (Servicio-Existe $NubeServicio) {
        & "$KitDir\nube.ps1" -SoloPublicacion
    }
}
catch {
    Write-Host ''
    Write-Host 'La actualización NO terminó. El sistema queda DETENIDO.' -ForegroundColor Red
    Write-Host "Respaldo de antes: el último de $RespaldosDir" -ForegroundColor Red
    Write-Host 'Mandá una foto de esta pantalla a Mauricio.' -ForegroundColor Red
    throw
}

Paso 'Arrancando'
Start-Service $ApacheServicio
Start-Service $ColaServicio
Remove-Item $bandera -Force
foreach ($tarea in @($TareaProgramador, $TareaVigilante)) {
    Enable-ScheduledTask -TaskName $tarea -ErrorAction SilentlyContinue | Out-Null
}

if (Esperar-Http 'http://127.0.0.1/up' 60) {
    Ok 'El sistema responde'
}
else {
    Aviso "No responde todavía. Corré salud.ps1 y revisá $AppDir\storage\logs."
}

Write-Host ''
Write-Host ' ACTUALIZADO. Hacé una venta de prueba y anulala (§18).' -ForegroundColor Green
Write-Host ''
