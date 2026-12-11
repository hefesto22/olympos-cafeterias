<?php

declare(strict_types=1);

namespace App\Traits;

use App\Support\Mayusculas;

/**
 * Guarda en mayúsculas los campos que el modelo diga, si la tienda lo tiene
 * encendido (6-dic-2026). En el modelo y no en el formulario: así el nombre
 * queda igual venga de donde venga —el formulario, la caja al fiar, una
 * importación o Duplicar—.
 *
 * El modelo declara `camposEnMayusculas()`. Nunca un código de barras.
 */
trait GuardaEnMayusculas
{
    public static function bootGuardaEnMayusculas(): void
    {
        static::saving(static function (self $modelo): void {
            $campos = array_filter(
                $modelo->camposEnMayusculas(),
                static fn (string $campo): bool => $modelo->isDirty($campo) && is_string($modelo->getAttribute($campo)),
            );

            if ($campos === [] || ! Mayusculas::activas()) {
                return;
            }

            foreach ($campos as $campo) {
                $modelo->setAttribute($campo, mb_strtoupper((string) $modelo->getAttribute($campo), 'UTF-8'));
            }
        });
    }

    /**
     * @return list<string>
     */
    abstract public function camposEnMayusculas(): array;
}
