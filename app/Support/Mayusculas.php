<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Tienda;

/**
 * TODO EN MAYÚSCULAS (6-dic-2026), si la tienda lo tiene encendido.
 *
 * Mauricio: "que todo sea en mayúsculas, menos los códigos de barras, ya que
 * ahí vienen en minúsculas o mayúsculas". Lo aplican los modelos al guardar
 * (GuardaEnMayusculas) —así vale igual desde el formulario, la caja o un
 * servicio— y los campos lo muestran mientras se escribe.
 *
 * Nunca a códigos de barras, SKU, correos, contraseñas ni enlaces.
 */
final class Mayusculas
{
    /**
     * ¿La instalación escribe en mayúsculas? Es de la tienda principal: el
     * catálogo es uno para todas las sucursales.
     */
    public static function activas(): bool
    {
        return (bool) Tienda::query()->orderByDesc('activa')->orderBy('id')->value('mayusculas');
    }

    /**
     * El texto como se guarda: en mayúsculas si la tienda lo pide. UTF-8:
     * «piña» queda «PIÑA», no «PIñA».
     */
    public static function aplicar(?string $texto): ?string
    {
        return $texto !== null && self::activas() ? mb_strtoupper($texto, 'UTF-8') : $texto;
    }

    /**
     * Para el campo: lo que se escribe ya se ve en mayúsculas.
     *
     * @return array<string, string>
     */
    public static function estilo(): array
    {
        return self::activas() ? ['style' => 'text-transform: uppercase'] : [];
    }
}
