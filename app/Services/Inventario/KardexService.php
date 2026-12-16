<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Domain\Exceptions\InventarioException;
use App\Enums\TipoMovimiento;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\Lote;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Support\Cantidad;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * LA ÚNICA PUERTA DEL INVENTARIO (§8.3 #3 · §8.4 · §11).
 *
 * Todo lo que mueve existencia pasa por acá: la entrada del camión, la venta,
 * la anulación, el ajuste. Cada llamada escribe UN movimiento en el kardex y
 * actualiza la existencia materializada en la MISMA transacción, con la fila
 * de existencia bloqueada (`FOR UPDATE`) y el estado vuelto a leer adentro.
 *
 * ── Siempre sobre la variante base ───────────────────────────────────────
 * Vender un fardo de 24 descuenta 24 de la Coca suelta. El que llama pasa la
 * presentación que se vendió o se compró; la conversión vive acá y en ningún
 * otro lado.
 *
 * ── Costo promedio ponderado (§8.3 #7 · golden §9.C9.2) ──────────────────
 *   · ENTRADA: valor += cantidad × costo; promedio = valor / existencia, con
 *     4 decimales. Es el único momento en que el promedio cambia.
 *   · SALIDA: se lleva existencia × promedio, redondeado al centavo. Si deja
 *     la existencia en cero, se lleva TODO el valor que quedaba: el residuo de
 *     redondeo lo absorbe la última salida, igual que la última cuota de un
 *     préstamo. Así el valor de un producto agotado es 0.00 exacto.
 *
 * ── Exige transacción ────────────────────────────────────────────────────
 * Igual que los correlativos: un `lockForUpdate()` fuera de transacción se
 * libera al instante y parece que funciona. Falla ruidosamente.
 *
 * ── Lotes (4-dic-2026) ───────────────────────────────────────────────────
 * Si el producto controla vencimiento, cada movimiento además mueve sus
 * lotes (LotesService): la entrada abre uno, la salida descuenta FEFO y la
 * reposición vuelve al lote de donde salió. El dinero no cambia.
 */
final class KardexService
{
    public function __construct(
        private readonly LotesService $lotes,
    ) {}

    /**
     * Bloquea, en orden, las existencias que se van a tocar.
     *
     * Dos ventas que bloquean las mismas filas en distinto orden se esperan
     * una a la otra para siempre (deadlock). Ordenadas por id, la segunda
     * espera a la primera y listo. Se llama ANTES de mover nada.
     *
     * @param iterable<Variante> $variantes las vendidas o compradas
     */
    public function bloquear(Tienda $tienda, iterable $variantes): void
    {
        $this->exigirTransaccion();

        $ids = [];

        foreach ($variantes as $variante) {
            $base = $variante->varianteDeExistencia();

            if ($base->controla_existencia) {
                $ids[$base->id] = $base->id;
            }
        }

        ksort($ids);

        foreach ($ids as $id) {
            $this->existenciaBloqueada($tienda->id, $id);
        }
    }

    /**
     * Mercadería que entra. `$cantidad` y `$costoUnitario` van en la
     * presentación comprada: 10 fardos a L 300.00 cada uno.
     */
    public function entrada(
        Tienda $tienda,
        Variante $variante,
        string $cantidad,
        string $costoUnitario,
        Carbon $fecha,
        User $usuario,
        ?Model $referencia,
        TipoMovimiento $tipo = TipoMovimiento::Entrada,
        ?string $motivo = null,
        ?Carbon $vence = null,
        ?string $lote = null,
    ): MovimientoInventario {
        $this->exigirTransaccion();

        [$base, $cantidadBase] = $this->aBase($variante, $cantidad);
        $valor = Dinero::redondear(Dinero::multiplicar($cantidad, $costoUnitario));

        $movimiento = $this->sumar($tienda, $base, $cantidadBase, $valor, $fecha, $usuario, $referencia, $tipo, $motivo);

        // Con fecha y producto que la controla: abre su lote (4-dic-2026).
        if ($vence instanceof Carbon && $this->lotes->controla($base)) {
            $this->lotes->recibir($movimiento, $vence, $lote, $referencia instanceof Entrada ? $referencia : null);
        }

        return $movimiento;
    }

    /**
     * Mercadería que sale por una venta. El movimiento devuelto trae el VALOR
     * que se llevó: ese es el costo de lo vendido, el que se congela en la
     * línea de la venta para el margen histórico (§8.4).
     */
    public function salida(
        Tienda $tienda,
        Variante $variante,
        string $cantidad,
        Carbon $fecha,
        User $usuario,
        ?Model $referencia,
        TipoMovimiento $tipo = TipoMovimiento::Venta,
        ?string $motivo = null,
        ?Lote $lote = null,
    ): MovimientoInventario {
        $this->exigirTransaccion();

        [$base, $cantidadBase] = $this->aBase($variante, $cantidad);

        return $this->restar($tienda, $base, $cantidadBase, null, $fecha, $usuario, $referencia, $tipo, $motivo, primero: $lote);
    }

    /**
     * Mercadería que vuelve al estante por una devolución (4-dic-2026). Entra
     * al COSTO CON QUE SALIÓ, no al promedio de hoy (§16), y vuelve a los
     * lotes de las salidas originales de esa venta.
     *
     * @param iterable<MovimientoInventario> $salidasOriginales
     */
    public function devolver(
        Tienda $tienda,
        Variante $variante,
        string $cantidad,
        string $valor,
        Carbon $fecha,
        User $usuario,
        Model $referencia,
        iterable $salidasOriginales,
        ?string $motivo = null,
    ): MovimientoInventario {
        $this->exigirTransaccion();

        [$base, $cantidadBase] = $this->aBase($variante, $cantidad);

        $movimiento = $this->sumar($tienda, $base, $cantidadBase, Dinero::redondear($valor), $fecha, $usuario, $referencia, TipoMovimiento::Devolucion, $motivo);

        if ($this->lotes->controla($base)) {
            $this->lotes->reponer($movimiento, $salidasOriginales);
        }

        return $movimiento;
    }

    /**
     * Deja la existencia en lo que se contó en el estante, con motivo.
     *
     * Contar es también lo que cierra una existencia "por revisar": después
     * de un ajuste la marca se apaga, aunque la diferencia haya sido cero.
     * Devuelve null cuando lo contado coincide con el sistema: no hay nada que
     * mover, y un movimiento de cero no cuenta ninguna historia.
     */
    public function ajustarA(
        Tienda $tienda,
        Variante $base,
        string $contada,
        Carbon $fecha,
        User $usuario,
        string $motivo,
    ): ?MovimientoInventario {
        $this->exigirTransaccion();

        if (trim($motivo) === '') {
            throw InventarioException::sinMotivo();
        }

        if (Dinero::comparar($contada, '0', Cantidad::ESCALA) < 0) {
            throw InventarioException::cantidadInvalida($contada);
        }

        $base = $base->varianteDeExistencia();
        $existencia = $this->existenciaBloqueada($tienda->id, $base->id);
        $diferencia = Dinero::restar(Dinero::redondear($contada, Cantidad::ESCALA), $existencia->cantidad);

        if (Dinero::comparar($diferencia, '0', Cantidad::ESCALA) === 0) {
            $existencia->update(['revisar' => false]);

            return null;
        }

        $movimiento = Dinero::comparar($diferencia, '0', Cantidad::ESCALA) > 0
            ? $this->sumar(
                $tienda,
                $base,
                Dinero::redondear($diferencia, Cantidad::ESCALA),
                Dinero::redondear(Dinero::multiplicar($diferencia, $this->costoVigente($existencia, $base))),
                $fecha,
                $usuario,
                null,
                TipoMovimiento::Ajuste,
                trim($motivo),
            )
            : $this->restar(
                $tienda,
                $base,
                Dinero::redondear(Dinero::multiplicar($diferencia, '-1'), Cantidad::ESCALA),
                null,
                $fecha,
                $usuario,
                null,
                TipoMovimiento::Ajuste,
                trim($motivo),
                permitirNegativa: true,
            );

        // Alguien contó: la existencia vuelve a ser confiable.
        $existencia->refresh()->update(['revisar' => false]);

        return $movimiento;
    }

    /**
     * Cambia el costo de lo que hay (15-dic-2026, "en existencias que pueda
     * cambiar el costo"). No se mueve ni una unidad: el valor pasa a
     * existencia × costo nuevo, y lo que subió o bajó queda en el kardex como
     * un movimiento `costo` de cantidad cero. El promedio queda en el costo
     * nuevo hasta la próxima entrada, que promedia desde ahí.
     *
     * Devuelve null si el costo es el mismo.
     */
    public function cambiarCosto(
        Tienda $tienda,
        Variante $base,
        string $costo,
        Carbon $fecha,
        User $usuario,
        string $motivo,
    ): ?MovimientoInventario {
        $this->exigirTransaccion();

        if (trim($motivo) === '') {
            throw InventarioException::sinMotivo();
        }

        if (! is_numeric($costo) || Dinero::comparar($costo, '0', 4) <= 0) {
            throw InventarioException::costoInvalido($costo);
        }

        $costo = Dinero::redondear($costo, 4);
        $base = $base->varianteDeExistencia();
        $existencia = $this->existenciaBloqueada($tienda->id, $base->id);

        if (Dinero::comparar($costo, $this->costoVigente($existencia, $base), 4) === 0) {
            return null;
        }

        // Sin existencia no hay nada que revalorizar: el valor queda como está.
        $nuevoValor = Dinero::comparar($existencia->cantidad, '0', Cantidad::ESCALA) > 0
            ? Dinero::redondear(Dinero::multiplicar($existencia->cantidad, $costo))
            : Dinero::redondear($existencia->valor);

        return $this->escribir(
            $tienda,
            $base,
            $existencia,
            TipoMovimiento::Costo,
            '0',
            $costo,
            Dinero::restar($nuevoValor, Dinero::redondear($existencia->valor)),
            Dinero::redondear($existencia->cantidad, Cantidad::ESCALA),
            $nuevoValor,
            $costo,
            false,
            $fecha,
            $usuario,
            null,
            trim($motivo),
        );
    }

    /**
     * Deshace TODO lo que una venta o una entrada movió, con movimientos de
     * signo contrario (§8.4). Nada se borra.
     *
     * Se revierte al costo ORIGINAL, no al promedio de hoy (§16): la Coca que
     * vuelve de una venta anulada entra a lo que costó cuando salió.
     */
    public function revertir(
        Tienda $tienda,
        Model $referencia,
        TipoMovimiento $tipoReverso,
        Carbon $fecha,
        User $usuario,
        ?string $motivo = null,
    ): void {
        $this->exigirTransaccion();

        $originales = MovimientoInventario::query()
            ->where('referencia_type', $referencia->getMorphClass())
            ->where('referencia_id', $referencia->getKey())
            ->whereIn('tipo', [TipoMovimiento::Venta->value, TipoMovimiento::Entrada->value])
            ->orderBy('variante_id')
            ->orderBy('id')
            ->get();

        foreach ($originales->pluck('variante_id')->unique()->sort() as $varianteId) {
            $this->existenciaBloqueada($tienda->id, (int) $varianteId);
        }

        foreach ($originales as $original) {
            /** @var Variante $base */
            $base = Variante::query()->withTrashed()->findOrFail($original->variante_id);
            $cantidad = Dinero::redondear(Dinero::multiplicar($original->cantidad, '-1'), Cantidad::ESCALA);
            $valor = Dinero::redondear(Dinero::multiplicar($original->valor, '-1'));

            if (Dinero::comparar($cantidad, '0', Cantidad::ESCALA) > 0) {
                // Vuelve lo que salió, al costo con que salió.
                $vuelta = $this->sumar($tienda, $base, $cantidad, $valor, $fecha, $usuario, $referencia, $tipoReverso, $motivo);

                // Y al lote de donde salió (4-dic-2026).
                if ($this->lotes->controla($base)) {
                    $this->lotes->reponer($vuelta, [$original]);
                }

                continue;
            }

            // Sale lo que había entrado, al costo con que entró. De lo que
            // quede de SU lote primero (4-dic-2026).
            $this->restar(
                $tienda,
                $base,
                Dinero::redondear(Dinero::multiplicar($cantidad, '-1'), Cantidad::ESCALA),
                Dinero::redondear(Dinero::multiplicar($valor, '-1')),
                $fecha,
                $usuario,
                $referencia,
                $tipoReverso,
                $motivo,
                primero: $this->lotes->controla($base) ? $this->lotes->loteDe($original) : null,
            );
        }
    }

    /**
     * La existencia actual, sin bloquear: para mostrar, nunca para decidir.
     */
    public function existenciaDe(Tienda $tienda, Variante $variante): ?Existencia
    {
        return Existencia::query()
            ->where('tienda_id', $tienda->id)
            ->where('variante_id', $variante->varianteDeExistencia()->id)
            ->first();
    }

    // ── Interno ───────────────────────────────────────────────────────────

    /**
     * @return array{0: Variante, 1: string}
     */
    private function aBase(Variante $variante, string $cantidad): array
    {
        $cantidad = Dinero::redondear($cantidad, Cantidad::ESCALA);

        if (Dinero::comparar($cantidad, '0', Cantidad::ESCALA) <= 0) {
            throw InventarioException::cantidadInvalida($cantidad);
        }

        $base = $variante->varianteDeExistencia();
        $factor = $base->is($variante) ? '1' : $variante->factor_base;

        return [$base, Dinero::redondear(Dinero::multiplicar($cantidad, $factor), Cantidad::ESCALA)];
    }

    private function sumar(
        Tienda $tienda,
        Variante $base,
        string $cantidadBase,
        string $valor,
        Carbon $fecha,
        User $usuario,
        ?Model $referencia,
        TipoMovimiento $tipo,
        ?string $motivo,
    ): MovimientoInventario {
        $existencia = $this->existenciaBloqueada($tienda->id, $base->id);

        $nuevaCantidad = Dinero::redondear(Dinero::sumar($existencia->cantidad, $cantidadBase), Cantidad::ESCALA);
        $nuevoValor = Dinero::redondear(Dinero::sumar($existencia->valor, $valor));
        $costoDeEsta = Dinero::redondear(Dinero::dividir($valor, $cantidadBase), 4);

        /*
         * El promedio solo se puede calcular sobre existencia positiva. Si la
         * entrada no alcanza a tapar lo vendido sin existencia, el promedio
         * pasa a ser el costo de esta entrada: es el dato más fresco que hay.
         */
        $nuevoPromedio = Dinero::comparar($nuevaCantidad, '0', Cantidad::ESCALA) > 0
            ? Dinero::redondear(Dinero::dividir($nuevoValor, $nuevaCantidad), 4)
            : $costoDeEsta;

        return $this->escribir($tienda, $base, $existencia, $tipo, $cantidadBase, $costoDeEsta, $valor, $nuevaCantidad, $nuevoValor, $nuevoPromedio, false, $fecha, $usuario, $referencia, $motivo);
    }

    /**
     * @param string|null $valorFijo el valor exacto que sale (reversa de una
     *                               entrada); null = al promedio vigente
     */
    private function restar(
        Tienda $tienda,
        Variante $base,
        string $cantidadBase,
        ?string $valorFijo,
        Carbon $fecha,
        User $usuario,
        ?Model $referencia,
        TipoMovimiento $tipo,
        ?string $motivo,
        bool $permitirNegativa = false,
        ?Lote $primero = null,
    ): MovimientoInventario {
        $existencia = $this->existenciaBloqueada($tienda->id, $base->id);

        $nuevaCantidad = Dinero::redondear(Dinero::restar($existencia->cantidad, $cantidadBase), Cantidad::ESCALA);
        $quedaNegativa = Dinero::comparar($nuevaCantidad, '0', Cantidad::ESCALA) < 0;

        /*
         * §8.3 #6: re-check DENTRO de la transacción, con la fila bloqueada.
         * Dos cajas vendiendo la última unidad: la segunda llega acá después
         * de que la primera soltó el lock, ve cero, y se detiene.
         */
        if ($quedaNegativa && ! $permitirNegativa && ! $tienda->permitir_existencia_negativa) {
            throw InventarioException::sinExistencia(
                (string) Producto::withTrashed()->whereKey($base->producto_id)->value('nombre'),
                Cantidad::formatear($existencia->cantidad),
                Cantidad::formatear($cantidadBase),
            );
        }

        $promedio = $this->costoVigente($existencia, $base);
        $valorSalida = $this->valorDeSalida($existencia, $cantidadBase, $nuevaCantidad, $promedio, $valorFijo);
        $nuevoValor = Dinero::redondear(Dinero::restar($existencia->valor, $valorSalida));

        /*
         * Una salida al promedio no lo cambia. Sacar una ENTRADA anulada sí:
         * se va mercadería que no costaba el promedio, y lo que queda vuelve a
         * valer lo que valía antes de que llegara.
         */
        if ($valorFijo !== null && Dinero::comparar($nuevaCantidad, '0', Cantidad::ESCALA) > 0) {
            $promedio = Dinero::redondear(Dinero::dividir($nuevoValor, $nuevaCantidad), 4);
        }

        $movimiento = $this->escribir(
            $tienda,
            $base,
            $existencia,
            $tipo,
            Dinero::redondear(Dinero::multiplicar($cantidadBase, '-1'), Cantidad::ESCALA),
            Dinero::redondear(Dinero::dividir($valorSalida, $cantidadBase), 4),
            Dinero::redondear(Dinero::multiplicar($valorSalida, '-1')),
            $nuevaCantidad,
            $nuevoValor,
            $promedio,
            $quedaNegativa,
            $fecha,
            $usuario,
            $referencia,
            $motivo,
        );

        // Toda salida descuenta de los lotes, FEFO (4-dic-2026).
        if ($this->lotes->controla($base)) {
            $this->lotes->consumir($movimiento, $primero);
        }

        return $movimiento;
    }

    /**
     * Cuánto valor se lleva una salida.
     *
     *  · Deja la existencia en cero → TODO lo que quedaba: absorbe el residuo
     *    de redondeo y el valor queda en 0.00 exacto (golden §9.C9.2).
     *  · Deja existencia positiva → cantidad × promedio, al centavo.
     *  · Se pasa de lo que había → lo que había, más lo que faltó al promedio.
     */
    private function valorDeSalida(
        Existencia $existencia,
        string $cantidadBase,
        string $nuevaCantidad,
        string $promedio,
        ?string $valorFijo,
    ): string {
        $comparacion = Dinero::comparar($nuevaCantidad, '0', Cantidad::ESCALA);

        if ($comparacion === 0) {
            return Dinero::redondear($existencia->valor);
        }

        if ($valorFijo !== null) {
            return Dinero::redondear($valorFijo);
        }

        if ($comparacion > 0) {
            return Dinero::redondear(Dinero::multiplicar($cantidadBase, $promedio));
        }

        $habia = Dinero::comparar($existencia->cantidad, '0', Cantidad::ESCALA) > 0 ? $existencia->cantidad : '0';
        $faltante = Dinero::restar($cantidadBase, $habia);
        $valorQueHabia = Dinero::comparar($existencia->cantidad, '0', Cantidad::ESCALA) > 0 ? $existencia->valor : '0';

        return Dinero::redondear(Dinero::sumar($valorQueHabia, Dinero::multiplicar($faltante, $promedio)));
    }

    /**
     * El promedio de la existencia, o —si todavía no entró nada— el costo que
     * la dueña digitó en la variante. Vender antes de la primera entrada no
     * puede costar cero: inflaría el margen de esa venta para siempre.
     */
    private function costoVigente(Existencia $existencia, Variante $base): string
    {
        if (! Dinero::esCero($existencia->costo_promedio)) {
            return Dinero::redondear($existencia->costo_promedio, 4);
        }

        return Dinero::redondear($base->costo, 4);
    }

    private function escribir(
        Tienda $tienda,
        Variante $base,
        Existencia $existencia,
        TipoMovimiento $tipo,
        string $cantidad,
        string $costoUnitario,
        string $valor,
        string $nuevaCantidad,
        string $nuevoValor,
        string $nuevoPromedio,
        bool $sinExistencia,
        Carbon $fecha,
        User $usuario,
        ?Model $referencia,
        ?string $motivo,
    ): MovimientoInventario {
        $existencia->update([
            'cantidad'       => $nuevaCantidad,
            'valor'          => $nuevoValor,
            'costo_promedio' => $nuevoPromedio,
            // Vender sin existencia deja la marca hasta que alguien cuente.
            'revisar' => $existencia->revisar || $sinExistencia,
        ]);

        return MovimientoInventario::create([
            'tienda_id'                 => $tienda->id,
            'variante_id'               => $base->id,
            'fecha_operacion'           => $fecha->toDateString(),
            'tipo'                      => $tipo,
            'cantidad'                  => $cantidad,
            'costo_unitario'            => $costoUnitario,
            'valor'                     => $valor,
            'existencia_resultante'     => $nuevaCantidad,
            'valor_resultante'          => $nuevoValor,
            'costo_promedio_resultante' => $nuevoPromedio,
            'sin_existencia'            => $sinExistencia,
            'referencia_type'           => $referencia?->getMorphClass(),
            'referencia_id'             => $referencia?->getKey(),
            'usuario_id'                => $usuario->id,
            'motivo'                    => $motivo,
        ]);
    }

    /**
     * La fila de existencia, creada si no existe y BLOQUEADA.
     *
     * Primero `FOR UPDATE` sobre la que ya existe: es el caso de todos los
     * días, y la espera tiene que pasar EN LA LECTURA, para que lo leído sea
     * lo que dejó la otra caja y no una foto vieja (lo prueba
     * UltimaUnidadConcurrenteTest).
     *
     * Si no existe, `insertOrIgnore` y otra vez `FOR UPDATE`, y no
     * firstOrCreate: dos ventas del primer día de un producto nuevo llegarían
     * a crear la fila al mismo tiempo y una reventaría contra el único. Así,
     * una inserta, la otra no hace nada, y las dos esperan su turno.
     */
    private function existenciaBloqueada(int $tiendaId, int $varianteId): Existencia
    {
        $existente = Existencia::query()
            ->where('tienda_id', $tiendaId)
            ->where('variante_id', $varianteId)
            ->lockForUpdate()
            ->first();

        if ($existente instanceof Existencia) {
            return $existente;
        }

        $ahora = Carbon::now();

        Existencia::query()->insertOrIgnore([
            'tienda_id'      => $tiendaId,
            'variante_id'    => $varianteId,
            'cantidad'       => '0',
            'costo_promedio' => '0',
            'valor'          => '0',
            'revisar'        => false,
            'created_at'     => $ahora,
            'updated_at'     => $ahora,
        ]);

        return Existencia::query()
            ->where('tienda_id', $tiendaId)
            ->where('variante_id', $varianteId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function exigirTransaccion(): void
    {
        if (DB::transactionLevel() === 0) {
            throw InventarioException::fueraDeTransaccion();
        }
    }
}
