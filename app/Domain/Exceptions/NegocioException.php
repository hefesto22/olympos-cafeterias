<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Errores de configuración del tipo de negocio (config/pos.php).
 *
 * Se lanzan al ARRANCAR, no a mitad de una venta: un `POS_NEGOCIO` mal
 * escrito tiene que tumbar la instalación con un mensaje que diga qué poner,
 * no dejar una caja que funciona a medias.
 */
final class NegocioException extends GrupoOlympoException
{
    /**
     * @param array<int, string> $disponibles
     */
    public static function desconocido(string $clave, array $disponibles): self
    {
        return new self(
            "POS_NEGOCIO='{$clave}' no es un tipo de negocio configurado. ".
            'Opciones: '.implode(', ', $disponibles).'. Corregilo en el .env y corré php artisan config:clear.'
        );
    }

    public static function moduloDesconocido(string $modulo): self
    {
        return new self("El módulo «{$modulo}» no está declarado en config/pos.php.");
    }

    public static function textoDesconocido(string $clave): self
    {
        return new self("El texto «{$clave}» no está declarado en config/pos.php.");
    }
}
