<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

/**
 * Una línea de lo que trajo el proveedor, en la presentación en que vino:
 * 10 fardos a L 300.00 cada fardo.
 *
 * `$vence` (Y-m-d) es obligatorio si el producto controla vencimiento; el
 * código de lote es opcional (4-dic-2026).
 */
final readonly class LineaDeEntrada
{
    public function __construct(
        public int $varianteId,
        public string $cantidad,
        public string $costoUnitario,
        public ?string $vence = null,
        public ?string $lote = null,
    ) {}
}
