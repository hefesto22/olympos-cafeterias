<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use App\Support\Dinero;

/**
 * Lo que impide fiar o abonar (5-dic-2026). Mensajes para la cajera, con el
 * cliente enfrente (§14).
 */
final class CreditoException extends GrupoOlympoException
{
    public static function sinIdentificacion(): self
    {
        return new self('Para vender al crédito hace falta el nombre completo de quien se lleva el fiado. La identidad es opcional, pero si se escribe van los 13 dígitos.');
    }

    public static function creditoDeMas(string $credito, string $pendiente): self
    {
        return new self('Al crédito va '.Dinero::formatear($credito).' pero solo quedan '.Dinero::formatear($pendiente).' por pagar. Lo fiado no da vuelto.');
    }

    public static function montoInvalido(): self
    {
        return new self('El abono tiene que ser mayor que cero.');
    }

    public static function sinSaldo(string $cliente): self
    {
        return new self("{$cliente} no debe nada: no hay a qué abonar.");
    }

    public static function abonoDeMas(string $monto, string $saldo): self
    {
        return new self('El abono de '.Dinero::formatear($monto).' es más de lo que debe ('.Dinero::formatear($saldo).').');
    }

    public static function efectivoSinTurno(): self
    {
        return new self('Un abono en efectivo entra a la caja: abrí tu turno primero. Por transferencia o depósito no hace falta.');
    }

    public static function anulacionSinMotivo(): self
    {
        return new self('Escribí el motivo de la anulación.');
    }

    public static function turnoDelAbonoCerrado(string $numero): self
    {
        return new self("El abono {$numero} fue en efectivo y su turno ya se cerró: ese dinero ya se contó. Si hubo un error, registralo con un abono nuevo o hablá con la dueña.");
    }
}
