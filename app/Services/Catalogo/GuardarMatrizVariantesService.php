<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Models\Producto;
use App\Models\Variante;

/**
 * Traduce la matriz que dejó el formulario (§10.7) en variantes persistidas.
 *
 * Vive en Services y no en un trait de la Page por §11: la Page es
 * orquestación delgada, el dominio va acá. De paso queda analizable por
 * PHPStan —`app/Filament/Resources/*​/Pages/*` está excluido— y testeable sin
 * levantar Livewire.
 *
 * La escritura real la hace GenerarVariantesService, que sigue siendo la única
 * puerta que toca `variantes` (§11). Este servicio solo sabe leer el formato
 * del formulario.
 */
final class GuardarMatrizVariantesService
{
    public function __construct(private readonly GenerarVariantesService $generador) {}

    /**
     * @param array<int, mixed> $matriz filas tal como las dejó el formulario
     */
    public function guardar(Producto $producto, array $matriz): void
    {
        if ($matriz === []) {
            return;
        }

        $clavesVigentes = [];

        foreach ($matriz as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $valores = array_map(intval(...), array_values((array) ($fila['valores'] ?? [])));
            $clave = Variante::construirClaveAtributos($valores);
            $clavesVigentes[] = $clave;

            /*
             * Cada fila es UNA combinación ya resuelta. Se pasa como grupos de
             * un solo valor cada uno para que el producto cartesiano devuelva
             * exactamente esa fila: así el servicio generador sigue siendo el
             * único que sabe construir claves, nombres y SKUs.
             */
            $grupos = array_map(static fn (int $id): array => [$id], $valores);

            $this->generador->paraProducto(
                $producto,
                $grupos,
                $this->datosDe($fila),
            );
        }

        /*
         * Lo que la dueña borró de la matriz se APAGA, no se elimina: puede
         * tener ventas históricas colgando y borrarlo dejaría líneas apuntando
         * a la nada (§8.4, snapshots inmutables).
         */
        $this->generador->desactivarSobrantes($producto, $clavesVigentes);
    }

    /**
     * @param array<string, mixed> $fila
     *
     * @return array<string, mixed>
     */
    private function datosDe(array $fila): array
    {
        $datos = [
            'precio_venta'        => $fila['precio_venta'] ?? '0.00',
            'costo'               => $fila['costo'] ?? '0',
            'tasa_isv'            => $fila['tasa_isv'] ?? config('honduras.impuestos.isv.tasa_general'),
            'controla_existencia' => (bool) ($fila['controla_existencia'] ?? false),
            'activo'              => (bool) ($fila['activo'] ?? true),
        ];

        // Un SKU vacío deja que el generador lo construya; uno escrito a mano
        // manda, porque la dueña puede estar copiando el de su proveedor.
        if (filled($fila['sku'] ?? null)) {
            $datos['sku'] = (string) $fila['sku'];
        }

        return $datos;
    }
}
