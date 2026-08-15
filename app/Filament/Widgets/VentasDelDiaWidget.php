<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\PagoVenta;
use App\Models\Venta;
use App\Support\Dinero;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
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
    /*
     * Mismo criterio que las páginas: sin el permiso, el widget no se dibuja.
     * Sin este trait aparece en el escritorio de cualquiera que entre.
     */
    use HasWidgetShield;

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

        $ayer = $this->totalDelDia(Carbon::parse($dia)->subDay()->toDateString());

        return [
            Stat::make('Vendido hoy', Dinero::formatear($total))
                /*
                 * Contra AYER y no contra un promedio: es la comparación que
                 * la dueña hace sola de todos modos, y un promedio de treinta
                 * días esconde justo lo que quiere ver —si hoy fue flojo—.
                 */
                ->description($this->comparacion($total, $ayer))
                ->descriptionIcon($this->mejoraSobre($total, $ayer)
                    ? 'heroicon-m-arrow-trending-up'
                    : 'heroicon-m-arrow-trending-down')
                ->chart($this->ultimosSieteDias($dia))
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
     * "L 340.00 más que ayer" · "L 120.00 menos que ayer" · "Igual que ayer".
     *
     * En lempiras y no en porcentaje: un +180 % sobre un día muerto no dice
     * nada, y la dueña razona en plata, no en tasas.
     */
    private function comparacion(string $hoy, string $ayer): string
    {
        $cantidad = $this->cantidadDelDia($this->diaDeCaja());
        $ventas = $cantidad === 1 ? '1 venta' : "{$cantidad} ventas";

        if (Dinero::esCero($ayer)) {
            return $ventas.' · ayer no hubo ventas';
        }

        $diferencia = Dinero::restar($hoy, $ayer);

        if (Dinero::esCero($diferencia)) {
            return $ventas.' · igual que ayer';
        }

        $palabra = Dinero::esNegativo($diferencia) ? 'menos' : 'más';
        $monto = Dinero::formatear(Dinero::esNegativo($diferencia)
            ? Dinero::restar('0', $diferencia)
            : $diferencia);

        return "{$ventas} · {$monto} {$palabra} que ayer";
    }

    private function mejoraSobre(string $hoy, string $ayer): bool
    {
        return Dinero::comparar($hoy, $ayer) >= 0;
    }

    /**
     * La chispa de la semana: siete números para ver la forma, no el detalle.
     *
     * @return array<int, float>
     */
    private function ultimosSieteDias(string $dia): array
    {
        $puntos = [];

        for ($atras = 6; $atras >= 0; $atras--) {
            $fecha = Carbon::parse($dia)->subDays($atras)->toDateString();

            $puntos[] = (float) $this->totalDelDia($fecha);
        }

        return $puntos;
    }

    private function totalDelDia(string $dia): string
    {
        return Dinero::redondear(
            Venta::query()
                ->whereDate('fecha_operacion', $dia)
                ->where('estado', EstadoVenta::Cobrada->value)
                ->sum('total')
        );
    }

    private function cantidadDelDia(string $dia): int
    {
        return Venta::query()
            ->whereDate('fecha_operacion', $dia)
            ->where('estado', EstadoVenta::Cobrada->value)
            ->count();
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
