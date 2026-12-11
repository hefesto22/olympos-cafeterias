<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Exceptions\CatalogoException;
use App\Domain\ValueObjects\CodigoBarras;
use App\Models\CodigoBarra;
use App\Models\Variante;

/**
 * Escribe los códigos de barra de una variante (§9.F). Única puerta.
 *
 * ── Un código, una variante (§9.F2) ──────────────────────────────────────
 * Si el código ya lo tiene otra variante se RECHAZA diciendo cuál, en vez de
 * reasignarlo al último que llegó. Un código que salta de producto es un
 * faltante de inventario esperando a pasar.
 *
 * ── Cambiar el principal no borra el viejo ───────────────────────────────
 * Cuando la dueña reemplaza el código, el anterior queda como secundario de
 * la MISMA variante: la mercadería vieja sigue en el estante con la etiqueta
 * vieja, y tiene que seguir escaneando.
 *
 * ── Otros códigos del mismo producto (6-dic-2026) ────────────────────────
 * "Hay botellas que tienen código distinto": el mismo jugo llega con otra
 * etiqueta (otro lote, otro proveedor). Los secundarios se ven y se editan en
 * el producto; todos venden y reciben lo mismo. Uno que la dueña quita de la
 * lista se borra: ya no escanea.
 */
final class CodigosDeBarraService
{
    /**
     * El mensaje para el formulario si `$codigo` no se puede usar en esa
     * variante, o null si se puede. No escribe nada.
     */
    public function conflicto(string $codigo, ?int $varianteId): ?string
    {
        $normalizado = CodigoBarras::normalizar($codigo);

        if ($normalizado === '') {
            return null;
        }

        $otro = CodigoBarra::query()
            ->where('codigo', $normalizado)
            ->when($varianteId !== null, fn ($q) => $q->where('variante_id', '!=', $varianteId))
            ->with('variante.producto:id,nombre')
            ->first();

        if (! $otro instanceof CodigoBarra) {
            return null;
        }

        return CatalogoException::codigoDuplicado($normalizado, self::nombreDe($otro->variante))->getMessage();
    }

    /**
     * Deja `$codigo` como el principal de la variante. Vacío = sin código
     * principal (el que había queda como secundario).
     */
    public function asignarPrincipal(Variante $variante, ?string $codigo): void
    {
        $normalizado = CodigoBarras::normalizar((string) $codigo);
        $actual = $variante->codigoPrincipal()->first();

        if ($actual instanceof CodigoBarra && $actual->codigo === $normalizado) {
            return;
        }

        if ($normalizado !== '') {
            $mensaje = $this->conflicto($normalizado, $variante->id);

            if ($mensaje !== null) {
                throw CatalogoException::codigoDuplicado($normalizado, self::nombreDe(
                    CodigoBarra::query()->where('codigo', $normalizado)->firstOrFail()->variante
                ));
            }
        }

        // El principal anterior baja a secundario, nunca se borra.
        $actual?->update(['es_principal' => false]);

        if ($normalizado === '') {
            return;
        }

        CodigoBarra::query()->updateOrCreate(
            ['codigo' => $normalizado],
            ['variante_id' => $variante->id, 'tipo' => self::tipoDe($normalizado), 'es_principal' => true],
        );
    }

    /**
     * Le suma un código a una presentación que ya existe (11-dic-2026): el
     * Welches que llegó con otra etiqueta se escanea en la entrada y se le
     * agrega al que ya está, sin abrir el producto. Si la presentación no
     * tenía código, este pasa a ser su principal; si no, queda como otro.
     */
    public function agregarOtro(Variante $variante, string $codigo): void
    {
        $normalizado = CodigoBarras::normalizar($codigo);

        if ($normalizado === '') {
            return;
        }

        $mensaje = $this->conflicto($normalizado, $variante->id);

        if ($mensaje !== null) {
            throw CatalogoException::codigoDuplicado($normalizado, self::nombreDe(
                CodigoBarra::query()->where('codigo', $normalizado)->with('variante.producto:id,nombre')->firstOrFail()->variante
            ));
        }

        if (CodigoBarra::query()->where('codigo', $normalizado)->exists()) {
            return;
        }

        CodigoBarra::query()->create([
            'variante_id'  => $variante->id,
            'codigo'       => $normalizado,
            'tipo'         => self::tipoDe($normalizado),
            'es_principal' => ! $variante->codigosBarra()->where('es_principal', true)->exists(),
        ]);
    }

    /**
     * Deja los códigos de varias variantes de un producto como dice el
     * formulario, todo junto (6-dic-2026). Por fila: `principal` (null = no
     * tocarlo; vacío = sin principal) y `extras`, los otros códigos (null =
     * no tocarlos). El principal que se reemplaza queda como secundario.
     *
     * Juntas y no una por una porque un código puede pasar de una
     * presentación a otra en el mismo guardado: de la unidad a la caja, o de
     * principal a la lista de otros.
     *
     * @param list<array{variante: Variante, principal: ?string, extras: ?list<string>}> $filas
     */
    public function sincronizar(array $filas): void
    {
        /** @var array<int, array{variante: Variante, principal: ?string, extras: ?list<string>}> $porVariante */
        $porVariante = [];
        /** @var array<string, array{variante: Variante, principal: bool}> $deseados */
        $deseados = [];

        foreach ($filas as $fila) {
            $porVariante[$fila['variante']->id] = $fila;
            $principal = $fila['principal'] !== null ? CodigoBarras::normalizar($fila['principal']) : '';

            if ($principal !== '') {
                $deseados[$principal] = ['variante' => $fila['variante'], 'principal' => true];
            }
        }

        // Los otros después: si uno repite el principal de su fila, gana el principal.
        foreach ($filas as $fila) {
            foreach ($fila['extras'] ?? [] as $extra) {
                $codigo = CodigoBarras::normalizar($extra);

                if ($codigo !== '' && ! isset($deseados[$codigo])) {
                    $deseados[$codigo] = ['variante' => $fila['variante'], 'principal' => false];
                }
            }
        }

        $ids = array_keys($porVariante);

        // §9.F2: un código de OTRO producto se rechaza diciendo de cuál.
        if ($deseados !== []) {
            $ajeno = CodigoBarra::query()
                ->whereIn('codigo', array_map(strval(...), array_keys($deseados)))
                ->whereNotIn('variante_id', $ids)
                ->with('variante.producto:id,nombre')
                ->first();

            if ($ajeno instanceof CodigoBarra) {
                throw CatalogoException::codigoDuplicado($ajeno->codigo, self::nombreDe($ajeno->variante));
            }
        }

        // Primero se bajan los principales que dejan de serlo: el índice
        // único admite UN principal por variante, también a mitad de camino.
        foreach (CodigoBarra::query()->whereIn('variante_id', $ids)->get() as $actual) {
            $fila = $porVariante[$actual->variante_id];
            $quiere = $deseados[$actual->codigo] ?? null;

            if ($quiere !== null) {
                if ($actual->es_principal && ($quiere['variante']->id !== $actual->variante_id || ! $quiere['principal'])) {
                    $actual->update(['es_principal' => false]);
                }

                continue;
            }

            if ($actual->es_principal) {
                // Reemplazado: baja a secundario y sigue escaneando.
                if ($fila['principal'] !== null) {
                    $actual->update(['es_principal' => false]);
                }

                continue;
            }

            // Un secundario que la dueña quitó de la lista.
            if ($fila['extras'] !== null) {
                $actual->delete();
            }
        }

        uasort($deseados, static fn (array $a, array $b): int => $a['principal'] <=> $b['principal']);

        foreach ($deseados as $codigo => $quiere) {
            $codigo = (string) $codigo;

            CodigoBarra::query()->updateOrCreate(
                ['codigo' => $codigo],
                ['variante_id' => $quiere['variante']->id, 'tipo' => self::tipoDe($codigo), 'es_principal' => $quiere['principal']],
            );
        }
    }

    /**
     * El tipo se deduce del código, no se le pregunta a la dueña: nadie sabe
     * qué es un EAN-8.
     */
    public static function tipoDe(string $codigo): string
    {
        return match (true) {
            CodigoBarras::esEan13Valido($codigo)   => 'ean13',
            preg_match('/^\d{8}$/', $codigo) === 1 => 'ean8',
            default                                => 'code128',
        };
    }

    private static function nombreDe(?Variante $variante): string
    {
        if (! $variante instanceof Variante) {
            return 'otro producto';
        }

        return trim(($variante->producto->nombre ?? '').' '.($variante->nombre_variante ?? ''));
    }
}
