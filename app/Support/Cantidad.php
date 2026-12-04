<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Cantidades de venta e inventario: NUMERIC(14,3) en la base (§8.3 #1).
 *
 * Desde el 13-oct-2026 una línea puede llevar 1.5 lb de frijol, así que
 * imprimir `(int) $cantidad` ya no alcanza: se comía el medio kilo. Esta clase
 * es la única puerta para leer lo que digita la cajera y para mostrarlo.
 *
 * La aritmética sigue siendo la de Dinero (bcmath sobre strings); acá solo
 * vive la escala de 3 decimales y el formato.
 */
final class Cantidad
{
    public const ESCALA = 3;

    /**
     * Lo que escribió la cajera → cantidad normalizada ('1.500'), o null si no
     * es una cantidad válida (vacía, cero, negativa o con letras).
     *
     * Acepta coma decimal: en el teclado numérico de muchas laptops la tecla
     * del punto escribe coma.
     *
     * @return numeric-string|null
     */
    public static function leer(string $texto): ?string
    {
        $texto = str_replace(',', '.', trim($texto));

        if ($texto === '' || preg_match('/^\d+(\.\d+)?$/', $texto) !== 1) {
            return null;
        }

        $cantidad = Dinero::redondear($texto, self::ESCALA);

        return Dinero::comparar($cantidad, '0', self::ESCALA) > 0 ? $cantidad : null;
    }

    /**
     * ¿Tiene decimales? Una libra se parte; una Coca no.
     */
    public static function tieneDecimales(mixed $cantidad): bool
    {
        // Por texto y no con floor(): nada de float sobre una cantidad (§8.3 #1).
        $normalizada = Dinero::redondear($cantidad, self::ESCALA);
        $punto = strpos($normalizada, '.');

        return $punto !== false && trim(substr($normalizada, $punto + 1), '0') !== '';
    }

    /**
     * Para mostrar: '1.500' → '1.5', '2.000' → '2', '0.250' → '0.25'.
     *
     * Sin separador de miles a propósito: en el ticket de 58 mm cada carácter
     * cuenta y nadie compra mil libras de frijol en el mostrador.
     */
    public static function formatear(mixed $cantidad): string
    {
        $texto = Dinero::redondear($cantidad, self::ESCALA);

        if (str_contains($texto, '.')) {
            $texto = rtrim(rtrim($texto, '0'), '.');
        }

        return $texto === '' || $texto === '-0' ? '0' : $texto;
    }
}
