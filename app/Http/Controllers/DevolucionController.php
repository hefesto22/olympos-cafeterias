<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Devolucion;
use Illuminate\View\View;

/**
 * Comprobante de devolución / nota de crédito imprimible (4-dic-2026).
 * Mismo criterio que el ticket: detrás de auth, HTML para la térmica, y todo
 * sale de los snapshots de la devolución y de la venta (§8.4).
 */
class DevolucionController extends Controller
{
    private const COLUMNAS = [58 => 32, 80 => 48];

    public function mostrar(Devolucion $devolucion): View
    {
        $devolucion->loadMissing(['tienda', 'venta', 'usuario', 'lineas']);

        $ancho = (int) ($devolucion->tienda->ancho_ticket ?? 80);

        return view('documentos.devolucion', [
            'devolucion' => $devolucion,
            'venta'      => $devolucion->venta,
            'tienda'     => $devolucion->tienda,
            'ancho'      => $ancho,
            'columnas'   => self::COLUMNAS[$ancho] ?? 48,
        ]);
    }
}
