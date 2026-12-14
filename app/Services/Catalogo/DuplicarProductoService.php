<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Exceptions\CatalogoException;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Producto;
use App\Models\Variante;
use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\NombreDeProducto;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DUPLICAR UN PRODUCTO (6-dic-2026): los sabores hermanos.
 *
 * Mauricio, sobre las malteadas: el precio de los sabores es "igual,
 * editable". Se carga Vainilla completa —categoría, precio, ganancia,
 * presentaciones— y se duplica como Chocolate y Fresa: solo cambia el nombre
 * y el código que trae cada una. Después cada uno se edita aparte.
 *
 * No copia: existencias (el producto nuevo nace en cero), fotos, ni ventas.
 * Copia el costo de hoy como costo inicial: mientras no entre mercadería, el
 * sugerido y el margen salen de ahí.
 *
 * Pasa por GuardarMatrizVariantesService, la misma puerta que el formulario:
 * los códigos se validan igual (§9.F2) y los empaques se enganchan igual.
 */
final class DuplicarProductoService
{
    public function __construct(
        private readonly GuardarMatrizVariantesService $matriz,
        private readonly SurtidoService $surtido,
    ) {}

    /**
     * 6-dic-2026, «otro tamaño»: la MALTEADA SULA MEDIO LITRO sale de la
     * PAJILLA con los mismos sabores y presentaciones, pero su caja trae 12 y
     * cuesta otra cosa. `$cambios` dice, por variante original, lo que el
     * nuevo trae distinto: `factor_base` (cuántas trae la caja), `costo` (el
     * inicial de la unidad) y `precio_venta`. `$surtidaTotal` es cuántas trae
     * la caja surtida del nuevo: se reparte parejo entre los mismos sabores.
     *
     * @param array<int|string, mixed> $codigos por id de la variante ORIGINAL; vacío = sin código propio
     * @param array<int, array<string, mixed>> $cambios por id de la variante ORIGINAL
     */
    public function duplicar(Producto $original, string $nombre, array $codigos = [], array $cambios = [], ?string $surtidaTotal = null): Producto
    {
        $nombre = trim($nombre);

        if ($nombre === '') {
            throw CatalogoException::duplicadoInvalido('ponele nombre al nuevo.');
        }

        // Sin mayúsculas ni tildes (14-dic-2026): ver `NombreDeProducto`.
        $repetido = NombreDeProducto::ocupado($nombre);

        if ($repetido !== null) {
            throw CatalogoException::duplicadoInvalido("ya hay un producto que se llama «{$repetido}».");
        }

        $variantes = $this->variantesDe($original);

        if ($variantes->isEmpty()) {
            throw CatalogoException::duplicadoInvalido("«{$original->nombre}» no tiene presentaciones activas.");
        }

        return DB::transaction(function () use ($original, $nombre, $codigos, $cambios, $surtidaTotal, $variantes): Producto {
            $nuevo = Producto::query()->create([
                'tipo_producto_id'     => $original->tipo_producto_id,
                'categoria_id'         => $original->categoria_id,
                'marca_id'             => $original->marca_id,
                'unidad_id'            => $original->unidad_id,
                'nombre'               => $nombre,
                'slug'                 => $this->slugLibre($nombre),
                'descripcion'          => $original->descripcion,
                'activo'               => true,
                'publicar_en_catalogo' => $original->publicar_en_catalogo,
                'orden_menu'           => $original->orden_menu,
                'ganancia'             => $original->ganancia,
                'controla_vencimiento' => $original->controla_vencimiento,
            ]);

            // La caja surtida de un producto con sabores no va en la matriz:
            // se copia al final, con lo que trae de cada sabor nuevo.
            $surtidaInterna = $variantes->first(static fn (Variante $v): bool => $v->clave_atributos === Variante::CLAVE_SURTIDA);
            $variantesDeMatriz = $variantes->reject(static fn (Variante $v): bool => $v->clave_atributos === Variante::CLAVE_SURTIDA);

            $costos = $this->surtido->costosVigentes(
                $variantesDeMatriz->map(static fn (Variante $v): int => $v->varianteDeExistencia()->id)->unique()->values()->all()
            );

            $filas = [];

            foreach ($variantesDeMatriz as $variante) {
                $base = $variante->base;
                $esEmpaque = $variante->variante_base_id !== null && $base instanceof Variante;
                $deExistencia = $variante->varianteDeExistencia()->id;
                $costoBase = $this->numero($cambios[$deExistencia]['costo'] ?? null) ?? $costos[$deExistencia] ?? $variante->costo;
                $factor = $this->numero($cambios[$variante->id]['factor_base'] ?? null) ?? $variante->factor_base;
                $precio = $this->numero($cambios[$variante->id]['precio_venta'] ?? null);
                $codigo = $codigos[$variante->id] ?? null;

                $filas[] = [
                    'clave'               => $variante->clave_atributos,
                    'valores'             => $variante->valores->pluck('id')->all(),
                    'codigo'              => is_string($codigo) ? $codigo : '',
                    'base'                => $esEmpaque ? $base->clave_atributos : null,
                    'factor_base'         => $factor,
                    'precio_venta'        => $precio !== null ? Dinero::redondear($precio) : $variante->precio_venta,
                    'costo'               => $esEmpaque ? Dinero::redondear(Dinero::multiplicar($costoBase, $factor), 4) : $costoBase,
                    'ganancia'            => $variante->ganancia,
                    'tasa_isv'            => $variante->tasa_isv,
                    'controla_existencia' => $variante->controla_existencia,
                    'activo'              => true,
                ];
            }

            $this->matriz->guardar($nuevo, $filas);

            // La caja surtida trae lo mismo, o lo que se dijo repartido parejo.
            if ($surtidaInterna instanceof Variante) {
                $trae = $this->trae($surtidaInterna, $variantesDeMatriz);
                $total = $this->numero($surtidaTotal);

                if ($total !== null && Dinero::comparar($total, Dinero::sumar('0', ...array_values($trae)), Cantidad::ESCALA) !== 0) {
                    $trae = $this->surtido->repartir($total, array_keys($trae));
                }

                $this->surtido->guardarCajaDelProducto(
                    $nuevo,
                    true,
                    is_string($codigos[$surtidaInterna->id] ?? null) ? $codigos[$surtidaInterna->id] : null,
                    $this->precioDeSurtida($surtidaInterna, $filas, $total),
                    $trae,
                );

                return $nuevo;
            }

            $surtida = $variantes->first();

            if ($surtida instanceof Variante && $surtida->componentes->isNotEmpty()) {
                $this->surtido->guardarDeProducto($nuevo, $surtida->componentes
                    ->map(static fn ($c): array => ['componente_id' => $c->componente_id, 'cantidad' => $c->cantidad])
                    ->all());
            }

            return $nuevo;
        });
    }

    /**
     * Cuántas trae de cada sabor la caja surtida del producto original, por
     * id de sabor: así cae en el sabor del mismo nombre del nuevo.
     *
     * @param Collection<int, Variante> $variantes las del original
     *
     * @return array<int, string>
     */
    private function trae(Variante $surtida, Collection $variantes): array
    {
        $trae = [];

        foreach ($surtida->componentes as $componente) {
            $unidad = $variantes->firstWhere('id', $componente->componente_id);
            $sabor = $unidad instanceof Variante
                ? $unidad->valores->first(static fn (AtributoValor $v): bool => $v->atributo instanceof Atributo && $v->atributo->valores_libres)
                : null;

            if ($sabor !== null) {
                $trae[(int) $sabor->id] = $componente->cantidad;
            }
        }

        return $trae;
    }

    /**
     * El precio de la caja surtida del nuevo: el de su caja que trae lo
     * mismo (la caja de 12 a L 372 → la surtida de 12 también), o el de la
     * original si no hay una igual.
     *
     * @param list<array<string, mixed>> $filas las del nuevo
     */
    private function precioDeSurtida(Variante $original, array $filas, ?string $total): string
    {
        foreach ($filas as $fila) {
            if ($total !== null && filled($fila['base'] ?? null) && is_numeric($fila['factor_base'] ?? null)
                && Dinero::comparar((string) $fila['factor_base'], $total, Cantidad::ESCALA) === 0 && is_numeric($fila['precio_venta'] ?? null)) {
                return (string) $fila['precio_venta'];
            }
        }

        return $original->precio_venta;
    }

    /**
     * Un número que llegó del formulario, o null.
     */
    private function numero(mixed $valor): ?string
    {
        return is_numeric($valor) ? (string) $valor : null;
    }

    /**
     * Las presentaciones activas, la principal primero y los empaques de
     * chico a grande: el mismo orden que el formulario.
     *
     * @return Collection<int, Variante>
     */
    public function variantesDe(Producto $producto): Collection
    {
        return $producto->variantes()
            ->where('activo', true)
            ->with(['valores:id,atributo_id,valor', 'valores.atributo:id,valores_libres', 'base', 'componentes', 'codigoPrincipal'])
            // Los sabores en el orden en que se cargaron.
            ->orderBy('id')
            ->get()
            ->sortBy([
                // La caja surtida al final: no es la principal de nada.
                static fn (Variante $a, Variante $b): int => ($a->clave_atributos === Variante::CLAVE_SURTIDA) <=> ($b->clave_atributos === Variante::CLAVE_SURTIDA),
                static fn (Variante $a, Variante $b): int => ($a->variante_base_id !== null) <=> ($b->variante_base_id !== null),
                static fn (Variante $a, Variante $b): int => Dinero::comparar($a->factor_base, $b->factor_base),
            ])
            ->values();
    }

    private function slugLibre(string $nombre): string
    {
        $slug = Str::slug($nombre) ?: 'producto';

        while (Producto::query()->withTrashed()->where('slug', $slug)->exists()) {
            $slug = Str::slug($nombre).'-'.Str::lower(Str::random(4));
        }

        return $slug;
    }
}
