# ═══════════════════════════════════════════════════════════════════════════
#  PASO 3 de 3 — Deja lista la CAJA: Chrome imprime el ticket directo, sin
#  ventana de impresión, en la impresora térmica, y el sistema abre solo al
#  prender la PC.
#
#  ⚠  Correrlo DENTRO DE LA SESIÓN DE WINDOWS QUE USA LA CAJERA (la impresora
#     predeterminada y el inicio automático son de cada usuario). Si esa
#     cuenta no es administradora, abrir PowerShell como administrador con
#     la clave de un administrador igual sirve para las políticas de Chrome,
#     pero la impresora predeterminada hay que elegirla desde esa cuenta.
#
#  Uso:
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\3-caja.ps1
# ═══════════════════════════════════════════════════════════════════════════

. "$PSScriptRoot\comun.ps1"

Exigir-Administrador

# ── Chrome ──────────────────────────────────────────────────────────────────
Paso 'Google Chrome'
$candidatos = @(
    "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
    "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
    "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
)
$chrome = $candidatos | Where-Object { Test-Path $_ } | Select-Object -First 1
if ($null -eq $chrome) {
    $msi = Get-ChildItem -Path $Descargas -Filter 'GoogleChromeStandaloneEnterprise64.msi' -File -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($null -eq $msi) {
        Falla 'Chrome no está instalado y el kit no trae GoogleChromeStandaloneEnterprise64.msi. Instalalo y volvé a correr este paso.'
    }
    Write-Host '    Instalando Chrome...'
    Ejecutar "$env:SystemRoot\System32\msiexec.exe" @('/i', $msi.FullName, '/qn', '/norestart') 'Instalar Chrome'
    $chrome = $candidatos | Where-Object { Test-Path $_ } | Select-Object -First 1
    if ($null -eq $chrome) {
        Falla 'Se instaló Chrome pero no encuentro chrome.exe.'
    }
}
Ok $chrome

# Políticas de la máquina: al imprimir usa la impresora PREDETERMINADA de
# Windows (la térmica) y sin encabezado/pie (fecha, URL) que gastan papel.
$politicas = 'HKLM:\SOFTWARE\Policies\Google\Chrome'
New-Item -Path $politicas -Force | Out-Null
Set-ItemProperty -Path $politicas -Name 'PrintPreviewUseSystemDefaultPrinter' -Value 1 -Type DWord
Set-ItemProperty -Path $politicas -Name 'PrintHeaderFooter' -Value 0 -Type DWord
Ok 'Imprime en la predeterminada, sin encabezado ni pie'

# ── Impresora del ticket ────────────────────────────────────────────────────
Paso 'Impresora del ticket'
$impresoras = @(Get-CimInstance -ClassName Win32_Printer | Sort-Object Name)
if ($impresoras.Count -eq 0) {
    Falla 'Windows no tiene ninguna impresora. Instalá el driver de la térmica y volvé a correr este paso.'
}
for ($i = 0; $i -lt $impresoras.Count; $i++) {
    $marca = if ($impresoras[$i].Default) { '  (predeterminada ahora)' } else { '' }
    Write-Host ("    [{0}] {1}{2}" -f ($i + 1), $impresoras[$i].Name, $marca)
}
while ($true) {
    $respuesta = (Read-Host '    ¿Cuál es la térmica del ticket? (número)').Trim()
    $numero = 0
    if ([int]::TryParse($respuesta, [ref]$numero) -and $numero -ge 1 -and $numero -le $impresoras.Count) {
        break
    }
    Aviso 'Escribí uno de los números de la lista.'
}
$termica = $impresoras[$numero - 1]
Invoke-CimMethod -InputObject $termica -MethodName SetDefaultPrinter | Out-Null

# Que Windows no cambie la predeterminada a "la última que se usó".
$windowsNt = 'HKCU:\Software\Microsoft\Windows NT\CurrentVersion\Windows'
Set-ItemProperty -Path $windowsNt -Name 'LegacyDefaultPrinterMode' -Value 1 -Type DWord
Ok "Predeterminada: $($termica.Name)"

# ── Accesos directos ────────────────────────────────────────────────────────
Paso 'Accesos directos'
New-Item -ItemType Directory -Path $ChromePerfil -Force | Out-Null
# Un perfil de Chrome aparte para la caja: lo que la dueña haga en su Chrome
# no le cambia nada a la caja, y viceversa.
#   --app             ventana sin barra de direcciones ni pestañas
#   --kiosk-printing  imprime directo, sin la ventana de vista previa
$argumentos = @(
    '--app=http://localhost/punto-de-venta-page',
    '--start-maximized',
    '--kiosk-printing',
    "--user-data-dir=`"$ChromePerfil`"",
    '--no-first-run',
    '--no-default-browser-check',
    '--disable-features=Translate'
) -join ' '

$shell = New-Object -ComObject WScript.Shell
$escritorio = [Environment]::GetFolderPath('Desktop')
$inicio = [Environment]::GetFolderPath('Startup')
foreach ($destino in @("$escritorio\Olympo Caja.lnk", "$inicio\Olympo Caja.lnk")) {
    $acceso = $shell.CreateShortcut($destino)
    $acceso.TargetPath = $chrome
    $acceso.Arguments = $argumentos
    $acceso.WorkingDirectory = Split-Path $chrome
    $acceso.IconLocation = "$chrome,0"
    $acceso.Description = 'Olympo POS - Caja'
    $acceso.Save()
}
Ok "Escritorio y arranque de Windows: 'Olympo Caja'"

Write-Host ''
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' PASO 3 LISTO' -ForegroundColor Green
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' Probalo ya:'
Write-Host '   1. Doble clic en "Olympo Caja" del escritorio.'
Write-Host '   2. Abrí caja, vendé algo, cobrá: el ticket tiene que salir solo.'
Write-Host '   3. Si el cajón no abre al imprimir: DIP switch 6 de la RPT004 en ON'
Write-Host '      (abre el cajón en cada corte de papel). Ver LEEME.md.'
Write-Host '   4. Anulá la venta de prueba.'
Write-Host ''
