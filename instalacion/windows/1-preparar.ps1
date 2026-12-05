# ═══════════════════════════════════════════════════════════════════════════
#  PASO 1 de 3 — Prepara la PC de la caja como servidor de Olympo POS.
#
#  Instala, sin Docker y como SERVICIOS de Windows (arrancan solos al prender
#  la PC y se levantan solos si se caen):
#    · Visual C++ (lo necesitan PHP y Apache)
#    · PostgreSQL 18        → servicio postgresql-x64-18, solo escucha localhost
#    · PHP 8.5              → C:\olympo\php
#    · Apache 2.4           → servicio OlympoApache, puerto 80
#  y deja la PC sin suspenderse, con el puerto 80 abierto SOLO a la red local.
#
#  Se puede correr dos veces: lo que ya está, lo salta.
#
#  Uso (PowerShell como administrador, dentro de la carpeta del kit):
#      powershell -ExecutionPolicy Bypass -File .\1-preparar.ps1
# ═══════════════════════════════════════════════════════════════════════════

. "$PSScriptRoot\comun.ps1"

Exigir-Administrador

Paso 'Revisando las descargas del kit'
$vcRedist   = Buscar-Descarga 'vc_redist.x64.exe' 'Visual C++ (vc_redist.x64.exe)'
$pgSetup    = Buscar-Descarga 'postgresql-18*-windows-x64.exe' 'el instalador de PostgreSQL 18'
$phpZip     = Buscar-Descarga 'php-8.5*-Win32-vs*-x64.zip' 'PHP 8.5 Thread Safe x64 (zip)'
$apacheZip  = Buscar-Descarga 'httpd-2.4*-Win64-VS*.zip' 'Apache 2.4 de Apache Lounge (zip)'
$winsw      = Buscar-Descarga 'WinSW*x64.exe' 'WinSW (WinSW-x64.exe)'
Ok 'Están todas'

Paso 'Que el puerto 80 esté libre'
$ocupado = Get-NetTCPConnection -LocalPort 80 -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
if ($null -ne $ocupado) {
    $proceso = Get-Process -Id $ocupado.OwningProcess -ErrorAction SilentlyContinue
    $nombre = if ($null -ne $proceso) { $proceso.ProcessName } else { "PID $($ocupado.OwningProcess)" }
    if ($nombre -ne 'httpd') {
        Falla "El puerto 80 lo está usando '$nombre'. Hay que quitarlo (IIS, Skype, XAMPP...) antes de seguir."
    }
}
Ok 'Libre (o ya es nuestro Apache)'

Paso 'Carpetas en C:\olympo'
foreach ($carpeta in @($Olympo, $KitDir, $RespaldosDir, $LogsDir, $HerramientasDir)) {
    New-Item -ItemType Directory -Path $carpeta -Force | Out-Null
}
# Una copia del kit queda en la PC: los respaldos, el vigilante y las
# actualizaciones corren desde aquí aunque se saque la memoria USB.
Get-ChildItem -Path $PSScriptRoot -File |
    Where-Object { $_.Extension -in @('.ps1', '.cmd', '.xml', '.plantilla', '.conf', '.md', '.php', '.txt') } |
    Copy-Item -Destination $KitDir -Force
Copy-Item $winsw "$HerramientasDir\OlympoCola.exe" -Force
Ok $Olympo

# ── Visual C++ ──────────────────────────────────────────────────────────────
Paso 'Visual C++ 2015-2026 (x64)'
$vc = Start-Process -FilePath $vcRedist -ArgumentList '/install', '/quiet', '/norestart' -Wait -PassThru
# 0 = instalado · 1638 = ya había uno igual o más nuevo · 3010 = pide reiniciar
if ($vc.ExitCode -notin @(0, 1638, 3010)) {
    Falla "Visual C++ terminó con código $($vc.ExitCode)."
}
Ok "Listo (código $($vc.ExitCode))"

# ── PostgreSQL ──────────────────────────────────────────────────────────────
Paso 'PostgreSQL 18'
if (Servicio-Existe $PgServicio) {
    Ok 'Ya estaba instalado'
}
else {
    $superClave = Clave-Aleatoria
    Guardar-Clave 'POSTGRES_PASSWORD' $superClave

    Write-Host '    Instalando (tarda 2 a 5 minutos, sin ventanas)...'
    $pg = Start-Process -FilePath $pgSetup -Wait -PassThru -ArgumentList @(
        '--mode', 'unattended',
        '--unattendedmodeui', 'none',
        '--superpassword', $superClave,
        '--serverport', "$PgPuerto",
        '--servicename', $PgServicio,
        '--disable-components', 'pgAdmin,stackbuilder',
        '--install_runtimes', '0'
    )
    if ($pg.ExitCode -ne 0) {
        Falla "El instalador de PostgreSQL terminó con código $($pg.ExitCode). Revisá %TEMP%\install-postgresql.log"
    }
    if (-not (Servicio-Existe $PgServicio)) {
        Falla "PostgreSQL se instaló pero no aparece el servicio $PgServicio."
    }
    Ok "Instalado en $PgDir"
}

Set-Service -Name $PgServicio -StartupType Automatic
if ((Get-Service $PgServicio).Status -ne 'Running') {
    Start-Service $PgServicio
}

# Solo desde esta misma PC: el celular entra al sistema por Apache, nunca a la
# base. Con '*' (lo que deja el instalador) la base queda expuesta a la red.
Psql "ALTER SYSTEM SET listen_addresses = 'localhost'"
Restart-Service $PgServicio
Start-Sleep -Seconds 3
Ok 'Escucha solo en localhost'

Paso "Base '$DbNombre' y usuario '$DbUsuario'"
$existeUsuario = Psql-Valor "SELECT 1 FROM pg_roles WHERE rolname = '$DbUsuario'"
if ($existeUsuario -ne '1') {
    $dbClave = Clave-Aleatoria
    Guardar-Clave 'DB_PASSWORD' $dbClave
    Psql "CREATE ROLE $DbUsuario LOGIN PASSWORD '$dbClave'"
    Ok "Usuario $DbUsuario creado"
}
else {
    Ok "Usuario $DbUsuario ya existía"
}

$existeBase = Psql-Valor "SELECT 1 FROM pg_database WHERE datname = '$DbNombre'"
if ($existeBase -ne '1') {
    Psql "CREATE DATABASE $DbNombre OWNER $DbUsuario ENCODING 'UTF8' TEMPLATE template0"
    Ok "Base $DbNombre creada"
}
else {
    Ok "Base $DbNombre ya existía"
}

# ── PHP ─────────────────────────────────────────────────────────────────────
Paso 'PHP 8.5'
if (-not (Test-Path $PhpExe)) {
    Extraer-Zip $phpZip $PhpDir
}

$ini = "$PhpDir\php.ini"
if (-not (Test-Path $ini)) {
    Copy-Item "$PhpDir\php.ini-production" $ini
}

$marca = '; ==== Olympo POS ===='
if (-not (Select-String -Path $ini -Pattern ([regex]::Escape($marca)) -Quiet)) {
    # Al final del php.ini: la última línea de cada ajuste es la que manda.
    # OPcache viene incluido en PHP 8.5 (ya no es una extensión aparte): solo
    # se configura, NO se carga con zend_extension.
    $bloque = @"

$marca
extension_dir = "$($PhpDir -replace '\\', '/')/ext"
extension=curl
extension=fileinfo
extension=gd
extension=intl
extension=mbstring
extension=openssl
extension=pdo_pgsql
extension=pgsql
extension=sodium
extension=zip

date.timezone = America/Tegucigalpa
memory_limit = 512M
max_execution_time = 120
upload_max_filesize = 20M
post_max_size = 25M
expose_php = Off
realpath_cache_size = 4096K
realpath_cache_ttl = 600

opcache.enable = 1
opcache.enable_cli = 0
opcache.memory_consumption = 192
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 1
opcache.revalidate_freq = 60
"@
    Add-Content -Path $ini -Value $bloque -Encoding ASCII
}

# Windows Defender revisa cada archivo que PHP, Apache y PostgreSQL abren:
# excluir sus carpetas hace el sistema y las actualizaciones bastante más
# rápidos (5-dic-2026).
try {
    Add-MpPreference -ExclusionPath $Olympo, $PgDir -ErrorAction Stop
    Add-MpPreference -ExclusionProcess $PhpExe, $HttpdExe, "$PgBin\postgres.exe" -ErrorAction Stop
    Ok 'Defender no revisa las carpetas del sistema'
}
catch {
    Aviso "No pude agregar las exclusiones de Defender: $($_.Exception.Message)"
}

# Lo que la app necesita sí o sí (composer.lock + bcmath para el dinero).
$modulos = & $PhpExe -m
$faltan = @('bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'iconv', 'intl', 'mbstring', 'openssl',
    'pdo_pgsql', 'pgsql', 'session', 'simplexml', 'sodium', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib') |
    Where-Object { $modulos -notcontains $_ }
if ($faltan.Count -gt 0) {
    Falla "A PHP le faltan módulos: $($faltan -join ', '). Revisá $ini"
}
Ok ((& $PhpExe -r 'echo PHP_VERSION;') + ' con todos los módulos')

# Que `php` funcione desde cualquier consola (y que Apache encuentre las DLL
# de PHP después de reiniciar: los servicios leen el PATH al arrancar Windows).
$pathMaquina = [Environment]::GetEnvironmentVariable('Path', 'Machine')
if (($pathMaquina -split ';') -notcontains $PhpDir) {
    [Environment]::SetEnvironmentVariable('Path', "$pathMaquina;$PhpDir", 'Machine')
    $env:Path = "$env:Path;$PhpDir"
    Ok "$PhpDir agregado al PATH"
}

# ── Apache ──────────────────────────────────────────────────────────────────
Paso 'Apache 2.4'
if (-not (Test-Path $HttpdExe)) {
    $temporal = "$Olympo\apache-zip"
    Remove-Item $temporal -Recurse -Force -ErrorAction SilentlyContinue
    Extraer-Zip $apacheZip $temporal
    $raiz = Get-ChildItem $temporal -Directory -Filter 'Apache24' -Recurse | Select-Object -First 1
    if ($null -eq $raiz) {
        Falla 'El zip de Apache no trae la carpeta Apache24.'
    }
    Move-Item $raiz.FullName $ApacheDir
    Remove-Item $temporal -Recurse -Force
}

# PHP carga sus extensiones desde ext\, y esas dependen de DLL que están en la
# raíz de PHP (libpq para Postgres, icu para intl, OpenSSL...). Apache no mira
# ahí: se precargan con LoadFile, en orden de dependencia. Es lo que hace XAMPP.
$dlls = @()
# Las que no existan en esta versión de PHP simplemente no se cargan. Igual,
# tras reiniciar, Apache las encuentra por el PATH: esto es el cinturón.
foreach ($patron in @('libcrypto-*.dll', 'libssl-*.dll', 'libsasl.dll', 'libpq.dll', 'nghttp2.dll', 'libssh2.dll',
        'brotlicommon.dll', 'brotlidec.dll', 'brotlienc.dll', 'libzstd.dll',
        'icudt*.dll', 'icuuc*.dll', 'icuin*.dll', 'icuio*.dll', 'libsodium.dll')) {
    foreach ($dll in Get-ChildItem -Path $PhpDir -Filter $patron -File -ErrorAction SilentlyContinue) {
        $dlls += 'LoadFile "' + ($dll.FullName -replace '\\', '/') + '"'
    }
}

$conf = Get-Content "$PSScriptRoot\httpd.conf.plantilla" -Raw -Encoding UTF8
$conf = $conf.Replace('{{APACHE}}', ($ApacheDir -replace '\\', '/'))
$conf = $conf.Replace('{{PHP}}', ($PhpDir -replace '\\', '/'))
$conf = $conf.Replace('{{APP}}', ($AppDir -replace '\\', '/'))
$conf = $conf.Replace('{{LOGS}}', ($LogsDir -replace '\\', '/'))
$conf = $conf.Replace('{{DLLS}}', ($dlls -join "`r`n"))
# Sin BOM: Apache no lo entiende.
[IO.File]::WriteAllText("$ApacheDir\conf\httpd.conf", $conf, (New-Object Text.UTF8Encoding($false)))

# Mientras la app no está instalada, Apache necesita que exista la carpeta.
New-Item -ItemType Directory -Path "$AppDir\public" -Force | Out-Null

$antes = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
$prueba = (& $HttpdExe -d $ApacheDir -f "$ApacheDir\conf\httpd.conf" -t 2>&1 | ForEach-Object { "$_" }) -join "`n"
$codigo = $LASTEXITCODE
$ErrorActionPreference = $antes
if ($codigo -ne 0) {
    Falla "La configuración de Apache tiene un error:`n$prueba"
}
Ok 'Configuración válida'

if (-not (Servicio-Existe $ApacheServicio)) {
    # -d y -f quedan guardados con el servicio: Apache no adivina que vive en C:\olympo.
    Ejecutar $HttpdExe @('-k', 'install', '-n', $ApacheServicio, '-d', $ApacheDir, '-f', "$ApacheDir\conf\httpd.conf") 'Registrar el servicio de Apache'
}
# Si se cae, Windows lo vuelve a levantar: a los 5 s, 5 s y 30 s.
Ejecutar "$env:SystemRoot\System32\sc.exe" @('failure', $ApacheServicio, 'reset=', '86400', 'actions=', 'restart/5000/restart/5000/restart/30000') 'Recuperación de Apache' | Out-Null
Set-Service -Name $ApacheServicio -StartupType Automatic
Restart-Service $ApacheServicio -ErrorAction SilentlyContinue
if ((Get-Service $ApacheServicio).Status -ne 'Running') {
    Start-Service $ApacheServicio
}
Ok "Servicio $ApacheServicio corriendo"

# ── Red ─────────────────────────────────────────────────────────────────────
Paso 'Firewall: puerto 80 solo para la red de la tienda'
foreach ($perfil in Get-NetConnectionProfile) {
    if ($perfil.NetworkCategory -eq 'Public') {
        Set-NetConnectionProfile -InterfaceIndex $perfil.InterfaceIndex -NetworkCategory Private
        Aviso "La red '$($perfil.Name)' estaba como Pública; quedó como Privada."
    }
}
Get-NetFirewallRule -DisplayName 'Olympo POS (web)' -ErrorAction SilentlyContinue | Remove-NetFirewallRule
New-NetFirewallRule -DisplayName 'Olympo POS (web)' -Direction Inbound -Protocol TCP -LocalPort 80 `
    -Action Allow -Profile Private -RemoteAddress LocalSubnet | Out-Null
Ok 'Celulares y otras PC de la tienda pueden entrar; internet no'

Paso 'Que la PC no se duerma'
# Si se suspende, el celular no llega y el respaldo no corre.
Ejecutar "$env:SystemRoot\System32\powercfg.exe" @('/change', 'standby-timeout-ac', '0') 'powercfg' | Out-Null
Ejecutar "$env:SystemRoot\System32\powercfg.exe" @('/change', 'hibernate-timeout-ac', '0') 'powercfg' | Out-Null
# Windows Update no reinicia solo entre 6 a. m. y 11 p. m.
$wu = 'HKLM:\SOFTWARE\Microsoft\WindowsUpdate\UX\Settings'
New-Item -Path $wu -Force | Out-Null
Set-ItemProperty -Path $wu -Name 'ActiveHoursStart' -Value 6 -Type DWord
Set-ItemProperty -Path $wu -Name 'ActiveHoursEnd' -Value 23 -Type DWord
Ok 'Sin suspensión; Windows Update no reinicia en horario de tienda'

$ip = IP-Local
Write-Host ''
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' PASO 1 LISTO' -ForegroundColor Green
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host " IP de esta PC en la red: $ip"
Write-Host ' (!) Reservá esa IP en el router (o poné IP fija en Windows):'
Write-Host '    si cambia, los celulares dejan de encontrar el sistema.'
Write-Host ''
Write-Host ' Siguiente: REINICIAR la PC y después correr 2-instalar-sistema.ps1'
Write-Host ''
