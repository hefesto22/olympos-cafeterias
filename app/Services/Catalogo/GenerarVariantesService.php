<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Models\AtributoValor;
use App\Models\Producto;
use App\Models\Variante;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Genera las variantes de un producto a partir de las combinaciones de sus
 * atributos (§8.2).
 *
 * Por qué existe como Service y no como método del modelo: es la ÚNICA puerta
 * que escribe variantes (§11). Tres cosas tienen que pasar juntas o no pasar:
 * la fila en `variantes`, su `clave_atributos` y sus filas en el pivote. Si se
 * desincronizan, el único compuesto deja de proteger y se cuelan variantes
 * duplicadas que la cajera ve como dos botones idénticos.
 *
 * Un producto sin atributos que generen variante recibe UNA variante única
 * implícita con `clave_atributos = ''`. Así una dona sin tamaños se maneja
 * igual que un latte con tres, sin bifurcar el código (§8.2).
 */
final class GenerarVariantesService
{
    /**
     * Crea o actualiza las variantes del producto.
     *
     * Idempotente: correrlo dos veces con los mismos datos no duplica nada,
     * porque hace match por `(producto_id, clave_atributos)` — el mismo par
     * que protege el único de la base.
     *
     * @param array<int, array<int, int>> $gruposDeValores ids de atributo_valores
     *                                                     agrupados POR ATRIBUTO.
     *                                                     Ej: [[1,2,3], [7,8]] = 3 tamaños × 2 tipos
     * @param array<string, mixed> $datosBase precio_venta, costo, tasa_isv,
     *                                        controla_existencia comunes a todas
     *
     * @return Collection<int, Variante>
     */
    public function paraProducto(Producto $producto, array $gruposDeValores, array $datosBase = []): Collection
    {
        $combinaciones = $this->combinar($gruposDeValores);

        return DB::transaction(function () use ($producto, $combinaciones, $datosBase): Collection {
            /** @var Collection<int, Variante> $variantes */
            $variantes = new Collection;

            foreach ($combinaciones as $combinacion) {
                $variantes->push($this->crearUna($producto, $combinacion, $datosBase));
            }

            return $variantes;
        });
    }

    /**
     * Producto cartesiano de los grupos de valores.
     *
     * [[1,2],[7,8]] → [[1,7],[1,8],[2,7],[2,8]]
     *
     * Sin grupos devuelve UNA combinación vacía, no cero combinaciones: ese es
     * el caso de la variante única implícita, y devolver un arreglo vacío
     * dejaría al producto sin nada que vender.
     *
     * @param array<int, array<int, int>> $grupos
     *
     * @return array<int, array<int, int>>
     */
    private function combinar(array $grupos): array
    {
        $grupos = array_values(array_filter($grupos, static fn (array $g): bool => $g !== []));

        if ($grupos === []) {
            return [[]];
        }

        $resultado = [[]];

        foreach ($grupos as $grupo) {
            $nuevo = [];

            foreach ($resultado as $parcial) {
                foreach ($grupo as $valorId) {
                    $nuevo[] = [...$parcial, (int) $valorId];
                }
            }

            $resultado = $nuevo;
        }

        return $resultado;
    }

    /**
     * @param array<int, int> $atributoValorIds
     * @param array<string, mixed> $datosBase
     */
    private function crearUna(Producto $producto, array $atributoValorIds, array $datosBase): Variante
    {
        $clave = Variante::construirClaveAtributos($atributoValorIds);

        $variante = Variante::updateOrCreate(
            ['producto_id' => $producto->id, 'clave_atributos' => $clave],
            [
                ...$datosBase,
                'nombre_variante' => $this->nombrar($atributoValorIds),
                'sku'             => $this->skuUnico($producto, $clave),
            ]
        );

        // sync y no attach: reconstruye el pivote desde cero para que jamás
        // quede un valor viejo colgando si la combinación cambió.
        $variante->valores()->sync($atributoValorIds);

        return $variante;
    }

    /**
     * Nombre legible para la pantalla de venta: "12 oz · Molido".
     * Se desnormaliza en la variante para no pagar un JOIN en el camino caliente.
     *
     * @param array<int, int> $atributoValorIds
     */
    private function nombrar(array $atributoValorIds): ?string
    {
        if ($atributoValorIds === []) {
            return null;
        }

        $valores = AtributoValor::query()
            ->whereIn('id', $atributoValorIds)
            ->orderBy('atributo_id')
            ->orderBy('orden')
            ->pluck('valor')
            ->all();

        return implode(' · ', $valores);
    }

    /**
     * SKU legible y único GLOBAL.
     *
     * Se arma del nombre del producto más la clave de la combinación
     * ("LATTE-3-7"). Si ya existe —dos productos distintos pueden llamarse
     * parecido— se le agrega un sufijo incremental. El loop toca la base, pero
     * corre al guardar el catálogo, nunca en la pantalla de venta.
     */
    private function skuUnico(Producto $producto, string $clave): string
    {
        $existente = Variante::withTrashed()
            ->where('producto_id', $producto->id)
            ->where('clave_atributos', $clave)
            ->value('sku');

        if (is_string($existente) && $existente !== '') {
            return $existente;
        }

        $base = Str::upper(Str::slug($producto->nombre));
        $base = Str::limit($base, 24, '');
        $candidato = $clave === '' ? $base : "{$base}-{$clave}";

        $intento = $candidato;
        $sufijo = 1;

        while (Variante::withTrashed()->where('sku', $intento)->exists()) {
            $sufijo++;
            $intento = "{$candidato}-{$sufijo}";
        }

        return $intento;
    }
}
