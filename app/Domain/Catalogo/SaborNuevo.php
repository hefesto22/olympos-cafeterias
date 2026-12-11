<?php

declare(strict_types=1);

namespace App\Domain\Catalogo;

/**
 * Un sabor de un producto nuevo (11-dic-2026): la malteada de VAINILLA, con
 * su código, el de su caja, su costo y su precio. Cada sabor lleva su propia
 * existencia; la presentación (la caja de 24) es la misma para todos.
 *
 * Montos como texto (§8.3 #1); el costo SIN ISV, por unidad.
 */
final readonly class SaborNuevo
{
    public function __construct(
        public string $nombre,
        public string $precio,
        public ?string $costo = null,
        public ?string $codigo = null,
        public ?string $codigoEmpaque = null,
        public ?string $precioEmpaque = null,
    ) {}
}
