<?php

declare(strict_types=1);

namespace App\Services\Credito;

use App\Domain\Exceptions\CreditoException;
use App\Enums\FormaAbono;
use App\Enums\FormaPago;
use App\Enums\TipoCorrelativo;
use App\Enums\TipoMovimientoCredito;
use App\Models\AbonoCredito;
use App\Models\CajaSesion;
use App\Models\Cliente;
use App\Models\Devolucion;
use App\Models\MovimientoCredito;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Venta;
use App\Services\Venta\SiguienteCorrelativoService;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * La cuenta de crédito de los clientes (5-dic-2026). ÚNICA PUERTA que mueve
 * un saldo de fiado (§11).
 *
 * Mauricio: "cuando se le da fiado al cliente, que tenga para abonos". La
 * cajera fía sin límite a quien da su nombre (16-dic-2026: la identidad pasó
 * a ser opcional).
 *
 * ── Cómo se guarda ───────────────────────────────────────────────────────
 * Como el kardex: cada cargo y cada abono deja un movimiento append-only
 * con el saldo que quedó, y `clientes.saldo_credito` se actualiza en la
 * misma transacción con la fila del cliente bloqueada (§8.3 #3 y #5). Dos
 * abonos simultáneos al mismo cliente se hacen en fila, no se pisan.
 *
 * ── Qué toca la caja ─────────────────────────────────────────────────────
 * Lo fiado no es dinero: no entra al arqueo. El abono en efectivo sí entra
 * al turno de quien lo recibe; por transferencia o depósito solo se
 * registra (respuesta de Mauricio). El cierre lo suma en CerrarCajaService.
 */
final class CreditoService
{
    public function __construct(
        private readonly SiguienteCorrelativoService $correlativos,
    ) {}

    /**
     * Lo fiado de una venta recién cobrada. Corre DENTRO de la transacción
     * del cobro: si esto falla, no hay venta.
     */
    public function cargarVenta(Venta $venta, Cliente $cliente, string $monto, User $usuario): MovimientoCredito
    {
        return $this->mover(
            clienteId: $cliente->id,
            tiendaId: $venta->tienda_id,
            tipo: TipoMovimientoCredito::Cargo,
            monto: Dinero::redondear($monto),
            usuario: $usuario,
            descripcion: 'Venta '.$venta->numero,
            ventaId: $venta->id,
        );
    }

    /**
     * Anular una venta fiada baja el saldo por lo que se había fiado. Corre
     * dentro de la transacción de la anulación.
     */
    public function revertirVenta(Venta $venta, User $usuario, string $motivo): void
    {
        $credito = self::alCreditoDe($venta);

        if ($venta->cliente_id === null || Dinero::esCero($credito)) {
            return;
        }

        $this->mover(
            clienteId: $venta->cliente_id,
            tiendaId: $venta->tienda_id,
            tipo: TipoMovimientoCredito::AnulacionVenta,
            monto: Dinero::redondear(Dinero::multiplicar($credito, '-1')),
            usuario: $usuario,
            descripcion: 'Venta '.$venta->numero.' anulada: '.trim($motivo),
            ventaId: $venta->id,
        );
    }

    /**
     * Se corrigió cómo se cobró una venta (15-dic-2026): lo fiado pasa de lo
     * que era a lo que es. Con el mismo cliente, un solo renglón por la
     * diferencia; si cambió el cliente, al de antes se le quita y al de ahora
     * se le carga. Corre dentro de la transacción de la corrección.
     */
    public function corregirVenta(
        Venta $venta,
        ?int $clienteAntes,
        string $creditoAntes,
        ?int $clienteAhora,
        string $creditoAhora,
        User $usuario,
        string $motivo,
    ): void {
        $descripcion = 'Venta '.$venta->numero.': pago corregido: '.trim($motivo);
        $antes = Dinero::redondear($creditoAntes);
        $ahora = Dinero::redondear($creditoAhora);

        if ($clienteAntes !== null && $clienteAntes === $clienteAhora) {
            $diferencia = Dinero::restar($ahora, $antes);

            if (! Dinero::esCero($diferencia)) {
                $this->mover($clienteAntes, $venta->tienda_id, TipoMovimientoCredito::CorreccionPago, $diferencia, $usuario, $descripcion, ventaId: $venta->id);
            }

            return;
        }

        if ($clienteAntes !== null && ! Dinero::esCero($antes)) {
            $this->mover($clienteAntes, $venta->tienda_id, TipoMovimientoCredito::CorreccionPago, Dinero::multiplicar($antes, '-1'), $usuario, $descripcion, ventaId: $venta->id);
        }

        if ($clienteAhora !== null && ! Dinero::esCero($ahora)) {
            $this->mover($clienteAhora, $venta->tienda_id, TipoMovimientoCredito::CorreccionPago, $ahora, $usuario, $descripcion, ventaId: $venta->id);
        }
    }

    /**
     * Lo de una devolución que baja el saldo en vez de salir en efectivo.
     */
    public function devolucion(Devolucion $devolucion, Venta $venta, string $monto, User $usuario): void
    {
        if ($venta->cliente_id === null || Dinero::esCero($monto)) {
            return;
        }

        $this->mover(
            clienteId: $venta->cliente_id,
            tiendaId: $venta->tienda_id,
            tipo: TipoMovimientoCredito::Devolucion,
            monto: Dinero::redondear(Dinero::multiplicar($monto, '-1')),
            usuario: $usuario,
            descripcion: 'Devolución '.$devolucion->numero.' de la venta '.$venta->numero,
            ventaId: $venta->id,
            devolucionId: $devolucion->id,
        );
    }

    /**
     * Cuánto de una venta se fió: la suma de sus pagos "Crédito".
     */
    public static function alCreditoDe(Venta $venta): string
    {
        return Dinero::redondear((string) $venta->pagos()
            ->where('forma_pago', FormaPago::Credito->value)
            ->sum('monto'));
    }

    /**
     * Un abono. El efectivo entra al turno abierto de quien lo recibe; sin
     * turno no se puede recibir efectivo. Transferencia y depósito no tocan
     * la caja, pero quedan colgados del turno si había uno, para el corte.
     *
     * Idempotente contra el doble clic, como el cobro (§8.3 #4).
     */
    public function abonar(
        Cliente $cliente,
        Tienda $tienda,
        User $usuario,
        FormaAbono $forma,
        string $monto,
        ?string $referencia,
        string $idempotencyKey,
    ): AbonoCredito {
        $existente = AbonoCredito::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existente instanceof AbonoCredito) {
            return $existente;
        }

        $monto = Dinero::redondear($monto);

        if (Dinero::comparar($monto, '0') <= 0) {
            throw CreditoException::montoInvalido();
        }

        $referencia = trim((string) $referencia);

        try {
            return DB::transaction(function () use ($cliente, $tienda, $usuario, $forma, $monto, $referencia, $idempotencyKey): AbonoCredito {
                /** @var Cliente $cliente */
                $cliente = Cliente::query()->lockForUpdate()->findOrFail($cliente->id);
                $saldo = Dinero::redondear($cliente->saldo_credito);

                if (Dinero::comparar($saldo, '0') <= 0) {
                    throw CreditoException::sinSaldo($cliente->nombre);
                }

                if (Dinero::comparar($monto, $saldo) > 0) {
                    throw CreditoException::abonoDeMas($monto, $saldo);
                }

                $turno = CajaSesion::query()
                    ->where('tienda_id', $tienda->id)
                    ->where('usuario_id', $usuario->id)
                    ->abiertas()
                    ->latest('id')
                    ->first();

                if ($forma->entraALaCaja() && ! $turno instanceof CajaSesion) {
                    throw CreditoException::efectivoSinTurno();
                }

                $abono = AbonoCredito::create([
                    'tienda_id'       => $tienda->id,
                    'cliente_id'      => $cliente->id,
                    'caja_sesion_id'  => $turno?->id,
                    'usuario_id'      => $usuario->id,
                    'numero'          => $this->correlativos->tomar($tienda, TipoCorrelativo::Abono),
                    'fecha_operacion' => DiaDeCaja::hoy()->toDateString(),
                    'forma_pago'      => $forma,
                    'monto'           => $monto,
                    'referencia'      => $referencia === '' ? null : mb_substr($referencia, 0, 64),
                    'saldo_anterior'  => $saldo,
                    'saldo_despues'   => Dinero::redondear(Dinero::restar($saldo, $monto)),
                    'idempotency_key' => $idempotencyKey,
                ]);

                $this->mover(
                    clienteId: $cliente->id,
                    tiendaId: $tienda->id,
                    tipo: TipoMovimientoCredito::Abono,
                    monto: Dinero::redondear(Dinero::multiplicar($monto, '-1')),
                    usuario: $usuario,
                    descripcion: 'Abono '.$abono->numero.' en '.mb_strtolower($forma->etiqueta()),
                    abonoId: $abono->id,
                );

                return $abono->refresh();
            });
        } catch (QueryException $e) {
            // Doble clic: la otra petición ya registró el abono.
            if ($e->getCode() === '23505') {
                $ganador = AbonoCredito::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($ganador instanceof AbonoCredito) {
                    return $ganador;
                }
            }

            throw $e;
        }
    }

    /**
     * Anular un abono vuelve a subir el saldo. El de efectivo, solo mientras
     * su turno siga abierto: cerrado, ese dinero ya se contó en el arqueo y
     * sacarlo ahora dejaría el corte descuadrado para siempre.
     */
    public function anularAbono(AbonoCredito $abono, User $usuario, string $motivo): AbonoCredito
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw CreditoException::anulacionSinMotivo();
        }

        return DB::transaction(function () use ($abono, $usuario, $motivo): AbonoCredito {
            /** @var AbonoCredito $abono */
            $abono = AbonoCredito::query()->lockForUpdate()->findOrFail($abono->id);

            if ($abono->estaAnulado()) {
                return $abono;
            }

            if ($abono->forma_pago->entraALaCaja() && ! ($abono->cajaSesion?->estaAbierta() ?? false)) {
                throw CreditoException::turnoDelAbonoCerrado($abono->numero);
            }

            $abono->update([
                'anulado_en'       => Carbon::now(),
                'anulado_por'      => $usuario->id,
                'motivo_anulacion' => $motivo,
            ]);

            $this->mover(
                clienteId: $abono->cliente_id,
                tiendaId: $abono->tienda_id,
                tipo: TipoMovimientoCredito::AnulacionAbono,
                monto: Dinero::redondear($abono->monto),
                usuario: $usuario,
                descripcion: 'Abono '.$abono->numero.' anulado: '.$motivo,
                abonoId: $abono->id,
            );

            return $abono->refresh();
        });
    }

    /**
     * El saldo contado desde cero, renglón por renglón. Tiene que dar
     * exactamente `clientes.saldo_credito` (§8.3 #5): es lo que verifica el
     * test, y lo que se mira si algún día no cuadra.
     */
    public function saldoSegunMovimientos(Cliente $cliente): string
    {
        return Dinero::redondear((string) MovimientoCredito::query()
            ->where('cliente_id', $cliente->id)
            ->sum('monto'));
    }

    /**
     * El único lugar que escribe un saldo. Siempre dentro de una transacción
     * y con el cliente bloqueado: el saldo de después se calcula sobre el de
     * la base, no sobre el que traía el modelo en memoria.
     */
    private function mover(
        int $clienteId,
        int $tiendaId,
        TipoMovimientoCredito $tipo,
        string $monto,
        User $usuario,
        string $descripcion,
        ?int $ventaId = null,
        ?int $abonoId = null,
        ?int $devolucionId = null,
    ): MovimientoCredito {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('La cuenta de crédito se mueve solo dentro de una transacción.');
        }

        /** @var Cliente $cliente */
        $cliente = Cliente::query()->lockForUpdate()->findOrFail($clienteId);
        $nuevo = Dinero::redondear(Dinero::sumar($cliente->saldo_credito, $monto));

        $cliente->forceFill(['saldo_credito' => $nuevo])->save();

        return MovimientoCredito::create([
            'tienda_id'        => $tiendaId,
            'cliente_id'       => $clienteId,
            'tipo'             => $tipo,
            'monto'            => $monto,
            'saldo_resultante' => $nuevo,
            'fecha_operacion'  => DiaDeCaja::hoy()->toDateString(),
            'venta_id'         => $ventaId,
            'abono_id'         => $abonoId,
            'devolucion_id'    => $devolucionId,
            'usuario_id'       => $usuario->id,
            'descripcion'      => mb_substr($descripcion, 0, 255),
            'created_at'       => Carbon::now(),
        ]);
    }
}
