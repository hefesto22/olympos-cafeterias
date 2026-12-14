<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Lo que un precio no debería ser, dicho donde se escribe (14-dic-2026).
 *
 * Mauricio: "no hagas solo lo que yo te diga, pensá más allá". Dos errores
 * que se guardaban sin que nadie dijera nada:
 *
 *   · CON PÉRDIDA. La entrada sube el costo y el producto con precio a mano
 *     (sin ganancia %) se queda igual: se vende perdiendo hasta que alguien
 *     se dé cuenta. Precio y costo se comparan los dos CON ISV, como la
 *     etiqueta: con la misma tasa es lo mismo que comparar sin ISV.
 *   · MÁS CARO QUE SUELTAS. El fardo de 24 a L 3,250 cuando la unidad vale
 *     L 15 (iba 325): nadie lo compraría, o lo cobran mal.
 *
 * Son avisos, no bloqueos: una liquidación por debajo del costo es una
 * decisión de la dueña. Una sola fuente para el formulario de Productos,
 * «Producto nuevo» de Entradas, la importación, la entrada al registrarse y
 * el Escritorio.
 */
final class AvisosDePrecio
{
    /**
     * «Se vende con pérdida: a L 40.00 y cuesta L 45.00 con ISV.», o null si
     * el precio cubre el costo o si todavía no hay costo.
     *
     * @param mixed $precio El de esta presentación, con ISV
     * @param mixed $costo El de esta presentación SIN ISV: el fardo, 24 × la unidad
     * @param mixed $tasa La de la presentación: '0.1500'
     */
    public static function conPerdida(mixed $precio, mixed $costo, mixed $tasa): ?string
    {
        if (! is_numeric($precio) || ! is_numeric($costo) || ! is_numeric($tasa)
            || Dinero::comparar($precio, '0') <= 0 || Dinero::comparar($costo, '0') <= 0) {
            return null;
        }

        $cuesta = self::costoConIsv($costo, $tasa);

        if (Dinero::comparar($precio, $cuesta) >= 0) {
            return null;
        }

        $conIsv = Dinero::comparar($tasa, '0', 4) > 0 ? ' con ISV' : '';

        return 'Se vende con pérdida: a '.Dinero::formatear($precio).' y cuesta '.Dinero::formatear($cuesta).$conIsv.'.';
    }

    /**
     * «FARDO de 24 a L 400.00 sale más caro que 24 sueltas (L 360.00).», o
     * null. Igual o más barato está bien: el paquete de promoción (14-dic-2026:
     * "la unidad al 15, el paquete de 3 al 12") es justamente más barato.
     *
     * @param mixed $precio El de la presentación, con ISV
     * @param mixed $trae Cuántas unidades (o libras) trae
     * @param mixed $precioBase El de la unidad, con ISV
     */
    public static function masCaraQueSueltas(mixed $precio, mixed $trae, mixed $precioBase, string $presentacion): ?string
    {
        if (! is_numeric($precio) || ! is_numeric($trae) || ! is_numeric($precioBase)
            || Dinero::comparar($precioBase, '0') <= 0 || Dinero::comparar($trae, '1', Cantidad::ESCALA) <= 0) {
            return null;
        }

        $sueltas = Dinero::redondear(Dinero::multiplicar($precioBase, $trae));

        if (Dinero::comparar($precio, $sueltas) <= 0) {
            return null;
        }

        $cuantas = Cantidad::formatear($trae);

        return "{$presentacion} de {$cuantas} a ".Dinero::formatear($precio)." sale más caro que {$cuantas} sueltas (".Dinero::formatear($sueltas).').';
    }

    /**
     * Lo que costó, con ISV y al centavo: lo que tiene que cubrir el precio.
     */
    public static function costoConIsv(mixed $costo, mixed $tasa): string
    {
        return Dinero::redondear(Dinero::multiplicar($costo, Dinero::sumar('1', $tasa)));
    }
}
