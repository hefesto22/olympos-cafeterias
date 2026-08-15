<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Estados de una venta (§8.4).
 *
 * `borrador → cobrada → (anulada)`. La venta en curso se persiste como
 * borrador atada a la sesión de caja: si se cae el internet o la cajera
 * recarga, el carrito se recupera. Sin eso, una desconexión con 15 productos
 * escaneados es una clienta furiosa.
 *
 * **`cobrada` es append-only.** No se edita ni se borra: se anula con motivo y
 * usuario, y la anulación genera el movimiento inverso.
 */
enum EstadoVenta: string
{
    case Borrador = 'borrador';
    case Cobrada = 'cobrada';
    case Anulada = 'anulada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Borrador => 'Borrador',
            self::Cobrada  => 'Cobrada',
            self::Anulada  => 'Anulada',
        };
    }

    /**
     * Una venta cobrada ya movió dinero: nada la vuelve editable.
     */
    public function esInmutable(): bool
    {
        return $this !== self::Borrador;
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
