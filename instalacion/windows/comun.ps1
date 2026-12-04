# ═══════════════════════════════════════════════════════════════════════════
#  Olympo POS — servidor local de la tienda en Windows (3-dic-2026)
#  Rutas y funciones que comparten todos los scripts del kit.
#
#  Cada script lo carga con:   . "$PSScriptRoot\comun.ps1"
#
#  Escrito para Windows PowerShell 5.1 (el que trae Windows 10/11): nada de
#  `??`, `?:` ni `&&`. El archivo va en UTF-8 CON BOM: sin BOM, PowerShell 5.1
#  lo lee como Windows-1252 y las tildes salen como "Ã©".
# ═══════════════════════════════════════════════════════════════════════════

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'   # Invoke-WebRequest y Expand-Archive van 10x más rápido sin la barra

# ── Dónde vive todo ─────────────────────────────────────────────────────────
$Olympo          = 'C:\olympo'
$PhpDir          = "$Olympo\php"
$PhpExe          = "$PhpDir\php.exe"
$ApacheDir       = "$Olympo\apache"
$HttpdExe        = "$ApacheDir\bin\httpd.exe"
$AppDir          = "$Olympo\app"
$KitDir          = "$Olympo\kit"
$RespaldosDir    = "$Olympo\respaldos"
$LogsDir         = "$Olympo\logs"
$HerramientasDir = "$Olympo\herramientas"
$ChromePerfil    = "$Olympo\chrome-caja"
$ClavesArchivo   = "$Olympo\claves.txt"

$PgDir           = Join-Path $env:ProgramFiles 'PostgreSQL\18'
$PgBin           = "$PgDir\bin"
$PgServicio      = 'postgresql-x64-18'
$PgPuerto        = 5432
$DbNombre        = 'olympo_pos'
$DbUsuario       = 'olympo'

$ApacheServicio  = 'OlympoApache'
$ColaServicio    = 'OlympoCola'
$NubeServicio    = 'OlympoNube'
$Publicacion     = 'olympo_nube'

# Tablas que NO viajan a la copia de la nube (4-dic-2026): son de la máquina,
# no del negocio. `migrations` sobre todo: si viajara, el VPS creería que ya
# corrió migraciones que nunca corrió.
$TablasQueNoViajan = @('migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens')

$TareaProgramador = 'Olympo - Programador'
$TareaRespaldo    = 'Olympo - Respaldo'
$TareaVigilante   = 'Olympo - Vigilante'

# Los instaladores que el kit trae en la memoria USB (los baja empaquetar.sh en la Mac).
$Descargas = Join-Path $PSScriptRoot 'descargas'

# ── Mensajes ────────────────────────────────────────────────────────────────
function Paso([string]$texto) {
    Write-Host ''
    Write-Host "==> $texto" -ForegroundColor Cyan
}

function Ok([string]$texto) {
    Write-Host "    OK  $texto" -ForegroundColor Green
}

function Aviso([string]$texto) {
    Write-Host "    !!  $texto" -ForegroundColor Yellow
}

function Falla([string]$texto) {
    Write-Host ''
    Write-Host "XX  $texto" -ForegroundColor Red
    Write-Host ''
    throw $texto
}

function Escribir-Log([string]$archivo, [string]$texto) {
    if (-not (Test-Path $LogsDir)) {
        New-Item -ItemType Directory -Path $LogsDir -Force | Out-Null
    }
    $linea = '{0}  {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $texto
    Add-Content -Path (Join-Path $LogsDir $archivo) -Value $linea -Encoding UTF8
}

# ── Comprobaciones ──────────────────────────────────────────────────────────
function Exigir-Administrador {
    $yo = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
    if (-not $yo.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        Falla 'Abrí PowerShell como ADMINISTRADOR (clic derecho > Ejecutar como administrador) y volvé a correr el script.'
    }
}

function Buscar-Descarga([string]$patron, [string]$queEs) {
    $archivo = Get-ChildItem -Path $Descargas -Filter $patron -File -ErrorAction SilentlyContinue |
        Sort-Object Name -Descending |
        Select-Object -First 1

    if ($null -eq $archivo) {
        Falla "Falta $queEs en $Descargas (busco '$patron'). Copiá la carpeta 'descargas' completa del kit."
    }

    return $archivo.FullName
}

# ── Programas externos ──────────────────────────────────────────────────────
# PowerShell 5.1 con ErrorActionPreference=Stop convierte en error cualquier
# línea que un .exe escriba en stderr (psql escribe ahí sus NOTICE, httpd -t
# escribe ahí "Syntax OK"). Por eso los .exe se corren con Continue y se juzga
# solo el código de salida.
function Ejecutar([string]$exe, [string[]]$argumentos, [string]$queEs) {
    $antes = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & $exe @argumentos
        $codigo = $LASTEXITCODE
    }
    finally {
        $ErrorActionPreference = $antes
    }

    if ($codigo -ne 0) {
        Falla "$queEs terminó con error (código $codigo)."
    }
}

function Artisan([string[]]$argumentos) {
    Push-Location $AppDir
    try {
        Ejecutar $PhpExe (@('artisan') + $argumentos + @('--no-interaction')) ("php artisan " + ($argumentos -join ' '))
    }
    finally {
        Pop-Location
    }
}

function Psql([string]$sql, [string]$base = 'postgres') {
    $env:PGPASSWORD = Leer-Clave 'POSTGRES_PASSWORD'
    try {
        Ejecutar "$PgBin\psql.exe" @('-h', '127.0.0.1', '-p', "$PgPuerto", '-U', 'postgres', '-d', $base, '-v', 'ON_ERROR_STOP=1', '-q', '-c', $sql) 'psql'
    }
    finally {
        Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
    }
}

function Psql-Valor([string]$sql, [string]$base = 'postgres') {
    $env:PGPASSWORD = Leer-Clave 'POSTGRES_PASSWORD'
    $antes = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $valor = & "$PgBin\psql.exe" -h 127.0.0.1 -p $PgPuerto -U postgres -d $base -t -A -c $sql
        return ("$valor").Trim()
    }
    finally {
        $ErrorActionPreference = $antes
        Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
    }
}

function Extraer-Zip([string]$zip, [string]$destino) {
    New-Item -ItemType Directory -Path $destino -Force | Out-Null

    # tar.exe (bsdtar) viene con Windows 10 1803+ y descomprime zip ~10x más
    # rápido que Expand-Archive, que con las ~15 mil piezas de vendor tarda.
    $tar = Join-Path $env:SystemRoot 'System32\tar.exe'
    if (Test-Path $tar) {
        Ejecutar $tar @('-xf', $zip, '-C', $destino) "Descomprimir $(Split-Path $zip -Leaf)"
    }
    else {
        Expand-Archive -Path $zip -DestinationPath $destino -Force
    }
}

# ── Claves (se generan aquí, nunca se escriben a mano) ─────────────────────
function Clave-Aleatoria([int]$largo = 24) {
    # Sin caracteres que confundan al dictarla por teléfono (0/O, 1/l/I) ni
    # que haya que escapar en el .env o en SQL.
    $letras = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'
    $bytes = New-Object byte[] $largo
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    return -join ($bytes | ForEach-Object { $letras[$_ % $letras.Length] })
}

function Proteger-Archivo([string]$ruta) {
    # Solo SYSTEM (S-1-5-18) y Administradores (S-1-5-32-544). Por SID y no por
    # nombre: en un Windows en español el grupo se llama "Administradores".
    Ejecutar "$env:SystemRoot\System32\icacls.exe" @($ruta, '/inheritance:r', '/grant:r', '*S-1-5-18:F', '*S-1-5-32-544:F') "Proteger $ruta" | Out-Null
}

function Leer-Clave([string]$nombre) {
    if (-not (Test-Path $ClavesArchivo)) {
        Falla "No existe $ClavesArchivo. ¿Corriste 1-preparar.ps1?"
    }
    foreach ($linea in Get-Content $ClavesArchivo -Encoding UTF8) {
        if ($linea -like "$nombre=*") {
            return $linea.Substring($nombre.Length + 1)
        }
    }
    Falla "No encuentro la clave $nombre en $ClavesArchivo."
}

function Guardar-Clave([string]$nombre, [string]$valor) {
    $lineas = @()
    if (Test-Path $ClavesArchivo) {
        $lineas = @(Get-Content $ClavesArchivo -Encoding UTF8 | Where-Object { $_ -notlike "$nombre=*" })
    }
    $lineas += "$nombre=$valor"
    Set-Content -Path $ClavesArchivo -Value $lineas -Encoding UTF8
    Proteger-Archivo $ClavesArchivo
}

# ── Red y servicios ─────────────────────────────────────────────────────────
function IP-Local {
    # La IPv4 de la tarjeta que tiene puerta de enlace (la de la red de la tienda).
    $config = Get-NetIPConfiguration |
        Where-Object { $null -ne $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' } |
        Select-Object -First 1

    if ($null -eq $config) {
        return $null
    }

    return ($config.IPv4Address | Select-Object -First 1).IPAddress
}

function Esperar-Http([string]$url, [int]$segundos = 60) {
    $limite = (Get-Date).AddSeconds($segundos)
    while ((Get-Date) -lt $limite) {
        try {
            $respuesta = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 10
            if ($respuesta.StatusCode -eq 200) {
                return $true
            }
        }
        catch {
            Start-Sleep -Seconds 2
        }
    }
    return $false
}

function Servicio-Existe([string]$nombre) {
    return $null -ne (Get-Service -Name $nombre -ErrorAction SilentlyContinue)
}

function Leer-Env([string]$clave) {
    $archivo = "$AppDir\.env"
    if (-not (Test-Path $archivo)) {
        return $null
    }
    foreach ($linea in Get-Content $archivo -Encoding UTF8) {
        if ($linea -like "$clave=*") {
            return $linea.Substring($clave.Length + 1).Trim('"')
        }
    }
    return $null
}

# ── El VPS (respaldos y copia en la nube) ───────────────────────────────────
# C:\olympo\respaldos\vps.txt:
#     HOST=vps.ejemplo.com
#     PUERTO=22
#     USUARIO=tienda-cololaca
#     CARPETA=/home/tienda-cololaca/respaldos
#     PUERTO_TUNEL=15432
function Leer-Vps {
    $archivo = "$RespaldosDir\vps.txt"
    if (-not (Test-Path $archivo)) {
        return $null
    }
    $vps = @{ PUERTO = '22'; PUERTO_TUNEL = '15432' }
    foreach ($linea in Get-Content $archivo -Encoding UTF8) {
        if ($linea -match '^\s*([A-Z_]+)\s*=\s*(.+?)\s*$') {
            $vps[$Matches[1]] = $Matches[2]
        }
    }
    return $vps
}
