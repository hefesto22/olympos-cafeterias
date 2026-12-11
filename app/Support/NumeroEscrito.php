<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Un monto como lo escribe la gente (11-dic-2026): «L 1,250.00», «1250»,
 * «12,5» del teclado numérico o 18.4 que llega de una celda de Excel. ÚNICA
 * fuente de esa lectura para el recuadro del producto nuevo y la importación.
 */
final class NumeroEscrito
{
    /**
     * El número como texto para bcmath, o null si está vacío o no es un
     * número no negativo. «1,250» y «1,250.00» llevan coma de miles; «12,5»
     * es coma decimal.
     *
     * @return numeric-string|null
     */
    public static function leer(mixed $valor): ?string
    {
        $texto = match (true) {
            is_float($valor)  => self::deFlotante($valor),
            is_int($valor)    => (string) $valor,
            is_string($valor) => trim($valor),
            default           => '',
        };

        $texto = (string) preg_replace('/^L\.?\s*/i', '', $texto);
        $texto = (string) preg_replace('/\s+/', '', $texto);
        $miles = str_contains($texto, '.') || preg_match('/^\d{1,3}(,\d{3})+$/', $texto) === 1;
        $texto = $miles ? str_replace(',', '', $texto) : str_replace(',', '.', $texto);

        if ($texto === '' || ! is_numeric($texto) || Dinero::esNegativo($texto)) {
            return null;
        }

        return $texto;
    }

    /**
     * Un flotante de Excel sin notación científica ni basura de redondeo:
     * 18.4 → «18.4», 1.0E+12 → «1000000000000».
     */
    public static function deFlotante(float $valor): string
    {
        $texto = number_format($valor, 6, '.', '');

        return str_contains($texto, '.') ? rtrim(rtrim($texto, '0'), '.') : $texto;
    }
}
