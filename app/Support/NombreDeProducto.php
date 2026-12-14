<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Producto;

/**
 * El nombre de un producto, como lo busca la cajera (14-dic-2026).
 *
 * Mauricio: "hay cosas que no traen código de barras y es solo nombre, que
 * no se repitan… habrá fardos que no traen código". Lo que no tiene código
 * se encuentra por nombre: si hay dos «CHÍCHARO», la cajera no sabe cuál
 * cobra ni la dueña cuál tiene existencia.
 *
 * Dos nombres son el mismo si solo cambian mayúsculas, tildes o espacios:
 * CHICHARO = Chícharo = «CHÍCHARO  ». La Ñ cuenta (AÑO no es ANO).
 *
 * Una sola fuente para Productos (crear y editar), «Producto nuevo» de
 * Entradas y la importación desde Excel.
 */
final class NombreDeProducto
{
    /** Lo que se le quita a cada letra para comparar, en PHP y en SQL. */
    private const CON_TILDE = 'ÁÉÍÓÚÜÑáéíóúü';

    private const SIN_TILDE = 'aeiouuñaeiouu';

    /**
     * `clave()` en SQL, para comparar o para un `whereIn`. Una constante
     * armada con las dos listas de arriba: no lleva nada que venga de afuera.
     */
    public const EXPRESION = "translate(lower(nombre), '".self::CON_TILDE."', '".self::SIN_TILDE."')";

    /** Sin espacios de más: «  COCA   COLA » → «COCA COLA». */
    public static function limpio(string $nombre): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $nombre));
    }

    /** La forma de comparar: «Chícharo  Verde» → «chicharo verde». */
    public static function clave(string $nombre): string
    {
        $limpio = mb_strtolower(self::limpio($nombre));

        return strtr($limpio, array_combine(
            mb_str_split(self::CON_TILDE),
            mb_str_split(self::SIN_TILDE),
        ));
    }

    /**
     * El nombre del producto que ya se llama así, o null si está libre.
     *
     * La comparación la hace Postgres con `EXPRESION` y las
     * mayúsculas con tilde también en la lista: `lower()` depende del idioma
     * con que se creó la base y en algunas deja la «Í» como está (la PC de
     * la tienda no es la Mac).
     *
     * @param int|null $salvo El producto que se está editando: no choca consigo mismo
     */
    public static function ocupado(string $nombre, ?int $salvo = null): ?string
    {
        $clave = self::clave($nombre);

        if ($clave === '') {
            return null;
        }

        $existente = Producto::query()
            ->whereRaw(self::EXPRESION.' = ?', [$clave])
            ->when($salvo !== null, fn ($consulta) => $consulta->whereKeyNot($salvo))
            ->value('nombre');

        return is_string($existente) ? $existente : null;
    }

    /** El producto que se llama así (sin mayúsculas ni tildes), o null. */
    public static function encontrar(string $nombre): ?Producto
    {
        $clave = self::clave($nombre);

        return $clave === '' ? null : Producto::query()->whereRaw(self::EXPRESION.' = ?', [$clave])->first();
    }

    /** «Ya hay un producto que se llama «CHÍCHARO».» o null. */
    public static function problema(string $nombre, ?int $salvo = null): ?string
    {
        $existente = self::ocupado($nombre, $salvo);

        return $existente === null ? null : "Ya hay un producto que se llama «{$existente}».";
    }
}
