<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoCajaSesion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Un puesto de cobro con su propio cajón (5-dic-2026): "Caja 1", "Caja 2".
 *
 * Cada caja tiene su turno y su corte. Quien abre el turno responde por ese
 * cajón hasta que lo cierra y lo cuadra.
 *
 * @property int $id
 * @property int $tienda_id
 * @property string $nombre
 * @property bool $activa
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Caja extends Model
{
    protected $table = 'cajas';

    protected $fillable = ['tienda_id', 'nombre', 'activa'];

    /**
     * El default de la base no llega al modelo en memoria tras create() (§9.C6).
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['activa' => true];

    protected function casts(): array
    {
        return [
            'activa' => 'boolean',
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
     * @return HasMany<CajaSesion, $this>
     */
    public function sesiones(): HasMany
    {
        return $this->hasMany(CajaSesion::class);
    }

    /**
     * El turno abierto de esta caja, si hay.
     *
     * @return HasOne<CajaSesion, $this>
     */
    public function turnoAbierto(): HasOne
    {
        return $this->hasOne(CajaSesion::class)->where('estado', EstadoCajaSesion::Abierta->value);
    }

    /**
     * @param Builder<Caja> $query
     *
     * @return Builder<Caja>
     */
    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activa', true);
    }
}
