# ═══════════════════════════════════════════════════════════════════════════
#  PASO 2 de 3 — Instala Olympo POS en C:\olympo\app y lo deja corriendo.
#
#  Pregunta los datos de la tienda y del primer usuario, arma el .env, crea
#  las tablas, siembra el perfil de abarrotería, crea los usuarios de prueba
#  si se piden (usuarios-prueba.ps1) y deja programado:
#    · OlympoCola        → servicio que procesa los trabajos en segundo plano
#    · Olympo - Programador → cada minuto (php artisan schedule:run)
#    · Olympo - Respaldo    → 1:00 p. m. y 7:30 p. m. (y al prender, si no corrió)
#    · Olympo - Vigilante   → cada 5 minutos levanta lo que se haya caído
#
#  Uso (PowerShell como administrador, dentro de la carpeta del kit):
#      powershell -ExecutionPolicy Bypass -File .\2-instalar-sistema.ps1
# ═══════════════════════════════════════════════════════════════════════════

. "$PSScriptRoot\comun.ps1"

Exigir-Administrador

Paso 'Revisando el paso 1'
foreach ($servicio in @($PgServicio, $ApacheServicio)) {
    if (-not (Servicio-Existe $servicio)) {
        Falla "No existe el servicio $servicio. Corré primero 1-preparar.ps1."
    }
}
if (-not (Test-Path $PhpExe)) {
    Falla "No está PHP en $PhpDir. Corré primero 1-preparar.ps1."
}
if (Test-Path "$AppDir\artisan") {
    Falla "El sistema ya está instalado en $AppDir. Para poner una versión nueva usá actualizar.ps1."
}
$zip = Get-ChildItem -Path $PSScriptRoot -Filter 'olympo-pos-*.zip' -File | Sort-Object Name -Descending | Select-Object -First 1
if ($null -eq $zip) {
    Falla "No encuentro olympo-pos-*.zip en $PSScriptRoot (lo arma empaquetar.sh en la Mac)."
}
Ok "Versión a instalar: $($zip.Name)"

# ── Datos ───────────────────────────────────────────────────────────────────
Paso 'Datos de la tienda (Enter para dejar en blanco lo opcional)'

function Preguntar([string]$texto, [bool]$obligatorio = $false) {
    while ($true) {
        $valor = (Read-Host "    $texto").Trim()
        if ($valor -ne '' -or -not $obligatorio) {
            return $valor
        }
        Aviso 'Este dato es obligatorio.'
    }
}

# Valor del .env: entre comillas (escapando \ y "), o null si quedó en blanco.
function Valor-Env([string]$valor) {
    if ($valor -eq '') {
        return 'null'
    }
    return '"' + $valor.Replace('\', '\\').Replace('"', '\"') + '"'
}

$tiendaNombre    = Preguntar 'Nombre de la tienda (como sale en el ticket)' $true
$tiendaRtn       = (Preguntar 'RTN de la tienda (14 dígitos, opcional)') -replace '\D', ''
$tiendaTelefono  = Preguntar 'Teléfono (opcional)'
$tiendaDireccion = Preguntar 'Dirección (opcional)'

if ($tiendaRtn -ne '' -and $tiendaRtn.Length -ne 14) {
    Aviso "El RTN tiene $($tiendaRtn.Length) dígitos, no 14. Se guarda igual; corregilo después en Configuración > Tiendas."
}

Write-Host ''
Write-Host '    Primer usuario (administrador del sistema; los de la dueña y la cajera se crean después en el panel)'
$adminNombre = Preguntar 'Nombre' $true
$adminCorreo = Preguntar 'Correo (es el usuario para entrar)' $true
while ($true) {
    $clave1 = Read-Host '    Contraseña (mínimo 8)' -AsSecureString
    $clave2 = Read-Host '    Repetila' -AsSecureString
    $plano1 = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($clave1))
    $plano2 = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($clave2))
    if ($plano1 -ne $plano2) {
        Aviso 'No coinciden.'
    }
    elseif ($plano1.Length -lt 8) {
        Aviso 'Muy corta.'
    }
    else {
        $adminClave = $plano1
        break
    }
}

Write-Host ''
Write-Host '    Actualizaciones automáticas (usuario y clave de esta tienda en el VPS)'
$actualizacionesUsuario = Preguntar 'Usuario (Enter = configurarlas después)'
$actualizacionesClave = ''
if ($actualizacionesUsuario -ne '') {
    $segura = Read-Host '    Clave' -AsSecureString
    $actualizacionesClave = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($segura))
}

Write-Host ''
$respuesta = (Read-Host '    ¿Crear usuarios de prueba (1 administrador y 2 cajeros)? [s/N]').Trim().ToLower()
$conUsuariosDePrueba = ($respuesta -eq 's' -or $respuesta -eq 'si' -or $respuesta -eq 'sí')

$ip = IP-Local
if ($null -eq $ip) {
    $ip = Preguntar 'No encontré la IP de la red. ¿Cuál es? (ej. 192.168.1.50)' $true
}
Ok "IP de la red: $ip"

# ── Archivos ────────────────────────────────────────────────────────────────
Paso "Descomprimiendo en $AppDir (1 a 3 minutos)"
Extraer-Zip $zip.FullName $AppDir
if (-not (Test-Path "$AppDir\artisan")) {
    Falla "El zip no trae el sistema en la raíz (no aparece $AppDir\artisan)."
}
Ok 'Listo'

Paso 'Armando el .env'
$contenidoEnv = Get-Content "$PSScriptRoot\env.tienda.plantilla" -Raw -Encoding UTF8
$contenidoEnv = $contenidoEnv.Replace('{{IP}}', $ip)
$contenidoEnv = $contenidoEnv.Replace('{{DB_PASSWORD}}', (Leer-Clave 'DB_PASSWORD'))
$contenidoEnv = $contenidoEnv.Replace('{{ADMIN_EMAIL}}', (Valor-Env $adminCorreo))
$contenidoEnv = $contenidoEnv.Replace('{{ADMIN_PASSWORD}}', (Valor-Env $adminClave))
$contenidoEnv = $contenidoEnv.Replace('{{ADMIN_NAME}}', (Valor-Env $adminNombre))
$contenidoEnv = $contenidoEnv.Replace('{{TIENDA_NOMBRE}}', (Valor-Env $tiendaNombre))
$contenidoEnv = $contenidoEnv.Replace('{{TIENDA_RTN}}', (Valor-Env $tiendaRtn))
$contenidoEnv = $contenidoEnv.Replace('{{TIENDA_TELEFONO}}', (Valor-Env $tiendaTelefono))
$contenidoEnv = $contenidoEnv.Replace('{{TIENDA_DIRECCION}}', (Valor-Env $tiendaDireccion))
# Sin BOM: con BOM, la primera variable del .env no se lee.
[IO.File]::WriteAllText("$AppDir\.env", $contenidoEnv, (New-Object Text.UTF8Encoding($false)))
Proteger-Archivo "$AppDir\.env"
Ok '.env listo (solo lo leen SYSTEM y administradores)'

# ── Base de datos ───────────────────────────────────────────────────────────
Paso 'Creando las tablas y los datos de arranque'
Artisan @('key:generate', '--force')
Artisan @('migrate', '--force')
# RoleSeeder, AdminUserSeeder (genera los permisos de Shield), BrandingSettingSeeder, TiendaSeeder.
Artisan @('db:seed', '--force')
Artisan @('db:seed', '--class=RolesDeCafeteriaSeeder', '--force')
Artisan @('pos:instalar', 'abarroteria')
Ok 'Base lista'

# La contraseña ya está guardada (cifrada) en la base: fuera del .env.
$contenido = Get-Content "$AppDir\.env" -Encoding UTF8 | ForEach-Object {
    if ($_ -like 'ADMIN_PASSWORD=*') { 'ADMIN_PASSWORD=' } else { $_ }
}
[IO.File]::WriteAllLines("$AppDir\.env", [string[]]$contenido, (New-Object Text.UTF8Encoding($false)))

Paso 'Optimizando'
Artisan @('storage:link')
Artisan @('optimize')
Artisan @('filament:optimize')
Ok 'Listo'

Restart-Service $ApacheServicio
if (-not (Esperar-Http 'http://127.0.0.1/up' 60)) {
    Falla "El sistema no responde en http://127.0.0.1/up. Revisá $LogsDir\apache-error.log y $AppDir\storage\logs."
}
Ok 'El sistema responde'

# ── Cola de trabajos ────────────────────────────────────────────────────────
Paso "Servicio $ColaServicio"
Copy-Item "$PSScriptRoot\olympo-cola.xml" "$HerramientasDir\OlympoCola.xml" -Force
if (-not (Servicio-Existe $ColaServicio)) {
    Ejecutar "$HerramientasDir\OlympoCola.exe" @('install') 'Registrar el servicio de la cola'
}
Start-Service $ColaServicio
Ok 'Corriendo'

# ── Tareas programadas ──────────────────────────────────────────────────────
Paso 'Tareas programadas'

function Registrar-Tarea([string]$nombre, [string]$exe, [string]$argumentos, $disparadores, [int]$minutosLimite) {
    $accion = New-ScheduledTaskAction -Execute $exe -Argument $argumentos -WorkingDirectory $AppDir
    $quien = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $ajustes = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
        -ExecutionTimeLimit (New-TimeSpan -Minutes $minutosLimite)
    Register-ScheduledTask -TaskName $nombre -Action $accion -Trigger $disparadores -Principal $quien -Settings $ajustes -Force | Out-Null
    Ok $nombre
}

$powershell = "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe"
$desdeHoy = (Get-Date).Date

Registrar-Tarea $TareaProgramador $PhpExe "`"$AppDir\artisan`" schedule:run" `
    @(New-ScheduledTaskTrigger -Once -At $desdeHoy -RepetitionInterval (New-TimeSpan -Minutes 1)) 10

Registrar-Tarea $TareaRespaldo $powershell "-NoProfile -ExecutionPolicy Bypass -File `"$KitDir\respaldo.ps1`"" `
    @((New-ScheduledTaskTrigger -Daily -At '13:00'), (New-ScheduledTaskTrigger -Daily -At '19:30')) 30

Registrar-Tarea $TareaVigilante $powershell "-NoProfile -ExecutionPolicy Bypass -File `"$KitDir\salud.ps1`" -Reparar -Silencioso" `
    @(New-ScheduledTaskTrigger -Once -At $desdeHoy -RepetitionInterval (New-TimeSpan -Minutes 5)) 5

# ── Primer respaldo ─────────────────────────────────────────────────────────
Paso 'Primer respaldo'
& "$KitDir\respaldo.ps1" -SinSubir

Write-Host ''
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' PASO 2 LISTO — el sistema está corriendo' -ForegroundColor Green
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host " En esta PC:      http://localhost"
Write-Host " Desde celulares: http://$ip   (conectados al Wi-Fi de la tienda)"
Write-Host " Usuario:         $adminCorreo"
Write-Host ''
Write-Host ' Siguiente: en la sesión de Windows de la CAJA, correr 3-caja.ps1'
Write-Host ''

# Actualizaciones automáticas (5-dic-2026). Si falla la conexión, el sistema
# queda instalado igual: se configuran después con actualizador.ps1 -Configurar.
if ($actualizacionesUsuario -ne '') {
    try {
        & "$KitDir\actualizador.ps1" -Configurar -Url 'https://actualizaciones.olympohn.com' -Usuario $actualizacionesUsuario -Clave $actualizacionesClave
    }
    catch {
        Aviso "Actualizaciones sin configurar: $($_.Exception.Message)"
        Aviso 'Después: powershell -ExecutionPolicy Bypass -File C:\olympo\kit\actualizador.ps1 -Configurar'
    }
}

# Al final, para que la clave quede a la vista (5-dic-2026).
if ($conUsuariosDePrueba) {
    & "$PSScriptRoot\usuarios-prueba.ps1"
}
