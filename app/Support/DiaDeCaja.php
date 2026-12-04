<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CajaSesion;
use Illuminate\Support\Carbon;

/**
 * La fecha de negocio de lo que pasa AHORA (§7.5). Una sola puerta.
 *
 * ── La regla (decidida por Mauricio, 14-oct-2026) ────────────────────────
 * Cada venta lleva el día REAL en que se cobró, en hora de Honduras
 * (`APP_TIMEZONE`, generada por PHP, nunca por Postgres). Antes la fecha la
 * fijaba la apertura del turno: un turno abierto el 13 a las 20:35 y nunca
 * cerrado dejaba todas las ventas del 14 con fecha 13. Además de confundir,
 * eso mandaba ventas de noviembre a la declaración de ISV de octubre y
 * revisaba la fecha límite del CAI contra un día viejo.
 *
 * El TURNO sigue siendo la unidad del arqueo: las ventas se juntan por
 * `caja_sesion_id`, no por fecha. Un turno que cruza la medianoche cuadra
 * igual; solo se avisa que conviene cerrarlo (`turnoViejo()`).
 *
 * Si algún día una tienda trabaja de madrugada y quiere que lo de las 2 am
 * cuente para el día anterior, la "hora de corte" se agrega ACÁ, como dato
 * de la tienda, y nada más cambia.
 */
final class DiaDeCaja
{
    public static function hoy(): Carbon
    {
        return Carbon::today();
    }

    public static function actual(): string
    {
        return self::hoy()->toDateString();
    }

    /**
     * El turno se abrió un día anterior y sigue abierto: el arqueo va a
     * juntar más de un día. No bloquea la venta; se avisa.
     */
    public static function turnoViejo(CajaSesion $sesion): bool
    {
        return $sesion->fecha_operacion->lt(self::hoy());
    }
}
