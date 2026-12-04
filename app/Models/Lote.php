<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Cantidad;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un lote: cuánto entró de un producto con una misma fecha de vencimiento, y
 * cuánto queda (4-dic-2026). Sin costo: el costo es el promedio (§8.3 #7).
 *
 * `restante` solo lo mueve LotesService, dentro de la transacción del kardex
 * y con la existencia de esa variante bloqueada.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $variante_id Variante BASE
 * @property int|null $entrada_id
 * @property string|null $codigo
 * @property Carbon $fecha_vencimiento
 * @property string $cantidad_inicial
 * @property string $restante
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tienda $tienda
 * @property-read Variante $variante
 * @property-read Entrada|null $entrada
 */
class Lote extends Model
{
    /** Días antes del vencimiento en que el lote empieza a avisar. */
    public const DIAS_DE_AVISO = 30;

    /** @var list<string> */
    protected $fillable = ['tienda_id', 'variante_id', 'entrada_id', 'codigo', 'fecha_vencimiento', 'cantidad_inicial', 'restante'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_vencimiento' => 'date',
            'cantidad_inicial'  => 'decimal:3',
            'restante'          => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Entrada, $this>
     */
    public function entrada(): BelongsTo
    {
        return $this->belongsTo(Entrada::class);
    }

    /**
     * @return HasMany<LoteMovimiento, $this>
     */
    public function movimientos(): HasMany
    {
        return $this->hasMany(LoteMovimiento::class);
    }

    /**
     * Lo que todavía está en el estante.
     *
     * @param Builder<Lote> $query
     *
     * @return Builder<Lote>
     */
    public function scopeConRestante(Builder $query): Builder
    {
        return $query->where('restante', '>', 0);
    }

    /**
     * @param Builder<Lote> $query
     *
     * @return Builder<Lote>
     */
    public function scopeVencidos(Builder $query): Builder
    {
        return $query->where('restante', '>', 0)->where('fecha_vencimiento', '<', Carbon::today()->toDateString());
    }

    /**
     * Vencen hoy o en los próximos DIAS_DE_AVISO días.
     *
     * @param Builder<Lote> $query
     *
     * @return Builder<Lote>
     */
    public function scopePorVencer(Builder $query): Builder
    {
        return $query->where('restante', '>', 0)->whereBetween('fecha_vencimiento', [
            Carbon::today()->toDateString(),
            Carbon::today()->addDays(self::DIAS_DE_AVISO)->toDateString(),
        ]);
    }

    public function estaVencido(): bool
    {
        return $this->fecha_vencimiento->lt(Carbon::today());
    }

    public function diasParaVencer(): int
    {
        return (int) Carbon::today()->diffInDays($this->fecha_vencimiento, false);
    }

    public function tieneRestante(): bool
    {
        return Dinero::comparar($this->restante, '0', Cantidad::ESCALA) > 0;
    }
}
