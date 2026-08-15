<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Grupo de modificadores (D5). CAPACIDAD UNIVERSAL, no de cafetería.
 *
 * "Tipo de leche", "Extras", "Envoltura de regalo". Cuelga de tipos_producto
 * en muchos a muchos, igual que los atributos cuelgan del tipo.
 *
 * @property int $id
 * @property string $nombre
 * @property string $slug
 * @property int $min_selecciones
 * @property int $max_selecciones
 * @property int $orden
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class GrupoModificador extends Model
{
    use HasAuditFields;

    protected $table = 'grupos_modificador';

    /** @var list<string> */
    protected $fillable = [
        'nombre',
        'slug',
        'min_selecciones',
        'max_selecciones',
        'orden',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_selecciones' => 'integer',
            'max_selecciones' => 'integer',
            'orden'           => 'integer',
            'activo'          => 'boolean',
        ];
    }

    /**
     * Un grupo obligatorio no deja cerrar la línea sin elegir.
     */
    public function esObligatorio(): bool
    {
        return $this->min_selecciones >= 1;
    }

    /**
     * true = se pinta como casillas múltiples; false = como radio.
     */
    public function permiteMultiple(): bool
    {
        return $this->max_selecciones > 1;
    }

    /**
     * @return HasMany<Modificador, $this>
     */
    public function modificadores(): HasMany
    {
        return $this->hasMany(Modificador::class)->orderBy('orden');
    }

    /**
     * @return BelongsToMany<TipoProducto, $this>
     */
    public function tiposProducto(): BelongsToMany
    {
        return $this->belongsToMany(
            TipoProducto::class,
            'grupo_modificador_tipo_producto'
        )->withPivot('orden');
    }

    /**
     * @param Builder<GrupoModificador> $query
     *
     * @return Builder<GrupoModificador>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true)->orderBy('orden');
    }
}
