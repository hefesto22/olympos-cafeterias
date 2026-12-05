<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Cómo paga un cliente lo que debe (5-dic-2026).
 *
 * Mauricio: "entra a la caja si es efectivo; si no, se registra si es
 * transferencia o depósito". Solo el efectivo suma al arqueo del turno.
 */
enum FormaAbono: string
{
    case Efectivo = 'efectivo';
    case Transferencia = 'transferencia';
    case Deposito = 'deposito';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Efectivo      => 'Efectivo',
            self::Transferencia => 'Transferencia',
            self::Deposito      => 'Depósito',
        };
    }

    public function entraALaCaja(): bool
    {
        return $this === self::Efectivo;
    }

    /** @return array<string, string> */
    public static function opciones(): array
    {
        $opciones = [];

        foreach (self::cases() as $forma) {
            $opciones[$forma->value] = $forma->etiqueta();
        }

        return $opciones;
    }
}
