<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Tipos de correlativo, uno por tienda (§8.3 #10).
 *
 * Cada tipo lleva su propia secuencia por sucursal. Se toma con
 * `SELECT … FOR UPDATE` dentro de la transacción, nunca con `MAX(numero)+1`:
 * dos cajeras cobrando al mismo segundo generarían el mismo número.
 */
enum TipoCorrelativo: string
{
    case Ticket = 'ticket';
    case Cai = 'cai';
    case Compra = 'compra';
    case Ajuste = 'ajuste';
    case Traslado = 'traslado';
    case Devolucion = 'devolucion';
    // 5-dic-2026: recibo de abono a una cuenta de crédito.
    case Abono = 'abono';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Ticket     => 'Ticket interno',
            self::Cai        => 'Factura con CAI',
            self::Compra     => 'Compra',
            self::Ajuste     => 'Ajuste de inventario',
            self::Traslado   => 'Traslado',
            self::Devolucion => 'Devolución',
            self::Abono      => 'Abono a crédito',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
