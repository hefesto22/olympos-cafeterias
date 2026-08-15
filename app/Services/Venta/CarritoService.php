<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Models\CajaSesion;
use App\Models\Carrito;
use App\Models\User;
use App\Models\Variante;

/**
 * Guarda y recupera el carrito en curso (§8.4).
 *
 * Una fila por turno. Se reescribe entera con cada toque —agregar, quitar,
 * cambiar la cantidad, editar los extras— y se borra al cobrar o al vaciar.
 *
 * ── Recuperar NO es confiar ──────────────────────────────────────────────
 * Entre la caída y el regreso pudo pasar cualquier cosa: que la dueña dé de
 * baja un producto, que borre una variante. Las líneas cuyo producto ya no se
 * puede vender se descartan al recuperar, porque cobrar una de ellas
 * reventaría contra la clave foránea con la clienta enfrente.
 *
 * Los PRECIOS, en cambio, se respetan tal como quedaron: es lo que la cajera
 * ya le dijo a la clienta hace dos minutos. Recuperar un carrito y que el
 * total haya subido solo es peor que perderlo.
 */
final class CarritoService
{
    /**
     * @param array<int, array<string, mixed>> $lineas
     */
    public function guardar(CajaSesion $sesion, User $usuario, array $lineas): void
    {
        if ($lineas === []) {
            $this->descartar($sesion);

            return;
        }

        Carrito::updateOrCreate(
            ['caja_sesion_id' => $sesion->id],
            ['lineas' => array_values($lineas), 'actualizado_por' => $usuario->id],
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recuperar(CajaSesion $sesion): array
    {
        $carrito = Carrito::query()->where('caja_sesion_id', $sesion->id)->first();

        if (! $carrito instanceof Carrito) {
            return [];
        }

        $lineas = $carrito->lineas;

        if ($lineas === []) {
            return [];
        }

        $vendibles = Variante::query()
            ->activas()
            ->whereIn('id', array_map(
                static fn (array $linea): int => (int) ($linea['variante_id'] ?? 0),
                $lineas,
            ))
            ->pluck('id')
            ->all();

        $recuperadas = [];

        foreach ($lineas as $linea) {
            if (! in_array((int) ($linea['variante_id'] ?? 0), $vendibles, true)) {
                continue;
            }

            // `modificadores` puede faltar si el carrito se guardó con una
            // versión anterior de la pantalla. Se normaliza acá y no en la
            // vista, que no tiene por qué saber de esto.
            $linea['modificadores'] = is_array($linea['modificadores'] ?? null)
                ? $linea['modificadores']
                : [];

            $recuperadas[] = $linea;
        }

        return $recuperadas;
    }

    public function descartar(CajaSesion $sesion): void
    {
        Carrito::query()->where('caja_sesion_id', $sesion->id)->delete();
    }
}
