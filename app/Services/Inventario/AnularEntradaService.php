<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Domain\Exceptions\InventarioException;
use App\Enums\EstadoEntrada;
use App\Enums\TipoMovimiento;
use App\Models\Entrada;
use App\Models\User;
use App\Support\DiaDeCaja;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Anula una entrada registrada por error (§9.D4).
 *
 * No la borra ni la edita: deja motivo y usuario, y saca del inventario lo que
 * la entrada había metido, al costo con que entró. Si esa mercadería ya se
 * vendió, la tienda sin "vender sin existencia" no deja anular: lo que hay que
 * hacer ahí es un ajuste con el conteo real, no fingir que el camión no vino.
 */
final class AnularEntradaService
{
    public function __construct(
        private readonly KardexService $kardex,
    ) {}

    public function anular(Entrada $entrada, User $usuario, string $motivo): Entrada
    {
        if (trim($motivo) === '') {
            throw InventarioException::sinMotivo();
        }

        return DB::transaction(function () use ($entrada, $usuario, $motivo): Entrada {
            /** @var Entrada $bloqueada */
            $bloqueada = Entrada::query()->lockForUpdate()->findOrFail($entrada->id);

            // Re-check adentro: dos clics en "Anular" no sacan dos veces (§8.3 #3).
            if ($bloqueada->estaAnulada()) {
                throw InventarioException::entradaYaAnulada($bloqueada->numero);
            }

            $tienda = $bloqueada->tienda;

            // §7.5: el día real, no el de un turno abierto (14-oct-2026).
            $fecha = DiaDeCaja::hoy();

            $this->kardex->revertir($tienda, $bloqueada, TipoMovimiento::AnulacionEntrada, $fecha, $usuario, trim($motivo));

            $bloqueada->update([
                'estado'           => EstadoEntrada::Anulada,
                'anulada_en'       => Carbon::now(),
                'anulada_por'      => $usuario->id,
                'motivo_anulacion' => trim($motivo),
            ]);

            return $bloqueada->refresh();
        });
    }
}
