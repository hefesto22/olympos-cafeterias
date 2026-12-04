<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use App\Enums\EstadoVenta;
use App\Models\Venta;
use App\Support\Cantidad;
use App\Support\Dinero;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Qué se vende y qué no (§8.4).
 *
 * ── Todo sale de los snapshots, no del catálogo ──────────────────────────
 * La descripción, el precio y el COSTO se leen de `venta_lineas`, congelados
 * al cobrar. Por eso el margen de marzo sigue siendo el de marzo aunque el
 * proveedor haya subido el café en abril: es la única forma de que el reporte
 * sirva para decidir algo.
 *
 * ── Solo lo cobrado ──────────────────────────────────────────────────────
 * Las anuladas quedan fuera de todo. Un producto que se vendió seis veces y
 * se anuló seis veces no se vendió.
 *
 * ── Agregación en SQL, no en PHP ─────────────────────────────────────────
 * Un mes de una cafetería son miles de líneas. Traerlas todas para sumarlas
 * en un foreach funciona en desarrollo con veinte ventas y se cae en
 * producción con el reporte del trimestre.
 */
final class ReporteDeMenuService
{
    /**
     * Las cifras de arriba: cuánto entró y cuánto quedó después del costo.
     *
     * @return array{ventas: int, total: string, ticket: string, base: string, costo: string, margen: string}
     */
    public function resumen(string $desde, string $hasta): array
    {
        $ventas = Venta::query()
            ->where('estado', EstadoVenta::Cobrada->value)
            ->whereBetween('fecha_operacion', [$desde, $hasta]);

        $cantidad = (clone $ventas)->count();
        $total = Dinero::redondear((clone $ventas)->sum('total'));

        $fila = $this->lineas($desde, $hasta)
            ->selectRaw('COALESCE(SUM(venta_lineas.base), 0) AS base')
            ->selectRaw('COALESCE(SUM(venta_lineas.costo_unitario * venta_lineas.cantidad), 0) AS costo')
            ->first();

        $base = Dinero::redondear($fila->base ?? 0);
        $costo = Dinero::redondear($fila->costo ?? 0);

        return [
            'ventas' => $cantidad,
            'total'  => $total,
            'ticket' => $cantidad > 0
                ? Dinero::redondear(Dinero::dividir($total, (string) $cantidad))
                : Dinero::redondear(0),
            /*
             * El margen se mide contra la BASE, no contra el total: el ISV no
             * es de la cafetería, es del SAR (§8.3 #2). Contarlo como ganancia
             * infla el margen un 15 % y lleva a fijar mal los precios.
             */
            'base'   => $base,
            'costo'  => $costo,
            'margen' => Dinero::redondear(Dinero::restar($base, $costo)),
        ];
    }

    /**
     * Lo más vendido del período: por unidades, o por lo que dejó después del
     * costo ('margen'). Lo que más se vende no siempre es lo que más deja: el
     * azúcar sale todo el día y casi no gana (3-dic-2026).
     *
     * @return array<int, array{descripcion: string, unidades: string, total: string, margen: string}>
     */
    public function masVendidos(string $desde, string $hasta, int $limite = 15, string $orden = 'unidades'): array
    {
        /*
         * Se agrupa por la DESCRIPCIÓN congelada y no por variante_id: si la
         * dueña renombró "Latte 12 oz" a "Latte mediano" a mitad de mes, el
         * reporte muestra las dos filas. Fusionarlas escondería justamente el
         * cambio que explica el salto de ventas.
         */
        $filas = $this->lineas($desde, $hasta)
            ->groupBy('venta_lineas.descripcion')
            ->selectRaw('venta_lineas.descripcion AS descripcion')
            ->selectRaw('SUM(venta_lineas.cantidad) AS unidades')
            ->selectRaw('SUM(venta_lineas.total_linea) AS total')
            ->selectRaw('SUM(venta_lineas.base - venta_lineas.costo_unitario * venta_lineas.cantidad) AS margen')
            ->orderByDesc($orden === 'margen' ? 'margen' : 'unidades')
            ->limit($limite)
            ->get();

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = [
                'descripcion' => (string) $fila->descripcion,
                // 1.5 lb de frijol suma 1.5, no se redondea a 2 (13-oct-2026).
                'unidades' => Cantidad::formatear($fila->unidades),
                'total'    => Dinero::redondear($fila->total),
                'margen'   => Dinero::redondear($fila->margen),
            ];
        }

        return $salida;
    }

    /**
     * A qué hora se vende. Es lo que decide horarios y turnos.
     *
     * @return array<int, array{hora: int, ventas: int, total: string}>
     */
    public function porHora(string $desde, string $hasta): array
    {
        /*
         * `cobrada_en` es timestamptz y Postgres lo guarda en UTC. Sin el
         * AT TIME ZONE, una venta de las 7 de la mañana en Honduras aparece a
         * la 1 de la tarde y el reporte dice que la cafetería vende de noche.
         */
        $zona = (string) config('app.timezone', 'UTC');

        /*
         * La conversión de hora va en una SUBCONSULTA y el agrupado va por el
         * alias.
         *
         * El intento directo —el mismo EXTRACT en el SELECT y en el GROUP BY—
         * no funciona con un parámetro: Postgres ve $1 en un lado y $2 en el
         * otro, no puede probar que valen lo mismo y rechaza la consulta con
         * «column "ventas.cobrada_en" must appear in the GROUP BY clause»
         * (42803). Y resolverlo interpolando la zona en el SQL cambia un
         * problema por otro: la cadena deja de ser literal y hay que empezar a
         * defenderse de la inyección.
         *
         * Con la subconsulta la expresión aparece UNA sola vez, el valor sigue
         * viajando como parámetro y afuera solo se agrupa por un nombre.
         */
        $porVenta = DB::table('ventas')
            ->where('estado', EstadoVenta::Cobrada->value)
            ->whereBetween('fecha_operacion', [$desde, $hasta])
            ->whereNotNull('cobrada_en')
            ->selectRaw('EXTRACT(HOUR FROM cobrada_en AT TIME ZONE ?)::int AS hora', [$zona])
            ->addSelect('total');

        $filas = DB::query()
            ->fromSub($porVenta, 'ventas_por_hora')
            ->groupBy('hora')
            ->select('hora')
            ->selectRaw('COUNT(*) AS ventas')
            ->selectRaw('SUM(total) AS total')
            ->orderBy('hora')
            ->get();

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = [
                'hora'   => (int) $fila->hora,
                'ventas' => (int) $fila->ventas,
                'total'  => Dinero::redondear($fila->total),
            ];
        }

        return $salida;
    }

    /**
     * Por categoría ACTUAL del producto.
     *
     * Ojo con esto: la categoría se resuelve por la relación, no por un
     * snapshot —`venta_lineas` no la guarda—, así que mover un producto de
     * categoría reescribe el pasado de este reporte. Está bien para pensar el
     * menú de hoy; no sirve como respaldo histórico. El dinero, que sí tiene
     * que ser inmutable, sale de los snapshots en todos los demás métodos.
     *
     * @return array<int, array{categoria: string, unidades: string, total: string}>
     */
    public function porCategoria(string $desde, string $hasta): array
    {
        $filas = $this->lineas($desde, $hasta)
            ->join('variantes', 'variantes.id', '=', 'venta_lineas.variante_id')
            ->join('productos', 'productos.id', '=', 'variantes.producto_id')
            ->join('categorias', 'categorias.id', '=', 'productos.categoria_id')
            ->groupBy('categorias.nombre')
            ->selectRaw('categorias.nombre AS categoria')
            ->selectRaw('SUM(venta_lineas.cantidad) AS unidades')
            ->selectRaw('SUM(venta_lineas.total_linea) AS total')
            ->orderByDesc('total')
            ->get();

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = [
                'categoria' => (string) $fila->categoria,
                'unidades'  => Dinero::redondear($fila->unidades, 0),
                'total'     => Dinero::redondear($fila->total),
            ];
        }

        return $salida;
    }

    /**
     * Lo que NO entró a la caja: descuentos dados y ventas anuladas
     * (3-dic-2026). Son los dos caminos por donde se va la plata sin que el
     * total del día lo muestre, y lo primero que la dueña revisa cuando no
     * cuadra.
     *
     * Los descuentos se suman desde las LÍNEAS: ahí está el de cada producto
     * y la parte que le tocó del descuento global (§8.3 #8). `ventas.descuento`
     * es solo el global.
     *
     * @return array{descuentos: string, conDescuento: int, anuladas: int, anulado: string, devoluciones: int, devuelto: string}
     */
    public function controles(string $desde, string $hasta): array
    {
        $descuentos = $this->lineas($desde, $hasta)
            ->selectRaw('COALESCE(SUM(venta_lineas.descuento), 0) AS monto')
            ->selectRaw('COUNT(DISTINCT venta_lineas.venta_id) FILTER (WHERE venta_lineas.descuento > 0) AS ventas')
            ->first();

        $anuladas = DB::table('ventas')
            ->where('estado', EstadoVenta::Anulada->value)
            ->whereBetween('fecha_operacion', [$desde, $hasta])
            ->selectRaw('COUNT(*) AS cuantas')
            ->selectRaw('COALESCE(SUM(total), 0) AS monto')
            ->first();

        // Devoluciones (4-dic-2026): efectivo que volvió a la clienta.
        $devoluciones = DB::table('devoluciones')
            ->whereBetween('fecha_operacion', [$desde, $hasta])
            ->selectRaw('COUNT(*) AS cuantas')
            ->selectRaw('COALESCE(SUM(total), 0) AS monto')
            ->first();

        return [
            'descuentos'   => Dinero::redondear($descuentos->monto ?? 0),
            'conDescuento' => (int) ($descuentos->ventas ?? 0),
            'anuladas'     => (int) ($anuladas->cuantas ?? 0),
            'anulado'      => Dinero::redondear($anuladas->monto ?? 0),
            'devoluciones' => (int) ($devoluciones->cuantas ?? 0),
            'devuelto'     => Dinero::redondear($devoluciones->monto ?? 0),
        ];
    }

    /**
     * Cada cajera: cuánto cobró, cuánto descontó y cuánto le anularon. La
     * anulación cuenta para quien COBRÓ la venta, no para quien la anuló:
     * lo que se mira es en qué turno pasan las cosas raras.
     *
     * @return array<int, array{cajero: string, ventas: int, total: string, descuentos: string, anuladas: int, anulado: string}>
     */
    public function porCajero(string $desde, string $hasta): array
    {
        $cobrada = EstadoVenta::Cobrada->value;
        $anulada = EstadoVenta::Anulada->value;

        $filas = DB::table('ventas')
            ->join('users', 'users.id', '=', 'ventas.cajero_id')
            ->whereIn('ventas.estado', [$cobrada, $anulada])
            ->whereBetween('ventas.fecha_operacion', [$desde, $hasta])
            ->groupBy('users.id', 'users.name')
            ->select('users.id', 'users.name AS cajero')
            ->selectRaw('COUNT(*) FILTER (WHERE ventas.estado = ?) AS ventas', [$cobrada])
            ->selectRaw('COALESCE(SUM(ventas.total) FILTER (WHERE ventas.estado = ?), 0) AS total', [$cobrada])
            ->selectRaw('COUNT(*) FILTER (WHERE ventas.estado = ?) AS anuladas', [$anulada])
            ->selectRaw('COALESCE(SUM(ventas.total) FILTER (WHERE ventas.estado = ?), 0) AS anulado', [$anulada])
            ->orderByDesc('total')
            ->get();

        $descuentos = $this->lineas($desde, $hasta)
            ->groupBy('ventas.cajero_id')
            ->selectRaw('ventas.cajero_id AS cajero_id')
            ->selectRaw('SUM(venta_lineas.descuento) AS monto')
            ->pluck('monto', 'cajero_id');

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = [
                'cajero'     => (string) $fila->cajero,
                'ventas'     => (int) $fila->ventas,
                'total'      => Dinero::redondear($fila->total),
                'descuentos' => Dinero::redondear($descuentos[$fila->id] ?? 0),
                'anuladas'   => (int) $fila->anuladas,
                'anulado'    => Dinero::redondear($fila->anulado),
            ];
        }

        return $salida;
    }

    /**
     * Las ventas anuladas del período, la más reciente primero, con quién
     * la cobró, quién la anuló y por qué (§13.2).
     *
     * @return array<int, array{id: int, numero: string, total: string, motivo: string, cajero: string, anulo: string, cuando: string}>
     */
    public function anuladas(string $desde, string $hasta, int $limite = 30): array
    {
        $filas = DB::table('ventas')
            ->join('users AS cajero', 'cajero.id', '=', 'ventas.cajero_id')
            ->leftJoin('users AS anulo', 'anulo.id', '=', 'ventas.anulada_por')
            ->where('ventas.estado', EstadoVenta::Anulada->value)
            ->whereBetween('ventas.fecha_operacion', [$desde, $hasta])
            ->orderByDesc('ventas.anulada_en')
            ->orderByDesc('ventas.id')
            ->limit($limite)
            ->get([
                'ventas.id',
                'ventas.numero',
                'ventas.total',
                'ventas.motivo_anulacion',
                'ventas.anulada_en',
                'cajero.name AS cajero',
                'anulo.name AS anulo',
            ]);

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = [
                'id'     => (int) $fila->id,
                'numero' => (string) ($fila->numero ?? '—'),
                'total'  => Dinero::redondear($fila->total),
                'motivo' => (string) ($fila->motivo_anulacion ?? ''),
                'cajero' => (string) $fila->cajero,
                'anulo'  => (string) ($fila->anulo ?? '—'),
                // timestamptz llega en UTC: a hora de Honduras (§7.5).
                'cuando' => $fila->anulada_en === null
                    ? '—'
                    : Carbon::parse((string) $fila->anulada_en)->setTimezone((string) config('app.timezone'))->format('d/m H:i'),
            ];
        }

        return $salida;
    }

    /**
     * Base común: las líneas de las ventas COBRADAS del período.
     *
     * Devuelve el query builder crudo y no Eloquent porque todo lo que sigue
     * son agregados: hidratar modelos para sumarlos sería trabajo puro.
     */
    private function lineas(string $desde, string $hasta): Builder
    {
        return DB::table('venta_lineas')
            ->join('ventas', 'ventas.id', '=', 'venta_lineas.venta_id')
            ->where('ventas.estado', EstadoVenta::Cobrada->value)
            ->whereBetween('ventas.fecha_operacion', [$desde, $hasta]);
    }
}
