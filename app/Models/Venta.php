<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoVenta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Venta (§8.4). `borrador → cobrada → (anulada)`.
 *
 * `cobrada` es append-only: no se edita ni se borra.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $caja_sesion_id
 * @property int $cajero_id
 * @property string|null $numero
 * @property Carbon $fecha_operacion
 * @property string $subtotal
 * @property string $descuento
 * @property string $base_imponible
 * @property string $isv
 * @property string $total
 * @property EstadoVenta $estado
 * @property string|null $idempotency_key
 * @property Carbon|null $cobrada_en
 * @property Carbon|null $anulada_en
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 */
class Venta extends Model
{
    protected $table = 'ventas';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id', 'caja_sesion_id', 'cajero_id', 'numero', 'fecha_operacion',
        'subtotal', 'descuento', 'base_imponible', 'isv', 'total', 'estado',
        'idempotency_key', 'cobrada_en', 'anulada_en', 'anulada_por', 'motivo_anulacion',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion' => 'date',
            'cobrada_en'      => 'datetime',
            'anulada_en'      => 'datetime',
            'subtotal'        => 'decimal:2',
            'descuento'       => 'decimal:2',
            'base_imponible'  => 'decimal:2',
            'isv'             => 'decimal:2',
            'total'           => 'decimal:2',
            'estado'          => EstadoVenta::class,
        ];
    }

    public function esEditable(): bool
    {
        return ! $this->estado->esInmutable();
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return BelongsTo<CajaSesion, $this>
     */
    public function cajaSesion(): BelongsTo
    {
        return $this->belongsTo(CajaSesion::class, 'caja_sesion_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cajero(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cajero_id');
    }

    /**
     * @return HasMany<VentaLinea, $this>
     */
    public function lineas(): HasMany
    {
        return $this->hasMany(VentaLinea::class)->orderBy('orden');
    }

    /**
     * @return HasMany<PagoVenta, $this>
     */
    public function pagos(): HasMany
    {
        return $this->hasMany(PagoVenta::class);
    }

    /**
     * @param Builder<Venta> $query
     *
     * @return Builder<Venta>
     */
    public function scopeCobradas(Builder $query): Builder
    {
        return $query->where('estado', EstadoVenta::Cobrada);
    }

    /**
     * Reportes del día: SIEMPRE por fecha_operacion, nunca por created_at
     * (§7.5). La venta de las 7 pm caería en el día siguiente si el servidor
     * está en UTC.
     *
     * @param Builder<Venta> $query
     *
     * @return Builder<Venta>
     */
    public function scopeDelDia(Builder $query, string $fecha): Builder
    {
        return $query->whereDate('fecha_operacion', $fecha);
    }
}
