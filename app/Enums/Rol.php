<?php

declare(strict_types=1);

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * Los roles del negocio (§9.G).
 *
 * ── Por qué solo tres ────────────────────────────────────────────────────
 * Una cafetería tiene dos personas frente al sistema: la que cobra y la que
 * manda. El súper (5-dic-2026) agrega una tercera: el encargado que recibe
 * mercadería y lleva el catálogo. Inventar "supervisor", "auditor" y
 * "encargado de turno" antes de que existan crea permisos que nadie sabe
 * quién debería tener, y termina con todos usando el del jefe.
 *
 * `super_admin` lo maneja Shield y no está acá: es el rol de instalación, no
 * un puesto de la cafetería.
 *
 * ── La línea que separa a los dos ────────────────────────────────────────
 * La CAJERA opera: vende, cobra, imprime y cierra su turno. La DUEÑA además
 * ve el dinero desde arriba —márgenes, reportes, ISV— y toca lo que tiene
 * consecuencias fiscales: el CAI, los precios, la configuración.
 *
 * Lo que la cajera NO puede hacer no es desconfianza: es que una cajera no
 * debería poder ver cuánto gana la dueña por cada café, ni anular una venta
 * cobrada sin que alguien más se entere.
 */
enum Rol: string
{
    case Duena = 'duena';
    /*
     * 5-dic-2026, supermercado: "los roles serán administrador y cajeros;
     * registran inventario y venden, pero no ven reportes, facturación,
     * marcas ni cajas". El administrador es el encargado de la tienda: lo de
     * la cajera más el catálogo, el inventario completo, anular, devolver y
     * cerrar el turno de otro. El dinero visto desde arriba y lo fiscal
     * siguen siendo de la dueña.
     */
    case Administrador = 'administrador';
    case Cajera = 'cajera';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Duena         => 'Dueña',
            self::Administrador => 'Administrador',
            self::Cajera        => 'Cajera',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Nombre legible de cualquier rol guardado, incluidos los de Shield:
     * la dueña asigna "Administrador", no "administrador".
     */
    public static function etiquetaDe(string $nombre): string
    {
        return self::tryFrom($nombre)?->etiqueta() ?? match ($nombre) {
            'super_admin' => 'Soporte Olympo',
            'panel_user'  => 'Acceso al panel',
            default       => Str::headline($nombre),
        };
    }
}
