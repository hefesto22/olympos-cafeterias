<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Aritmética de dinero del POS (§8.3 #1).
 *
 * ── Por qué existe ───────────────────────────────────────────────────────
 * §8.3 #1 es tajante: bcmath sobre strings, escala interna 12, redondeo
 * half-up solo al exponer, y `float`/`double` PROHIBIDOS. Cumplir eso llamando
 * a `bcadd()` suelto en cada Service tiene dos costos: el contrato se repite
 * (y se olvida en algún lado), y PHPStan nivel 7 exige `numeric-string` en
 * cada llamada, así que el código se llena de `is_numeric()` defensivos que
 * tapan el síntoma.
 *
 * Acá el estrechamiento de tipo pasa UNA vez, en `n()`, y de ahí para adentro
 * todo es `numeric-string`.
 *
 * ── Por qué no se usa el Value Object Monto ──────────────────────────────
 * `App\Domain\ValueObjects\Monto` viene de la plantilla y guarda `float`. Sirve
 * para mostrar montos, no para calcular los de una venta: 0.1 + 0.2 en float
 * no da 0.3, y acá eso es un centavo de diferencia contra la etiqueta que la
 * clienta reclama en el mostrador.
 */
final class Dinero
{
    /** Escala de presentación: lempiras con centavos. */
    public const ESCALA = 2;

    /**
     * Escala de trabajo interno (§8.3 #1). Más dígitos de los que se muestran
     * para que el error de redondeo no se acumule al prorratear un descuento
     * entre quince líneas.
     */
    public const ESCALA_INTERNA = 12;

    /**
     * Normaliza cualquier entrada a una cadena numérica segura para bcmath.
     *
     * Es el ÚNICO punto donde entra algo que no está tipado. Un valor no
     * numérico se convierte en '0' en vez de reventar: en la pantalla de venta,
     * un campo vacío vale cero, no una excepción con fila enfrente.
     *
     * @return numeric-string
     */
    public static function n(mixed $valor, int $escala = self::ESCALA_INTERNA): string
    {
        $texto = match (true) {
            is_string($valor)                => trim($valor),
            is_int($valor), is_float($valor) => (string) $valor,
            default                          => '0',
        };

        if (! is_numeric($texto)) {
            $texto = '0';
        }

        /** @var numeric-string $normalizado */
        $normalizado = bcadd($texto, '0', $escala);

        return $normalizado;
    }

    /**
     * @return numeric-string
     */
    public static function sumar(mixed ...$valores): string
    {
        $total = self::n(0);

        foreach ($valores as $valor) {
            /** @var numeric-string $total */
            $total = bcadd($total, self::n($valor), self::ESCALA_INTERNA);
        }

        return $total;
    }

    /**
     * @return numeric-string
     */
    public static function restar(mixed $a, mixed $b): string
    {
        /** @var numeric-string $resultado */
        $resultado = bcsub(self::n($a), self::n($b), self::ESCALA_INTERNA);

        return $resultado;
    }

    /**
     * @return numeric-string
     */
    public static function multiplicar(mixed $a, mixed $b): string
    {
        /** @var numeric-string $resultado */
        $resultado = bcmul(self::n($a), self::n($b), self::ESCALA_INTERNA);

        return $resultado;
    }

    /**
     * Divide. Un divisor cero devuelve cero en vez de lanzar: es lo que pasa
     * al prorratear un descuento sobre una venta sin líneas, y no debe tumbar
     * la pantalla.
     *
     * @return numeric-string
     */
    public static function dividir(mixed $a, mixed $b): string
    {
        $divisor = self::n($b);

        if (bccomp($divisor, '0', self::ESCALA_INTERNA) === 0) {
            return self::n(0);
        }

        /** @var numeric-string $resultado */
        $resultado = bcdiv(self::n($a), $divisor, self::ESCALA_INTERNA);

        return $resultado;
    }

    /**
     * −1 si $a < $b, 0 si son iguales, 1 si $a > $b.
     */
    public static function comparar(mixed $a, mixed $b, int $escala = self::ESCALA): int
    {
        return bccomp(self::n($a), self::n($b), $escala);
    }

    public static function esCero(mixed $valor): bool
    {
        return self::comparar($valor, 0) === 0;
    }

    public static function esNegativo(mixed $valor): bool
    {
        return self::comparar($valor, 0) < 0;
    }

    /**
     * Redondeo HALF-UP a la escala de presentación (§8.3 #1).
     *
     * bcmath TRUNCA, no redondea: `bcadd('1.005', '0', 2)` da `1.00`, no `1.01`.
     * Sumar medio dígito de la última posición antes de truncar es lo que
     * convierte el truncado en half-up. Sin esto, cada línea de cada venta
     * pierde hasta un centavo, siempre en contra de la tienda.
     *
     * @return numeric-string
     */
    public static function redondear(mixed $valor, int $escala = self::ESCALA): string
    {
        $numero = self::n($valor);
        // Pasa por n() como todo lo demás: una concatenación es
        // literal-string para PHPStan, no numeric-string, y esta clase existe
        // justamente para que el estrechamiento ocurra en un solo lugar.
        $medio = self::n('0.'.str_repeat('0', $escala).'5');

        /** @var numeric-string $redondeado */
        $redondeado = self::esNegativo($numero)
            ? bcsub($numero, $medio, $escala)
            : bcadd($numero, $medio, $escala);

        return $redondeado;
    }

    /**
     * Formato de salida al usuario: `L 1,250.00` (§8.3 #11).
     */
    public static function formatear(mixed $valor, string $simbolo = 'L'): string
    {
        return $simbolo.' '.number_format((float) self::redondear($valor), self::ESCALA, '.', ',');
    }

    /**
     * Formato de un COSTO: guarda 4 decimales (§8.3 #1) y muestra solo los
     * que dicen algo. `12.5000` → `L 12.50`; `726.1842` → `L 726.1842`.
     *
     * "L 12.5000" en cada fila parece un error de captura; recortar a 2
     * escondería los 18 centavos de 726.1842 que explican por qué el
     * inventario no da redondo (golden §9.C9.2). Sin float: se arma de texto.
     */
    public static function formatearCosto(mixed $valor, string $simbolo = 'L'): string
    {
        $texto = self::redondear($valor, 4);
        $negativo = str_starts_with($texto, '-');
        $partes = explode('.', ltrim($texto, '-'));

        $entero = ltrim($partes[0], '0');
        $entero = $entero === '' ? '0' : $entero;
        $entero = strrev(implode(',', str_split(strrev($entero), 3)));
        $decimales = str_pad(rtrim($partes[1] ?? '', '0'), 2, '0');

        $signo = $negativo && ($entero !== '0' || trim($decimales, '0') !== '') ? '-' : '';

        return $simbolo.' '.$signo.$entero.'.'.$decimales;
    }
}
