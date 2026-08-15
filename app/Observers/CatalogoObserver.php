<?php

declare(strict_types=1);

namespace App\Observers;

use App\Services\Catalogo\ArmarMenuPublicoService;
use Illuminate\Database\Eloquent\Model;

/**
 * Invalida el cache del menú público cuando cambia algo que el menú muestra.
 *
 * §9.G.6: "Cache con invalidación por evento, no por TTL ciego: al guardar
 * producto, variante, precio, imagen o existencia se invalida el cache de esa
 * tienda. Un catálogo con precios viejos genera un reclamo en el mostrador."
 *
 * Se invalida TODO, no solo la tienda afectada: el catálogo es global a la
 * instalación (los productos no tienen `tienda_id`), así que un cambio de
 * precio afecta a todas las sucursales por definición. Con una instalación
 * por cliente, "todas" son una o tres.
 */
class CatalogoObserver
{
    public function saved(Model $model): void
    {
        $this->invalidar();
    }

    public function deleted(Model $model): void
    {
        $this->invalidar();
    }

    public function restored(Model $model): void
    {
        $this->invalidar();
    }

    private function invalidar(): void
    {
        app(ArmarMenuPublicoService::class)->olvidarTodo();
    }
}
