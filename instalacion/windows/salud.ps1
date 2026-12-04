# ═══════════════════════════════════════════════════════════════════════════
#  ¿Está todo bien? Revisa servicios, que el sistema responda, el disco, el
#  último respaldo y que la IP no haya cambiado.
#
#  A mano (cuando llamen diciendo "no abre el sistema"):
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\salud.ps1
#
#  -Reparar     levanta los servicios caídos (lo hace la tarea "Olympo -
#               Vigilante" cada 5 minutos, como SYSTEM).
#  -Silencioso  no escribe en pantalla; solo deja en logs\vigilante.log lo
#               que tuvo que reparar.
#
#  Sale con código 1 si algo está mal.
# ═══════════════════════════════════════════════════════════════════════════

param(
    [switch]$Reparar,
    [switch]$Silencioso
)

. "$PSScriptRoot\comun.ps1"

$problemas = 0

function Bien([string]$texto) {
    if (-not $Silencioso) { Ok $texto }
}

function Mal([string]$texto) {
    $script:problemas++
    if (-not $Silencioso) { Aviso $texto }
}

# Durante una actualización el vigilante no toca nada.
if (Test-Path "$Olympo\actualizando.txt") {
    if (-not $Silencioso) { Aviso 'Hay una actualización en curso (C:\olympo\actualizando.txt). No reviso nada.' }
    exit 0
}

if (-not $Silencioso) { Paso 'Servicios' }
$servicios = @($PgServicio, $ApacheServicio, $ColaServicio)
if (Servicio-Existe $NubeServicio) {
    # El túnel a la copia en la nube, si se instaló (4-dic-2026).
    $servicios += $NubeServicio
}
foreach ($nombre in $servicios) {
    $servicio = Get-Service -Name $nombre -ErrorAction SilentlyContinue
    if ($null -eq $servicio) {
        Mal "$nombre no está instalado"
        continue
    }
    if ($servicio.Status -eq 'Running') {
        Bien "$nombre corriendo"
        continue
    }
    if ($Reparar) {
        try {
            Start-Service $nombre
            Escribir-Log 'vigilante.log' "Levanté $nombre (estaba $($servicio.Status))"
            Bien "$nombre estaba $($servicio.Status): lo levanté"
        }
        catch {
            Escribir-Log 'vigilante.log' "NO pude levantar ${nombre}: $($_.Exception.Message)"
            Mal "$nombre está $($servicio.Status) y no pude levantarlo"
        }
    }
    else {
        Mal "$nombre está $($servicio.Status)"
    }
}

if (-not $Silencioso) { Paso 'El sistema' }
if (Esperar-Http 'http://127.0.0.1/up' 15) {
    Bien 'Responde en http://localhost'
}
else {
    Mal "No responde. Revisá $LogsDir\apache-error.log y $AppDir\storage\logs"
    if ($Reparar -and (Servicio-Existe $ApacheServicio)) {
        Restart-Service $ApacheServicio -ErrorAction SilentlyContinue
        Escribir-Log 'vigilante.log' 'El sistema no respondía: reinicié Apache'
    }
}

if ($Silencioso) {
    exit [int]($problemas -gt 0)
}

Paso 'Disco'
$disco = Get-PSDrive -Name C
$libreGb = [math]::Round($disco.Free / 1073741824, 1)
$porcentaje = [math]::Round(100 * $disco.Free / ($disco.Free + $disco.Used))
if ($porcentaje -lt 10) {
    Mal "Quedan $libreGb GB ($porcentaje %) en C:"
}
else {
    Bien "$libreGb GB libres ($porcentaje %)"
}

Paso 'Respaldos'
$ultimo = Get-ChildItem $RespaldosDir -Filter 'olympo_pos_*.dump' -File -ErrorAction SilentlyContinue |
    Where-Object { $_.Extension -eq '.dump' } |
    Sort-Object LastWriteTime -Descending | Select-Object -First 1
if ($null -eq $ultimo) {
    Mal 'No hay ningún respaldo'
}
else {
    $horas = [math]::Round(((Get-Date) - $ultimo.LastWriteTime).TotalHours)
    if ($horas -gt 30) {
        Mal "El último respaldo es de hace $horas horas ($($ultimo.Name))"
    }
    else {
        Bien "Último: $($ultimo.Name) (hace $horas h)"
    }
    if (Test-Path "$RespaldosDir\vps.txt") {
        if (Test-Path "$($ultimo.FullName).subido") {
            Bien 'Subido al VPS'
        }
        else {
            Mal 'El último respaldo todavía no se sube al VPS (¿sin internet?)'
        }
    }
}

Paso 'Red'
$ip = IP-Local
$appUrl = Leer-Env 'APP_URL'
if ($null -eq $ip) {
    Mal 'Esta PC no tiene red'
}
elseif ($appUrl -ne "http://$ip") {
    Mal "La IP cambió: ahora es $ip y el sistema dice $appUrl. Reservá la IP en el router (LEEME.md)."
}
else {
    Bien "Celulares: http://$ip"
}

Write-Host ''
if ($problemas -eq 0) {
    Write-Host '  TODO BIEN' -ForegroundColor Green
}
else {
    Write-Host "  $problemas cosa(s) para revisar" -ForegroundColor Yellow
}
Write-Host ''
exit [int]($problemas -gt 0)
