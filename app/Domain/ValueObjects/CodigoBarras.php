<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

/**
 * Reglas del código de barras (§9.F). Funciones puras, sin base de datos.
 *
 * ── El código es STRING, jamás entero (§9.F4) ────────────────────────────
 * Un EAN que empieza en 0 casteado a int pierde el cero y nunca vuelve a
 * escanear.
 *
 * ── UPC-A de 12 dígitos → EAN-13 (§9.F3) ─────────────────────────────────
 * El mismo producto gringo trae un UPC-A de 12 dígitos impreso, y según cómo
 * esté configurado el lector llega como 12 o como 13 (con un 0 adelante). Si
 * se guarda como vino, el producto entra dos veces o no se encuentra nunca.
 * Se normaliza SIEMPRE a 13, al guardar y al buscar: un UPC-A es un EAN-13
 * que empieza en 0, con el mismo dígito verificador.
 */
final class CodigoBarras
{
    /**
     * Lo que dispara el lector → la forma con que se guarda y se busca.
     *
     * Quita espacios y saltos (el sufijo Enter de algunos lectores) y lleva el
     * UPC-A a EAN-13. Un código alfanumérico (CODE128) se deja tal cual.
     */
    public static function normalizar(string $codigo): string
    {
        $limpio = trim(preg_replace('/\s+/', '', $codigo) ?? '');

        if (preg_match('/^\d{12}$/', $limpio) === 1) {
            return '0'.$limpio;
        }

        return $limpio;
    }

    /**
     * Dígito verificador GS1 (módulo 10) para los 12 primeros dígitos de un
     * EAN-13. Se CALCULA siempre (§9.F8): un EAN con verificador malo no lo
     * lee ningún lector, y el error aparece cuando ya se imprimieron 300
     * etiquetas.
     */
    public static function digitoVerificador(string $doceDigitos): int
    {
        $suma = 0;

        // De izquierda a derecha: posiciones impares pesan 1, pares pesan 3.
        foreach (str_split($doceDigitos) as $i => $digito) {
            $suma += (int) $digito * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - ($suma % 10)) % 10;
    }

    public static function esEan13Valido(string $codigo): bool
    {
        if (preg_match('/^\d{13}$/', $codigo) !== 1) {
            return false;
        }

        return self::digitoVerificador(substr($codigo, 0, 12)) === (int) $codigo[12];
    }

    /**
     * La unidad que va adentro de un empaque (14-dic-2026).
     *
     * El código del fardo o de la caja suele ser un GTIN-14 (DUN-14): un
     * dígito indicador del 1 al 8, los 12 primeros dígitos del EAN-13 de la
     * unidad y su propio verificador. Del fardo sale la botella:
     *
     *   1 742100019876 2  →  742100019876 + verificador 5  →  7421000198765
     *
     * Null si no tiene esa forma o si el verificador del empaque no cuadra:
     * no se adivina. Un UPC adentro sale con su 0 adelante, igual que lo
     * guarda `normalizar`.
     */
    public static function unidadDelEmpaque(string $codigo): ?string
    {
        $limpio = self::normalizar($codigo);

        if (preg_match('/^[1-8]\d{13}$/', $limpio) !== 1 || self::verificadorGtin(substr($limpio, 0, 13)) !== (int) $limpio[13]) {
            return null;
        }

        $doce = substr($limpio, 1, 12);

        return $doce.self::digitoVerificador($doce);
    }

    /**
     * Verificador GS1 de cualquier largo: desde la derecha, el último dígito
     * pesa 3, el anterior 1, y así.
     */
    private static function verificadorGtin(string $cuerpo): int
    {
        $suma = 0;
        $largo = strlen($cuerpo);

        foreach (str_split($cuerpo) as $i => $digito) {
            $suma += (int) $digito * (($largo - $i) % 2 === 1 ? 3 : 1);
        }

        return (10 - ($suma % 10)) % 10;
    }

    /**
     * ¿Parece salido de un lector? Solo dígitos y largo de EAN/UPC.
     *
     * Sirve para decidir qué hacer cuando no se encuentra: un código de
     * barras desconocido se avisa y se limpia; un nombre sin coincidencias se
     * deja escrito para que la cajera lo corrija.
     */
    public static function pareceCodigo(string $texto): bool
    {
        return preg_match('/^\d{8,14}$/', self::normalizar($texto)) === 1;
    }
}
