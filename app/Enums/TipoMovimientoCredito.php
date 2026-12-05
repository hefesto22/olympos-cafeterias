<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Los renglones de la cuenta de crédito de un cliente (5-dic-2026).
 *
 * El signo va en el monto: un cargo sube lo que debe; el resto lo baja,
 * salvo anular un abono, que lo vuelve a subir (CHECK en la base).
 */
enum TipoMovimientoCredito: string
{
    case Cargo = 'cargo';
    case Abono = 'abono';
    case AnulacionVenta = 'anulacion_venta';
    case Devolucion = 'devolucion';
    case AnulacionAbono = 'anulacion_abono';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Cargo          => 'Compra al crédito',
            self::Abono          => 'Abono',
            self::AnulacionVenta => 'Venta anulada',
            self::Devolucion     => 'Devolución',
            self::AnulacionAbono => 'Abono anulado',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Cargo, self::AnulacionAbono                   => 'danger',
            self::Abono, self::AnulacionVenta, self::Devolucion => 'success',
        };
    }
}
