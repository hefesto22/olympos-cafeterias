<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\GuardaEnMayusculas;
use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Producto padre del catálogo (§8.2).
 *
 * PROHIBIDAS LAS COLUMNAS DE RUBRO (§1.1): lo específico vive en atributos.
 * SIN tienda_id: el catálogo es global a la instalación (§8.7 #2).
 *
 * @property int $id
 * @property int $tipo_producto_id
 * @property int $categoria_id
 * @property int|null $marca_id
 * @property int $unidad_id
 * @property string $nombre
 * @property string $slug
 * @property string|null $descripcion
 * @property bool $activo
 * @property bool $publicar_en_catalogo
 * @property int $orden_menu
 * @property string|null $ganancia % sobre el costo, la general del producto (5-dic-2026: ya no hay de categoría)
 * @property bool $controla_vencimiento Lleva lotes con fecha de vencimiento (4-dic-2026)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Producto extends Model
{
    use GuardaEnMayusculas;
    use HasAuditFields;
    use SoftDeletes;

    protected $table = 'productos';

    /** @var list<string> */
    protected $fillable = [
        'tipo_producto_id',
        'categoria_id',
        'marca_id',
        'unidad_id',
        'nombre',
        'slug',
        'descripcion',
        'activo',
        'publicar_en_catalogo',
        'orden_menu',
        'ganancia',
        'controla_vencimiento',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'activo'               => 'boolean',
            'publicar_en_catalogo' => 'boolean',
            'orden_menu'           => 'integer',
            'ganancia'             => 'decimal:2',
            'controla_vencimiento' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<TipoProducto, $this>
     */
    public function tipoProducto(): BelongsTo
    {
        return $this->belongsTo(TipoProducto::class);
    }

    /**
     * @return BelongsTo<Categoria, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    /**
     * @return BelongsTo<Marca, $this>
     */
    public function marca(): BelongsTo
    {
        return $this->belongsTo(Marca::class);
    }

    /**
     * @return BelongsTo<Unidad, $this>
     */
    public function unidad(): BelongsTo
    {
        return $this->belongsTo(Unidad::class);
    }

    /**
     * @return HasMany<Variante, $this>
     */
    public function variantes(): HasMany
    {
        return $this->hasMany(Variante::class);
    }

    /**
     * @return MorphMany<Imagen, $this>
     */
    public function imagenes(): MorphMany
    {
        return $this->morphMany(Imagen::class, 'imageable')->orderBy('orden');
    }

    /**
     * La foto de la tarjeta del menú y de la pantalla de venta.
     * MorphOne para poder hacer eager loading sin traer todas las imágenes.
     *
     * @return MorphOne<Imagen, $this>
     */
    public function imagenPrincipal(): MorphOne
    {
        return $this->morphOne(Imagen::class, 'imageable')->where('es_principal', true);
    }

    /**
     * Productos visibles en la vitrina pública (§8.6 · §9.G).
     *
     * Se usa en la ÚNICA ruta expuesta a internet abierto: no filtra por
     * permisos ni por usuario, así que el scope es la última línea de defensa
     * contra publicar algo que la dueña no marcó.
     *
     * @param Builder<Producto> $query
     *
     * @return Builder<Producto>
     */
    public function scopePublicados(Builder $query): Builder
    {
        return $query
            ->where('activo', true)
            ->where('publicar_en_catalogo', true)
            ->orderBy('orden_menu');
    }

    /**
     * @param Builder<Producto> $query
     *
     * @return Builder<Producto>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    /**
     * Lo que se guarda en mayúsculas si la tienda lo pide (6-dic-2026).
     *
     * @return list<string>
     */
    public function camposEnMayusculas(): array
    {
        return ['nombre', 'descripcion'];
    }
}
