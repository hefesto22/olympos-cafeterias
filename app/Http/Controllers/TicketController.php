<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\EstadoVenta;
use App\Models\Venta;
use App\Services\Venta\ArmarTicketService;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Ticket de venta imprimible (§15).
 *
 * Detrás de `auth`: es un documento de la operación, no algo público. Se abre
 * en una pestaña nueva y se manda a imprimir solo.
 *
 * Reimprimir el mismo ticket da EXACTAMENTE el mismo papel, porque todo sale
 * de los snapshots congelados en `venta_lineas` (§8.4) y no del catálogo.
 */
class TicketController extends Controller
{
    public function __construct(private readonly ArmarTicketService $armador) {}

    public function mostrar(Venta $venta): View
    {
        // Un borrador no tiene número ni cobro: no hay ticket que imprimir.
        if ($venta->estado === EstadoVenta::Borrador) {
            throw new NotFoundHttpException;
        }

        return view('documentos.ticket', $this->armador->paraVenta($venta));
    }
}
