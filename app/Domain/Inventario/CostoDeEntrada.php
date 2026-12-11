<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Support\Dinero;

/**
 * El costo que entra al inventario por cada línea de una entrada
 * (10-dic-2026). ÚNICA fuente de la cuenta: la usan el servicio que registra
 * y la tabla que la muestra mientras se carga.
 *
 * Mauricio, con las facturas del súper: descuento por línea, flete repartido
 * "según lo que vale cada línea" y el costo escrito como viene en la factura.
 *
 *   importe  = cantidad × costo de la factura − descuento     (lo pagado)
 *   flete    = flete × importe ÷ suma de importes             (su parte)
 *   real     = importe + flete                                (puesto en la tienda)
 *   sin ISV  = real ÷ (1 + tasa)        si el costo se escribe con ISV
 *   c/u      = sin ISV ÷ cantidad, a 4 decimales              (al kardex)
 *
 * ── Por qué el flete también se divide ───────────────────────────────────
 * Lo que se guarda "sin ISV" es el costo real puesto en la tienda dividido
 * entre (1 + tasa). Así el sugerido (costo × (1 + ganancia) × (1 + tasa)) es
 * el costo real × (1 + ganancia), que es la regla de la dueña, y el margen
 * sobre el precio sin ISV es el mismo que sobre el precio con ISV. Sumar el
 * flete después de dividir rompería las dos cuentas.
 *
 * ── Redondeo ─────────────────────────────────────────────────────────────
 * El flete de cada línea va a 2 decimales; lo que sobra o falta por redondeo
 * lo absorbe la línea de mayor importe, igual que el descuento global de la
 * venta (§8.3 #8). La suma de los fletes es exactamente el flete.
 */
final class CostoDeEntrada
{
    /**
     * @param list<array{cantidad: string, costo: string, descuento: string, tasa: string}> $lineas
     *
     * @return array{
     *     lineas: list<array{importe: string, flete: string, costo_unitario: string, subtotal: string}>,
     *     importe: string,
     *     valor: string,
     * }
     */
    public static function calcular(array $lineas, string $flete, bool $conIsv): array
    {
        $importes = [];

        foreach ($lineas as $linea) {
            $importes[] = self::importe($linea['cantidad'], $linea['costo'], $linea['descuento']);
        }

        $suma = Dinero::redondear(Dinero::sumar('0', ...$importes));
        $fletes = self::repartir(Dinero::redondear($flete), $importes, $suma);
        $resultado = [];
        $valor = '0';

        foreach ($lineas as $i => $linea) {
            $real = Dinero::sumar($importes[$i], $fletes[$i]);
            $sinIsv = $conIsv && Dinero::comparar($linea['tasa'], '0', 4) > 0
                ? Dinero::dividir($real, Dinero::sumar('1', $linea['tasa']))
                : $real;
            $costoUnitario = Dinero::redondear(Dinero::dividir($sinIsv, $linea['cantidad']), 4);
            $subtotal = Dinero::redondear(Dinero::multiplicar($linea['cantidad'], $costoUnitario));

            $resultado[] = [
                'importe'        => $importes[$i],
                'flete'          => $fletes[$i],
                'costo_unitario' => $costoUnitario,
                'subtotal'       => $subtotal,
            ];

            $valor = Dinero::sumar($valor, $subtotal);
        }

        return ['lineas' => $resultado, 'importe' => $suma, 'valor' => Dinero::redondear($valor)];
    }

    /**
     * Lo pagado por la línea: cantidad × costo − descuento, a 2 decimales.
     */
    public static function importe(mixed $cantidad, mixed $costo, mixed $descuento): string
    {
        return Dinero::redondear(Dinero::restar(Dinero::multiplicar($cantidad, $costo), $descuento));
    }

    /**
     * El flete en partes proporcionales al importe de cada línea.
     *
     * @param list<string> $importes
     *
     * @return list<string>
     */
    private static function repartir(string $flete, array $importes, string $suma): array
    {
        if (Dinero::esCero($flete) || Dinero::comparar($suma, '0') <= 0) {
            return array_fill(0, count($importes), '0.00');
        }

        $partes = [];
        $repartido = '0';
        $mayor = 0;

        foreach ($importes as $i => $importe) {
            $parte = Dinero::redondear(Dinero::dividir(Dinero::multiplicar($flete, $importe), $suma));
            $partes[] = $parte;
            $repartido = Dinero::sumar($repartido, $parte);

            if (Dinero::comparar($importe, $importes[$mayor]) > 0) {
                $mayor = $i;
            }
        }

        $partes[$mayor] = Dinero::redondear(Dinero::sumar($partes[$mayor], Dinero::restar($flete, $repartido)));

        // Mismo orden que las líneas.
        return array_values($partes);
    }
}
