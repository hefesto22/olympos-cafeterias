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
 * Tipo de producto — el corazón del catálogo universal (§8.2).
 *
 * Define qué atributos aplican y qué grupos de modificadores se ofrecen.
 * NO es global de la instalación: varios tipos vivos en la misma tienda.
 *
 * @property int $id
 * @property string $nombre
 * @property string $slug
 * @property int $orden
 * @property bool $activo
 * @property bool $es_surtido Sus productos traen otros adentro (6-dic-2026)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TipoProducto extends Model
{
    use HasAuditFields;

    protected $table = 'tipos_producto';

    /** @var list<string> */
    protected $fillable = ['nombre', 'slug', 'orden', 'activo', 'es_surtido'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['activo' => 'boolean', 'orden' => 'integer', 'es_surtido' => 'boolean'];
    }

    /**
     * ¿Los productos de este tipo son cajas surtidas? (6-dic-2026). El
     * formulario de producto lo pregunta al elegir el tipo.
     */
    public static function esSurtido(mixed $id): bool
    {
        return is_numeric($id) && (bool) self::query()->whereKey((int) $id)->value('es_surtido');
    }

    /**
     * @return HasMany<Atributo, $this>
     */
    public function atributos(): HasMany
    {
        return $this->hasMany(Atributo::class)->orderBy('orden');
    }

    /**
     * Solo los atributos que multiplican el inventario en variantes.
     * Es la lista que genera las combinaciones al guardar un producto.
     *
     * @return HasMany<Atributo, $this>
     */
    public function atributosDeVariante(): HasMany
    {
        return $this->atributos()->where('genera_variante', true);
    }

    /**
     * @return HasMany<Producto, $this>
     */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }

    /**
     * @return BelongsToMany<GrupoModificador, $this>
     */
    public function gruposModificador(): BelongsToMany
    {
        return $this->belongsToMany(
            GrupoModificador::class,
            'grupo_modificador_tipo_producto'
        )->withPivot('orden')->orderBy('grupo_modificador_tipo_producto.orden');
    }

    /**
     * @param Builder<TipoProducto> $query
     *
     * @return Builder<TipoProducto>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true)->orderBy('orden');
    }
}
