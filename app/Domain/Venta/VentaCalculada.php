<?php

declare(strict_types=1);

namespace App\Domain\Venta;

/**
 * Totales de una venta completa.
 *
 * Invariantes garantizadas:
 *  - `baseImponible + isv === total`, exacto.
 *  - `total === suma de los totales de línea`, exacto.
 *
 * Si alguna de las dos falla, el ticket no cuadra y la clienta reclama.
 */
final readonly class VentaCalculada
{
    /**
     * @param array<int, LineaCalculada> $lineas
     */
    public function __construct(
        public array $lineas,
        public string $subtotal,
        public string $descuento,
        public string $baseImponible,
        public string $isv,
        public string $total,
    ) {}
}
