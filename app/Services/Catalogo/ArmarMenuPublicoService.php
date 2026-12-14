<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Tienda;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Arma el menú público de una tienda (§8.6 · §9.G).
 *
 * ── Por qué devuelve arreglos planos y no modelos ────────────────────────
 * §9.G.2 prohíbe exponer costo, costo promedio, margen, proveedor, existencia
 * exacta e IDs internos secuenciales. Si la vista recibiera un modelo
 * `Variante`, bastaría un `@json($variante)` distraído —o un `dd()` olvidado—
 * para publicar el costo de cada producto en internet.
 *
 * Devolviendo un arreglo armado a mano, el costo NO ESTÁ en la estructura.
 * No es una vista cuidadosa: es que el dato no viaja. El test de fuga de
 * §9.G.2 confirma el resultado, pero la garantía real es esta.
 *
 * ── Solo lectura ─────────────────────────────────────────────────────────
 * §9.G.11: el catálogo nunca escribe en la base de operación.
 *
 * ── Cache ────────────────────────────────────────────────────────────────
 * §9.G.6 pide invalidación por evento, no TTL ciego: un menú con precios
 * viejos genera un reclamo en el mostrador. La invalidación la dispara
 * CatalogoObserver al guardar producto, variante, imagen o categoría.
 * El TTL largo queda solo como red de seguridad por si un evento se escapa.
 */
final class ArmarMenuPublicoService
{
    private const TTL_RED_DE_SEGURIDAD = 60 * 60 * 24;

    /**
     * @return array<string, mixed>
     */
    public function paraTienda(Tienda $tienda): array
    {
        return Cache::remember(
            self::claveDe($tienda),
            self::TTL_RED_DE_SEGURIDAD,
            fn (): array => $this->construir($tienda),
        );
    }

    public static function claveDe(Tienda $tienda): string
    {
        return "catalogo:menu:{$tienda->slug}";
    }

    /**
     * Invalida el menú de todas las tiendas. Se llama desde CatalogoObserver.
     *
     * Se borran claves explícitas en vez de usar tags porque los tags no
     * funcionan en todos los drivers de cache, y esto tiene que andar igual
     * en Redis local que en el file cache de un VPS chico.
     */
    public function olvidarTodo(): void
    {
        Tienda::query()->pluck('slug')->each(
            static fn (string $slug): bool => Cache::forget("catalogo:menu:{$slug}")
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function construir(Tienda $tienda): array
    {
        return [
            'tienda' => [
                'nombre'    => $tienda->nombre,
                'slug'      => $tienda->slug,
                'telefono'  => $tienda->telefono,
                'whatsapp'  => $tienda->whatsapp,
                'direccion' => $tienda->direccion,
            ],
            'categorias' => $this->categorias(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function categorias(): array
    {
        /*
         * §9.G.3: EL SCOPING SE HACE EN EL QUERY, NO EN LA VISTA.
         * Un @if en el Blade no es seguridad. Este whereHas es lo que impide
         * que un producto sin publicar llegue al HTML.
         */
        $productos = Producto::query()
            ->publicados()
            ->with([
                // Lo que solo se compra no se ofrece en la vitrina (14-dic-2026).
                'variantes' => fn ($q) => $q->where('activo', true)->where('se_vende', true)
                    ->select(['id', 'producto_id', 'nombre_variante', 'precio_venta'])
                    ->orderBy('precio_venta'),
                'imagenes'                                     => fn ($q) => $q->orderBy('orden'),
                'tipoProducto.gruposModificador'               => fn ($q) => $q->where('activo', true),
                'tipoProducto.gruposModificador.modificadores' => fn ($q) => $q->where('activo', true),
            ])
            ->select(['id', 'categoria_id', 'tipo_producto_id', 'nombre', 'slug', 'descripcion', 'orden_menu'])
            ->get()
            ->groupBy('categoria_id');

        if ($productos->isEmpty()) {
            return [];
        }

        $categorias = Categoria::query()
            ->whereIn('id', $productos->keys()->all())
            ->where('activa', true)
            ->orderBy('orden')
            ->get(['id', 'nombre', 'slug']);

        $salida = [];

        foreach ($categorias as $categoria) {
            $delGrupo = $productos->get($categoria->id);

            if ($delGrupo === null || $delGrupo->isEmpty()) {
                continue;
            }

            $salida[] = [
                'nombre'    => $categoria->nombre,
                'slug'      => $categoria->slug,
                'productos' => $delGrupo->map(fn (Producto $p): array => $this->producto($p))->values()->all(),
            ];
        }

        return $salida;
    }

    /**
     * @return array<string, mixed>
     */
    private function producto(Producto $producto): array
    {
        return [
            // Sin `id`: §9.G.2 prohíbe exponer IDs internos secuenciales.
            // El slug identifica igual y no le dice a nadie cuántos productos
            // tenemos ni en qué orden se cargaron.
            'slug'        => $producto->slug,
            'nombre'      => $producto->nombre,
            'descripcion' => $producto->descripcion,
            'imagenes'    => $producto->imagenes
                ->map(fn ($img): array => [
                    'url' => Storage::disk('public')->url($img->ruta),
                    'alt' => $img->alt ?? $producto->nombre,
                ])
                ->values()
                ->all(),
            'variantes' => $producto->variantes
                ->map(fn ($v): array => [
                    'nombre' => $v->nombre_variante,
                    // Precio de lista CON ISV incluido (§8.3 #2): es lo que la
                    // clienta paga y lo que debe decir el menú. El desglose no
                    // se muestra aquí; se calcula al emitir el documento.
                    'precio' => (string) $v->precio_venta,
                ])
                ->values()
                ->all(),
            'modificadores' => $this->modificadores($producto),
        ];
    }

    /**
     * Grupos de extras que aplican al tipo de este producto (D5).
     *
     * @return array<int, array<string, mixed>>
     */
    private function modificadores(Producto $producto): array
    {
        $tipo = $producto->tipoProducto;

        if ($tipo === null) {
            return [];
        }

        return $tipo->gruposModificador
            ->map(fn ($grupo): array => [
                'nombre'   => $grupo->nombre,
                'opciones' => $grupo->modificadores
                    ->map(fn ($m): array => [
                        'nombre' => $m->nombre,
                        // Con ISV incluido, igual que el precio de la variante.
                        'precio_extra' => (string) $m->precio_extra,
                    ])
                    ->values()
                    ->all(),
            ])
            ->filter(fn (array $g): bool => $g['opciones'] !== [])
            ->values()
            ->all();
    }
}
