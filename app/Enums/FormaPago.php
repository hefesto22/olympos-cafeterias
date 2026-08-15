<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Formas de pago aceptadas (§8.4).
 *
 * El pago MIXTO es normal en tienda: parte tarjeta, parte efectivo. Por eso
 * los pagos viven en su propia tabla y no como una columna de `ventas`.
 */
enum FormaPago: string
{
    case Efectivo = 'efectivo';
    case Tarjeta = 'tarjeta';
    case Transferencia = 'transferencia';
    case Otro = 'otro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Efectivo      => 'Efectivo',
            self::Tarjeta       => 'Tarjeta',
            self::Transferencia => 'Transferencia',
            self::Otro          => 'Otro',
        };
    }

    /**
     * Solo el efectivo genera vuelto. Pagar de más con tarjeta no existe.
     */
    public function admiteVuelto(): bool
    {
        return $this === self::Efectivo;
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
