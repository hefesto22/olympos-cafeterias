<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Filament v4 toma control de "/" porque el panel está configurado con
| ->path('/') en AdminPanelProvider. NO definir aquí Route::get('/') —
| Filament lo perderá si la ruta web tiene mayor prioridad.
|
| Este archivo queda disponible para rutas custom adicionales (webhooks,
| callbacks OAuth, endpoints públicos puntuales) que NO conflictúen con
| las rutas de Filament.
|
| Las rutas internas del panel (/login, /dashboard, /users, /shield/roles,
| /horizon, etc.) las gestiona Filament automáticamente.
*/

use App\Http\Controllers\AbonoController;
use App\Http\Controllers\CatalogoPublicoController;
use App\Http\Controllers\CorteDeCajaController;
use App\Http\Controllers\DevolucionController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Catálogo público — el menú digital (§8.6 · §9.G)
|--------------------------------------------------------------------------
|
| Es el ÚNICO punto del sistema expuesto a internet abierto y se trata como
| zona hostil (§9.G.1): rutas propias, rate limiting propio y cero sesión.
|
| Convive con el panel de Filament montado en "/" porque estos prefijos
| (/catalogo, /robots.txt) no chocan con ninguna ruta que Filament registre.
|
*/

Route::middleware(['throttle:catalogo'])->group(function (): void {
    Route::get('/catalogo/{tienda:slug}', [CatalogoPublicoController::class, 'menu'])
        ->name('catalogo.menu');
});

Route::get('/robots.txt', [CatalogoPublicoController::class, 'robots'])
    ->name('catalogo.robots');

/*
 * El QR imprimible NO es público: lo genera la dueña desde el panel para
 * pegarlo en la puerta. Va detrás de auth, fuera del grupo con throttle.
 */
Route::middleware('auth')
    ->get('/menu-qr/{tienda:slug}', [CatalogoPublicoController::class, 'qr'])
    ->name('catalogo.qr');

/*
 * Ticket de venta. Detrás de auth: es un documento de la operación.
 * NO es un PDF a propósito — ver el comentario de la vista.
 */
Route::middleware('auth')
    ->get('/ticket/{venta}', [TicketController::class, 'mostrar'])
    ->name('venta.ticket');

/*
 * Corte de caja. Mismo criterio que el ticket: documento de la operación,
 * detrás de auth, HTML imprimible y no PDF.
 */
Route::middleware('auth')
    ->get('/corte-de-caja/{sesion}', [CorteDeCajaController::class, 'mostrar'])
    ->name('caja.corte');

/*
 * Devolución / nota de crédito (4-dic-2026). Mismo criterio que el ticket.
 */
Route::middleware('auth')
    ->get('/devolucion/{devolucion}', [DevolucionController::class, 'mostrar'])
    ->name('venta.devolucion');

/*
 * Recibo de abono a una cuenta de crédito (5-dic-2026). Mismo criterio que
 * el ticket.
 */
Route::middleware('auth')
    ->get('/abono/{abono}', [AbonoController::class, 'mostrar'])
    ->name('credito.abono');
