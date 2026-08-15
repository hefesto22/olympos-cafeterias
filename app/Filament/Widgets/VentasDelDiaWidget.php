<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\PagoVenta;
use App\Models\Venta;
use App\Support\Dinero;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

/**
 * Las cinco cifras del día, arriba del historial de ventas.
 *
 * ── "Hoy" es el DÍA DE CAJA, no el del reloj (§7.5) ──────────────────────
 * Si hay un turno abierto, se usa SU fecha de operación. Una cafetería que
 * cierra a la 1 am tiene ventas de madrugada que pertenecen al día anterior:
 * medirlas contra `Carbon::today()` partiría el día en dos justo cuando la
 * cajera está por hacer el arqueo, y los números no cuadrarían con nada.
 *
 * ── Solo cuenta lo COBRADO ───────────────────────────────────────────────
 * Las anuladas se muestran aparte y no suman. El total de este widget tiene
 * que ser lo que debería estar en la caja, no una suma que mezcla dinero que
 * se devolvió.
 */
class VentasDelDiaWidget extends StatsOverviewWidget
{
    protected function getColumns(): int
    {
        return 4;
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $dia = $this->diaDeCaja();

        $cobradas = Venta::query()
            ->whereDate('fecha_operacion', $dia)
            ->where('estado', EstadoVenta::Cobrada->value);

        $cantidad = (clone $cobradas)->count();
        $total = Dinero::redondear((clone $cobradas)->sum('total'));

        $porForma = $this->totalesPorFormaDePago($dia);

        $promedio = $cantidad > 0
            ? Dinero::redondear(Dinero::dividir($total, (string) $cantidad))
            : Dinero::redondear(0);

        $anuladas = Venta::query()
            ->whereDate('fecha_operacion', $dia)
            ->where('estado', EstadoVenta::Anulada->value)
            ->count();

        return [
            Stat::make('Vendido hoy', Dinero::formatear($total))
                ->description($cantidad === 1 ? '1 venta cobrada' : "{$cantidad} ventas cobradas")
                ->descriptionIcon('heroicon-m-shopping-bag')
                ->color('success'),

            Stat::make('Efectivo', Dinero::formatear($porForma[FormaPago::Efectivo->value]))
                ->description('Lo que debería estar en la caja, más el fondo')
                ->descriptionIcon('heroicon-m-banknotes'),

            Stat::make('Tarjeta', Dinero::formatear($porForma[FormaPago::Tarjeta->value]))
                ->description('No entra al arqueo de efectivo')
                ->descriptionIcon('heroicon-m-credit-card'),

            Stat::make('Ticket promedio', Dinero::formatear($promedio))
                ->description($anuladas === 0
                    ? 'Sin anulaciones'
                    : ($anuladas === 1 ? '1 venta anulada' : "{$anuladas} ventas anuladas"))
                ->descriptionIcon($anuladas === 0 ? 'heroicon-m-check-circle' : 'heroicon-m-x-circle')
                ->color($anuladas === 0 ? 'gray' : 'danger'),
        ];
    }

    /**
     * El día que manda: el del turno abierto si lo hay, y si no el de hoy.
     */
    private function diaDeCaja(): string
    {
        $abierta = CajaSesion::query()->abiertas()->first();

        return $abierta instanceof CajaSesion
            ? $abierta->fecha_operacion->toDateString()
            : Carbon::today()->toDateString();
    }

    /**
     * @return array<string, string>
     */
    private function totalesPorFormaDePago(string $dia): array
    {
        $totales = array_fill_keys(FormaPago::valores(), Dinero::redondear(0));

        $filas = PagoVenta::query()
            ->join('ventas', 'ventas.id', '=', 'pagos_venta.venta_id')
            ->whereDate('ventas.fecha_operacion', $dia)
            ->where('ventas.estado', EstadoVenta::Cobrada->value)
            ->groupBy('pagos_venta.forma_pago')
            ->selectRaw('pagos_venta.forma_pago, SUM(pagos_venta.monto) AS total')
            ->pluck('total', 'forma_pago');

        foreach ($filas as $forma => $monto) {
            // El SUM() de Postgres vuelve como string justamente porque la
            // columna es NUMERIC: se normaliza sin pasar nunca por float.
            $totales[(string) $forma] = Dinero::redondear($monto);
        }

        return $totales;
    }
}
