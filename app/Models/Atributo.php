<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Atributo de un tipo de producto (§8.2).
 *
 * `genera_variante` es la primera pregunta al modelar cualquier rubro:
 *  - true  → cada combinación produce una variante con SKU, precio y costo.
 *  - false → ficha informativa; no multiplica nada.
 *
 * @property int $id
 * @property int $tipo_producto_id
 * @property string $nombre
 * @property int $orden
 * @property bool $genera_variante
 * @property bool $valores_libres Los valores se escriben en el producto: sabores (6-dic-2026)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Atributo extends Model
{
    protected $table = 'atributos';

    /** @var list<string> */
    protected $fillable = ['tipo_producto_id', 'nombre', 'orden', 'genera_variante', 'valores_libres'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['genera_variante' => 'boolean', 'orden' => 'integer', 'valores_libres' => 'boolean'];
    }

    /**
     * @return BelongsTo<TipoProducto, $this>
     */
    public function tipoProducto(): BelongsTo
    {
        return $this->belongsTo(TipoProducto::class);
    }

    /**
     * @return HasMany<AtributoValor, $this>
     */
    public function valores(): HasMany
    {
        return $this->hasMany(AtributoValor::class)->orderBy('orden');
    }

    /**
     * @param Builder<Atributo> $query
     *
     * @return Builder<Atributo>
     */
    public function scopeDeVariante(Builder $query): Builder
    {
        return $query->where('genera_variante', true)->orderBy('orden');
    }
}
