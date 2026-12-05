<?php

declare(strict_types=1);

namespace App\Support;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;

/**
 * Arma los nombres de permiso igual que Shield.
 *
 * ── Por qué no se escriben a mano ────────────────────────────────────────
 * Shield genera `ViewAny:Venta` a partir de dos ajustes de configuración: el
 * separador y el caso. Escribir esos nombres literales en un seeder o en un
 * `can()` significa que el día que alguien cambie `':'` por `'_'`, TODO deja
 * de coincidir en silencio: las pantallas se ven vacías y nadie sabe por qué.
 *
 * Acá se arman con la misma función que usa Shield, leyendo la misma config.
 * Es la única puerta del proyecto para nombrar un permiso.
 */
final class Permisos
{
    /**
     * `ViewAny:Venta`, `Delete:Producto`, `Anular:Venta`.
     *
     * El sujeto es el nombre del MODELO para los recursos y el de la CLASE
     * para las páginas — así lo resuelve Shield según su config.
     */
    public static function clave(string $accion, string $sujeto): string
    {
        return FilamentShield::defaultPermissionKeyBuilder(
            $accion,
            (string) config('filament-shield.permissions.separator', ':'),
            $sujeto,
            (string) config('filament-shield.permissions.case', 'pascal'),
        );
    }

    /**
     * Los permisos de un recurso completo: ver, crear, editar y borrar.
     *
     * @param array<int, string> $acciones
     *
     * @return array<int, string>
     */
    public static function deRecurso(string $modelo, array $acciones): array
    {
        return array_map(
            static fn (string $accion): string => self::clave($accion, $modelo),
            $acciones,
        );
    }

    /**
     * Solo mirar: es lo que necesita quien consulta y no toca.
     *
     * @return array<int, string>
     */
    public static function soloLectura(string $modelo): array
    {
        return self::deRecurso($modelo, ['viewAny', 'view']);
    }

    /**
     * Ver, crear y editar — pero NO borrar.
     *
     * Borrar un producto que ya se vendió deja líneas de venta apuntando a la
     * nada. Se desactiva, y para eso alcanza con editar.
     *
     * @return array<int, string>
     */
    public static function gestion(string $modelo): array
    {
        return self::deRecurso($modelo, ['viewAny', 'view', 'create', 'update']);
    }

    /**
     * Gestión completa, borrado incluido. Solo para lo que todavía no dejó
     * rastro en una venta: categorías, marcas, unidades.
     *
     * @return array<int, string>
     */
    public static function gestionTotal(string $modelo): array
    {
        return self::deRecurso($modelo, [
            'viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete', 'reorder',
        ]);
    }

    /**
     * El permiso de una página del panel.
     */
    public static function dePagina(string $clasePagina): string
    {
        return self::clave(
            (string) config('filament-shield.pages.prefix', 'view'),
            class_basename($clasePagina),
        );
    }

    /**
     * El permiso de un widget del panel.
     */
    public static function deWidget(string $claseWidget): string
    {
        return self::clave(
            (string) config('filament-shield.widgets.prefix', 'view'),
            class_basename($claseWidget),
        );
    }

    /** Anular una venta cobrada: acción aparte, permiso aparte (§8.4). */
    public static function anularVenta(): string
    {
        return self::clave('anular', 'Venta');
    }

    /**
     * Devolver productos de una venta cobrada (4-dic-2026): sale efectivo de
     * la caja y, si la venta fue con factura, se emite nota de crédito.
     */
    public static function devolverVenta(): string
    {
        return self::clave('devolver', 'Venta');
    }

    /**
     * Administrar todas las cajas (4 y 5-dic-2026): ver las ventas y los
     * cortes de todas, contar los turnos que se cerraron solos y cerrar el
     * turno de otra persona. Sin él, cada cajera ve y cierra solo lo suyo.
     */
    public static function revisarCaja(): string
    {
        return self::clave('revisar', 'CajaSesion');
    }

    /**
     * Anular una entrada de mercadería (13-oct-2026): saca del inventario lo
     * que había entrado. Igual que anular una venta, no es "editar".
     */
    public static function anularEntrada(): string
    {
        return self::clave('anular', 'Entrada');
    }

    /**
     * Ajustar la existencia a lo contado (13-oct-2026). Es por donde se tapa
     * un faltante: queda con motivo y usuario, y es de la dueña.
     */
    public static function ajustarExistencia(): string
    {
        return self::clave('ajustar', 'Existencia');
    }

    /** Anular un gasto registrado (13-oct-2026). */
    public static function anularGasto(): string
    {
        return self::clave('anular', 'Gasto');
    }

    /**
     * Ver las cuentas de crédito y su estado de cuenta (5-dic-2026). La
     * cajera las ve: es quien recibe los abonos en el mostrador.
     */
    public static function verCredito(): string
    {
        return self::clave('ver', 'Credito');
    }

    /** Recibir un abono a una cuenta de crédito (5-dic-2026). */
    public static function abonarCredito(): string
    {
        return self::clave('abonar', 'Credito');
    }

    /**
     * Anular un abono (5-dic-2026): vuelve a subir lo que el cliente debe.
     * Es del administrador y de la dueña, no de la cajera.
     */
    public static function anularAbono(): string
    {
        return self::clave('anular', 'Abono');
    }
}
