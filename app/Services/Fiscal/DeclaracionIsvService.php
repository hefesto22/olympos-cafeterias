<?php

declare(strict_types=1);

namespace App\Services\Fiscal;

use App\Enums\EstadoVenta;
use App\Models\Devolucion;
use App\Models\Venta;
use App\Support\Dinero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lo que hay que declararle al SAR de un mes (§8.5).
 *
 * ── Qué es y qué NO es ───────────────────────────────────────────────────
 * Es un RESUMEN para que la dueña sepa cuánto va a pagar y para que el
 * contador tenga el libro de ventas. NO presenta nada ante el SAR, no cierra
 * el período y no bloquea nada: si mañana se anula una venta de este mes, los
 * números cambian. Cerrar un período es una decisión fiscal con consecuencias
 * —y una máquina de estados propia—, no un botón que se agrega de paso.
 *
 * ── El desglose sale por TASA, no por dos columnas fijas ─────────────────
 * Honduras tiene 15 % general y 18 % para alcohol y tabaco, y la declaración
 * los separa. Se agrupa por la `tasa_isv` congelada en cada línea en vez de
 * hardcodear dos columnas: si el SAR agrega una tasa mañana, o si una venta
 * vieja se emitió con otra, el reporte la muestra igual en vez de esconderla
 * dentro de "gravado".
 *
 * ── Exento no es lo mismo que sin ISV ────────────────────────────────────
 * Una línea con tasa 0 va a la columna EXENTO por su total, no por su base:
 * en un producto exento base y total son el mismo número, y mezclarlo con lo
 * gravado descuadra la declaración.
 *
 * ── Las anuladas se informan, no se suman ────────────────────────────────
 * El SAR pide los números anulados: un hueco en la numeración hay que
 * justificarlo. Van aparte, con su cantidad y su monto, y no tocan el ISV.
 */
final class DeclaracionIsvService
{
    /**
     * @return array{
     *     anio: int,
     *     mes: int,
     *     etiqueta: string,
     *     desde: string,
     *     hasta: string,
     *     ventas: int,
     *     anuladas: int,
     *     totalAnulado: string,
     *     exento: string,
     *     porTasa: array<int, array{tasa: string, porcentaje: string, base: string, isv: string}>,
     *     gravado: string,
     *     isvDebito: string,
     *     isvCredito: string,
     *     devoluciones: int,
     *     totalDevuelto: string,
     *     isvDevuelto: string,
     *     aPagar: string,
     *     facturado: string,
     *     ticketInterno: string,
     *     total: string
     * }
     */
    public function paraMes(int $anio, int $mes): array
    {
        $inicio = Carbon::create($anio, $mes, 1)->startOfMonth();
        $desde = $inicio->toDateString();
        $hasta = $inicio->copy()->endOfMonth()->toDateString();

        $cobradas = Venta::query()
            ->where('estado', EstadoVenta::Cobrada->value)
            ->whereBetween('fecha_operacion', [$desde, $hasta]);

        $anuladas = Venta::query()
            ->where('estado', EstadoVenta::Anulada->value)
            ->whereBetween('fecha_operacion', [$desde, $hasta]);

        $porTasa = [];
        $exento = Dinero::redondear(0);
        $gravado = Dinero::redondear(0);
        $isvDebito = Dinero::redondear(0);

        foreach ($this->agrupadoPorTasa($desde, $hasta) as $fila) {
            $tasa = Dinero::n($fila['tasa_isv'], 4);

            if (Dinero::esCero($tasa)) {
                // Exento: por su TOTAL, no por su base. En una línea sin ISV
                // los dos números son el mismo, y mezclarla con lo gravado
                // descuadra la declaración.
                $exento = Dinero::redondear($fila['total']);

                continue;
            }

            $base = Dinero::redondear($fila['base']);
            $isv = Dinero::redondear($fila['isv']);

            $porTasa[] = [
                'tasa'       => $tasa,
                'porcentaje' => rtrim(rtrim(Dinero::redondear(Dinero::multiplicar($tasa, '100')), '0'), '.').' %',
                'base'       => $base,
                'isv'        => $isv,
            ];

            $gravado = Dinero::sumar($gravado, $base);
            $isvDebito = Dinero::sumar($isvDebito, $isv);
        }

        /*
         * ISV crédito en cero y dicho en voz alta: todavía no hay módulo de
         * compras. Mostrarlo como una línea vacía —en vez de esconderlo— es lo
         * que le avisa al contador que ese dato le falta al sistema, no que la
         * cafetería no haya comprado nada.
         */
        $isvCredito = Dinero::redondear(0);

        /*
         * Devoluciones del mes (4-dic-2026): el ISV de lo devuelto ya no se le
         * debe al SAR. Con factura, es el de las notas de crédito; con recibo,
         * el de la constancia — en los dos casos esa venta se contó entera en
         * el débito.
         */
        $devoluciones = Devolucion::query()->whereBetween('fecha_operacion', [$desde, $hasta]);
        $isvDevuelto = Dinero::redondear((clone $devoluciones)->sum('isv'));

        return [
            'anio'     => $anio,
            'mes'      => $mes,
            'etiqueta' => $this->nombreDelMes($mes).' '.$anio,
            'desde'    => $desde,
            'hasta'    => $hasta,

            'ventas'       => (clone $cobradas)->count(),
            'anuladas'     => (clone $anuladas)->count(),
            'totalAnulado' => Dinero::redondear((clone $anuladas)->sum('total')),

            'exento'  => Dinero::redondear($exento),
            'porTasa' => $porTasa,
            'gravado' => Dinero::redondear($gravado),

            'isvDebito'     => Dinero::redondear($isvDebito),
            'isvCredito'    => $isvCredito,
            'devoluciones'  => (clone $devoluciones)->count(),
            'totalDevuelto' => Dinero::redondear((clone $devoluciones)->sum('total')),
            'isvDevuelto'   => $isvDevuelto,
            'aPagar'        => Dinero::redondear(Dinero::restar(Dinero::restar($isvDebito, $isvDevuelto), $isvCredito)),

            // Cuánto salió con CAI y cuánto como ticket interno. El contador lo
            // necesita: solo lo facturado da crédito fiscal a la clienta.
            'facturado'     => Dinero::redondear((clone $cobradas)->whereNotNull('numero_fiscal')->sum('total')),
            'ticketInterno' => Dinero::redondear((clone $cobradas)->whereNull('numero_fiscal')->sum('total')),
            'total'         => Dinero::redondear((clone $cobradas)->sum('total')),
        ];
    }

    /**
     * El libro de ventas: una fila por documento, anuladas incluidas.
     *
     * Es lo que el contador carga en su sistema. Va ordenado por número y NO
     * por fecha: un hueco en la numeración tiene que saltar a la vista.
     *
     * @return array<int, array<string, string>>
     */
    public function libroDeVentas(int $anio, int $mes): array
    {
        $inicio = Carbon::create($anio, $mes, 1)->startOfMonth();

        $ventas = Venta::query()
            ->with('lineas:id,venta_id,tasa_isv,base,isv,total_linea')
            ->whereBetween('fecha_operacion', [$inicio->toDateString(), $inicio->copy()->endOfMonth()->toDateString()])
            ->whereIn('estado', [EstadoVenta::Cobrada->value, EstadoVenta::Anulada->value])
            ->orderBy('numero')
            ->get();

        $filas = [];

        foreach ($ventas as $venta) {
            $exento = Dinero::redondear(0);
            $gravado = Dinero::redondear(0);
            $isv = Dinero::redondear(0);

            foreach ($venta->lineas as $linea) {
                if (Dinero::esCero($linea->tasa_isv)) {
                    $exento = Dinero::sumar($exento, $linea->total_linea);

                    continue;
                }

                $gravado = Dinero::sumar($gravado, $linea->base);
                $isv = Dinero::sumar($isv, $linea->isv);
            }

            $anulada = $venta->estado === EstadoVenta::Anulada;

            $filas[] = [
                'fecha'   => $venta->fecha_operacion->format('d/m/Y'),
                'ticket'  => (string) $venta->numero,
                'factura' => (string) ($venta->numero_fiscal ?? ''),
                'cai'     => (string) ($venta->cai_codigo ?? ''),
                // A nombre de quién salió: el SAR lo pide en toda factura con
                // crédito fiscal, y sale del snapshot, no del cliente de hoy.
                'cliente' => (string) ($venta->cliente_nombre ?? ''),
                'rtn'     => (string) ($venta->cliente_rtn ?? ''),
                'estado'  => $venta->estado->etiqueta(),
                // Una anulada va en CERO en las columnas de dinero pero SIGUE
                // en el libro: el número existió y hay que justificarlo.
                'exento'  => $anulada ? '0.00' : Dinero::redondear($exento),
                'gravado' => $anulada ? '0.00' : Dinero::redondear($gravado),
                'isv'     => $anulada ? '0.00' : Dinero::redondear($isv),
                'total'   => $anulada ? '0.00' : Dinero::redondear($venta->total),
                'motivo'  => (string) ($venta->motivo_anulacion ?? ''),
            ];
        }

        return $filas;
    }

    /**
     * Base, ISV y total agrupados por la tasa CONGELADA en cada línea.
     *
     * Devuelve arreglos con FORMA DECLARADA y no la Collection de stdClass que
     * da el query builder. Sobre un stdClass, cualquier propiedad que se pida
     * compila: PHPStan no puede avisar que el SELECT dejó de traer esa
     * columna. Con la forma escrita acá, tocar el SELECT rompe el análisis en
     * vez de romper la declaración de ISV en producción.
     *
     * @return array<int, array{tasa_isv: string, base: string, isv: string, total: string}>
     */
    private function agrupadoPorTasa(string $desde, string $hasta): array
    {
        $filas = DB::table('venta_lineas')
            ->join('ventas', 'ventas.id', '=', 'venta_lineas.venta_id')
            ->where('ventas.estado', EstadoVenta::Cobrada->value)
            ->whereBetween('ventas.fecha_operacion', [$desde, $hasta])
            ->groupBy('venta_lineas.tasa_isv')
            ->select('venta_lineas.tasa_isv')
            ->selectRaw('SUM(venta_lineas.base) AS base')
            ->selectRaw('SUM(venta_lineas.isv) AS isv')
            ->selectRaw('SUM(venta_lineas.total_linea) AS total')
            ->orderBy('venta_lineas.tasa_isv')
            ->get();

        $salida = [];

        foreach ($filas as $cruda) {
            $salida[] = [
                'tasa_isv' => (string) $cruda->tasa_isv,
                'base'     => (string) $cruda->base,
                'isv'      => (string) $cruda->isv,
                'total'    => (string) $cruda->total,
            ];
        }

        return $salida;
    }

    private function nombreDelMes(int $mes): string
    {
        $meses = [
            1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
            5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
            9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
        ];

        return $meses[$mes] ?? (string) $mes;
    }

    /**
     * @return array<int, string>
     */
    public function meses(): array
    {
        $salida = [];

        for ($mes = 1; $mes <= 12; $mes++) {
            $salida[$mes] = $this->nombreDelMes($mes);
        }

        return $salida;
    }
}
