<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Por qué se movió la existencia (§8.4). Cada valor tiene su CHECK en la base.
 *
 * No hay tipo "corrección": un error se corrige con el movimiento contrario
 * del mismo tipo que lo causó (anular la venta, anular la entrada) o con un
 * ajuste con motivo. Así el kardex cuenta la historia completa.
 */
enum TipoMovimiento: string
{
    case Entrada = 'entrada';
    case Venta = 'venta';
    case AnulacionVenta = 'anulacion_venta';
    case AnulacionEntrada = 'anulacion_entrada';
    case Ajuste = 'ajuste';
    case Devolucion = 'devolucion';
    // 15-dic-2026: cambia lo que vale lo que hay, sin mover unidades.
    case Costo = 'costo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Entrada          => 'Entrada',
            self::Venta            => 'Venta',
            self::AnulacionVenta   => 'Venta anulada',
            self::AnulacionEntrada => 'Entrada anulada',
            self::Ajuste           => 'Ajuste',
            self::Devolucion       => 'Devolución',
            self::Costo            => 'Cambio de costo',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Entrada, self::AnulacionVenta, self::Devolucion => 'success',
            self::Venta                                           => 'gray',
            self::AnulacionEntrada                                => 'danger',
            self::Ajuste                                          => 'warning',
            self::Costo                                           => 'info',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
