<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Enums\FormaPago;
use App\Models\Venta;
use App\Support\Dinero;

/**
 * Arma los datos del ticket de venta (§15).
 *
 * ── Por qué el ancho importa tanto ───────────────────────────────────────
 * El papel térmico no tiene margen de error: lo que no entra en la línea, se
 * corta. En 58 mm caben ~32 caracteres monoespaciados; en 80 mm, ~48. La
 * plantilla se diseña a 58 y ESCALA a 80, nunca al revés (§8.7 #9): lo que
 * entra en el angosto entra en el ancho.
 *
 * ── Todo sale del snapshot, no del catálogo ──────────────────────────────
 * La descripción, el precio y la tasa se leen de `venta_lineas`, que se
 * congelaron al cobrar (§8.4). Reimprimir un ticket de la semana pasada debe
 * dar exactamente el mismo papel, aunque el producto ya cueste otra cosa.
 */
final class ArmarTicketService
{
    /** Caracteres por línea en fuente monoespaciada, por ancho de papel. */
    private const COLUMNAS = [58 => 32, 80 => 48];

    /**
     * @return array<string, mixed>
     */
    public function paraVenta(Venta $venta): array
    {
        $venta->loadMissing(['tienda', 'cajero', 'lineas.modificadores', 'pagos']);

        $ancho = (int) ($venta->tienda->ancho_ticket ?? 80);
        $columnas = self::COLUMNAS[$ancho] ?? 48;

        $efectivo = $venta->pagos
            ->where('forma_pago', FormaPago::Efectivo)
            ->reduce(static fn (string $t, $p): string => Dinero::sumar($t, $p->monto), Dinero::n(0));

        $pagado = $venta->pagos->reduce(
            static fn (string $t, $p): string => Dinero::sumar($t, $p->monto),
            Dinero::n(0)
        );

        return [
            'venta'    => $venta,
            'ancho'    => $ancho,
            'columnas' => $columnas,
            'pagado'   => Dinero::redondear($pagado),
            // El vuelto solo sale del efectivo (§8.4).
            'vuelto' => Dinero::esCero($efectivo)
                ? Dinero::redondear(0)
                : Dinero::redondear(max(0, (float) Dinero::restar($pagado, $venta->total))),
            /*
             * §8.5: sin número fiscal el documento es un TICKET INTERNO y
             * tiene que decirlo. Prometer crédito fiscal sin CAI es un
             * problema con el SAR, no un detalle de diseño.
             *
             * Se pregunta por el NÚMERO de la venta y no por el toggle de la
             * tienda: el toggle cambia, y una factura emitida hace tres meses
             * sigue siendo una factura aunque hoy el CAI esté apagado. Al
             * revés también: encender el CAI hoy no convierte en fiscales los
             * tickets internos de ayer.
             */
            'esTicketInterno' => ! $venta->esFiscal(),
        ];
    }

    /**
     * Corta un texto al ancho del papel. No hay elipsis: en un ticket cada
     * carácter cuenta, y "Croissant de manteq…" se lee peor que cortado.
     */
    public static function recortar(string $texto, int $columnas): string
    {
        return mb_strimwidth($texto, 0, $columnas, '');
    }
}
