<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Domain\Exceptions\CreditoException;
use App\Domain\Exceptions\VentaException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoCajaSesion;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\Cliente;
use App\Models\CorreccionPago;
use App\Models\PagoVenta;
use App\Models\User;
use App\Models\Venta;
use App\Services\Credito\CreditoService;
use App\Support\Dinero;
use App\Support\Permisos;
use Illuminate\Support\Facades\DB;

/**
 * Cambiar cómo se cobró una venta (15-dic-2026): "puso efectivo pero era a
 * crédito, entonces que la edite desde ahí".
 *
 * ── Cuándo ───────────────────────────────────────────────────────────────
 * Solo con el turno de esa venta ABIERTO (respuesta de Mauricio): el corte
 * todavía no se contó, y al cerrarlo ya sale con la forma correcta. Con el
 * turno cerrado, el arqueo ya se hizo y no se toca. La corrige quien abrió
 * ese turno, o quien puede anular ventas (la dueña).
 *
 * ── Qué cambia y qué no ──────────────────────────────────────────────────
 * Cambian los pagos —se reemplazan— y, si entra o sale crédito, la cuenta
 * del cliente. NO cambian el número, los productos, los totales ni el
 * inventario: la venta es la misma, solo se cobró distinto. Lo que había y
 * lo que quedó queda en `correcciones_pago` (append-only), con el motivo.
 *
 * Los pagos nuevos suman EXACTO el total: el vuelto ya se dio, y lo que se
 * guarda es lo que quedó en la caja (PagosNetos).
 */
final class CorregirPagoService
{
    public function __construct(
        private readonly CreditoService $credito,
    ) {}

    /**
     * ¿Puede este usuario corregir los pagos de este turno?
     */
    public static function puede(User $usuario, CajaSesion $sesion): bool
    {
        return $sesion->usuario_id === $usuario->id || $usuario->can(Permisos::anularVenta());
    }

    /**
     * @param array<int, PagoDeVenta> $pagos lo que de verdad pagó
     * @param Cliente|null $cliente a quién se le fía, si algo va al crédito
     */
    public function corregir(Venta $venta, array $pagos, ?Cliente $cliente, User $usuario, string $motivo): Venta
    {
        if (trim($motivo) === '') {
            throw VentaException::correccionSinMotivo();
        }

        $pagos = array_values(array_filter(
            $pagos,
            static fn (PagoDeVenta $p): bool => Dinero::comparar($p->monto, '0') > 0,
        ));

        return DB::transaction(function () use ($venta, $pagos, $cliente, $usuario, $motivo): Venta {
            // Re-check DENTRO, con la venta bloqueada (§8.3 #3).
            /** @var Venta $venta */
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);
            $numero = (string) $venta->numero;

            if ($venta->estado !== EstadoVenta::Cobrada) {
                throw VentaException::pagoNoCorregible($numero, 'no está cobrada.');
            }

            if ($venta->devoluciones()->exists()) {
                throw VentaException::pagoNoCorregible($numero, 'ya tiene devoluciones.');
            }

            $sesion = CajaSesion::query()->lockForUpdate()->find($venta->caja_sesion_id);

            if (! $sesion instanceof CajaSesion || $sesion->estado !== EstadoCajaSesion::Abierta) {
                throw VentaException::pagoNoCorregible($numero, 'el turno ya se cerró.');
            }

            if (! self::puede($usuario, $sesion)) {
                throw VentaException::pagoNoCorregible($numero, 'es de otro turno.');
            }

            $total = Dinero::redondear($venta->total);
            $pagado = Dinero::redondear(Dinero::sumar('0', ...array_map(static fn (PagoDeVenta $p): string => $p->monto, $pagos)));

            if (Dinero::comparar($pagado, $total) !== 0) {
                throw VentaException::pagoNoCuadra(Dinero::formatear($total), Dinero::formatear($pagado));
            }

            $alCredito = Dinero::redondear(Dinero::sumar('0', ...array_map(
                static fn (PagoDeVenta $p): string => $p->formaPago === FormaPago::Credito ? $p->monto : '0',
                $pagos,
            )));
            $fiado = ! Dinero::esCero($alCredito);

            if ($fiado && (! $cliente instanceof Cliente || ! $cliente->puedeComprarAlCredito())) {
                throw CreditoException::sinIdentificacion();
            }

            // Una factura no cambia de cliente: el nombre y el RTN son fiscales.
            if ($fiado && $venta->esFiscal() && $venta->cliente_id !== $cliente?->id) {
                throw VentaException::pagoNoCorregible($numero, 'es una factura y el cliente no se puede cambiar.');
            }

            $antes = self::foto($venta->pagos()->orderBy('id')->get()->all());
            $despues = array_map(static fn (PagoDeVenta $p): array => [
                'forma_pago' => $p->formaPago->value,
                'monto'      => Dinero::redondear($p->monto),
                'referencia' => self::referencia($p->referencia),
            ], $pagos);

            if (self::igual($antes, $despues)) {
                throw VentaException::mismoPago();
            }

            $creditoAntes = CreditoService::alCreditoDe($venta);
            $clienteAntes = $venta->cliente_id;

            $venta->pagos()->delete();

            foreach ($pagos as $pago) {
                $monto = Dinero::redondear($pago->monto);
                $venta->pagos()->create([
                    'forma_pago' => $pago->formaPago,
                    'monto'      => $monto,
                    // El vuelto ya se dio: en la caja quedó el monto.
                    'recibido'   => $pago->formaPago === FormaPago::Efectivo ? $monto : null,
                    'referencia' => self::referencia($pago->referencia),
                ]);
            }

            if ($fiado && $cliente instanceof Cliente && $venta->cliente_id !== $cliente->id) {
                // Igual que al cobrar (§8.5): el nombre y la identidad se copian.
                $venta->update([
                    'cliente_id'     => $cliente->id,
                    'cliente_nombre' => $cliente->nombre,
                    'cliente_rtn'    => $cliente->rtn,
                    'cliente_dni'    => $cliente->rtn === null ? Cliente::normalizarDni($cliente->dni) : null,
                ]);
            }

            $this->credito->corregirVenta(
                $venta,
                Dinero::esCero($creditoAntes) ? null : $clienteAntes,
                $creditoAntes,
                $fiado ? $cliente?->id : null,
                $alCredito,
                $usuario,
                $motivo,
            );

            CorreccionPago::create([
                'venta_id'       => $venta->id,
                'caja_sesion_id' => $sesion->id,
                'usuario_id'     => $usuario->id,
                'antes'          => $antes,
                'despues'        => $despues,
                'motivo'         => trim($motivo),
            ]);

            activity('ventas')
                ->performedOn($venta)
                ->causedBy($usuario)
                ->event('updated')
                ->withProperties(['antes' => $antes, 'despues' => $despues, 'motivo' => trim($motivo)])
                ->log('Pago corregido');

            return $venta->refresh();
        });
    }

    /**
     * @param array<int, PagoVenta> $pagos
     *
     * @return list<array{forma_pago: string, monto: string, referencia: string|null, recibido?: string}>
     */
    private static function foto(array $pagos): array
    {
        $foto = [];

        foreach ($pagos as $pago) {
            $fila = [
                'forma_pago' => $pago->forma_pago->value,
                'monto'      => Dinero::redondear($pago->monto),
                'referencia' => self::referencia($pago->referencia),
            ];

            if ($pago->recibido !== null) {
                $fila['recibido'] = Dinero::redondear($pago->recibido);
            }

            $foto[] = $fila;
        }

        return $foto;
    }

    private static function referencia(?string $referencia): ?string
    {
        $limpia = trim((string) $referencia);

        return $limpia === '' ? null : mb_substr($limpia, 0, 64);
    }

    /**
     * Misma forma y mismo monto, sin importar el orden ni el recibido.
     *
     * @param list<array<string, string|null>> $antes
     * @param list<array<string, string|null>> $despues
     */
    private static function igual(array $antes, array $despues): bool
    {
        $clave = static fn (array $filas): array => collect($filas)
            ->map(static fn (array $f): string => $f['forma_pago'].'|'.$f['monto'])
            ->sort()
            ->values()
            ->all();

        return $clave($antes) === $clave($despues);
    }
}
