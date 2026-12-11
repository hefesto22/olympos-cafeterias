<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Domain\Exceptions\CaiException;
use App\Domain\Exceptions\CajaException;
use App\Domain\Exceptions\VentaException;
use App\Enums\EstadoVenta;
use App\Enums\TipoCorrelativo;
use App\Enums\TipoMovimiento;
use App\Models\CajaSesion;
use App\Models\Devolucion;
use App\Models\DevolucionLinea;
use App\Models\MovimientoInventario;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\VentaLinea;
use App\Models\VentaLineaComponente;
use App\Services\Credito\CreditoService;
use App\Services\Inventario\KardexService;
use App\Support\Cantidad;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use App\Support\Negocio;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Devoluciones parciales de una venta cobrada (4-dic-2026).
 *
 * Decisiones de Mauricio:
 *  · El dinero sale en EFECTIVO de la caja ABIERTA de la tienda; el arqueo de
 *    ese turno lo descuenta (CajaSesion::efectivoEsperado()).
 *  · Por línea se elige si vuelve al estante (entra al kardex AL COSTO CON QUE
 *    SALIÓ, §16, y a los lotes de donde salió) o si es dañado (no entra).
 *  · Venta con factura CAI → NOTA DE CRÉDITO con el CAI de uso
 *    `nota_credito`. Si no hay uno vigente, constancia interna: la devolución
 *    no se le niega a la clienta por un trámite pendiente con el SAR, y el
 *    comprobante lo dice.
 *
 * ── Los montos, sin centavos sueltos ─────────────────────────────────────
 * Se devuelve la parte proporcional del TOTAL de la línea (con su descuento
 * ya aplicado): 2 de 3 latas de una línea de L 100.00 son L 66.67. Cuando la
 * devolución se lleva lo último que quedaba de la línea, se lleva el resto
 * exacto (total − lo ya devuelto): devolver las 3 latas en tres veces suma
 * L 100.00, no L 100.01. La base se deriva del total y el ISV es la resta
 * (§8.3 #2), igual que en la venta.
 *
 * Append-only: una devolución no se edita ni se anula. Y una venta con
 * devoluciones ya no se anula (CobrarVentaService::anular).
 */
final class DevolverVentaService
{
    public function __construct(
        private readonly KardexService $kardex,
        private readonly SiguienteCorrelativoService $correlativos,
        private readonly AsignarNumeroFiscalService $numerosFiscales,
        private readonly CreditoService $credito,
    ) {}

    /**
     * @param array<int, array{cantidad: string, al_estante?: bool}> $lineas por venta_linea_id
     */
    public function devolver(Venta $venta, User $usuario, array $lineas, string $motivo, string $idempotencyKey): Devolucion
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw VentaException::devolucionSinMotivo();
        }

        $pedidas = [];

        foreach ($lineas as $lineaId => $pedido) {
            $cantidad = Cantidad::leer((string) $pedido['cantidad']);

            if ($cantidad !== null && Dinero::comparar($cantidad, '0', Cantidad::ESCALA) > 0) {
                $pedidas[(int) $lineaId] = ['cantidad' => $cantidad, 'al_estante' => (bool) ($pedido['al_estante'] ?? true)];
            }
        }

        if ($pedidas === []) {
            throw VentaException::devolucionVacia();
        }

        try {
            return DB::transaction(function () use ($venta, $usuario, $pedidas, $motivo, $idempotencyKey): Devolucion {
                /*
                 * La venta bloqueada serializa las devoluciones de ESA venta:
                 * dos clics en "Devolver" no devuelven dos veces la misma lata.
                 */
                /** @var Venta $venta */
                $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);

                if ($venta->estado !== EstadoVenta::Cobrada) {
                    throw VentaException::soloCobradasSeDevuelven();
                }

                /** @var Tienda $tienda */
                $tienda = $venta->tienda;

                /*
                 * 5-dic-2026: el efectivo sale del cajón de quien devuelve, en
                 * SU turno. Si no tiene turno (la dueña) y hay UNA sola caja
                 * abierta, sale de esa: es el único cajón posible. Con varias,
                 * no se adivina: la hace quien tiene la caja.
                 */
                $abiertas = CajaSesion::query()
                    ->where('tienda_id', $tienda->id)
                    ->abiertas()
                    ->orderByRaw('usuario_id = ? DESC', [$usuario->id])
                    ->lockForUpdate()
                    ->get();

                $caja = $abiertas->first(fn (CajaSesion $s): bool => $s->usuario_id === $usuario->id)
                    ?? ($abiertas->count() === 1 ? $abiertas->first() : null);

                if (! $caja instanceof CajaSesion) {
                    throw $abiertas->isEmpty()
                        ? CajaException::noHayCajaAbierta($tienda->nombre)
                        : CajaException::sinTurnoPropio();
                }

                $hoy = DiaDeCaja::hoy();

                $lineasDeVenta = VentaLinea::query()
                    ->where('venta_id', $venta->id)
                    ->whereIn('id', array_keys($pedidas))
                    ->orderBy('orden')
                    ->get()
                    ->keyBy('id');

                if ($lineasDeVenta->count() !== count($pedidas)) {
                    throw VentaException::devolucionVacia();
                }

                // Los montos primero: la devolución nace con su total (CHECK).
                $montos = [];
                $base = Dinero::n(0);
                $isv = Dinero::n(0);
                $total = Dinero::n(0);

                foreach ($lineasDeVenta as $lineaId => $linea) {
                    $montos[$lineaId] = $this->montosDe($linea, $pedidas[$lineaId]['cantidad']);
                    $base = Dinero::sumar($base, $montos[$lineaId]['base']);
                    $isv = Dinero::sumar($isv, $montos[$lineaId]['isv']);
                    $total = Dinero::sumar($total, $montos[$lineaId]['total']);
                }

                /*
                 * FIADO (5-dic-2026): lo que de esta venta se fió y todavía
                 * no se devolvió baja el saldo del cliente; solo el resto
                 * sale en efectivo. Ese dinero nunca entró a la caja.
                 */
                $aCredito = $this->aCreditoDe($venta, Dinero::redondear($total));

                $numero = $this->correlativos->tomar($tienda, TipoCorrelativo::Devolucion);

                // Nota de crédito solo si la venta fue con factura (§8.5).
                $cai = null;
                $numeroFiscal = null;

                if ($venta->numero_fiscal !== null) {
                    try {
                        ['cai' => $cai, 'numero' => $numeroFiscal] = $this->numerosFiscales->tomar($tienda, $hoy, 'nota_credito');
                    } catch (CaiException) {
                        // Sin CAI de notas de crédito vigente: constancia interna.
                    }
                }

                $devolucion = Devolucion::create([
                    'tienda_id'        => $tienda->id,
                    'venta_id'         => $venta->id,
                    'caja_sesion_id'   => $caja->id,
                    'usuario_id'       => $usuario->id,
                    'numero'           => $numero,
                    'fecha_operacion'  => $hoy->toDateString(),
                    'motivo'           => $motivo,
                    'base_imponible'   => Dinero::redondear($base),
                    'isv'              => Dinero::redondear($isv),
                    'total'            => Dinero::redondear($total),
                    'a_credito'        => $aCredito,
                    'cai_id'           => $cai?->id,
                    'numero_fiscal'    => $numeroFiscal,
                    'cai_codigo'       => $cai?->codigo,
                    'cai_rango_desde'  => $cai?->rangoDesdeFormateado(),
                    'cai_rango_hasta'  => $cai?->rangoHastaFormateado(),
                    'cai_fecha_limite' => $cai?->fecha_limite_emision,
                    'idempotency_key'  => $idempotencyKey,
                ]);

                $conInventario = Negocio::actual()->usa('inventario');

                if ($conInventario) {
                    // Lo que trajo cada caja surtida vuelve a su estante: se
                    // bloquea junto con lo demás (6-dic-2026).
                    $ids = $lineasDeVenta->pluck('variante_id')
                        ->merge(VentaLineaComponente::query()->whereIn('venta_linea_id', $lineasDeVenta->keys())->pluck('variante_id'))
                        ->unique();

                    $variantes = Variante::query()->withTrashed()->findMany($ids)->all();
                    $this->kardex->bloquear($tienda, $variantes);
                }

                $costoRepuesto = Dinero::n(0);

                foreach ($lineasDeVenta as $lineaId => $linea) {
                    ['cantidad' => $cantidad, 'al_estante' => $alEstante] = $pedidas[$lineaId];

                    $devuelta = DevolucionLinea::create([
                        'devolucion_id'  => $devolucion->id,
                        'venta_linea_id' => $linea->id,
                        'variante_id'    => $linea->variante_id,
                        'descripcion'    => $linea->descripcion,
                        'cantidad'       => $cantidad,
                        'tasa_isv'       => $linea->tasa_isv,
                        'base'           => $montos[$lineaId]['base'],
                        'isv'            => $montos[$lineaId]['isv'],
                        'total'          => $montos[$lineaId]['total'],
                        'costo_unitario' => $linea->costo_unitario,
                        'al_estante'     => $alEstante,
                    ]);

                    if ($alEstante && $conInventario) {
                        $costoRepuesto = Dinero::sumar($costoRepuesto, $this->alEstante($tienda, $venta, $linea, $devuelta, $devolucion, $usuario));
                    }
                }

                $devolucion->update(['costo_repuesto' => Dinero::redondear($costoRepuesto)]);

                $this->credito->devolucion($devolucion, $venta, $aCredito, $usuario);

                return $devolucion->refresh();
            });
        } catch (QueryException $e) {
            // Doble clic: la otra petición ya la registró (como al cobrar).
            if ($e->getCode() === '23505') {
                $ganadora = Devolucion::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($ganadora instanceof Devolucion) {
                    return $ganadora;
                }
            }

            throw $e;
        }
    }

    /**
     * Cuánto de esta devolución baja el saldo de crédito (5-dic-2026): lo
     * fiado de la venta menos lo que otras devoluciones ya bajaron, hasta el
     * total de esta.
     */
    private function aCreditoDe(Venta $venta, string $total): string
    {
        $fiado = CreditoService::alCreditoDe($venta);

        if (Dinero::esCero($fiado)) {
            return Dinero::redondear(0);
        }

        $yaBajado = (string) $venta->devoluciones()->sum('a_credito');
        $disponible = Dinero::restar($fiado, $yaBajado);

        if (Dinero::comparar($disponible, '0') <= 0) {
            return Dinero::redondear(0);
        }

        return Dinero::redondear(Dinero::comparar($disponible, $total) < 0 ? $disponible : $total);
    }

    /**
     * Lo que cuesta devolver `$cantidad` de una línea: la parte proporcional
     * de su total, o el resto exacto si es lo último que quedaba.
     *
     * @return array{base: string, isv: string, total: string}
     */
    public function montosDe(VentaLinea $linea, string $cantidad): array
    {
        $disponible = $linea->cantidadDevolvible();

        if (Dinero::comparar($cantidad, $disponible, Cantidad::ESCALA) > 0) {
            throw VentaException::devuelveDeMas($linea->descripcion, Cantidad::formatear($disponible));
        }

        if (Dinero::comparar($cantidad, $disponible, Cantidad::ESCALA) === 0) {
            // Lo último: el resto exacto, para que las partes sumen la línea.
            $previas = $linea->devoluciones()->selectRaw('COALESCE(SUM(base), 0) AS base, COALESCE(SUM(total), 0) AS total')->first();
            $total = Dinero::redondear(Dinero::restar($linea->total_linea, (string) ($previas->total ?? '0')));
            $base = Dinero::redondear(Dinero::restar($linea->base, (string) ($previas->base ?? '0')));
        } else {
            $total = Dinero::redondear(Dinero::dividir(Dinero::multiplicar($linea->total_linea, $cantidad), $linea->cantidad));
            $base = Dinero::redondear(Dinero::dividir($total, Dinero::sumar('1', $linea->tasa_isv)));
        }

        return [
            'base'  => $base,
            'isv'   => Dinero::redondear(Dinero::restar($total, $base)),
            'total' => $total,
        ];
    }

    /**
     * Vuelve al estante al costo con que salió, y a los lotes de donde salió.
     * Devuelve el valor que entró al inventario.
     */
    private function alEstante(Tienda $tienda, Venta $venta, VentaLinea $linea, DevolucionLinea $devuelta, Devolucion $devolucion, User $usuario): string
    {
        $componentes = $linea->componentes()->get();

        if ($componentes->isNotEmpty()) {
            return $this->surtidaAlEstante($tienda, $venta, $linea, $componentes->all(), $devuelta, $devolucion, $usuario);
        }

        /** @var Variante $variante */
        $variante = Variante::query()->withTrashed()->findOrFail($linea->variante_id);
        $base = $variante->varianteDeExistencia();

        if (! $base->controla_existencia) {
            return '0';
        }

        $valor = Dinero::redondear(Dinero::multiplicar($linea->costo_unitario, $devuelta->cantidad));

        $salidas = MovimientoInventario::query()
            ->where('referencia_type', $venta->getMorphClass())
            ->where('referencia_id', $venta->id)
            ->where('tipo', TipoMovimiento::Venta->value)
            ->where('variante_id', $base->id)
            ->orderBy('id')
            ->get();

        $this->kardex->devolver(
            $tienda,
            $variante,
            $devuelta->cantidad,
            $valor,
            DiaDeCaja::hoy(),
            $usuario,
            $devolucion,
            $salidas,
            'Devolución '.$devolucion->numero.' de la venta '.$venta->numero,
        );

        return $valor;
    }

    /**
     * CAJA SURTIDA (6-dic-2026): vuelve a su estante cada producto que trajo,
     * en proporción a las cajas devueltas y al costo con que SALIÓ (lo
     * congelado en la línea, §8.4), aunque la caja haya cambiado de reparto.
     *
     * @param array<int, VentaLineaComponente> $componentes
     */
    private function surtidaAlEstante(Tienda $tienda, Venta $venta, VentaLinea $linea, array $componentes, DevolucionLinea $devuelta, Devolucion $devolucion, User $usuario): string
    {
        $total = '0';

        foreach ($componentes as $componente) {
            /** @var Variante $variante */
            $variante = Variante::query()->withTrashed()->findOrFail($componente->variante_id);
            $base = $variante->varianteDeExistencia();

            if (! $base->controla_existencia) {
                continue;
            }

            $cantidad = Dinero::redondear(
                Dinero::dividir(Dinero::multiplicar($componente->cantidad, $devuelta->cantidad), $linea->cantidad),
                Cantidad::ESCALA,
            );

            if (Dinero::comparar($cantidad, '0', Cantidad::ESCALA) <= 0) {
                continue;
            }

            $valor = Dinero::redondear(Dinero::multiplicar($componente->costo_unitario, $cantidad));

            $salidas = MovimientoInventario::query()
                ->where('referencia_type', $venta->getMorphClass())
                ->where('referencia_id', $venta->id)
                ->where('tipo', TipoMovimiento::Venta->value)
                ->where('variante_id', $base->id)
                ->orderBy('id')
                ->get();

            $this->kardex->devolver(
                $tienda,
                $variante,
                $cantidad,
                $valor,
                DiaDeCaja::hoy(),
                $usuario,
                $devolucion,
                $salidas,
                'Devolución '.$devolucion->numero.' de la venta '.$venta->numero.' ('.$linea->descripcion.')',
            );

            $total = Dinero::sumar($total, $valor);
        }

        return $total;
    }
}
