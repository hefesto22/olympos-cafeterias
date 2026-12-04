<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Búsqueda por nombre como la escribe la gente en el mostrador (14-oct-2026).
 *
 * Mauricio escribió «frijoles» y no salió el «Frijol rojo»: la búsqueda
 * pedía el texto tal cual. Ahora:
 *
 *   · Cada palabra tiene que estar, en cualquier orden: «quintal frijol».
 *   · Sin tildes ni mayúsculas: «jabon» encuentra «Jabón».
 *   · Sin plural: «frijoles» → frijol, «huevos» → huevo, «arroces» → arroz.
 *
 * Es un LIKE por palabra contra la columna sin tildes; con unos miles de
 * productos no necesita índice. Si el catálogo crece a decenas de miles, el
 * siguiente paso es `pg_trgm` y un índice GIN, no más PHP.
 */
final class BuscarPorPalabras
{
    private const CON_TILDE = 'áéíóúüñ';

    private const SIN_TILDE = 'aeiouun';

    /**
     * Por cada palabra, las raíces que valen: minúsculas, sin tildes y sin
     * plural. Casi siempre una; «dulces» da dos (dulc, dulz) porque el plural
     * en -ces puede venir de -ce o de -z.
     *
     * @return list<list<string>>
     */
    public static function raices(string $texto): array
    {
        $texto = strtr(mb_strtolower(trim($texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        $raices = [];

        foreach (preg_split('/\s+/u', $texto) ?: [] as $palabra) {
            if ($palabra !== '') {
                $raices[] = self::singulares($palabra);
            }
        }

        return $raices;
    }

    /**
     * Cada raíz tiene que aparecer en ALGUNA de las columnas.
     *
     * @param list<literal-string> $columnas Columnas calificadas ('productos.nombre'). Nunca texto del usuario.
     */
    public static function aplicar(Builder $consulta, array $columnas, string $texto): void
    {
        foreach (self::raices($texto) as $alternativas) {
            $consulta->where(function (Builder $unaPalabra) use ($columnas, $alternativas): void {
                foreach ($alternativas as $raiz) {
                    $patron = '%'.addcslashes($raiz, '\\%_').'%';

                    foreach ($columnas as $columna) {
                        $unaPalabra->orWhereRaw(
                            "translate(lower({$columna}), ?, ?) like ?",
                            [self::CON_TILDE, self::SIN_TILDE, $patron],
                        );
                    }
                }
            });
        }
    }

    /**
     * Plural del español, a lo bruto pero suficiente para buscar: la raíz se
     * busca como "contiene", así que «aceit» encuentra «aceite» y «frijol»
     * encuentra «frijoles».
     *
     * @return list<string>
     */
    private static function singulares(string $palabra): array
    {
        $largo = mb_strlen($palabra);

        return match (true) {
            $largo >= 5 && str_ends_with($palabra, 'ces') => [mb_substr($palabra, 0, -2), mb_substr($palabra, 0, -3).'z'],
            $largo >= 5 && str_ends_with($palabra, 'es')  => [mb_substr($palabra, 0, -2)],
            $largo >= 4 && str_ends_with($palabra, 's')   => [mb_substr($palabra, 0, -1)],
            default                                       => [$palabra],
        };
    }
}
