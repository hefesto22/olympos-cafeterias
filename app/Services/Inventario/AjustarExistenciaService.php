<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\MovimientoInventario;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Support\DiaDeCaja;
use Illuminate\Support\Facades\DB;

/**
 * Conteo físico de un producto: la existencia queda en lo que hay en el
 * estante, con motivo (merma, daño, robo, conteo) y quién lo hizo.
 *
 * Es también lo que resuelve una existencia "por revisar": la venta sin
 * existencia avisó, alguien contó, y la marca se apaga.
 */
final class AjustarExistenciaService
{
    public function __construct(
        private readonly KardexService $kardex,
    ) {}

    public function ajustar(Tienda $tienda, Variante $variante, string $contada, User $usuario, string $motivo): ?MovimientoInventario
    {
        return DB::transaction(function () use ($tienda, $variante, $contada, $usuario, $motivo): ?MovimientoInventario {
            // §7.5: el día real, no el de un turno abierto (14-oct-2026).
            $fecha = DiaDeCaja::hoy();

            return $this->kardex->ajustarA($tienda, $variante, $contada, $fecha, $usuario, $motivo);
        });
    }
}
