<?php

declare(strict_types=1);

namespace App\Services\Caja;

use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\Devolucion;
use App\Support\Dinero;

/**
 * Arma los datos del corte de caja imprimible (§8.4).
 *
 * ── Qué es este papel ────────────────────────────────────────────────────
 * Lo que la cajera firma y deja en la caja al cerrar el turno. Es el
 * documento que la dueña compara contra el dinero físico cuando algo no
 * cuadra, así que tiene que decir de dónde sale cada número: el fondo, lo
 * vendido en efectivo, lo esperado, lo contado y la diferencia.
 *
 * ── Los totales se leen de la sesión, no se recalculan ───────────────────
 * CerrarCajaService ya los congeló al cerrar. Recalcularlos acá daría otro
 * número si alguien anuló una venta después del cierre — y el papel firmado
 * dejaría de coincidir con lo que se contó esa noche.
 *
 * Lo único que se cuenta en vivo son las ANULADAS, y es a propósito: son
 * información de contexto, no plata del arqueo.
 */
final class ArmarCorteService
{
    /** Caracteres por línea en fuente monoespaciada, por ancho de papel. */
    private const COLUMNAS = [58 => 32, 80 => 48];

    /**
     * @return array<string, mixed>
     */
    public function paraSesion(CajaSesion $sesion): array
    {
        $sesion->loadMissing(['tienda', 'caja', 'usuario', 'cerradaPor']);

        $ancho = (int) ($sesion->tienda->ancho_ticket ?? 80);

        $cobradas = $sesion->ventas()->where('estado', EstadoVenta::Cobrada->value);
        $anuladas = $sesion->ventas()->where('estado', EstadoVenta::Anulada->value);

        return [
            'sesion'   => $sesion,
            'ancho'    => $ancho,
            'columnas' => self::COLUMNAS[$ancho] ?? 48,

            'ventas'       => (clone $cobradas)->count(),
            'totalVendido' => Dinero::redondear((clone $cobradas)->sum('total')),

            /*
             * Las anuladas van en el papel aunque no sumen: un turno con seis
             * anulaciones es una conversación que hay que tener, y esconderlas
             * en un reporte aparte es no tenerla nunca.
             */
            'anuladas'     => (clone $anuladas)->count(),
            'totalAnulado' => Dinero::redondear((clone $anuladas)->sum('total')),

            // Devoluciones (4-dic-2026): efectivo que salió del turno.
            'devoluciones'  => Devolucion::query()->where('caja_sesion_id', $sesion->id)->count(),
            'totalDevuelto' => Dinero::redondear($sesion->total_devuelto ?? '0'),

            'formas' => [
                FormaPago::Efectivo->value      => Dinero::redondear($sesion->total_efectivo),
                FormaPago::Tarjeta->value       => Dinero::redondear($sesion->total_tarjeta),
                FormaPago::SinContacto->value   => Dinero::redondear($sesion->total_sin_contacto),
                FormaPago::Transferencia->value => Dinero::redondear($sesion->total_transferencia),
                FormaPago::Credito->value       => Dinero::redondear($sesion->total_credito ?? '0'),
                FormaPago::Otro->value          => Dinero::redondear($sesion->total_otro),
            ],

            // Abonos a crédito (5-dic-2026): el efectivo entra al arqueo.
            'abonosEfectivo' => Dinero::redondear($sesion->total_abonos_efectivo ?? '0'),
            'abonosOtros'    => Dinero::redondear($sesion->total_abonos_otros ?? '0'),

            // Fondo + ventas en efectivo + abonos en efectivo − devoluciones. Es contra ESTE número que se cuenta.
            'esperado'   => $sesion->efectivoEsperado(),
            'contado'    => Dinero::redondear($sesion->monto_contado ?? 0),
            'diferencia' => Dinero::redondear($sesion->diferencia ?? 0),
        ];
    }

    /**
     * Corta un texto al ancho del papel. Sin elipsis: en un corte cada
     * carácter cuenta igual que en el ticket.
     */
    public static function recortar(string $texto, int $columnas): string
    {
        return mb_strimwidth($texto, 0, $columnas, '');
    }
}
