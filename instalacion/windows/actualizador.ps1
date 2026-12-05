# ═══════════════════════════════════════════════════════════════════════════
#  Actualizaciones automáticas de Olympo POS (5-dic-2026).
#
#  La tarea "Olympo - Actualizador" lo corre cada 30 minutos y al prender la
#  PC (como SYSTEM). Cada vez:
#    1. Pregunta al VPS cuál es la última versión (ultima.json).
#    2. Si es más nueva que la instalada, revisa la FIRMA y baja el zip sin
#       detener nada. Si la firma o el SHA-256 no cuadran, no instala nada.
#    3. La instala con actualizar.ps1 solo si:
#         · es de noche (9 p. m. a 6 a. m.) o la PC se prendió hace menos de
#           una hora, y
#         · NO hay ningún turno de caja abierto (pos:puede-actualizar).
#       Si algo falla, actualizar.ps1 vuelve solo a la versión anterior.
#
#  Configurarlo (una vez, PowerShell como administrador):
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\actualizador.ps1 -Configurar
#
#  Instalar YA lo que haya (sin turno de caja abierto):
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\actualizador.ps1 -Ahora
#
#  Registro: C:\olympo\logs\actualizador.log
# ═══════════════════════════════════════════════════════════════════════════

param(
    [switch]$Configurar,
    [switch]$Ahora,
    [string]$Url = '',
    [string]$Usuario = '',
    [string]$Clave = ''
)

. "$PSScriptRoot\comun.ps1"

$TareaActualizador = 'Olympo - Actualizador'
$CarpetaDescargas = "$Olympo\actualizaciones"
$LlavePublica = "$KitDir\llave-actualizaciones.txt"
$Firma = "$KitDir\firma.php"
$Log = 'actualizador.log'

# PowerShell 5.1 negocia TLS 1.0 por defecto y el VPS no lo acepta.
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

function Leer-Clave-Opcional([string]$nombre) {
    if (-not (Test-Path $ClavesArchivo)) {
        return ''
    }
    foreach ($linea in Get-Content $ClavesArchivo -Encoding UTF8) {
        if ($linea -like "$nombre=*") {
            return $linea.Substring($nombre.Length + 1)
        }
    }
    return ''
}

function Encabezados([string]$usuario, [string]$clave) {
    # Ojo: "$usuario:$clave" PowerShell lo lee como variable con alcance.
    $credencial = $usuario + ':' + $clave
    return @{ Authorization = 'Basic ' + [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($credencial)) }
}

function Leer-Ultima([string]$url, $encabezados) {
    $respuesta = Invoke-WebRequest -Uri "$url/ultima.json" -Headers $encabezados -UseBasicParsing -TimeoutSec 30
    $ultima = $respuesta.Content | ConvertFrom-Json

    # Nada de lo que llega se usa sin revisar su forma: ni rutas, ni comandos.
    if ("$($ultima.version)" -notmatch '^\d{4}-\d{2}-\d{2}_\d{4}$') {
        throw "ultima.json trae una versión inválida: '$($ultima.version)'"
    }
    if ("$($ultima.archivo)" -ne "olympo-pos-$($ultima.version).zip") {
        throw "ultima.json trae un archivo inválido: '$($ultima.archivo)'"
    }
    if ("$($ultima.sha256)" -notmatch '^[0-9a-f]{64}$') {
        throw 'ultima.json trae un SHA-256 inválido'
    }
    if ("$($ultima.firma)" -notmatch '^[A-Za-z0-9+/=]{80,100}$') {
        throw 'ultima.json trae una firma inválida'
    }
    return $ultima
}

function Version-Instalada {
    if (Test-Path "$AppDir\VERSION") {
        return (Get-Content "$AppDir\VERSION" -Raw).Trim()
    }
    # Instalada desde un kit anterior a las actualizaciones automáticas.
    return '0000-00-00_0000'
}

function Firma-Valida($ultima) {
    if (-not (Test-Path $LlavePublica)) {
        throw "Falta ${LlavePublica}. Sin la llave pública no se instala nada."
    }
    $antes = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & $PhpExe $Firma verificar $LlavePublica $ultima.version $ultima.sha256 $ultima.firma 2>&1 | Out-Null
        return ($LASTEXITCODE -eq 0)
    }
    finally {
        $ErrorActionPreference = $antes
    }
}

function Sha256([string]$archivo) {
    return (Get-FileHash -Path $archivo -Algorithm SHA256).Hash.ToLowerInvariant()
}

function Puede-Actualizar {
    $antes = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    Push-Location $AppDir
    try {
        $salida = & $PhpExe artisan pos:puede-actualizar --no-interaction 2>&1
        return @{ Puede = ($LASTEXITCODE -eq 0); Motivo = ("$salida").Trim() }
    }
    finally {
        Pop-Location
        $ErrorActionPreference = $antes
    }
}

# Lo que lee la página Sistema → Actualización del panel (5-dic-2026).
function Escribir-Estado([string]$disponible, [bool]$lista, [string]$mensaje) {
    New-Item -ItemType Directory -Path $CarpetaDescargas -Force | Out-Null
    $estado = [ordered]@{
        revisado   = (Get-Date -Format 'dd/MM/yyyy HH:mm')
        disponible = $disponible
        lista      = $lista
        mensaje    = $mensaje
    }
    $estado | ConvertTo-Json | Set-Content -Path "$CarpetaDescargas\estado.json" -Encoding UTF8
}

# ── Configurar (una vez) ────────────────────────────────────────────────────
if ($Configurar) {
    Exigir-Administrador

    Paso 'Actualizaciones automáticas'
    if ($Url -eq '') {
        $Url = (Read-Host '    Dirección (Enter = https://actualizaciones.olympohn.com)').Trim()
        if ($Url -eq '') {
            $Url = 'https://actualizaciones.olympohn.com'
        }
    }
    $Url = $Url.TrimEnd('/')
    if ($Url -notmatch '^https://') {
        Falla 'La dirección tiene que empezar con https://'
    }
    if ($Usuario -eq '') {
        $Usuario = (Read-Host '    Usuario de esta tienda').Trim()
    }
    if ($Clave -eq '') {
        $segura = Read-Host '    Clave' -AsSecureString
        $Clave = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($segura))
    }
    if ($Usuario -eq '' -or $Clave -eq '') {
        Falla 'Faltan el usuario o la clave.'
    }
    if (-not (Test-Path $LlavePublica)) {
        Falla "Falta $LlavePublica. Copiá el kit nuevo (empaquetado después de publicar.sh --llave)."
    }

    Paso 'Probando la conexión'
    $ultima = $null
    try {
        $ultima = Leer-Ultima $Url (Encabezados $Usuario $Clave)
    }
    catch {
        $codigo = $null
        if ($null -ne $_.Exception.Response) {
            $codigo = [int]$_.Exception.Response.StatusCode
        }
        if ($codigo -eq 404) {
            Aviso 'Conecta, pero todavía no hay ninguna versión publicada.'
        }
        elseif ($codigo -eq 401) {
            Falla 'Usuario o clave incorrectos.'
        }
        else {
            Falla "No pude conectar con $Url ($($_.Exception.Message))."
        }
    }
    if ($null -ne $ultima) {
        if (-not (Firma-Valida $ultima)) {
            Falla "La versión publicada ($($ultima.version)) NO tiene una firma válida para la llave de este kit."
        }
        Ok "Conecta. Última versión publicada: $($ultima.version) (firma válida). Instalada: $(Version-Instalada)"
    }

    Guardar-Clave 'ACTUALIZACIONES_URL' $Url
    Guardar-Clave 'ACTUALIZACIONES_USUARIO' $Usuario
    Guardar-Clave 'ACTUALIZACIONES_CLAVE' $Clave
    Ok "Guardado en $ClavesArchivo"

    Paso "Tarea $TareaActualizador"
    $powershell = "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe"
    $accion = New-ScheduledTaskAction -Execute $powershell -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$KitDir\actualizador.ps1`"" -WorkingDirectory $KitDir
    $alPrender = New-ScheduledTaskTrigger -AtStartup
    # Dos minutos después de prender: que la red y PostgreSQL ya estén arriba.
    $alPrender.Delay = 'PT2M'
    $cadaMedia = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 30)
    $quien = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $ajustes = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
        -ExecutionTimeLimit (New-TimeSpan -Minutes 40)
    Register-ScheduledTask -TaskName $TareaActualizador -Action $accion -Trigger @($alPrender, $cadaMedia) -Principal $quien -Settings $ajustes -Force | Out-Null
    Ok 'Revisa cada 30 minutos y al prender la PC'

    # Con el inicio rápido de Windows, "Apagar" no apaga de verdad: al prender
    # no corre lo de "al prender" y la PC cree que lleva días encendida.
    $energia = 'HKLM:\SYSTEM\CurrentControlSet\Control\Session Manager\Power'
    Set-ItemProperty -Path $energia -Name 'HiberbootEnabled' -Value 0 -Type DWord
    Ok 'Inicio rápido de Windows apagado (apagar = apagar)'

    Write-Host ''
    Write-Host ' Las versiones nuevas se instalan solas de noche (9 p. m. a 6 a. m.)' -ForegroundColor Green
    Write-Host ' o al prender la PC, nunca con un turno de caja abierto.' -ForegroundColor Green
    Write-Host " Registro: $LogsDir\$Log"
    Write-Host ''
    return
}

# ── Revisión (la tarea programada) ──────────────────────────────────────────
if (Test-Path "$Olympo\actualizando.txt") {
    return
}

# "Instalar ahora" desde el panel (5-dic-2026): la app deja este aviso y
# lanza esta tarea. Vale como -Ahora: no espera la noche, pero el turno de
# caja abierto se revisa igual.
$avisoDelPanel = "$CarpetaDescargas\instalar-ahora.txt"
if (Test-Path $avisoDelPanel) {
    Remove-Item $avisoDelPanel -Force -ErrorAction SilentlyContinue
    $Ahora = $true
}

$url = Leer-Clave-Opcional 'ACTUALIZACIONES_URL'
$usuario = Leer-Clave-Opcional 'ACTUALIZACIONES_USUARIO'
$clave = Leer-Clave-Opcional 'ACTUALIZACIONES_CLAVE'
if ($url -eq '' -or $usuario -eq '' -or $clave -eq '') {
    if ($Ahora) {
        Falla 'Las actualizaciones no están configuradas. Corré actualizador.ps1 -Configurar.'
    }
    return
}

try {
    $ultima = Leer-Ultima $url (Encabezados $usuario $clave)
}
catch {
    # Sin internet o sin versión publicada: se reintenta en 30 minutos.
    Escribir-Estado '' $false 'Sin conexión con el servidor de actualizaciones'
    if ($Ahora) {
        Aviso "No pude leer la última versión: $($_.Exception.Message)"
    }
    return
}

$instalada = Version-Instalada
if ([string]::CompareOrdinal($ultima.version, $instalada) -le 0) {
    Escribir-Estado $ultima.version $false 'Está al día'
    if ($Ahora) {
        Ok "Ya está al día ($instalada)."
    }
    return
}

if (-not (Firma-Valida $ultima)) {
    Escribir-Log $Log "ALERTA $($ultima.version): la firma NO es válida. No se baja ni se instala."
    Escribir-Estado '' $false 'La versión publicada NO tiene una firma válida: no se instala'
    if ($Ahora) {
        Falla "La versión $($ultima.version) no tiene una firma válida. No se instala."
    }
    return
}

# ── Bajar (sin detener nada) ────────────────────────────────────────────────
New-Item -ItemType Directory -Path $CarpetaDescargas -Force | Out-Null
$zip = "$CarpetaDescargas\$($ultima.archivo)"
if (-not ((Test-Path $zip) -and (Sha256 $zip) -eq $ultima.sha256)) {
    Escribir-Log $Log "Bajando $($ultima.version)"
    if ($Ahora) {
        Paso "Bajando $($ultima.archivo)"
    }
    try {
        Invoke-WebRequest -Uri "$url/$($ultima.archivo)" -Headers (Encabezados $usuario $clave) -UseBasicParsing -TimeoutSec 900 -OutFile "$zip.parcial"
    }
    catch {
        Remove-Item "$zip.parcial" -Force -ErrorAction SilentlyContinue
        Escribir-Log $Log "No se pudo bajar $($ultima.version): $($_.Exception.Message)"
        if ($Ahora) {
            Falla "No se pudo bajar: $($_.Exception.Message)"
        }
        return
    }
    if ((Sha256 "$zip.parcial") -ne $ultima.sha256) {
        Remove-Item "$zip.parcial" -Force
        Escribir-Log $Log "ALERTA $($ultima.version): el zip bajado no cuadra con su SHA-256 firmado. Se borró."
        if ($Ahora) {
            Falla 'El zip bajado no cuadra con su firma. No se instala.'
        }
        return
    }
    Move-Item "$zip.parcial" $zip -Force
    Escribir-Log $Log "Lista para instalar: $($ultima.version) (firma y SHA-256 verificados)"
}
Escribir-Estado $ultima.version $true 'Lista para instalar (firma verificada)'

# ── ¿Instalar ahora? ────────────────────────────────────────────────────────
# Una versión que ya falló (y volvió sola a la anterior) no se reintenta cada
# 30 minutos: espera a que Mauricio publique otra, o a un -Ahora a mano.
$marcaDeFallo = "$CarpetaDescargas\fallo-$($ultima.version).txt"
if ((Test-Path $marcaDeFallo) -and -not $Ahora) {
    return
}

$hora = (Get-Date).Hour
$prendidaHace = ((Get-Date) - (Get-CimInstance -ClassName Win32_OperatingSystem).LastBootUpTime).TotalMinutes
$esHora = ($hora -ge 21) -or ($hora -lt 6) -or ($prendidaHace -lt 60)
if (-not ($Ahora -or $esHora)) {
    return
}

$turnos = Puede-Actualizar
if (-not $turnos.Puede) {
    Escribir-Estado $ultima.version $true 'Lista: se instala cuando no haya turno de caja abierto'
    Escribir-Log $Log "Espera para instalar $($ultima.version): $($turnos.Motivo)"
    if ($Ahora) {
        Aviso "No se instala ahora: $($turnos.Motivo)"
    }
    return
}

Escribir-Log $Log "Instalando $($ultima.version) (estaba $instalada)"
$codigo = 1
try {
    & "$KitDir\actualizar.ps1" -Zip $zip -Desatendido
    $codigo = $LASTEXITCODE
}
catch {
    # Lo que falla ANTES de detener el sistema (el respaldo, el zip) sale
    # por aquí: la tienda sigue con la versión de antes, funcionando.
    Escribir-Log $Log "No se empezó a instalar $($ultima.version): $($_.Exception.Message)"
}

if ($codigo -eq 0 -and (Version-Instalada) -eq $ultima.version) {
    Escribir-Estado $ultima.version $false 'Instalada'
    Escribir-Log $Log "OK instalada $($ultima.version)"
    Remove-Item $marcaDeFallo -Force -ErrorAction SilentlyContinue
    # Solo se guarda la instalada: las viejas ocupan disco sin servir.
    Get-ChildItem $CarpetaDescargas -Filter 'olympo-pos-*.zip' -File |
        Where-Object { $_.Name -ne $ultima.archivo } |
        Remove-Item -Force -ErrorAction SilentlyContinue
}
else {
    Escribir-Estado $ultima.version $false "Falló la instalación de esa versión: sigue la anterior, funcionando"
    Set-Content -Path $marcaDeFallo -Value "Falló el $(Get-Date) (código $codigo). Ver $LogsDir\actualizaciones.log" -Encoding UTF8
    Escribir-Log $Log "FALLO instalando $($ultima.version) (código $codigo). No se reintenta solo. Ver actualizaciones.log."
}
