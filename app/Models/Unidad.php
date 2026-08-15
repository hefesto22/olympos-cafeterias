<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Unidad de medida. Dato sembrado (§1.1).
 * v1 vende en enteros; el peso fraccionable es alcance nuevo (§1.3).
 *
 * @property int $id
 * @property string $nombre
 * @property string $abreviatura
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Unidad extends Model
{
    protected $table = 'unidades';

    /** @var list<string> */
    protected $fillable = ['nombre', 'abreviatura'];

    /**
     * @return HasMany<Producto, $this>
     */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }
}
