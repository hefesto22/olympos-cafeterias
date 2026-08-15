<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CajaSesion;
use App\Services\Caja\ArmarCorteService;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Corte de caja imprimible (§8.4).
 *
 * Solo de turnos CERRADOS. Un turno abierto no tiene arqueo: imprimir uno a
 * media mañana daría un papel con "Contado 0.00" que después nadie sabe
 * interpretar — y peor, adelantaría el esperado, que es justo lo que el
 * cierre a ciegas evita mostrar antes de contar.
 */
class CorteDeCajaController extends Controller
{
    public function __construct(private readonly ArmarCorteService $armador) {}

    public function mostrar(CajaSesion $sesion): View
    {
        if ($sesion->estaAbierta()) {
            throw new NotFoundHttpException;
        }

        return view('documentos.corte', $this->armador->paraSesion($sesion));
    }
}
