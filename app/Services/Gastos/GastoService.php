<?php

declare(strict_types=1);

namespace App\Services\Gastos;

use App\Domain\Exceptions\GastoException;
use App\Enums\CategoriaGasto;
use App\Models\Gasto;
use App\Models\Tienda;
use App\Models\User;
use App\Support\Dinero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Registra y anula gastos (13-oct-2026). Única puerta (§11).
 *
 * Solo registro: no toca la caja ni el arqueo. Sirve para que el reporte
 * muestre lo que queda de verdad después de pagar la luz y el alquiler.
 */
final class GastoService
{
    public function registrar(
        Tienda $tienda,
        User $usuario,
        Carbon $fecha,
        CategoriaGasto $categoria,
        string $concepto,
        string $monto,
        ?string $pagadoA = null,
        ?string $documento = null,
    ): Gasto {
        $monto = trim(str_replace(',', '', $monto));

        if (! is_numeric($monto) || Dinero::comparar($monto, '0') <= 0) {
            throw GastoException::montoInvalido($monto);
        }

        if (trim($concepto) === '') {
            throw GastoException::sinConcepto();
        }

        if ($fecha->isAfter(Carbon::today())) {
            throw GastoException::fechaFutura();
        }

        return Gasto::create([
            'tienda_id'       => $tienda->id,
            'fecha_operacion' => $fecha->toDateString(),
            'categoria'       => $categoria,
            'concepto'        => trim($concepto),
            'monto'           => Dinero::redondear($monto),
            'pagado_a'        => self::limpio($pagadoA),
            'documento'       => self::limpio($documento),
            'usuario_id'      => $usuario->id,
        ]);
    }

    public function anular(Gasto $gasto, User $usuario, string $motivo): Gasto
    {
        if (trim($motivo) === '') {
            throw GastoException::sinMotivo();
        }

        return DB::transaction(function () use ($gasto, $usuario, $motivo): Gasto {
            /** @var Gasto $bloqueado */
            $bloqueado = Gasto::query()->lockForUpdate()->findOrFail($gasto->id);

            if ($bloqueado->estaAnulado()) {
                throw GastoException::yaAnulado();
            }

            $bloqueado->update([
                'estado'           => Gasto::ANULADO,
                'anulado_en'       => Carbon::now(),
                'anulado_por'      => $usuario->id,
                'motivo_anulacion' => trim($motivo),
            ]);

            return $bloqueado->refresh();
        });
    }

    /**
     * Total de gastos vigentes del rango, y por categoría. Por `fecha_operacion`
     * y nunca por `created_at` (§7.5).
     *
     * @return array{total: string, categorias: array<int, array{categoria: string, total: string}>}
     */
    public function resumen(string $desde, string $hasta): array
    {
        $filas = Gasto::query()
            ->vigentes()
            ->whereBetween('fecha_operacion', [$desde, $hasta])
            ->groupBy('categoria')
            ->selectRaw('categoria, SUM(monto) AS total')
            ->orderByDesc('total')
            ->toBase()
            ->get();

        $total = Dinero::n(0);
        $categorias = [];

        foreach ($filas as $fila) {
            $categoria = CategoriaGasto::tryFrom((string) ($fila->categoria ?? ''));
            $monto = Dinero::redondear($fila->total ?? 0);
            $total = Dinero::sumar($total, $monto);

            $categorias[] = [
                'categoria' => $categoria instanceof CategoriaGasto ? $categoria->etiqueta() : (string) ($fila->categoria ?? ''),
                'total'     => $monto,
            ];
        }

        return ['total' => Dinero::redondear($total), 'categorias' => $categorias];
    }

    private static function limpio(?string $texto): ?string
    {
        $texto = trim((string) $texto);

        return $texto === '' ? null : $texto;
    }
}
