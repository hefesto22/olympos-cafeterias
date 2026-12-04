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
