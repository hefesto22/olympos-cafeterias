# ═══════════════════════════════════════════════════════════════════════════
#  Usuarios para PROBAR la instalación (5-dic-2026): un administrador y dos
#  cajeros, con la misma clave. La clave se genera aquí y queda guardada en
#  C:\olympo\claves.txt (USUARIOS_PRUEBA), que solo leen los administradores.
#
#  Uso (PowerShell como administrador):
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\usuarios-prueba.ps1
#
#  ⚠  Antes de abrir la tienda, desactivarlos:
#      powershell -ExecutionPolicy Bypass -File C:\olympo\kit\usuarios-prueba.ps1 -Desactivar
#
#  Correrlo otra vez no duplica nada: les pone una clave nueva.
# ═══════════════════════════════════════════════════════════════════════════

param(
    [switch]$Desactivar
)

. "$PSScriptRoot\comun.ps1"

Exigir-Administrador

if (-not (Test-Path "$AppDir\artisan")) {
    Falla "No hay sistema instalado en $AppDir. Corré primero 2-instalar-sistema.ps1."
}

if ($Desactivar) {
    Paso 'Desactivando los usuarios de prueba'
    Artisan @('pos:usuarios-prueba', '--desactivar')
    Ok 'Ya no pueden entrar'
    return
}

Paso 'Usuarios de prueba'
$clave = 'prueba-' + (Get-Random -Minimum 100000 -Maximum 1000000)
Guardar-Clave 'USUARIOS_PRUEBA' $clave
Artisan @('pos:usuarios-prueba', "--clave=$clave")

Write-Host ''
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' USUARIOS DE PRUEBA' -ForegroundColor Green
Write-Host '════════════════════════════════════════════════════════════' -ForegroundColor Green
Write-Host ' administrador@prueba.test   Administrador'
Write-Host ' cajero1@prueba.test         Cajera'
Write-Host ' cajero2@prueba.test         Cajera'
Write-Host " Clave de los tres:          $clave   (también en $ClavesArchivo)"
Write-Host ''
Write-Host ' Antes de abrir la tienda: usuarios-prueba.ps1 -Desactivar' -ForegroundColor Yellow
Write-Host ''
