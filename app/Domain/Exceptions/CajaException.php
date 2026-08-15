<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Errores de negocio de la caja (§8.4).
 *
 * Mensajes escritos para la cajera, no para el log: quien los lee tiene una
 * fila enfrente y necesita saber qué hacer, no qué clase falló.
 */
final class CajaException extends GrupoOlympoException
{
    public static function yaHayUnaAbierta(string $tienda): self
    {
        return new self(
            "Ya hay una caja abierta en {$tienda}. Hay que cerrar ese turno antes de abrir uno nuevo."
        );
    }

    public static function noHayCajaAbierta(string $tienda): self
    {
        return new self(
            "No hay una caja abierta en {$tienda}. Abrí el turno antes de cobrar."
        );
    }

    public static function yaEstaCerrada(): self
    {
        return new self('Este turno ya fue cerrado. No se puede cerrar dos veces.');
    }

    public static function montoNegativo(): self
    {
        return new self('El monto no puede ser negativo.');
    }
}
