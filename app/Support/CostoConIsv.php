<?php

declare(strict_types=1);

namespace App\Support;

/**
 * El costo como lo escribe la dueña y como lo guarda el sistema
 * (10-dic-2026). ÚNICA fuente de la conversión.
 *
 * "Los costos que coloque siempre los colocarán con ISV si es gravado; si es
 * exento, solo el costo." Así vienen las facturas del súper. El sistema los
 * guarda divididos entre (1 + tasa): el sugerido (costo × (1 + ganancia) ×
 * (1 + tasa)) queda en costo real × (1 + ganancia), que es su regla, y el
 * margen sobre el precio sin ISV cuadra.
 *
 * Si el negocio escribe los costos sin ISV (`costo_con_isv` apagado), las
 * dos conversiones devuelven el mismo número.
 */
final class CostoConIsv
{
    /**
     * Lo que se escribió (con ISV) → lo que se guarda (sin ISV), a 4
     * decimales.
     */
    public static function paraGuardar(mixed $escrito, mixed $tasa): string
    {
        if (! Negocio::actual()->costoConIsv()) {
            return Dinero::redondear($escrito, 4);
        }

        return Dinero::redondear(Dinero::dividir($escrito, Dinero::sumar('1', $tasa)), 4);
    }

    /**
     * Lo guardado (sin ISV) → lo que se ve y se escribe (con ISV), a 4
     * decimales.
     */
    public static function paraMostrar(mixed $guardado, mixed $tasa): string
    {
        if (! Negocio::actual()->costoConIsv()) {
            return Dinero::redondear($guardado, 4);
        }

        return Dinero::redondear(Dinero::multiplicar($guardado, Dinero::sumar('1', $tasa)), 4);
    }

    /**
     * «Costo con ISV» o «Costo»: el encabezado de donde se escribe.
     */
    public static function etiqueta(): string
    {
        return Negocio::actual()->costoConIsv() ? 'Costo con ISV' : 'Costo';
    }
}
