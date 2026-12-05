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
    public static function yaHayUnaAbierta(string $caja): self
    {
        return new self(
            "La {$caja} ya tiene un turno abierto. Hay que cerrar ese turno antes de abrir uno nuevo."
        );
    }

    public static function yaTenesUnaAbierta(string $caja): self
    {
        return new self("Ya tenés la {$caja} abierta. Cerrala con su conteo antes de abrir otra.");
    }

    public static function cajaOcupada(string $caja, string $quien): self
    {
        return new self("La {$caja} está abierta por {$quien}. Para usarla, {$quien} tiene que cerrarla con su conteo.");
    }

    public static function noEsTuTurno(string $quien): self
    {
        return new self("Este turno es de {$quien}: lo cierra quien lo abrió o el administrador.");
    }

    public static function sinTurnoPropio(): self
    {
        return new self('No tenés un turno abierto. Abrí tu caja: el efectivo de la devolución sale de tu cajón.');
    }

    public static function sinCaja(string $tienda): self
    {
        return new self("{$tienda} no tiene una caja activa. Creala en Configuración → Cajas.");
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

    public static function noEstaPorRevisar(): self
    {
        return new self('Este turno no está pendiente de revisión.');
    }

    public static function montoNegativo(): self
    {
        return new self('El monto no puede ser negativo.');
    }
}
