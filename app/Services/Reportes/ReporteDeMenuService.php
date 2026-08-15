<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use App\Enums\EstadoVenta;
use App\Models\Venta;
use App\Support\Dinero;
use Illuminate\Database\Query\Builder;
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
     * Lo más vendido del período, por unidades.
     *
     * @return array<int, array{descripcion: string, unidades: string, total: string, margen: string}>
     */
    public function masVendidos(string $desde, string $hasta, int $limite = 15): array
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
            ->orderByDesc('unidades')
            ->limit($limite)
            ->get();

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = [
                'descripcion' => (string) $fila->descripcion,
                'unidades'    => Dinero::redondear($fila->unidades, 0),
                'total'       => Dinero::redondear($fila->total),
                'margen'      => Dinero::redondear($fila->margen),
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
