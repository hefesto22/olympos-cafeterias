<?php

declare(strict_types=1);

namespace App\Domain\Venta;

use App\Domain\Exceptions\VentaException;
use App\Enums\FormaPago;
use App\Support\Dinero;

/**
 * Lo que la clienta ENTREGÓ, convertido en lo que QUEDA en la caja
 * (14-oct-2026).
 *
 * ── El error que corrige ─────────────────────────────────────────────────
 * Venta de L 54.00, la clienta paga con L 60.00. El pago se guardaba como
 * L 60.00 y el arqueo esperaba fondo + 60: cada vuelto que se daba aparecía
 * al cierre como un FALTANTE que nadie robó. La tarjeta «Efectivo» del
 * escritorio sumaba lo mismo.
 *
 * ── La regla ─────────────────────────────────────────────────────────────
 * `pagos_venta.monto` es lo que se queda: la suma de los montos es SIEMPRE
 * el total de la venta. Lo entregado va en `recibido`, solo en efectivo, para
 * que el ticket diga «Efectivo 60.00 · Vuelto 6.00». El vuelto sale del
 * ÚLTIMO pago en efectivo hacia atrás (§8.4: nunca de tarjeta ni de
 * transferencia), y un efectivo que se devolvió entero no deja fila: en la
 * caja no quedó nada de él.
 */
final class PagosNetos
{
    /**
     * @param array<int, PagoDeVenta> $pagos Tal como los capturó la pantalla de cobro.
     *
     * @return list<array{forma_pago: FormaPago, monto: string, recibido: string|null, referencia: string|null}>
     */
    public static function de(string $total, array $pagos): array
    {
        $pagos = array_values($pagos);

        $pagado = Dinero::sumar('0', ...array_map(
            static fn (PagoDeVenta $p): string => $p->monto,
            $pagos,
        ));

        $vuelto = Dinero::restar($pagado, $total);

        if (Dinero::esNegativo($vuelto)) {
            throw VentaException::pagoInsuficiente($total, $pagado);
        }

        $netos = [];

        for ($i = count($pagos) - 1; $i >= 0; $i--) {
            $pago = $pagos[$i];
            $monto = Dinero::redondear($pago->monto);
            $recibido = null;

            if ($pago->formaPago === FormaPago::Efectivo) {
                $recibido = $monto;

                if (Dinero::comparar($vuelto, '0') > 0) {
                    $sale = Dinero::comparar($monto, $vuelto) <= 0 ? $monto : $vuelto;
                    $monto = Dinero::redondear(Dinero::restar($monto, $sale));
                    $vuelto = Dinero::restar($vuelto, $sale);
                }
            }

            $netos[$i] = [
                'forma_pago' => $pago->formaPago,
                'monto'      => $monto,
                'recibido'   => $recibido,
                'referencia' => $pago->referencia,
            ];
        }

        // Lo que sobró y no lo cubre el efectivo no tiene de dónde salir.
        if (Dinero::comparar($vuelto, '0') > 0) {
            throw VentaException::vueltoSinEfectivo(Dinero::redondear($vuelto));
        }

        ksort($netos);

        return array_values(array_filter(
            $netos,
            static fn (array $neto): bool => ! Dinero::esCero($neto['monto']),
        ));
    }
}
