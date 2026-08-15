<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use App\Enums\TipoCorrelativo;

/**
 * Errores al tomar un correlativo (§8.3 #10).
 */
final class CorrelativoException extends GrupoOlympoException
{
    public static function noConfigurado(string $tienda, TipoCorrelativo $tipo): self
    {
        return new self(
            "La tienda {$tienda} no tiene configurado el correlativo de {$tipo->etiqueta()}. ".
            'Se configura una vez al instalar.'
        );
    }

    public static function fueraDeTransaccion(): self
    {
        return new self(
            'Un correlativo solo se puede tomar dentro de una transacción: el lock '.
            'no sirve de nada si la transacción no existe.'
        );
    }
}
