<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Marca del producto. Dato sembrado, nullable en `productos` a propósito:
 * una cafetería casi no las usa, una perfumería vive de ellas.
 *
 * @property int $id
 * @property string $nombre
 * @property string $slug
 * @property bool $activa
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Marca extends Model
{
    use HasAuditFields;

    protected $table = 'marcas';

    /** @var list<string> */
    protected $fillable = ['nombre', 'slug', 'activa'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    /**
     * @return HasMany<Producto, $this>
     */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }

    /**
     * @param Builder<Marca> $query
     *
     * @return Builder<Marca>
     */
    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activa', true);
    }
}
