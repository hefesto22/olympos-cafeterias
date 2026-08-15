<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Domain\Venta\LineaCalculada;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\VentaCalculada;
use App\Support\Dinero;

/**
 * Calcula los totales de una venta (§8.3).
 *
 * Función pura: no toca base de datos, no toca Eloquent, no toca el reloj. Se
 * puede probar cada regla de dinero sin levantar nada, y por eso sus tests
 * corren en milisegundos y no hay excusa para no ejecutarlos.
 *
 * ── Las tres reglas duras que implementa ─────────────────────────────────
 *
 * 1. EL PRECIO YA TRAE EL ISV (§8.3 #2). El desglose se calcula HACIA ATRÁS:
 *        base = total / (1 + tasa)
 *        isv  = total − base
 *    Nunca `isv = base × tasa` sumado al total: eso desvía un centavo respecto
 *    de la etiqueta, y la clienta reclama contra lo que dice el estante.
 *    Calcular el isv como resta garantiza que `base + isv` cuadre EXACTO.
 *
 * 2. EL DESCUENTO GLOBAL SE PRORRATEA POR LÍNEA (§8.3 #8), proporcional al
 *    subtotal de cada una. Sin prorratear, el desglose de ISV no cuadra:
 *    ¿de cuál tasa se descuenta si la venta tiene una bebida al 15% y una
 *    cerveza al 18%?
 *
 * 3. EL RESIDUO DE REDONDEO VA A LA LÍNEA DE MAYOR SUBTOTAL. Repartir 10.00
 *    entre tres líneas da 3.33 + 3.33 + 3.33 = 9.99: falta un centavo. Ese
 *    centavo tiene que caer en algún lado, y ponerlo en la línea más grande es
 *    lo que menos distorsiona.
 *
 * ── Los modificadores suman al precio unitario ───────────────────────────
 * Un shot extra encarece la bebida ANTES de multiplicar por la cantidad: dos
 * lattes con leche de almendra pagan el recargo dos veces. El modificador no
 * tiene tasa propia; hereda la de la línea (D5).
 */
final class CalculadoraDeVenta
{
    /**
     * @param array<int, LineaDeVenta> $lineas
     */
    public function calcular(array $lineas, string $descuentoGlobal = '0'): VentaCalculada
    {
        if ($lineas === []) {
            $cero = Dinero::redondear(0);

            return new VentaCalculada([], $cero, $cero, $cero, $cero, $cero);
        }

        // ── 1. Total bruto de cada línea, con modificadores y descuento propio
        $brutos = [];

        foreach ($lineas as $i => $linea) {
            $precioConExtras = Dinero::sumar(
                $linea->precioUnitario,
                ...array_map(
                    static fn (array $m): string => $m['precio_extra'],
                    $linea->modificadores,
                )
            );

            $bruto = Dinero::multiplicar($precioConExtras, $linea->cantidad);
            $conDescuento = Dinero::restar($bruto, $linea->descuento);

            // Un descuento de línea mayor que la línea dejaría un total
            // negativo, y el CHECK de la base lo rechazaría al guardar.
            $brutos[$i] = Dinero::esNegativo($conDescuento) ? Dinero::n(0) : $conDescuento;
        }

        $subtotal = Dinero::sumar(...$brutos);

        // ── 2. Prorrateo del descuento global
        $descuento = Dinero::esNegativo($descuentoGlobal) ? Dinero::n(0) : Dinero::n($descuentoGlobal);

        if (Dinero::comparar($descuento, $subtotal) > 0) {
            // Nadie regala más de lo que vale la venta.
            $descuento = $subtotal;
        }

        $prorrateo = $this->prorratear($descuento, $brutos, $subtotal);

        // ── 3. Desglose hacia atrás, línea por línea
        $calculadas = [];
        $sumaBases = Dinero::n(0);
        $sumaIsv = Dinero::n(0);
        $sumaTotales = Dinero::n(0);

        foreach ($lineas as $i => $linea) {
            $totalLinea = Dinero::redondear(Dinero::restar($brutos[$i], $prorrateo[$i]));

            $base = Dinero::redondear(
                Dinero::dividir($totalLinea, Dinero::sumar('1', $linea->tasaIsv))
            );

            // isv como RESTA, no como base × tasa: así base + isv === total,
            // exacto, sin importar cómo caiga el redondeo.
            $isv = Dinero::redondear(Dinero::restar($totalLinea, $base));

            $calculadas[] = new LineaCalculada(
                origen: $linea,
                precioUnitario: Dinero::redondear($linea->precioUnitario),
                descuento: Dinero::redondear(Dinero::sumar($linea->descuento, $prorrateo[$i])),
                base: $base,
                isv: $isv,
                total: $totalLinea,
                modificadores: $linea->modificadores,
            );

            $sumaBases = Dinero::sumar($sumaBases, $base);
            $sumaIsv = Dinero::sumar($sumaIsv, $isv);
            $sumaTotales = Dinero::sumar($sumaTotales, $totalLinea);
        }

        /*
         * Los totales de la venta son la SUMA DE LAS LÍNEAS YA REDONDEADAS, no
         * un cálculo aparte sobre el gran total. Si se calcularan por separado,
         * el ticket podría mostrar líneas que suman 99.99 y un total de 100.00.
         */
        return new VentaCalculada(
            lineas: $calculadas,
            subtotal: Dinero::redondear($subtotal),
            descuento: Dinero::redondear($descuento),
            baseImponible: Dinero::redondear($sumaBases),
            isv: Dinero::redondear($sumaIsv),
            total: Dinero::redondear($sumaTotales),
        );
    }

    /**
     * Reparte el descuento global entre las líneas, proporcional a su peso.
     *
     * El residuo por redondeo se le carga a la línea de mayor subtotal: es
     * donde un centavo se nota menos, y tiene que ir a algún lado porque la
     * suma de las partes redondeadas casi nunca da el total exacto.
     *
     * @param array<int, string> $brutos
     *
     * @return array<int, string>
     */
    private function prorratear(string $descuento, array $brutos, string $subtotal): array
    {
        $reparto = array_map(static fn (): string => Dinero::n(0), $brutos);

        if (Dinero::esCero($descuento) || Dinero::esCero($subtotal)) {
            return $reparto;
        }

        $asignado = Dinero::n(0);

        /*
         * El índice se lleva a mano y no con array_key_first(): esa función
         * devuelve int|string|null por firma, y eso ensancha el tipo de las
         * claves del arreglo de salida aunque acá siempre sean enteros.
         */
        $indiceMayor = 0;
        $mayor = Dinero::n(0);

        foreach ($brutos as $i => $bruto) {
            $parte = Dinero::redondear(
                Dinero::dividir(Dinero::multiplicar($descuento, $bruto), $subtotal)
            );

            $reparto[$i] = $parte;
            $asignado = Dinero::sumar($asignado, $parte);

            if (Dinero::comparar($bruto, $mayor) > 0) {
                $mayor = $bruto;
                $indiceMayor = $i;
            }
        }

        $residuo = Dinero::restar($descuento, $asignado);

        if (! Dinero::esCero($residuo)) {
            $reparto[$indiceMayor] = Dinero::sumar($reparto[$indiceMayor], $residuo);
        }

        return $reparto;
    }
}
