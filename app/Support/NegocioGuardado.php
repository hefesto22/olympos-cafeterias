<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ConfiguracionSistema;
use Illuminate\Database\QueryException;

/**
 * El tipo de negocio elegido desde el panel, leído UNA vez por request.
 *
 * `Negocio::actual()` se llama decenas de veces por página (cada ítem del
 * menú pregunta si su módulo está encendido); sin esto serían decenas de
 * queries iguales. Se registra como `scoped` en el contenedor: vive lo que
 * dura un request o un job, y no queda viejo entre uno y otro.
 *
 * No se usa el cache de Redis a propósito: en local la misma Redis atiende a
 * `pos_dev` y a `pos_abarroteria`, y un valor cacheado de una base se le
 * serviría a la otra.
 */
final class NegocioGuardado
{
    private bool $leido = false;

    private ?string $clave = null;

    public function clave(): ?string
    {
        if (! $this->leido) {
            $this->clave = $this->leer();
            $this->leido = true;
        }

        return $this->clave;
    }

    /** Después de guardar otro negocio: la próxima lectura va a la base. */
    public function olvidar(): void
    {
        $this->leido = false;
        $this->clave = null;
    }

    private function leer(): ?string
    {
        try {
            $valor = ConfiguracionSistema::query()->orderBy('id')->value('negocio');
        } catch (QueryException) {
            // Antes de correr las migraciones la tabla no existe: manda el .env.
            return null;
        }

        return is_string($valor) && $valor !== '' ? $valor : null;
    }
}
