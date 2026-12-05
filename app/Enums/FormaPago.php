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
    // 5-dic-2026: tarjeta o celular acercado a la terminal (NFC).
    case SinContacto = 'sin_contacto';
    case Transferencia = 'transferencia';
    /*
     * 5-dic-2026: fiado. No es dinero que entra: sube el saldo del cliente
     * (App\Services\Credito\CreditoService) y no va al arqueo.
     */
    case Credito = 'credito';
    case Otro = 'otro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Efectivo      => 'Efectivo',
            self::Tarjeta       => 'Tarjeta',
            self::SinContacto   => 'Sin contacto',
            self::Transferencia => 'Transferencia',
            self::Credito       => 'Crédito',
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
