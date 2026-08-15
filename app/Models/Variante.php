<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * LA VARIANTE ES LA UNIDAD REAL DE NEGOCIO (§8.2).
 *
 * Precio, costo, tasa de ISV y códigos de barra viven aquí, nunca en el
 * producto. Un producto sin atributos de variante tiene una variante única
 * implícita con `clave_atributos = ''`.
 *
 * @property int $id
 * @property int $producto_id
 * @property string $sku
 * @property string|null $nombre_variante
 * @property string $clave_atributos
 * @property string $precio_venta Con ISV incluido (§8.3 #2)
 * @property string $costo Digitado a mano (C2)
 * @property string $tasa_isv
 * @property bool $controla_existencia
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Variante extends Model
{
    use HasAuditFields;
    use SoftDeletes;

    protected $table = 'variantes';

    /** @var list<string> */
    protected $fillable = [
        'producto_id',
        'sku',
        'nombre_variante',
        'clave_atributos',
        'precio_venta',
        'costo',
        'tasa_isv',
        'controla_existencia',
        'activo',
    ];

    /**
     * decimal:N devuelve STRING, no float. §8.3 #1 prohíbe float y double
     * para dinero: los cálculos van con bcmath sobre strings.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'precio_venta'        => 'decimal:2',
            'costo'               => 'decimal:4',
            'tasa_isv'            => 'decimal:4',
            'controla_existencia' => 'boolean',
            'activo'              => 'boolean',
        ];
    }

    /**
     * Construye la clave del único compuesto a partir de los ids de
     * atributo_valores. Ordenada para que {7,3} y {3,7} den la misma clave —
     * si no, se cuela un latte de 12 oz duplicado y la cajera ve dos botones
     * idénticos en la pantalla de venta.
     *
     * Cadena vacía = variante única implícita.
     *
     * @param array<int, int> $atributoValorIds
     */
    public static function construirClaveAtributos(array $atributoValorIds): string
    {
        if ($atributoValorIds === []) {
            return '';
        }

        $ids = array_values(array_unique(array_map(intval(...), $atributoValorIds)));
        sort($ids);

        return implode('-', $ids);
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    /**
     * @return BelongsToMany<AtributoValor, $this>
     */
    public function valores(): BelongsToMany
    {
        return $this->belongsToMany(AtributoValor::class, 'variante_valores');
    }

    /**
     * @return HasMany<CodigoBarra, $this>
     */
    public function codigosBarra(): HasMany
    {
        return $this->hasMany(CodigoBarra::class);
    }

    /**
     * El código que se imprime en la etiqueta y en el ticket.
     *
     * @return HasOne<CodigoBarra, $this>
     */
    public function codigoPrincipal(): HasOne
    {
        return $this->hasOne(CodigoBarra::class)->where('es_principal', true);
    }

    /**
     * @return MorphMany<Imagen, $this>
     */
    public function imagenes(): MorphMany
    {
        return $this->morphMany(Imagen::class, 'imageable')->orderBy('orden');
    }

    /**
     * @param Builder<Variante> $query
     *
     * @return Builder<Variante>
     */
    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    /**
     * Solo las variantes que sí llevan kardex (C1).
     * En la cafetería este scope no devuelve nada, y está bien.
     *
     * @param Builder<Variante> $query
     *
     * @return Builder<Variante>
     */
    public function scopeConInventario(Builder $query): Builder
    {
        return $query->where('controla_existencia', true);
    }
}
