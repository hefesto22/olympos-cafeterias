<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\MovimientoInventario;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use Illuminate\Support\Facades\DB;

/**
 * El costo de un producto, cambiado a mano (15-dic-2026): desde la ventana
 * «Actualizar» de Existencias.
 *
 * Cambia dos cosas en la misma transacción: lo que vale lo que hay (por el
 * kardex, con un movimiento `costo`) y el costo digitado de la variante, que
 * es el que se usa mientras no haya existencia. El costo va SIN ISV, como se
 * guarda siempre (CostoConIsv lo convierte antes de llegar acá).
 */
final class CambiarCostoService
{
    public function __construct(
        private readonly KardexService $kardex,
    ) {}

    public function cambiar(Tienda $tienda, Variante $variante, string $costo, User $usuario, string $motivo): ?MovimientoInventario
    {
        return DB::transaction(function () use ($tienda, $variante, $costo, $usuario, $motivo): ?MovimientoInventario {
            $base = $variante->varianteDeExistencia();
            $antes = Dinero::redondear((string) $base->costo, 4);

            $movimiento = $this->kardex->cambiarCosto($tienda, $base, $costo, DiaDeCaja::hoy(), $usuario, $motivo);

            if ($movimiento === null) {
                return null;
            }

            $base->update(['costo' => Dinero::redondear($costo, 4)]);

            activity('costos')
                ->performedOn($base)
                ->causedBy($usuario)
                ->event('updated')
                ->withChanges(['attributes' => ['costo' => Dinero::redondear($costo, 4)], 'old' => ['costo' => $antes]])
                ->withProperties(['motivo' => $motivo])
                ->log('Costo cambiado');

            return $movimiento;
        });
    }
}
