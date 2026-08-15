<?php

declare(strict_types=1);

namespace App\Domain\Venta;

/**
 * Una línea ya calculada, lista para congelarse en `venta_lineas`.
 *
 * Invariante que este objeto garantiza: **`base + isv === total`, exacto**.
 * No "aproximadamente": exacto, al centavo. Es lo que hace que el ticket
 * cuadre con la etiqueta del producto (§8.3 #2).
 */
final readonly class LineaCalculada
{
    /**
     * @param array<int, array{nombre: string, precio_extra: string, modificador_id?: int|null}> $modificadores
     */
    public function __construct(
        public LineaDeVenta $origen,
        public string $precioUnitario,
        public string $descuento,
        public string $base,
        public string $isv,
        public string $total,
        public array $modificadores,
    ) {}
}
