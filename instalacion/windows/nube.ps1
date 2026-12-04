# ═══════════════════════════════════════════════════════════════════════════
#  COPIA EN LA NUBE — lado de la tienda (4-dic-2026)
#
#  "Tienda principal, VPS recibe": la tienda vende con su propia base y el VPS
#  recibe una copia por REPLICACIÓN LÓGICA de PostgreSQL. Cada venta llega al
#  VPS en segundos cuando hay internet; sin internet, PostgreSQL guarda los
#  cambios (hasta 2 GB) y los manda cuando vuelve. La tienda nunca espera.
#
#  Este script deja la tienda lista para publicar:
#    1. wal_level = logical (reinicia PostgreSQL unos segundos)
#    2. un usuario `replicador` que solo puede LEER
#    3. la publicación `olympo_nube` con las tablas del negocio
#    4. el servicio OlympoNube: un túnel SSH hacia el VPS que se levanta solo.
#       El VPS no entra a la tienda: la tienda abre el túnel (sin abrir puertos
#       en el router de la tienda).
#
#  Antes: C:\olympo\respaldos\vps.txt y la llave (LEEME.md, "Copia en la nube").
#
#  Uso (PowerShell como administrador):
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\nube.ps1
#  Después de actualizar el sistema (lo hace actualizar.ps1 solo):
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\nube.ps1 -SoloPublicacion
# ═══════════════════════════════════════════════════════════════════════════

param(
    [switch]$SoloPublicacion
)

. "$PSScriptRoot\comun.ps1"

Exigir-Administrador

# ── La publicación: las tablas del negocio, sin las de la máquina ──────────
function Publicar {
    $fuera = ($TablasQueNoViajan | ForEach-Object { "'$_'" }) -join ', '
    $lista = Psql-Valor "SELECT string_agg(format('%I', tablename), ', ' ORDER BY tablename) FROM pg_tables WHERE schemaname = 'public' AND tablename NOT IN ($fuera)" $DbNombre

    if ($lista -eq '') {
        Falla 'No encontré tablas que publicar. ¿Está instalado el sistema?'
    }

    $existe = Psql-Valor "SELECT 1 FROM pg_publication WHERE pubname = '$Publicacion'" $DbNombre
    if ($existe -eq '1') {
        Psql "ALTER PUBLICATION $Publicacion SET TABLE $lista" $DbNombre
    }
    else {
        Psql "CREATE PUBLICATION $Publicacion FOR TABLE $lista" $DbNombre
    }

    # El replicador lee también las tablas nuevas de cada actualización.
    Psql "GRANT SELECT ON ALL TABLES IN SCHEMA public TO replicador" $DbNombre

    $cuantas = ($lista -split ',').Count
    Ok "Publicación $Publicacion con $cuantas tablas"
}

if ($SoloPublicacion) {
    Paso 'Actualizando la publicación de la copia en la nube'
    Publicar
    return
}

$vps = Leer-Vps
if ($null -eq $vps -or -not $vps.ContainsKey('HOST') -or -not $vps.ContainsKey('USUARIO')) {
    Falla "Falta $RespaldosDir\vps.txt con HOST y USUARIO (LEEME.md, 'Copia en la nube')."
}
$llave = "$RespaldosDir\llave_vps"
if (-not (Test-Path $llave)) {
    Falla "Falta la llave $llave (LEEME.md, 'Respaldo al VPS')."
}

# ── 1. wal_level ────────────────────────────────────────────────────────────
Paso 'PostgreSQL en modo replicación lógica'
$wal = Psql-Valor 'SHOW wal_level'
if ($wal -ne 'logical') {
    Psql "ALTER SYSTEM SET wal_level = 'logical'"
    # Tope para lo que se guarda esperando al VPS: si el VPS pasa semanas
    # sin conectarse, la tienda NO se queda sin disco; la copia se rehace.
    Psql "ALTER SYSTEM SET max_slot_wal_keep_size = '2GB'"
    Aviso 'Reiniciando PostgreSQL (unos segundos sin sistema)...'
    Restart-Service $PgServicio
    Start-Sleep -Seconds 5
    $wal = Psql-Valor 'SHOW wal_level'
    if ($wal -ne 'logical') {
        Falla "wal_level quedó en '$wal'. Revisá el registro de PostgreSQL."
    }
}
Ok 'wal_level = logical'

# ── 2. El replicador ────────────────────────────────────────────────────────
Paso 'Usuario replicador (solo lectura)'
$existe = Psql-Valor "SELECT 1 FROM pg_roles WHERE rolname = 'replicador'"
if ($existe -ne '1') {
    $clave = Clave-Aleatoria
    Guardar-Clave 'REPLICADOR_PASSWORD' $clave
    Psql "CREATE ROLE replicador WITH LOGIN REPLICATION PASSWORD '$clave'"
}
Psql "GRANT CONNECT ON DATABASE $DbNombre TO replicador"
Psql "GRANT USAGE ON SCHEMA public TO replicador" $DbNombre
Psql "ALTER DEFAULT PRIVILEGES FOR ROLE $DbUsuario IN SCHEMA public GRANT SELECT ON TABLES TO replicador" $DbNombre
Ok 'replicador'

# ── 3. La publicación ───────────────────────────────────────────────────────
Paso 'Publicación'
Publicar

# ── 4. El túnel ─────────────────────────────────────────────────────────────
Paso "Servicio $NubeServicio (túnel SSH al VPS)"
$ssh = "$env:SystemRoot\System32\OpenSSH\ssh.exe"
if (-not (Test-Path $ssh)) {
    Falla 'Windows no tiene el cliente OpenSSH (Configuración > Aplicaciones > Características opcionales > Cliente OpenSSH).'
}

$puertoTunel = $vps['PUERTO_TUNEL']
$argumentos = @(
    '-N', '-T',
    '-R', "127.0.0.1:${puertoTunel}:127.0.0.1:$PgPuerto",
    '-p', $vps['PUERTO'],
    '-i', $llave,
    '-o', 'BatchMode=yes',
    '-o', 'ExitOnForwardFailure=yes',
    '-o', 'ServerAliveInterval=30',
    '-o', 'ServerAliveCountMax=3',
    '-o', 'StrictHostKeyChecking=accept-new',
    '-o', "UserKnownHostsFile=$RespaldosDir\known_hosts",
    ('{0}@{1}' -f $vps['USUARIO'], $vps['HOST'])
) -join ' '

$xml = @"
<!-- Olympo POS - túnel SSH a la copia en la nube. Lo genera nube.ps1. -->
<service>
  <id>$NubeServicio</id>
  <name>Olympo POS - Copia en la nube</name>
  <description>Túnel SSH hacia el VPS para la replicación de la base (solo sale; no abre puertos en la tienda).</description>
  <executable>$ssh</executable>
  <arguments>$argumentos</arguments>
  <startmode>Automatic</startmode>
  <depend>$PgServicio</depend>
  <!-- Sin internet ssh se cae: se vuelve a intentar a los 30 s, para siempre. -->
  <onfailure action="restart" delay="30 sec"/>
  <resetfailure>1 hour</resetfailure>
  <logpath>$LogsDir</logpath>
  <log mode="roll-by-size">
    <sizeThreshold>2048</sizeThreshold>
    <keepFiles>3</keepFiles>
  </log>
</service>
"@

if (-not (Test-Path "$HerramientasDir\$NubeServicio.exe")) {
    Copy-Item "$HerramientasDir\OlympoCola.exe" "$HerramientasDir\$NubeServicio.exe"
}
[IO.File]::WriteAllText("$HerramientasDir\$NubeServicio.xml", $xml, (New-Object Text.UTF8Encoding($false)))

if (Servicio-Existe $NubeServicio) {
    Stop-Service $NubeServicio -ErrorAction SilentlyContinue
    Ejecutar "$HerramientasDir\$NubeServicio.exe" @('uninstall') 'Quitar el servicio anterior' | Out-Null
    Start-Sleep -Seconds 2
}
Ejecutar "$HerramientasDir\$NubeServicio.exe" @('install') 'Registrar el servicio del túnel'
Start-Service $NubeServicio
Ok 'Corriendo'

Write-Host ''
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' TIENDA LISTA PARA LA COPIA EN LA NUBE' -ForegroundColor Green
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' Para el VPS (instalacion/nube/espejo.conf):'
Write-Host "   PUERTO_TUNEL=$puertoTunel"
Write-Host "   REPLICADOR_PASSWORD=$(Leer-Clave 'REPLICADOR_PASSWORD')"
Write-Host ''
Write-Host ' Dejá esta PC prendida y con internet mientras se arma el VPS.'
Write-Host ''
