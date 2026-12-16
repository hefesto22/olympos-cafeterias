<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Venta\LineaDeVenta;

/**
 * Las líneas como las maneja la pantalla de venta → las del dominio.
 *
 * Una sola conversión para el carrito en pantalla y para las cuentas en
 * espera (15-dic-2026): si mañana la pantalla guarda otra clave, cambia acá
 * y en ningún otro lado.
 */
final class LineasDeCarrito
{
    /**
     * @param array<int, array<string, mixed>> $lineas
     *
     * @return array<int, LineaDeVenta>
     */
    public static function aDominio(array $lineas): array
    {
        $dominio = [];

        foreach ($lineas as $linea) {
            /** @var array<int, array<string, mixed>> $extras */
            $extras = is_array($linea['modificadores'] ?? null) ? $linea['modificadores'] : [];

            /*
             * `grupo_id` se queda afuera: es estado de la pantalla, no del
             * dominio. LineaDeVenta declara exactamente estas tres claves y la
             * forma la verifica PHPStan, así que mandar de más no compila.
             */
            $modificadores = [];

            foreach ($extras as $extra) {
                $modificadores[] = [
                    'modificador_id' => (int) $extra['modificador_id'],
                    'nombre'         => (string) $extra['nombre'],
                    'precio_extra'   => (string) $extra['precio_extra'],
                ];
            }

            $dominio[] = new LineaDeVenta(
                varianteId: (int) $linea['variante_id'],
                descripcion: (string) $linea['descripcion'],
                cantidad: (string) $linea['cantidad'],
                precioUnitario: (string) $linea['precio'],
                tasaIsv: (string) $linea['tasa'],
                costoUnitario: (string) $linea['costo'],
                modificadores: $modificadores,
                codigoBarraUsado: isset($linea['codigo']) && is_string($linea['codigo']) ? $linea['codigo'] : null,
            );
        }

        return $dominio;
    }
}
