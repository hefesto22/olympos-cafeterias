<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

final class GastoException extends GrupoOlympoException
{
    public static function montoInvalido(string $monto): self
    {
        return new self("«{$monto}» no es un monto válido: tiene que ser mayor que cero.");
    }

    public static function sinConcepto(): self
    {
        return new self('Escribí en qué se gastó: es lo que la dueña va a leer a fin de mes.');
    }

    public static function sinMotivo(): self
    {
        return new self('Hace falta el motivo para anular el gasto.');
    }

    public static function yaAnulado(): self
    {
        return new self('Ese gasto ya estaba anulado.');
    }

    public static function fechaFutura(): self
    {
        return new self('Un gasto no puede tener fecha futura.');
    }
}
