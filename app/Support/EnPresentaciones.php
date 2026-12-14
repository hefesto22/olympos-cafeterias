<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Unidad;
use App\Models\Variante;

/**
 * La existencia contada como se ve en el estante (14-dic-2026, "debe de
 * manejarse según qué presentaciones tenga"): 290 unidades de NATURAS son
 * «24 cajas · 2 unidades», y 49 huevos «1 cartón · 1 medio cartón · 4
 * unidades».
 *
 * La existencia sigue viviendo en la unidad (§8.2) y el kardex en unidades:
 * esto solo la muestra y la cuenta por presentación.
 *
 * @phpstan-type Presentacion array{id: int, nombre: string, factor: numeric-string}
 */
final class EnPresentaciones
{
    private const ESCALA = 3;

    /** Los que no salen agregando «s» o «es» a la última palabra. */
    private const PLURALES = [
        'six pack'     => 'six packs',
        'medio carton' => 'medios cartones',
        'medio cartón' => 'medios cartones',
    ];

    /**
     * Las presentaciones de esa unidad, de la más grande a la más chica, con
     * su nombre sin el sabor: «Caja», no «Caja · Vainilla».
     *
     * @param iterable<Variante> $presentaciones
     *
     * @return list<Presentacion>
     */
    public static function de(Variante $base, iterable $presentaciones): array
    {
        $deLaBase = self::partes($base->nombre_variante);
        $lista = [];

        foreach ($presentaciones as $presentacion) {
            if (! $presentacion->activo
                || $presentacion->variante_base_id !== $base->id
                || Dinero::comparar((string) $presentacion->factor_base, '1', self::ESCALA) <= 0) {
                continue;
            }

            $propias = array_values(array_diff(self::partes($presentacion->nombre_variante), $deLaBase));

            $lista[] = [
                'id'     => (int) $presentacion->id,
                'nombre' => $propias !== [] ? implode(' · ', $propias) : (string) ($presentacion->nombre_variante ?? 'Presentación'),
                'factor' => Dinero::redondear((string) $presentacion->factor_base, self::ESCALA),
            ];
        }

        usort($lista, static fn (array $a, array $b): int => Dinero::comparar($b['factor'], $a['factor'], self::ESCALA));

        return $lista;
    }

    /**
     * Cuántas de cada una, la más grande primero, y lo que queda suelto.
     * Negativo (vendido sin existencia) no se reparte: todo queda suelto.
     *
     * @param list<Presentacion> $presentaciones
     *
     * @return array{0: array<int, string>, 1: string} cuántas por id, y las sueltas
     */
    public static function repartir(mixed $cantidad, array $presentaciones): array
    {
        $resto = Dinero::redondear($cantidad, self::ESCALA);
        $cuantas = [];

        foreach ($presentaciones as $presentacion) {
            $cuantas[$presentacion['id']] = '0';
        }

        if (Dinero::comparar($resto, '0', self::ESCALA) <= 0) {
            return [$cuantas, $resto];
        }

        foreach ($presentaciones as $presentacion) {
            // Enteras: bcdiv a escala 0 trunca, y el resto es positivo.
            $enteras = bcdiv($resto, $presentacion['factor'], 0);
            $cuantas[$presentacion['id']] = $enteras;
            $resto = bcsub($resto, bcmul($enteras, $presentacion['factor'], self::ESCALA), self::ESCALA);
        }

        return [$cuantas, $resto];
    }

    /**
     * Lo contado en unidades: cajas × lo que trae cada una, más las sueltas.
     *
     * @param list<Presentacion> $presentaciones
     * @param array<int|string, mixed> $cuantas por id
     *
     * @return numeric-string|null null si algo no es un número
     */
    public static function total(array $presentaciones, array $cuantas, mixed $sueltas): ?string
    {
        $total = self::leer($sueltas);

        if ($total === null) {
            return null;
        }

        foreach ($presentaciones as $presentacion) {
            $numero = self::leer($cuantas[$presentacion['id']] ?? null);

            if ($numero === null) {
                return null;
            }

            $total = bcadd($total, bcmul($numero, $presentacion['factor'], self::ESCALA), self::ESCALA);
        }

        return $total;
    }

    /**
     * «24 cajas · 2 unidades». Solo lo que hay: «24 cajas» si no sobra nada;
     * sin presentaciones, «290 unidades».
     *
     * @param list<Presentacion> $presentaciones
     */
    public static function enTexto(mixed $cantidad, array $presentaciones, ?Unidad $unidad): string
    {
        [$cuantas, $sueltas] = self::repartir($cantidad, $presentaciones);
        $partes = [];

        foreach ($presentaciones as $presentacion) {
            $n = $cuantas[$presentacion['id']];

            if (Dinero::comparar($n, '0', self::ESCALA) > 0) {
                $partes[] = Cantidad::formatear($n).' '.self::nombre($presentacion['nombre'], $n);
            }
        }

        if ($partes === [] || ! Dinero::esCero($sueltas)) {
            $partes[] = self::deLaUnidad($sueltas, $unidad);
        }

        return implode(' · ', $partes);
    }

    /** «290 unidades», «12.5 libras». */
    public static function deLaUnidad(mixed $cantidad, ?Unidad $unidad): string
    {
        return $unidad instanceof Unidad ? $unidad->enTexto($cantidad) : Cantidad::formatear($cantidad);
    }

    /** «caja» con 1, «cajas» con 24; «medio cartón», «medios cartones». */
    public static function nombre(string $nombre, mixed $cantidad): string
    {
        $minusculas = mb_strtolower(trim($nombre));

        if (Cantidad::formatear($cantidad) === '1') {
            return $minusculas;
        }

        if (isset(self::PLURALES[$minusculas])) {
            return self::PLURALES[$minusculas];
        }

        $palabras = explode(' ', $minusculas);
        $ultima = (string) array_pop($palabras);

        return implode(' ', [...$palabras, self::plural($ultima)]);
    }

    private static function plural(string $palabra): string
    {
        $sinTilde = strtr($palabra, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);

        return match (true) {
            $palabra === ''                                => '',
            preg_match('/[aeiouáéíóú]$/u', $palabra) === 1 => $palabra.'s',
            preg_match('/[áéíóú][ns]$/u', $palabra) === 1  => $sinTilde.'es',
            str_ends_with($palabra, 'z')                   => mb_substr($palabra, 0, -1).'ces',
            default                                        => $palabra.'es',
        };
    }

    /**
     * Lo escrito en una casilla del conteo: vacío es cero, la coma vale como
     * punto. Null si es negativo o tiene letras.
     *
     * @return numeric-string|null
     */
    public static function leer(mixed $valor): ?string
    {
        $texto = str_replace(',', '.', trim(is_scalar($valor) ? (string) $valor : ''));

        if ($texto === '') {
            return Dinero::redondear('0', self::ESCALA);
        }

        return preg_match('/^\d+(\.\d+)?$/', $texto) === 1 ? Dinero::redondear($texto, self::ESCALA) : null;
    }

    /**
     * @return list<string>
     */
    private static function partes(?string $nombre): array
    {
        return array_values(array_filter(array_map('trim', explode('·', (string) $nombre)), static fn (string $p): bool => $p !== ''));
    }
}
