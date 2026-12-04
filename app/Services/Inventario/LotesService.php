<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Domain\Exceptions\InventarioException;
use App\Enums\TipoMovimiento;
use App\Models\Entrada;
use App\Models\Lote;
use App\Models\LoteMovimiento;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\User;
use App\Models\Variante;
use App\Support\Cantidad;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Los lotes y su vencimiento (4-dic-2026).
 *
 * Lo llama SOLO KardexService, desde adentro de su transacción y con la
 * existencia de la variante ya bloqueada: eso serializa todo lo que toca los
 * lotes de un producto sin un lock propio. La única excepción es darDeBaja(),
 * que entra por el kardex como cualquier salida.
 *
 * ── FEFO: primero lo que vence primero ───────────────────────────────────
 * La cajera no elige el lote al escanear; el sistema descuenta del que vence
 * antes, que es lo que se le pide al estante. Lo YA vencido se descuenta al
 * final: si salió, alguien lo vendió vencido, y si no salió tiene que quedar
 * a la vista para darlo de baja.
 *
 * ── Sin costo ────────────────────────────────────────────────────────────
 * Decisión de Mauricio: el lote es cantidad y fecha. El costo es el promedio
 * ponderado de la existencia (§8.3 #7) y acá no se calcula nada de dinero.
 */
final class LotesService
{
    /** @var array<int, bool> */
    private array $controla = [];

    /**
     * ¿Esta variante base lleva lotes?
     */
    public function controla(Variante $base): bool
    {
        return $this->controla[$base->producto_id] ??= (bool) Producto::withTrashed()
            ->whereKey($base->producto_id)
            ->value('controla_vencimiento');
    }

    /**
     * Una entrada con fecha de vencimiento abre su lote.
     */
    public function recibir(MovimientoInventario $movimiento, Carbon $vence, ?string $codigo, ?Entrada $entrada): Lote
    {
        $lote = Lote::create([
            'tienda_id'         => $movimiento->tienda_id,
            'variante_id'       => $movimiento->variante_id,
            'entrada_id'        => $entrada?->id,
            'codigo'            => self::limpio($codigo),
            'fecha_vencimiento' => $vence->toDateString(),
            'cantidad_inicial'  => $movimiento->cantidad,
            'restante'          => $movimiento->cantidad,
        ]);

        LoteMovimiento::create([
            'lote_id'                  => $lote->id,
            'movimiento_inventario_id' => $movimiento->id,
            'cantidad'                 => $movimiento->cantidad,
        ]);

        return $lote;
    }

    /**
     * Una salida del kardex descuenta de los lotes: primero `$primero` (la
     * baja de un lote puntual, o el lote de una entrada que se anula), después
     * FEFO. Lo que no alcance a cubrir ningún lote sale de lo "sin lote".
     */
    public function consumir(MovimientoInventario $movimiento, ?Lote $primero = null): void
    {
        $pendiente = Dinero::redondear(Dinero::multiplicar($movimiento->cantidad, '-1'), Cantidad::ESCALA);

        if ($primero instanceof Lote) {
            $primero = Lote::query()->lockForUpdate()->findOrFail($primero->id);
            $pendiente = $this->tomar($primero, $movimiento, $pendiente);
        }

        if (! self::quedaAlgo($pendiente)) {
            return;
        }

        $hoy = Carbon::today()->toDateString();

        $lotes = Lote::query()
            ->where('tienda_id', $movimiento->tienda_id)
            ->where('variante_id', $movimiento->variante_id)
            ->where('restante', '>', 0)
            ->when($primero instanceof Lote, fn ($q) => $q->whereKeyNot($primero->id))
            // Lo vencido al final: queda a la vista para darlo de baja.
            ->orderByRaw('fecha_vencimiento < ?::date', [$hoy])
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($lotes as $lote) {
            $pendiente = $this->tomar($lote, $movimiento, $pendiente);

            if (! self::quedaAlgo($pendiente)) {
                return;
            }
        }
    }

    /**
     * Una reposición (venta anulada, devolución) vuelve a los MISMOS lotes de
     * los que salió, hasta lo que salió de cada uno y menos lo que ya se
     * repuso antes. Lo que sobre queda "sin lote".
     *
     * @param iterable<MovimientoInventario> $salidas los movimientos originales
     */
    public function reponer(MovimientoInventario $movimiento, iterable $salidas): void
    {
        $ids = [];

        foreach ($salidas as $salida) {
            $ids[] = $salida->id;
        }

        if ($ids === []) {
            return;
        }

        $pendiente = Dinero::redondear($movimiento->cantidad, Cantidad::ESCALA);

        $consumos = LoteMovimiento::query()
            ->whereIn('movimiento_inventario_id', $ids)
            ->where('cantidad', '<', 0)
            ->orderByDesc('id')
            ->get();

        foreach ($consumos as $consumo) {
            $yaRepuesto = (string) LoteMovimiento::query()->where('repone_id', $consumo->id)->sum('cantidad');
            $disponible = Dinero::redondear(Dinero::restar(Dinero::multiplicar($consumo->cantidad, '-1'), $yaRepuesto), Cantidad::ESCALA);

            if (! self::quedaAlgo($disponible)) {
                continue;
            }

            $dar = Dinero::comparar($disponible, $pendiente, Cantidad::ESCALA) < 0 ? $disponible : $pendiente;

            /** @var Lote $lote */
            $lote = Lote::query()->lockForUpdate()->findOrFail($consumo->lote_id);
            $lote->update(['restante' => Dinero::redondear(Dinero::sumar($lote->restante, $dar), Cantidad::ESCALA)]);

            LoteMovimiento::create([
                'lote_id'                  => $lote->id,
                'movimiento_inventario_id' => $movimiento->id,
                'cantidad'                 => $dar,
                'repone_id'                => $consumo->id,
            ]);

            $pendiente = Dinero::redondear(Dinero::restar($pendiente, $dar), Cantidad::ESCALA);

            if (! self::quedaAlgo($pendiente)) {
                return;
            }
        }
    }

    /**
     * El lote que abrió este movimiento de entrada, si abrió alguno.
     */
    public function loteDe(MovimientoInventario $entrada): ?Lote
    {
        $loteId = LoteMovimiento::query()
            ->where('movimiento_inventario_id', $entrada->id)
            ->where('cantidad', '>', 0)
            ->whereNull('repone_id')
            ->value('lote_id');

        return $loteId === null ? null : Lote::query()->whereKey((int) $loteId)->first();
    }

    /**
     * Da de baja lo que queda de un lote (vencido, dañado). Sale por el
     * kardex como AJUSTE con motivo, al costo promedio: es una pérdida y el
     * reporte de existencias tiene que verla.
     */
    public function darDeBaja(Lote $lote, User $usuario, string $motivo, ?string $cantidad = null): MovimientoInventario
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw InventarioException::sinMotivo();
        }

        return DB::transaction(function () use ($lote, $usuario, $motivo, $cantidad): MovimientoInventario {
            /** @var Lote $lote */
            $lote = Lote::query()->lockForUpdate()->findOrFail($lote->id);

            $cuanto = $cantidad === null ? $lote->restante : Cantidad::leer($cantidad);

            if ($cuanto === null || ! self::quedaAlgo($cuanto) || Dinero::comparar($cuanto, $lote->restante, Cantidad::ESCALA) > 0) {
                throw InventarioException::cantidadInvalida((string) $cantidad);
            }

            /** @var Variante $base */
            $base = Variante::query()->withTrashed()->findOrFail($lote->variante_id);
            $kardex = app(KardexService::class);
            $kardex->bloquear($lote->tienda, [$base]);

            $detalle = 'lote '.($lote->codigo ?? '#'.$lote->id).', vence '.$lote->fecha_vencimiento->format('d/m/Y');

            return $kardex->salida(
                $lote->tienda,
                $base,
                $cuanto,
                DiaDeCaja::hoy(),
                $usuario,
                null,
                TipoMovimiento::Ajuste,
                $motivo.' · '.$detalle,
                lote: $lote,
            );
        });
    }

    // ── Interno ───────────────────────────────────────────────────────────

    /**
     * Saca de `$lote` lo que pueda de `$pendiente` y devuelve lo que falta.
     */
    private function tomar(Lote $lote, MovimientoInventario $movimiento, string $pendiente): string
    {
        if (! $lote->tieneRestante() || ! self::quedaAlgo($pendiente)) {
            return $pendiente;
        }

        $sale = Dinero::comparar($lote->restante, $pendiente, Cantidad::ESCALA) < 0 ? Dinero::redondear($lote->restante, Cantidad::ESCALA) : $pendiente;

        $lote->update(['restante' => Dinero::redondear(Dinero::restar($lote->restante, $sale), Cantidad::ESCALA)]);

        LoteMovimiento::create([
            'lote_id'                  => $lote->id,
            'movimiento_inventario_id' => $movimiento->id,
            'cantidad'                 => Dinero::redondear(Dinero::multiplicar($sale, '-1'), Cantidad::ESCALA),
        ]);

        return Dinero::redondear(Dinero::restar($pendiente, $sale), Cantidad::ESCALA);
    }

    private static function quedaAlgo(string $cantidad): bool
    {
        return Dinero::comparar($cantidad, '0', Cantidad::ESCALA) > 0;
    }

    private static function limpio(?string $texto): ?string
    {
        $texto = trim((string) $texto);

        return $texto === '' ? null : mb_substr($texto, 0, 40);
    }
}
