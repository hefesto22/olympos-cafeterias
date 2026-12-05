<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Models\Existencia;
use App\Models\Producto;
use App\Models\User;
use App\Models\Variante;
use App\Support\Dinero;
use Illuminate\Support\Facades\DB;

/**
 * Precio de venta sugerido por la ganancia sobre el costo (3-dic-2026).
 *
 * "Ingresar el costo de compra y calcular automáticamente el precio de
 * venta". Decisión: SUGERIDO, y se aplica con un clic. El precio nunca cambia
 * solo a espaldas de la etiqueta del estante; la dueña lo ve en Existencias,
 * en la entrada y en el producto, y lo acepta para uno o para muchos.
 *
 * ── La cuenta ────────────────────────────────────────────────────────────
 *   costo   = costo de la base × lo que trae   libra L 40; arroba (25) L 1,000
 *   sin ISV = costo × (1 + ganancia)          costo L 40, ganancia 20 % → L 48
 *   precio  = sin ISV × (1 + tasa ISV)        × 1.15 → L 55.20
 *   redondeado HACIA ARRIBA a L 0.50          → L 55.50
 *
 * El costo es el promedio ponderado de la existencia, sin ISV (§8.3 #7). El
 * precio de lista lleva ISV incluido (§8.3 #2). Se redondea hacia arriba
 * porque hacia abajo se come la ganancia, y a L 0.50 porque es lo que se
 * puede dar de vuelto en el mostrador sin monedas de 5 y 10 centavos.
 *
 * ── La ganancia (5-dic-2026) ─────────────────────────────────────────────
 * La de la presentación, o la del producto. Ya no hay de categoría: "si cada
 * producto ya tiene su propia ganancia no tiene sentido que la tenga en
 * categorías". Y cada presentación puede llevar la suya, porque quien compra
 * el quintal no paga el 20 % de la libra sino el 15.
 *
 * Una presentación con precio CERO no se toca: es la que solo se compra (el
 * quintal que llega del proveedor y se vende por libra).
 */
final class PrecioSugeridoService
{
    public const REDONDEO = '0.50';

    /**
     * La ganancia que manda: la de la presentación, o la del producto.
     */
    public function ganancia(Producto $producto, ?Variante $variante = null): ?string
    {
        if ($variante instanceof Variante && $variante->ganancia !== null) {
            return $variante->ganancia;
        }

        return $producto->ganancia;
    }

    /**
     * El precio con ISV que daría esa ganancia, o null si no hay ganancia
     * configurada o todavía no hay costo.
     *
     * `$costoDeLaBase` es lo que cuesta UNA unidad de la base (la libra): la
     * arroba cuesta eso por 25. Para la base misma, el factor es 1.
     */
    public function sugerido(Variante $variante, mixed $costoDeLaBase): ?string
    {
        $ganancia = $this->ganancia($variante->producto, $variante);

        if ($ganancia === null || Dinero::comparar($costoDeLaBase ?? 0, '0') <= 0) {
            return null;
        }

        return self::precioPara(
            Dinero::multiplicar($costoDeLaBase, self::factorDe($variante)),
            $ganancia,
            $variante->tasa_isv,
        );
    }

    /**
     * La cuenta pura, sin modelos: la usa también el formulario del producto
     * mientras la dueña escribe la ganancia.
     */
    public static function precioPara(mixed $costo, mixed $ganancia, mixed $tasaIsv): string
    {
        $sinIsv = Dinero::multiplicar($costo, Dinero::sumar('1', Dinero::dividir($ganancia ?? 0, '100')));
        $conIsv = Dinero::multiplicar($sinIsv, Dinero::sumar('1', $tasaIsv ?? 0));

        return self::redondearHaciaArriba($conIsv, self::REDONDEO);
    }

    /**
     * El sugerido de la BASE de una fila de Existencias, si es distinto del
     * precio de hoy. Null = no hay nada que proponer. Es el que se ve en la
     * columna de precio.
     */
    public function propuesta(Existencia $fila): ?string
    {
        $sugerido = $this->sugerido($fila->variante, $fila->costo_promedio);

        if ($sugerido === null || Dinero::comparar($sugerido, $fila->variante->precio_venta) === 0) {
            return null;
        }

        return $sugerido;
    }

    /**
     * Todo lo que cambiaría en una fila de Existencias: la base y cada
     * presentación activa que se vende (la arroba, el quintal, el fardo), cada
     * una con su ganancia. Vacío = nada que proponer.
     *
     * @return list<array{variante: Variante, antes: string, precio: string}>
     */
    public function propuestas(Existencia $fila): array
    {
        $base = $fila->variante;
        $salida = [];

        foreach ([$base, ...$base->presentaciones->all()] as $variante) {
            if ($variante !== $base) {
                if (! $variante->activo || Dinero::comparar($variante->precio_venta, '0') <= 0) {
                    continue;
                }

                $variante->setRelation('producto', $base->producto);
            }

            $sugerido = $this->sugerido($variante, $fila->costo_promedio);

            if ($sugerido !== null && Dinero::comparar($sugerido, $variante->precio_venta) !== 0) {
                $salida[] = ['variante' => $variante, 'antes' => $variante->precio_venta, 'precio' => $sugerido];
            }
        }

        return $salida;
    }

    /**
     * Aplica el sugerido a las filas marcadas. Cada cambio queda en la
     * bitácora con el precio de antes, el de después y quién lo cambió: es uno
     * de los tres eventos que la dueña va a querer auditar (§13.2).
     *
     * @param iterable<Existencia> $filas
     *
     * @return int Cuántos precios cambiaron.
     */
    public function aplicar(iterable $filas, User $usuario): int
    {
        return DB::transaction(function () use ($filas, $usuario): int {
            $cambiados = 0;

            foreach ($filas as $fila) {
                foreach ($this->propuestas($fila) as ['variante' => $variante, 'antes' => $antes, 'precio' => $nuevo]) {
                    $variante->update(['precio_venta' => $nuevo]);

                    activity('precios')
                        ->performedOn($variante)
                        ->causedBy($usuario)
                        ->event('updated')
                        ->withChanges([
                            'attributes' => ['precio_venta' => $nuevo],
                            'old'        => ['precio_venta' => $antes],
                        ])
                        ->withProperties(['motivo' => 'Precio sugerido por la ganancia sobre el costo'])
                        ->log('Precio actualizado al sugerido');

                    $cambiados++;
                }
            }

            return $cambiados;
        });
    }

    private static function factorDe(Variante $variante): string
    {
        return $variante->variante_base_id !== null ? $variante->factor_base : '1';
    }

    /**
     * Hacia arriba al múltiplo de `paso`: 55.20 → 55.50, 55.50 → 55.50.
     */
    public static function redondearHaciaArriba(mixed $valor, string $paso): string
    {
        $valor = Dinero::n($valor);
        $paso = Dinero::n($paso);

        $veces = bcdiv($valor, $paso, 0);

        if (bccomp(bcmul($veces, $paso, Dinero::ESCALA_INTERNA), $valor, Dinero::ESCALA_INTERNA) < 0) {
            $veces = bcadd($veces, '1', 0);
        }

        return Dinero::redondear(bcmul($veces, $paso, Dinero::ESCALA_INTERNA));
    }
}
