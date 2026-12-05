<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Lo que impide pedir una actualización desde el panel (5-dic-2026).
 */
final class ActualizacionException extends GrupoOlympoException
{
    public static function turnoAbierto(): self
    {
        return new self('Hay un turno de caja abierto. Cerralo primero: la actualización detiene el sistema unos 2 minutos.');
    }

    public static function sinVersionNueva(): self
    {
        return new self('No hay una versión nueva para instalar.');
    }

    public static function sinCarpeta(string $carpeta): self
    {
        return new self("No pude crear {$carpeta}.");
    }

    public static function sinTarea(): self
    {
        return new self('No pude iniciar el actualizador. ¿Está configurado? (actualizador.ps1 -Configurar)');
    }
}
