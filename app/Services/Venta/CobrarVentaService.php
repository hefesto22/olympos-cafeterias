<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Domain\Exceptions\CajaException;
use App\Domain\Exceptions\CreditoException;
use App\Domain\Exceptions\VentaException;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Domain\Venta\PagosNetos;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Enums\TipoCorrelativo;
use App\Enums\TipoMovimiento;
use App\Models\CajaSesion;
use App\Models\Cliente;
use App\Models\PagoVenta;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\VentaLinea;
use App\Models\VentaLineaComponente;
use App\Models\VentaLineaModificador;
use App\Services\Credito\CreditoService;
use App\Services\Inventario\KardexService;
use App\Support\Cantidad;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use App\Support\Mayusculas;
use App\Support\Negocio;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cobra una venta (§8.3 · §8.4). ÚNICA PUERTA que escribe ventas (§11).
 *
 * ── Todo pasa dentro de una transacción ──────────────────────────────────
 * El correlativo, la venta, sus líneas, sus modificadores y sus pagos se
 * escriben juntos o no se escribe nada. Una venta sin sus pagos es dinero que
 * el arqueo no encuentra.
 *
 * ── Idempotencia contra el doble clic (§8.3 #4) ──────────────────────────
 * La cajera hace doble clic en "Cobrar" todo el tiempo. La `idempotency_key`
 * se verifica ANTES de tomar el correlativo: si se verificara después, cada
 * reintento quemaría un número de ticket y dejaría huecos que hay que
 * justificar.
 *
 * Y si dos requests llegan al mismo milisegundo, los dos pasan la
 * verificación: ahí entra el único de la base, se captura la violación y se
 * devuelve la venta que ganó la carrera. Nunca dos ventas, nunca un error en
 * la cara de la clienta.
 *
 * ── fecha_operacion sale de la caja, no del reloj (§7.5) ─────────────────
 * Si la cafetería cierra a la 1 am, esa venta pertenece al día que abrió el
 * turno. Filtrar reportes por `created_at` correría el corte seis horas en un
 * servidor en UTC.
 */
final class CobrarVentaService
{
    public function __construct(
        private readonly CalculadoraDeVenta $calculadora,
        private readonly SiguienteCorrelativoService $correlativos,
        private readonly AsignarNumeroFiscalService $numerosFiscales,
        private readonly KardexService $kardex,
        private readonly CreditoService $credito,
    ) {}

    /**
     * `$emitirFactura` solo pesa en una tienda con factura a pedido
     * (13-oct-2026): ahí la cajera elige en cada cobro si sale factura con CAI
     * o recibo. En cualquier otra tienda manda la configuración —con CAI todo
     * es factura, sin CAI todo es ticket interno— y el parámetro se ignora.
     * Null significa "lo de siempre": factura si hay CAI.
     *
     * @param array<int, LineaDeVenta> $lineas
     * @param array<int, PagoDeVenta> $pagos
     */
    public function cobrar(
        CajaSesion $sesion,
        User $cajero,
        array $lineas,
        array $pagos,
        string $idempotencyKey,
        string $descuentoGlobal = '0',
        ?Cliente $cliente = null,
        ?bool $emitirFactura = null,
        ?string $nombreCliente = null,
        ?string $dniCliente = null,
    ): Venta {
        if ($lineas === []) {
            throw VentaException::sinLineas();
        }

        $existente = Venta::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existente instanceof Venta) {
            return $existente;
        }

        $calculada = $this->calculadora->calcular($lineas, $descuentoGlobal);

        /*
         * FIADO (5-dic-2026): lo que va al crédito necesita a alguien con
         * nombre (16-dic-2026: la identidad pasó a ser opcional). Se valida
         * antes de tocar ningún número, y
         * antes que el vuelto: "fiaste de más" se entiende mejor que "no hay
         * efectivo para el vuelto".
         */
        $alCredito = self::alCredito($pagos);

        if (! Dinero::esCero($alCredito)) {
            $this->validarCredito($calculada->total, $pagos, $alCredito, $cliente, $nombreCliente, $dniCliente);
        }

        $this->validarPagos($calculada->total, $pagos);

        try {
            return DB::transaction(function () use ($sesion, $cajero, $calculada, $pagos, $idempotencyKey, $cliente, $emitirFactura, $nombreCliente, $dniCliente, $alCredito): Venta {
                $sesion->refresh();

                if (! $sesion->estaAbierta()) {
                    throw CajaException::noHayCajaAbierta($sesion->tienda->nombre);
                }

                /** @var Tienda $tienda */
                $tienda = $sesion->tienda;

                /*
                 * 5-dic-2026: de L 10,000 para arriba la factura no sale a
                 * consumidor final. Se valida antes de tomar ningún número.
                 */
                $desde = (string) config('honduras.sar.factura_identificacion_desde', '10000.00');

                if (self::emiteFactura($tienda, $emitirFactura)
                    && Dinero::comparar($calculada->total, $desde) > 0
                    && ($cliente === null || $cliente->rtn === null)
                    && $dniCliente === null) {
                    throw VentaException::facturaSinIdentificacion($desde);
                }

                /*
                 * La fecha de la venta es el día REAL del cobro, no el de la
                 * apertura del turno (14-oct-2026, App\Support\DiaDeCaja).
                 * El turno sigue mandando en el arqueo: va por
                 * `caja_sesion_id`, no por fecha.
                 */
                $hoy = DiaDeCaja::hoy();

                // El número se consume ACÁ, no al abrir el borrador: una venta
                // abandonada no debe llevarse un correlativo.
                $numero = $this->correlativos->tomar($tienda, TipoCorrelativo::Ticket);

                /*
                 * §8.5: si la tienda tiene el CAI encendido, además del
                 * correlativo interno se toma un número FISCAL del rango que
                 * autorizó el SAR. Son dos series independientes y las dos van
                 * en el papel.
                 *
                 * Si el CAI está vencido o agotado, esto lanza y la
                 * transacción entera se revierte: no se cobra. Emitir igual
                 * dejaría en manos de la clienta un documento que el SAR no
                 * reconoce, y el correlativo interno ya estaría quemado.
                 */
                $cai = null;
                $numeroFiscal = null;

                if (self::emiteFactura($tienda, $emitirFactura)) {
                    ['cai' => $cai, 'numero' => $numeroFiscal] = $this->numerosFiscales
                        ->tomar($tienda, $hoy);
                }

                /*
                 * Quien se lleva el fiado queda registrado como cliente: su
                 * cuenta vive ahí. Con identidad se busca por identidad; con
                 * solo el nombre, por el nombre. Si es la primera vez, se crea.
                 */
                if (! Dinero::esCero($alCredito) && ! $cliente instanceof Cliente) {
                    $cliente = self::clienteParaFiar($dniCliente, (string) $nombreCliente);
                }

                $venta = Venta::create([
                    'tienda_id'       => $sesion->tienda_id,
                    'caja_sesion_id'  => $sesion->id,
                    'cajero_id'       => $cajero->id,
                    'numero'          => $numero,
                    'fecha_operacion' => $hoy->toDateString(),
                    'subtotal'        => $calculada->subtotal,
                    'descuento'       => $calculada->descuento,
                    'base_imponible'  => $calculada->baseImponible,
                    'isv'             => $calculada->isv,
                    'total'           => $calculada->total,
                    'estado'          => EstadoVenta::Cobrada,
                    'idempotency_key' => $idempotencyKey,
                    'cobrada_en'      => Carbon::now(),

                    /*
                     * §8.5: el nombre y el RTN se COPIAN. Una empresa cambia de
                     * razón social; si el ticket los leyera por la relación, la
                     * reimpresión de una factura de marzo saldría con el nombre
                     * nuevo sobre un número viejo — un documento que nunca
                     * existió. `cliente_id` queda solo para buscar el histórico.
                     */
                    'cliente_id'     => $cliente?->id,
                    'cliente_nombre' => $cliente instanceof Cliente ? $cliente->nombre : Mayusculas::aplicar($nombreCliente),
                    'cliente_rtn'    => $cliente?->rtn,
                    'cliente_dni'    => $cliente?->rtn === null ? Cliente::normalizarDni($dniCliente ?? $cliente?->dni) : null,

                    // Snapshot fiscal: el ticket se arma con estas columnas y
                    // no con la relación, para que una reimpresión de dentro
                    // de seis meses salga con el CAI que la autorizó y no con
                    // el que esté vigente ese día (§8.4).
                    'cai_id'           => $cai?->id,
                    'numero_fiscal'    => $numeroFiscal,
                    'cai_codigo'       => $cai?->codigo,
                    'cai_rango_desde'  => $cai?->rangoDesdeFormateado(),
                    'cai_rango_hasta'  => $cai?->rangoHastaFormateado(),
                    'cai_fecha_limite' => $cai?->fecha_limite_emision,
                ]);

                /*
                 * INVENTARIO (13-oct-2026): lo que lleva existencia sale por
                 * el kardex, con la fila bloqueada y el estado vuelto a leer
                 * adentro (§8.3 #3). Se bloquean TODAS antes de mover una, en
                 * orden: dos cajas con los mismos productos en distinto orden
                 * no se trancan entre sí.
                 *
                 * Si falta existencia y la tienda no permite vender sin ella,
                 * esto lanza y la transacción entera se revierte: ni venta, ni
                 * correlativo, ni número de CAI.
                 */
                /*
                 * Solo si la instalación usa el módulo de inventario. En la
                 * cafetería (C1) no hay pantalla de entradas: una variante
                 * marcada "lleva inventario" —el café en grano del demo— nunca
                 * recibiría existencia y bloquearía la venta para siempre.
                 */
                $conInventario = Negocio::actual()->usa('inventario');

                $variantes = $conInventario
                    ? Variante::query()
                        ->with(['base', 'componentes.componente.base'])
                        ->findMany(array_map(static fn ($c): int => $c->origen->varianteId, $calculada->lineas))
                        ->keyBy('id')
                    : collect();

                // La caja surtida no tiene existencia: se bloquea lo que trae
                // (6-dic-2026), junto con todo lo demás y en el mismo orden.
                $aBloquear = $variantes->all();

                foreach ($variantes as $vendida) {
                    foreach ($vendida->componentes as $componente) {
                        if ($componente->componente instanceof Variante) {
                            $aBloquear[] = $componente->componente;
                        }
                    }
                }

                $this->kardex->bloquear($tienda, $aBloquear);

                foreach ($calculada->lineas as $orden => $calc) {
                    /*
                     * El costo que se congela: con inventario, el que se llevó
                     * el kardex (promedio ponderado, §8.3 #7); sin inventario,
                     * el digitado en la variante (C2).
                     */
                    $costo = $calc->origen->costoUnitario;
                    $variante = $variantes->get($calc->origen->varianteId);
                    $sacado = [];

                    if ($variante instanceof Variante && $variante->componentes->isNotEmpty()) {
                        [$costo, $sacado] = $this->sacarSurtida($tienda, $variante, $calc->origen->cantidad, $hoy, $cajero, $venta);
                    } elseif ($variante instanceof Variante && $variante->varianteDeExistencia()->controla_existencia) {
                        $movimiento = $this->kardex->salida(
                            $tienda,
                            $variante,
                            $calc->origen->cantidad,
                            $hoy,
                            $cajero,
                            $venta,
                        );

                        $costo = Dinero::redondear(
                            Dinero::dividir(Dinero::multiplicar($movimiento->valor, '-1'), $calc->origen->cantidad),
                            4,
                        );
                    }

                    /*
                     * SNAPSHOTS CONGELADOS (§8.4): la descripción, el precio, la
                     * tasa y el costo se guardan como estaban AL VENDER. Si
                     * mañana sube el precio del latte, el reporte de márgenes de
                     * la semana pasada no cambia.
                     */
                    $linea = VentaLinea::create([
                        'venta_id'           => $venta->id,
                        'variante_id'        => $calc->origen->varianteId,
                        'descripcion'        => $calc->origen->descripcion,
                        'codigo_barra_usado' => $calc->origen->codigoBarraUsado,
                        'cantidad'           => $calc->origen->cantidad,
                        'precio_unitario'    => $calc->precioUnitario,
                        'descuento'          => $calc->descuento,
                        'tasa_isv'           => $calc->origen->tasaIsv,
                        'base'               => $calc->base,
                        'isv'                => $calc->isv,
                        'total_linea'        => $calc->total,
                        'costo_unitario'     => $costo,
                        'orden'              => $orden,
                    ]);

                    // Lo que sacó la caja surtida, congelado (§8.4).
                    foreach ($sacado as $fila) {
                        VentaLineaComponente::create(['venta_linea_id' => $linea->id, ...$fila]);
                    }

                    foreach ($calc->modificadores as $modificador) {
                        VentaLineaModificador::create([
                            'venta_linea_id' => $linea->id,
                            'modificador_id' => $modificador['modificador_id'] ?? null,
                            'nombre'         => $modificador['nombre'],
                            'precio_extra'   => $modificador['precio_extra'],
                        ]);
                    }
                }

                /*
                 * Se guarda lo que QUEDA en la caja, no lo que se entregó
                 * (14-oct-2026): con el vuelto adentro, el arqueo esperaba
                 * dinero que salió por el mostrador. Lo entregado va en
                 * `recibido`, para el ticket.
                 */
                foreach (PagosNetos::de($calculada->total, $pagos) as $neto) {
                    PagoVenta::create(['venta_id' => $venta->id, ...$neto]);
                }

                if ($cliente instanceof Cliente && ! Dinero::esCero($alCredito)) {
                    $this->credito->cargarVenta($venta, $cliente, $alCredito, $cajero);
                }

                return $venta->refresh();
            });
        } catch (QueryException $e) {
            /*
             * 23505 = unique_violation sobre idempotency_key: otro request
             * ganó la carrera. Se devuelve SU venta en vez de reventar: para
             * la cajera, el doble clic simplemente no hizo nada raro.
             */
            if ($e->getCode() === '23505') {
                $ganadora = Venta::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($ganadora instanceof Venta) {
                    return $ganadora;
                }
            }

            throw $e;
        }
    }

    /**
     * Anula una venta cobrada (§8.4).
     *
     * NO la borra ni la edita: `cobrada` es append-only. La anulación deja
     * motivo y usuario, y el correlativo queda quemado — un número reutilizado
     * en un documento fiscal no se justifica; un hueco, sí.
     */
    public function anular(Venta $venta, User $usuario, string $motivo): Venta
    {
        if ($venta->estado === EstadoVenta::Borrador) {
            throw VentaException::noSePuedeAnularUnBorrador();
        }

        if (trim($motivo) === '') {
            throw VentaException::anulacionSinMotivo();
        }

        return DB::transaction(function () use ($venta, $usuario, $motivo): Venta {
            /*
             * Re-check DENTRO, con la venta bloqueada (§8.3 #3): dos clics en
             * "Anular" no pueden devolver dos veces la mercadería al estante.
             * La segunda encuentra la venta ya anulada y no hace nada.
             */
            /** @var Venta $venta */
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);

            if ($venta->estado === EstadoVenta::Anulada) {
                return $venta;
            }

            /*
             * Con devoluciones, anular devolvería otra vez al estante y a la
             * caja lo que ya se devolvió (4-dic-2026). Lo que queda se
             * devuelve.
             */
            if ($venta->devoluciones()->exists()) {
                throw VentaException::tieneDevoluciones((string) $venta->numero);
            }

            /*
             * Lo que la venta sacó del inventario vuelve, al costo con que
             * salió (§16). Una venta sin productos con existencia no tiene
             * movimientos y esto no hace nada.
             *
             * La anulación pasa HOY, aunque la venta sea de ayer (§7.5): el
             * movimiento de vuelta lleva la fecha real, no la del turno.
             */
            $tienda = $venta->tienda;
            $fecha = DiaDeCaja::hoy();

            $this->kardex->revertir($tienda, $venta, TipoMovimiento::AnulacionVenta, $fecha, $usuario, trim($motivo));

            // Lo que se había fiado sale de la cuenta del cliente (5-dic-2026).
            $this->credito->revertirVenta($venta, $usuario, $motivo);

            $venta->update([
                'estado'           => EstadoVenta::Anulada,
                'anulada_en'       => Carbon::now(),
                'anulada_por'      => $usuario->id,
                'motivo_anulacion' => trim($motivo),
            ]);

            return $venta->refresh();
        });
    }

    /**
     * ¿Esta venta consume un número del CAI?
     *
     * Sin CAI, nunca. Con CAI y sin factura a pedido, siempre. Con factura a
     * pedido, lo que eligió la cajera — y si nadie eligió nada, factura: ante
     * la duda, el documento fiscal es el que no le trae problemas a la tienda.
     */
    public static function emiteFactura(Tienda $tienda, ?bool $emitirFactura): bool
    {
        if (! $tienda->cai_activo) {
            return false;
        }

        if (! $tienda->factura_a_pedido) {
            return true;
        }

        return $emitirFactura ?? true;
    }

    /**
     * Cuánto de los pagos va al crédito.
     *
     * @param array<int, PagoDeVenta> $pagos
     */
    public static function alCredito(array $pagos): string
    {
        return Dinero::redondear(Dinero::sumar('0', ...array_map(
            static fn (PagoDeVenta $p): string => $p->formaPago === FormaPago::Credito ? $p->monto : '0',
            $pagos,
        )));
    }

    /**
     * Para fiar: el nombre (16-dic-2026; la identidad es opcional, pero si
     * viene tiene que ser válida). Y lo fiado no puede pasarse de lo que
     * falta por pagar: el vuelto solo sale del efectivo, y fiar de más sería
     * regalar el vuelto.
     *
     * @param array<int, PagoDeVenta> $pagos
     */
    private function validarCredito(string $total, array $pagos, string $alCredito, ?Cliente $cliente, ?string $nombre, ?string $dni): void
    {
        $sinDni = trim((string) $dni) === '';
        $identificado = $cliente instanceof Cliente
            ? $cliente->puedeComprarAlCredito()
            : ($sinDni || Cliente::dniEsValido($dni)) && trim((string) $nombre) !== '';

        if (! $identificado) {
            throw CreditoException::sinIdentificacion();
        }

        $otros = Dinero::sumar('0', ...array_map(
            static fn (PagoDeVenta $p): string => in_array($p->formaPago, [FormaPago::Efectivo, FormaPago::Credito], true) ? '0' : $p->monto,
            $pagos,
        ));
        $pendiente = Dinero::redondear(Dinero::restar($total, $otros));

        if (Dinero::comparar($alCredito, $pendiente) > 0) {
            throw CreditoException::creditoDeMas($alCredito, Dinero::esNegativo($pendiente) ? '0.00' : $pendiente);
        }
    }

    /**
     * El cliente de esa identidad o, sin identidad, el de ese nombre; si no
     * está, uno nuevo. Con la fila bloqueada: dos cajas fiándole a la misma
     * persona por primera vez no crean dos clientes (con identidad, el único
     * de la base lo frena).
     *
     * Con solo el nombre, el mismo nombre es la misma cuenta (16-dic-2026):
     * para dos personas que se llaman igual, se usa la identidad.
     */
    private static function clienteParaFiar(?string $dni, string $nombre): Cliente
    {
        $dni = Cliente::dniEsValido($dni) ? Cliente::normalizarDni($dni) : null;
        $nombre = trim((string) Mayusculas::aplicar(trim($nombre)));

        $existente = $dni !== null
            ? Cliente::query()->where('dni', $dni)->lockForUpdate()->first()
            : Cliente::query()->conNombre($nombre)->lockForUpdate()->first();

        if ($existente instanceof Cliente) {
            return $existente;
        }

        return Cliente::create(['dni' => $dni, 'nombre' => $nombre, 'activo' => true]);
    }

    /**
     * Los pagos tienen que cubrir el total, y el exceso tiene que poder
     * devolverse EN EFECTIVO (§8.4). No se le da vuelto a quien pagó de más
     * con tarjeta: eso sería sacar plata de la caja sin respaldo.
     *
     * @param array<int, PagoDeVenta> $pagos
     */
    private function validarPagos(string $total, array $pagos): void
    {
        $pagado = Dinero::sumar(...array_map(
            static fn (PagoDeVenta $p): string => $p->monto,
            $pagos,
        ));

        if (Dinero::comparar($pagado, $total) < 0) {
            throw VentaException::pagoInsuficiente($total, $pagado);
        }

        $exceso = Dinero::restar($pagado, $total);

        if (Dinero::esCero($exceso)) {
            return;
        }

        $efectivo = Dinero::sumar(...array_map(
            static fn (PagoDeVenta $p): string => $p->formaPago === FormaPago::Efectivo ? $p->monto : '0',
            $pagos,
        ));

        if (Dinero::comparar($efectivo, $exceso) < 0) {
            throw VentaException::vueltoSinEfectivo($exceso);
        }
    }

    /**
     * CAJA SURTIDA (6-dic-2026): "por sabor". La caja no tiene existencia;
     * sale del kardex cada producto que trae, por las cajas vendidas. El
     * costo de la línea es la suma de lo que salió, por caja.
     *
     * @return array{0: string, 1: list<array{variante_id: int, cantidad: string, costo_unitario: string}>}
     */
    private function sacarSurtida(Tienda $tienda, Variante $surtida, string $cajas, Carbon $fecha, User $cajero, Venta $venta): array
    {
        $valor = '0';
        $sacado = [];

        foreach ($surtida->componentes as $componente) {
            $producto = $componente->componente;

            if (! $producto instanceof Variante) {
                continue;
            }

            $cantidad = Dinero::redondear(Dinero::multiplicar($componente->cantidad, $cajas), Cantidad::ESCALA);

            if ($producto->varianteDeExistencia()->controla_existencia) {
                $movimiento = $this->kardex->salida($tienda, $producto, $cantidad, $fecha, $cajero, $venta);
                $costoDeEste = Dinero::multiplicar($movimiento->valor, '-1');
            } else {
                $costoDeEste = Dinero::multiplicar($producto->costo, $cantidad);
            }

            $valor = Dinero::sumar($valor, $costoDeEste);
            $sacado[] = [
                'variante_id'    => $producto->id,
                'cantidad'       => $cantidad,
                'costo_unitario' => Dinero::redondear(Dinero::dividir($costoDeEste, $cantidad), 4),
            ];
        }

        return [Dinero::redondear(Dinero::dividir($valor, $cajas), 4), $sacado];
    }
}
