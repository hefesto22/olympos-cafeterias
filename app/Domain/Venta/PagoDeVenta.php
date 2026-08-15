<?php

declare(strict_types=1);

namespace App\Domain\Venta;

use App\Enums\FormaPago;

/**
 * Un pago tal como lo captura la pantalla de cobro.
 *
 * Es una lista porque el PAGO MIXTO es lo normal en tienda: parte tarjeta,
 * parte efectivo (§8.4).
 */
final readonly class PagoDeVenta
{
    public function __construct(
        public FormaPago $formaPago,
        public string $monto,
        public ?string $referencia = null,
    ) {}
}
