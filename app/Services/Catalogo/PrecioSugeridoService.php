<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Models\Categoria;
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
 * solo a espaldas de la etiqueta del estante; la dueña lo ve en Existencias y
 * en la entrada, y lo acepta para uno o para muchos.
 *
 * ── La cuenta ────────────────────────────────────────────────────────────
 *   sin ISV = costo × (1 + ganancia)          costo L 40, ganancia 20 % → L 48
 *   precio  = sin ISV × (1 + tasa ISV)        × 1.15 → L 55.20
 *   redondeado HACIA ARRIBA a L 0.50          → L 55.50
 *
 * El costo es el promedio ponderado de la existencia, sin ISV (§8.3 #7). El
 * precio de lista lleva ISV incluido (§8.3 #2). Se redondea hacia arriba
 * porque hacia abajo se come la ganancia, y a L 0.50 porque es lo que se
 * puede dar de vuelto en el mostrador sin monedas de 5 y 10 centavos.
 *
 * Solo para la variante BASE: el fardo tiene su propio precio, normalmente
 * con menos ganancia por unidad, y eso lo decide la dueña.
 */
final class PrecioSugeridoService
{
    public const REDONDEO = '0.50';

    /**
     * La ganancia que manda: la del producto, o la de su categoría.
     */
    public function ganancia(Producto $producto): ?string
    {
        if ($producto->ganancia !== null) {
            return $producto->ganancia;
        }

        $categoria = $producto->categoria;

        return $categoria instanceof Categoria ? $categoria->ganancia : null;
    }

    /**
     * El precio con ISV que daría esa ganancia, o null si no hay ganancia
     * configurada o todavía no hay costo.
     */
    public function sugerido(Variante $base, mixed $costo): ?string
    {
        $ganancia = $this->ganancia($base->producto);

        if ($ganancia === null || Dinero::comparar($costo ?? 0, '0') <= 0) {
            return null;
        }

        $sinIsv = Dinero::multiplicar($costo, Dinero::sumar('1', Dinero::dividir($ganancia, '100')));
        $conIsv = Dinero::multiplicar($sinIsv, Dinero::sumar('1', $base->tasa_isv));

        return self::redondearHaciaArriba($conIsv, self::REDONDEO);
    }

    /**
     * El sugerido de una fila de Existencias, si es distinto del precio de
     * hoy. Null = no hay nada que proponer.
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
                $nuevo = $this->propuesta($fila);

                if ($nuevo === null) {
                    continue;
                }

                $variante = $fila->variante;
                $antes = $variante->precio_venta;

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

            return $cambiados;
        });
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
