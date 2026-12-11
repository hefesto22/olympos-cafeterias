<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Exceptions\InventarioException;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\Variante;
use App\Support\Cantidad;
use App\Support\Dinero;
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
     * @param array<string, mixed> $datosBase valores comunes a todas las variantes
     * @param array<string, array<string, mixed>> $datosPorClave overrides por combinación,
     *                                                           indexados por clave_atributos.
     *                                                           Ej: ['3' => ['precio_venta' => '45.00']]
     *
     * @return Collection<int, Variante>
     */
    public function paraProducto(
        Producto $producto,
        array $gruposDeValores,
        array $datosBase = [],
        array $datosPorClave = [],
    ): Collection {
        $combinaciones = $this->combinar($gruposDeValores);

        return DB::transaction(function () use ($producto, $combinaciones, $datosBase, $datosPorClave): Collection {
            /** @var Collection<int, Variante> $variantes */
            $variantes = new Collection;

            foreach ($combinaciones as $combinacion) {
                $clave = Variante::construirClaveAtributos($combinacion);

                /*
                 * Los overrides por combinación son lo que hace esto usable de
                 * verdad: un latte de 8 oz no cuesta lo mismo que uno de 16, y
                 * §10.7 exige que la dueña edite precio y SKU fila por fila
                 * ANTES de guardar.
                 */
                $datos = [...$datosBase, ...($datosPorClave[$clave] ?? [])];

                $variantes->push($this->crearUna($producto, $combinacion, $datos));
            }

            return $variantes;
        });
    }

    /**
     * Devuelve la matriz de variantes que se generaría, SIN tocar la base.
     *
     * Alimenta la previsualización de §10.7: la dueña tiene que ver las 12
     * variantes antes de crearlas, no descubrirlas después. Se llama en cada
     * cambio de los checkboxes del formulario, así que no escribe nada.
     *
     * @param array<int, array<int, int>> $gruposDeValores
     *
     * @return array<int, array{clave: string, nombre: string|null, valores: array<int, int>}>
     */
    public function previsualizar(array $gruposDeValores): array
    {
        $filas = [];

        foreach ($this->combinar($gruposDeValores) as $combinacion) {
            $filas[] = [
                'clave'   => Variante::construirClaveAtributos($combinacion),
                'nombre'  => $this->nombrar($combinacion),
                'valores' => $combinacion,
            ];
        }

        return $filas;
    }

    /**
     * Engancha una presentación a la variante de la que descuenta: el fardo
     * de 24 a la Coca suelta (13-oct-2026). `$base` null = lleva su propia
     * existencia.
     *
     * Reglas que la base de datos no puede ver sola:
     *   · la base es del MISMO producto;
     *   · un solo nivel: la base no tiene base, y una variante que ya es base
     *     de otras no puede pasar a descontar de una tercera;
     *   · una variante con existencia propia no se engancha: esas unidades
     *     quedarían huérfanas. Primero se ajustan a cero.
     */
    public function enlazarPresentacion(Variante $variante, ?Variante $base, string $factor = '1'): void
    {
        $nombre = trim(($variante->producto->nombre ?? '').' '.($variante->nombre_variante ?? ''));

        if (! $base instanceof Variante) {
            if ($variante->variante_base_id !== null) {
                $variante->update(['variante_base_id' => null, 'factor_base' => '1']);
            }

            return;
        }

        $factorLeido = Cantidad::leer($factor);

        $razon = match (true) {
            $base->is($variante)                          => 'no puede descontar de sí misma.',
            $base->producto_id !== $variante->producto_id => 'es de otro producto.',
            $base->variante_base_id !== null              => 'esa presentación ya descuenta de otra; se engancha a la que lleva la existencia.',
            $variante->presentaciones()->exists()         => 'otras presentaciones ya descuentan de esta.',
            $factorLeido === null                         => 'la cantidad que trae tiene que ser mayor que cero.',
            default                                       => null,
        };

        if ($razon !== null) {
            throw InventarioException::baseInvalida($nombre, $razon);
        }

        $conExistenciaPropia = $variante->variante_base_id === null && Existencia::query()
            ->where('variante_id', $variante->id)
            ->where('cantidad', '!=', 0)
            ->exists();

        if ($conExistenciaPropia) {
            throw InventarioException::baseInvalida($nombre, 'tiene existencia propia. Ajustala a cero antes de engancharla.');
        }

        $variante->update([
            'variante_base_id' => $base->id,
            'factor_base'      => Dinero::redondear((string) $factorLeido, Cantidad::ESCALA),
        ]);

        /*
         * 6-dic-2026: la presentación nace suelta y con su fila en cero
         * (Variante::booted) antes de engancharse. Ya enganchada descuenta de
         * su base: esa fila vacía sobra y salía en Existencias como otro
         * producto. Solo se borra si nunca tuvo movimientos.
         */
        Existencia::query()
            ->where('variante_id', $variante->id)
            ->where('cantidad', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('movimientos_inventario')
                ->whereColumn('movimientos_inventario.variante_id', 'existencias.variante_id')
                ->whereColumn('movimientos_inventario.tienda_id', 'existencias.tienda_id'))
            ->delete();
    }

    /**
     * Desactiva las variantes cuya combinación ya no está entre las vigentes.
     *
     * NO las borra. §10.7 permite descartar combinaciones que la tienda no
     * maneja, pero una variante puede tener ventas históricas colgando y
     * borrarla dejaría líneas apuntando a la nada. Se apaga: desaparece de la
     * pantalla de venta y el histórico sigue cuadrando (§8.4, snapshots
     * inmutables).
     *
     * @param array<int, string> $clavesVigentes
     */
    public function desactivarSobrantes(Producto $producto, array $clavesVigentes): int
    {
        return Variante::query()
            ->where('producto_id', $producto->id)
            ->whereNotIn('clave_atributos', $clavesVigentes)
            ->where('activo', true)
            ->update(['activo' => false]);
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
    public function nombrar(array $atributoValorIds): ?string
    {
        if ($atributoValorIds === []) {
            return null;
        }

        // El sabor va primero (6-dic-2026): «Vainilla · Caja», no «Caja · Vainilla».
        $valores = AtributoValor::query()
            ->join('atributos', 'atributos.id', '=', 'atributo_valores.atributo_id')
            ->whereIn('atributo_valores.id', $atributoValorIds)
            ->orderByDesc('atributos.valores_libres')
            ->orderBy('atributo_valores.atributo_id')
            ->orderBy('atributo_valores.orden')
            ->pluck('atributo_valores.valor')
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

    /**
     * El id del sabor escrito en el producto (6-dic-2026): «vainilla» encuentra
     * «Vainilla» si ya existe; si no, lo crea. Los sabores no son una lista
     * fija como la presentación: cada producto escribe los suyos.
     */
    public function valorLibre(int $atributoId, string $texto): ?int
    {
        $texto = Str::ucfirst(trim((string) preg_replace('/\s+/u', ' ', $texto)));

        if ($texto === '' || ! Atributo::query()->whereKey($atributoId)->where('valores_libres', true)->exists()) {
            return null;
        }

        $existente = AtributoValor::query()
            ->where('atributo_id', $atributoId)
            ->whereRaw('lower(valor) = ?', [mb_strtolower($texto)])
            ->value('id');

        if (is_numeric($existente)) {
            return (int) $existente;
        }

        return AtributoValor::query()->firstOrCreate(
            ['atributo_id' => $atributoId, 'valor' => Str::limit($texto, 60, '')],
            ['orden' => 0],
        )->id;
    }

    /**
     * Le cambia la combinación a una variante que ya existe, sin perder su
     * existencia, sus códigos ni sus ventas (6-dic-2026): la «Unidad» de una
     * malteada con mercadería pasa a ser «Vainilla · Unidad» al agregarle
     * sabores. Si otra variante del producto ya tiene esa combinación, no
     * toca nada y devuelve false.
     *
     * @param array<int, int> $atributoValorIds
     */
    public function reclavar(Variante $variante, array $atributoValorIds): bool
    {
        $clave = Variante::construirClaveAtributos($atributoValorIds);

        if ($variante->clave_atributos === $clave) {
            return true;
        }

        $ocupada = Variante::withTrashed()
            ->where('producto_id', $variante->producto_id)
            ->where('clave_atributos', $clave)
            ->exists();

        if ($ocupada) {
            return false;
        }

        DB::transaction(function () use ($variante, $clave, $atributoValorIds): void {
            $variante->update([
                'clave_atributos' => $clave,
                'nombre_variante' => $this->nombrar($atributoValorIds),
            ]);

            $variante->valores()->sync($atributoValorIds);
        });

        return true;
    }

    /**
     * La caja surtida de un producto con sabores (6-dic-2026): una variante
     * más, sin existencia propia, con su clave fija. Lo que trae lo escribe
     * SurtidoService.
     *
     * @param array<string, mixed> $datos precio_venta, costo, tasa_isv, activo
     */
    public function surtidaDe(Producto $producto, array $datos): Variante
    {
        $variante = Variante::updateOrCreate(
            ['producto_id' => $producto->id, 'clave_atributos' => Variante::CLAVE_SURTIDA],
            [
                ...$datos,
                'nombre_variante'     => 'Caja surtida',
                'controla_existencia' => false,
                'variante_base_id'    => null,
                'factor_base'         => '1',
                'sku'                 => $this->skuUnico($producto, Variante::CLAVE_SURTIDA),
            ]
        );

        $variante->valores()->sync([]);

        return $variante;
    }
}
