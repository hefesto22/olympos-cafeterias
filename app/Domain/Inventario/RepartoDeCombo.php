<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Support\Dinero;

/**
 * Lo que costó un combo, repartido entre lo que trae (11-dic-2026).
 *
 * Mauricio: "compramos una promoción de un champú y un acondicionador, el
 * costo total fue de 1,000; un cliente se quiere llevar solo uno". Cada
 * producto necesita su costo para venderse suelto, y la factura solo dice
 * el del paquete.
 *
 * ── Según el precio de venta de cada uno (compra en paquete) ─────────────
 * La forma contable: el costo se reparte en proporción a lo que vale cada
 * producto por separado.
 *
 *   Champú 700 ml        se vende a L 750   750 ÷ 1,200 = 62.5 %   → L 625
 *   Acondicionador 300   se vende a L 450   450 ÷ 1,200 = 37.5 %   → L 375
 *
 * Los dos quedan con el mismo margen (cuestan el 83.3 % de su precio): ni el
 * champú parece regalado ni el acondicionador carísimo. Y con la misma
 * ganancia %, el precio que sale de ese costo es el que ya tenían.
 *
 * ── Si alguno no tiene con qué medirse ───────────────────────────────────
 * Sin precio ni costo de alguno, no hay proporción posible: se reparte por
 * igual por unidad y se avisa (`por_igual`). Después, "sobre ese costo el
 * margen de ganancia": el precio sale de la ganancia al registrar.
 *
 * La parte de cada producto va a 2 decimales; lo que sobra o falta por
 * redondeo va a la parte más grande, como el flete (§8.3 #8). El costo de
 * cada unidad, a 4.
 */
final class RepartoDeCombo
{
    /**
     * @param string $costo Lo que costó UN combo
     * @param list<array{variante_id: int, cantidad: string, peso: ?string}> $partes Lo que trae un combo y cuánto vale cada uno suelto
     *
     * @return array{costos: array<int, string>, partes: array<int, string>, por_igual: bool}
     */
    public static function repartir(string $costo, array $partes): array
    {
        $porIgual = false;
        $valores = [];

        foreach ($partes as $parte) {
            if ($parte['peso'] === null || Dinero::comparar($parte['peso'], '0') <= 0) {
                $porIgual = true;
            }

            $valores[] = Dinero::multiplicar($parte['cantidad'], $parte['peso'] ?? '0');
        }

        if ($porIgual) {
            $valores = array_map(static fn (array $parte): string => Dinero::n($parte['cantidad']), $partes);
        }

        $suma = Dinero::sumar('0', ...$valores);
        $costo = Dinero::redondear($costo);
        $montos = [];
        $repartido = '0';
        $mayor = 0;

        foreach ($valores as $i => $valor) {
            $monto = Dinero::comparar($suma, '0') > 0 ? Dinero::redondear(Dinero::dividir(Dinero::multiplicar($costo, $valor), $suma)) : '0.00';
            $montos[] = $monto;
            $repartido = Dinero::sumar($repartido, $monto);

            if (Dinero::comparar($monto, $montos[$mayor]) > 0) {
                $mayor = $i;
            }
        }

        if ($montos !== []) {
            $montos[$mayor] = Dinero::redondear(Dinero::sumar($montos[$mayor], Dinero::restar($costo, $repartido)));
        }

        $costos = [];
        $porProducto = [];

        foreach ($partes as $i => $parte) {
            $porProducto[$parte['variante_id']] = $montos[$i];
            $costos[$parte['variante_id']] = Dinero::redondear(Dinero::dividir($montos[$i], $parte['cantidad']), 4);
        }

        return ['costos' => $costos, 'partes' => $porProducto, 'por_igual' => $porIgual];
    }
}
