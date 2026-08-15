<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Errores del módulo CAI (§8.5).
 *
 * Los mensajes están escritos para la cajera parada frente a la clienta, no
 * para el log: dicen qué pasó y qué hacer. "CAI_RANGE_EXHAUSTED" no le sirve
 * a nadie a las siete de la mañana.
 */
final class CaiException extends GrupoOlympoException
{
    public static function noHayCaiActivo(string $tienda): self
    {
        return new self(
            "«{$tienda}» tiene la facturación con CAI encendida pero no hay ningún CAI registrado. ".
            'Cargalo en Configuración → CAI, o apagá el CAI de la tienda para seguir emitiendo tickets internos.'
        );
    }

    public static function vencido(string $tienda, string $fechaLimite): self
    {
        return new self(
            "El CAI de «{$tienda}» venció el {$fechaLimite}. Ya no autoriza emitir facturas: ".
            'hay que tramitar uno nuevo en el SAR y cargarlo en el sistema.'
        );
    }

    public static function agotado(string $tienda, string $ultimo): self
    {
        return new self(
            "El CAI de «{$tienda}» llegó a su último número autorizado ({$ultimo}). ".
            'No se pueden emitir más facturas con este CAI: hay que tramitar el siguiente en el SAR.'
        );
    }

    public static function fueraDeTransaccion(): self
    {
        return new self(
            'El número fiscal se toma dentro de la transacción de la venta. '.
            'Llamarlo fuera puede entregar el mismo número dos veces.'
        );
    }
}
