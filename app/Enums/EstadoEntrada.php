<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Una entrada se registra y, si estuvo mal, se anula con motivo (§9.D4).
 * No hay borrador: lo que llegó en el camión ya está en el estante.
 */
enum EstadoEntrada: string
{
    case Registrada = 'registrada';
    case Anulada = 'anulada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Registrada => 'Registrada',
            self::Anulada    => 'Anulada',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Registrada => 'success',
            self::Anulada    => 'danger',
        };
    }
}
