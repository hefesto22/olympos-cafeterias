<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Estados de una sesión de caja (§8.4).
 *
 * Enum tipado + CHECK en la base (§11): el enum evita el string mágico en PHP
 * y el CHECK impide que un INSERT directo meta un estado inventado.
 */
enum EstadoCajaSesion: string
{
    case Abierta = 'abierta';
    case Cerrada = 'cerrada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Abierta => 'Abierta',
            self::Cerrada => 'Cerrada',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
