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

    /**
     * La cerró el sistema a las 11:59 p. m. porque nadie la cerró
     * (4-dic-2026). Tiene los totales congelados pero falta contar el
     * efectivo: el conteo a ciegas lo hace quien la revisa.
     */
    case PorRevisar = 'por_revisar';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Abierta    => 'Abierta',
            self::Cerrada    => 'Cerrada',
            self::PorRevisar => 'Pendiente de revisión',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Abierta    => 'warning',
            self::Cerrada    => 'gray',
            self::PorRevisar => 'danger',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
