<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Cómo se arma el carrito en la pantalla de venta.
 *
 * NO es un rubro (§1.1): es una forma de trabajar el mostrador, y la decide
 * cuántos productos hay y si traen código de barras.
 *
 *  · MENÚ — una cuadrícula de tarjetas que se tocan. Sirve cuando el surtido
 *    cabe en una pantalla: el menú de una cafetería, 40 productos.
 *  · ESCÁNER — el input de código manda y el carrito ocupa la pantalla. Sirve
 *    cuando hay cientos o miles de productos empacados: una abarrotería, una
 *    perfumería. Dibujar 3,000 tarjetas en cada escaneo rompe §1.5.
 */
enum ModoVenta: string
{
    case Menu = 'menu';
    case Escaner = 'escaner';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Menu    => 'Menú de tarjetas',
            self::Escaner => 'Escáner de código de barras',
        };
    }

    public function descripcion(): string
    {
        return match ($this) {
            self::Menu    => 'Los productos se ven como tarjetas y se tocan. Para surtidos chicos, como el menú de una cafetería.',
            self::Escaner => 'Se cobra escaneando; la búsqueda por nombre muestra solo las coincidencias. Para cientos o miles de productos empacados.',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return array<string, string> */
    public static function opciones(): array
    {
        $opciones = [];

        foreach (self::cases() as $caso) {
            $opciones[$caso->value] = $caso->etiqueta();
        }

        return $opciones;
    }
}
