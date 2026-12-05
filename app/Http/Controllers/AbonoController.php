<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AbonoCredito;
use App\Services\Venta\ArmarTicketService;
use App\Support\Permisos;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Recibo de abono a una cuenta de crédito (5-dic-2026). Mismo criterio que el
 * ticket: HTML imprimible en la térmica, detrás de auth. Todo sale del abono
 * congelado (saldo de antes y de después): reimprimir da el mismo papel.
 */
class AbonoController extends Controller
{
    public function mostrar(AbonoCredito $abono): View
    {
        Gate::authorize(Permisos::verCredito());

        $abono->loadMissing(['tienda', 'cliente', 'usuario']);

        $ancho = (int) ($abono->tienda->ancho_ticket ?? 80);

        return view('documentos.abono', [
            'abono'    => $abono,
            'ancho'    => $ancho,
            'columnas' => $ancho === 58 ? 32 : 48,
            'logo'     => ArmarTicketService::logo(),
        ]);
    }
}
