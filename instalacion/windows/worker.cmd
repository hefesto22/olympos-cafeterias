@echo off
rem ════════════════════════════════════════════════════════════════════════
rem  Olympo POS - cola de trabajos. Lo corre el servicio OlympoCola (WinSW).
rem
rem  queue:work termina solo cada hora (--max-time) para soltar memoria. Al
rem  terminar sale con 1 A PROPOSITO: WinSW solo levanta de nuevo un proceso
rem  que "fallo"; si saliera con 0, el servicio quedaria detenido.
rem
rem  En Windows no hay pcntl: --timeout no corta un trabajo colgado. Por eso
rem  --max-time y el vigilante (salud.ps1 -Reparar) cada 5 minutos.
rem ════════════════════════════════════════════════════════════════════════
cd /d C:\olympo\app
C:\olympo\php\php.exe artisan queue:work database --sleep=3 --tries=3 --max-time=3600 --memory=256
exit /b 1
