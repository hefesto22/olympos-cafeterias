<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Los roles del negocio (§9.G).
 *
 * ── Por qué solo dos ─────────────────────────────────────────────────────
 * Una cafetería tiene dos personas frente al sistema: la que cobra y la que
 * manda. Inventar "supervisor", "auditor" y "encargado de turno" antes de que
 * existan crea permisos que nadie sabe quién debería tener, y termina con
 * todos usando el del jefe.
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
    case Cajera = 'cajera';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Duena  => 'Dueña',
            self::Cajera => 'Cajera',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
