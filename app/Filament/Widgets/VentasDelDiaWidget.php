<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\EstadoVenta;
use App\Enums\FormaAbono;
use App\Enums\FormaPago;
use App\Models\AbonoCredito;
use App\Models\Devolucion;
use App\Models\PagoVenta;
use App\Models\Venta;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use App\Support\Permisos;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Las cinco cifras del día, arriba del historial de ventas.
 *
 * ── "Hoy" es el día real (§7.5, 14-oct-2026) ─────────────────────────────
 * Cada venta lleva el día en que se cobró, y este widget cuenta el de hoy,
 * con la misma fuente que el filtro de la tabla (App\Support\DiaDeCaja). El
 * arqueo, que es por turno, vive en Cortes de caja.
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

        $cobradas = $this->ventas()
            ->whereDate('fecha_operacion', $dia)
            ->where('estado', EstadoVenta::Cobrada->value);

        $cantidad = (clone $cobradas)->count();
        $total = Dinero::redondear((clone $cobradas)->sum('total'));

        $porForma = $this->totalesPorFormaDePago($dia);

        $promedio = $cantidad > 0
            ? Dinero::redondear(Dinero::dividir($total, (string) $cantidad))
            : Dinero::redondear(0);

        $anuladas = $this->ventas()
            ->whereDate('fecha_operacion', $dia)
            ->where('estado', EstadoVenta::Anulada->value)
            ->count();

        $ayer = $this->totalDelDia(Carbon::parse($dia)->subDay()->toDateString());

        // Lo devuelto en efectivo hoy salió de la caja (4-dic-2026). Lo que
        // bajó el saldo de un fiado, no (5-dic-2026).
        $devuelto = Dinero::redondear((string) Devolucion::query()->whereDate('fecha_operacion', $dia)
            ->when($this->soloLoSuyo(), fn ($q) => $q->where('usuario_id', auth()->id()))
            ->selectRaw('COALESCE(SUM(total - a_credito), 0) AS efectivo')
            ->value('efectivo'));

        // Los abonos de crédito en efectivo sí entraron (5-dic-2026).
        $abonos = AbonoCredito::query()
            ->whereDate('fecha_operacion', $dia)
            ->whereNull('anulado_en')
            ->when($this->soloLoSuyo(), fn ($q) => $q->where('usuario_id', auth()->id()));
        $abonosEfectivo = Dinero::redondear((string) (clone $abonos)->where('forma_pago', FormaAbono::Efectivo->value)->sum('monto'));
        $abonosTotal = Dinero::redondear((string) (clone $abonos)->sum('monto'));

        $efectivo = Dinero::redondear(Dinero::restar(Dinero::sumar($porForma[FormaPago::Efectivo->value], $abonosEfectivo), $devuelto));
        $fiado = $porForma[FormaPago::Credito->value];

        $tarjetas = [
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

            Stat::make('Efectivo', Dinero::formatear($efectivo))
                ->description(Dinero::esCero($devuelto)
                    ? 'Lo que debería estar en la caja, más el fondo'.(Dinero::esCero($abonosEfectivo) ? '' : ' (con abonos)')
                    : 'Ya restados '.Dinero::formatear($devuelto).' devueltos; más el fondo')
                ->descriptionIcon('heroicon-m-banknotes'),

            Stat::make('Tarjeta y sin contacto', Dinero::formatear(Dinero::sumar($porForma[FormaPago::Tarjeta->value], $porForma[FormaPago::SinContacto->value])))
                ->description('No entra al arqueo de efectivo')
                ->descriptionIcon('heroicon-m-credit-card'),

            Stat::make('Ticket promedio', Dinero::formatear($promedio))
                ->description($anuladas === 0
                    ? 'Sin anulaciones'
                    : ($anuladas === 1 ? '1 venta anulada' : "{$anuladas} ventas anuladas"))
                ->descriptionIcon($anuladas === 0 ? 'heroicon-m-check-circle' : 'heroicon-m-x-circle')
                ->color($anuladas === 0 ? 'gray' : 'danger'),
        ];

        // El fiado del día y lo abonado, solo si hubo (5-dic-2026).
        if (! Dinero::esCero($fiado) || ! Dinero::esCero($abonosTotal)) {
            $tarjetas[] = Stat::make('Fiado hoy', Dinero::formatear($fiado))
                ->description('Abonaron '.Dinero::formatear($abonosTotal).' · lo fiado no entra a la caja')
                ->descriptionIcon('heroicon-m-book-open')
                ->color('warning');
        }

        return $tarjetas;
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
            $this->ventas()
                ->whereDate('fecha_operacion', $dia)
                ->where('estado', EstadoVenta::Cobrada->value)
                ->sum('total')
        );
    }

    private function cantidadDelDia(string $dia): int
    {
        return $this->ventas()
            ->whereDate('fecha_operacion', $dia)
            ->where('estado', EstadoVenta::Cobrada->value)
            ->count();
    }

    /**
     * 5-dic-2026: la cajera ve SUS ventas; el administrador, las de todas
     * las cajas. Misma regla que el listado de abajo (§9.E6).
     *
     * @return Builder<Venta>
     */
    private function ventas(): Builder
    {
        return Venta::query()->when($this->soloLoSuyo(), fn (Builder $q) => $q->where('cajero_id', auth()->id()));
    }

    private function soloLoSuyo(): bool
    {
        $usuario = auth()->user();

        return $usuario !== null && ! $usuario->can(Permisos::revisarCaja());
    }

    /**
     * Hoy. La misma fuente que el filtro de la tabla de abajo: si no, las
     * tarjetas y el listado cuentan días distintos (14-oct-2026).
     */
    private function diaDeCaja(): string
    {
        return DiaDeCaja::actual();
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
            ->when($this->soloLoSuyo(), fn ($q) => $q->where('ventas.cajero_id', auth()->id()))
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
