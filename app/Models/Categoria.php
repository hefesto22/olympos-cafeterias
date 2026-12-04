<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Categoría del catálogo. Árbol vía parent_id. Dato sembrado (§1.1).
 *
 * @property int $id
 * @property int|null $parent_id
 * @property string $nombre
 * @property string $slug
 * @property int $orden
 * @property bool $activa
 * @property string|null $ganancia % sobre el costo para sugerir el precio (3-dic-2026)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Categoria extends Model
{
    use HasAuditFields;

    protected $table = 'categorias';

    /** @var list<string> */
    protected $fillable = [
        'parent_id',
        'nombre',
        'slug',
        'orden',
        'activa',
        'ganancia',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'activa'   => 'boolean',
            'orden'    => 'integer',
            'ganancia' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Categoria, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Categoria, $this>
     */
    public function hijas(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('orden');
    }

    /**
     * @return HasMany<Producto, $this>
     */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }

    /**
     * @return MorphMany<Imagen, $this>
     */
    public function imagenes(): MorphMany
    {
        return $this->morphMany(Imagen::class, 'imageable');
    }

    /**
     * @param Builder<Categoria> $query
     *
     * @return Builder<Categoria>
     */
    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activa', true)->orderBy('orden');
    }

    /**
     * @param Builder<Categoria> $query
     *
     * @return Builder<Categoria>
     */
    public function scopeRaices(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }
}
