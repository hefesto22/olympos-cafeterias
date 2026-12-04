<?php

declare(strict_types=1);

namespace App\Services\Configuracion;

use App\Models\ConfiguracionSistema;
use App\Models\Tienda;
use App\Support\Negocio;
use App\Support\NegocioGuardado;
use Illuminate\Support\Facades\DB;

/**
 * Elige el tipo de negocio de la instalación (13-oct-2026). ÚNICA PUERTA: la
 * usan la página «Tipo de negocio» del panel y `php artisan pos:instalar`.
 *
 * Hace tres cosas, juntas o ninguna:
 *   1. Guarda el negocio elegido en `configuracion_sistema`.
 *   2. Siembra su perfil (tipos, atributos, categorías, unidades). Es
 *      idempotente y componible: correrlo de nuevo no duplica nada.
 *   3. Si se pide, deja las tiendas con los valores de arranque del negocio
 *      (modo de caja, vitrina, venta sin existencia, factura a pedido).
 *
 * NO borra ni esconde datos: los productos y las ventas que ya existen se
 * quedan. Cambia qué módulos se ven y cómo cobra la caja.
 */
final class CambiarNegocioService
{
    public function __construct(private readonly NegocioGuardado $guardado) {}

    public function cambiar(string $clave, bool $configurarTiendas = true): Negocio
    {
        // Valida la clave ANTES de tocar nada: un negocio inventado lanza.
        $negocio = Negocio::de($clave);

        DB::transaction(function () use ($negocio, $configurarTiendas): void {
            ConfiguracionSistema::fila()->fill(['negocio' => $negocio->clave()])->save();

            app($negocio->perfil())->setContainer(app())->__invoke();

            if ($configurarTiendas) {
                $preset = $negocio->presetTienda();

                // Modelo por modelo: así corren los observers (cache de la vitrina).
                Tienda::query()->orderBy('id')->each(fn (Tienda $tienda): bool => $tienda->update($preset));
            }
        });

        $this->guardado->olvidar();

        return $negocio;
    }
}
