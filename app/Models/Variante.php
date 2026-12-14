<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\Negocio;
use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 * @property int|null $variante_base_id Presentación que lleva la existencia (13-oct-2026)
 * @property string $factor_base Cuántas de la base trae esta presentación
 * @property string|null $ganancia % sobre el costo de esta presentación; null = la del producto (5-dic-2026)
 * @property string|null $existencia_minima Debajo de esto avisa por agotarse; null = sin aviso (3-dic-2026)
 * @property bool $activo
 * @property bool $se_vende Sale en caja; false = solo se compra (14-dic-2026)
 * @property bool $se_compra Se ofrece en Entradas (14-dic-2026)
 * @property-read Variante|null $base
 * @property-read Collection<int, VarianteComponente> $componentes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Variante extends Model
{
    use HasAuditFields;
    use SoftDeletes;

    /**
     * La caja surtida dentro de un producto con sabores (6-dic-2026). No sale
     * de la combinación de atributos: es una sola por producto.
     */
    public const CLAVE_SURTIDA = 'surtida';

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
        'variante_base_id',
        'factor_base',
        'existencia_minima',
        'ganancia',
        'activo',
        'se_vende',
        'se_compra',
    ];

    /**
     * Defaults de la base que tienen que existir en memoria tras create()
     * (§9.C6): KardexService lee el factor de una variante recién creada.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'factor_base' => '1.000',
        'se_vende'    => true,
        'se_compra'   => true,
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
            'factor_base'         => 'decimal:3',
            'existencia_minima'   => 'decimal:3',
            'ganancia'            => 'decimal:2',
            'activo'              => 'boolean',
            'se_vende'            => 'boolean',
            'se_compra'           => 'boolean',
        ];
    }

    /**
     * 5-dic-2026, súper: "los productos no aparecen en existencias hasta el
     * primer ingreso, y no se pueden manejar". Un producto que lleva
     * inventario nace con su fila en cero en cada tienda: así sale en
     * Existencias y se le puede cargar lo que hay con Ajustar.
     */
    protected static function booted(): void
    {
        static::saved(static function (Variante $variante): void {
            if ($variante->variante_base_id !== null || ! $variante->controla_existencia) {
                return;
            }

            // En la cafetería no hay pantalla de inventario (C1).
            if (! Negocio::actual()->usa('inventario')) {
                return;
            }

            // Solo al crearla o al encenderle el inventario, no en cada cambio de precio.
            if (! $variante->wasRecentlyCreated && ! $variante->wasChanged('controla_existencia')) {
                return;
            }

            $ahora = Carbon::now();
            $costo = Dinero::comparar($variante->costo ?? '0', '0') > 0 ? Dinero::redondear($variante->costo, 4) : '0';

            foreach (Tienda::query()->pluck('id') as $tiendaId) {
                // insertOrIgnore: si ya hay fila (o la crea otra caja), no se toca.
                Existencia::query()->insertOrIgnore([
                    'tienda_id'      => $tiendaId,
                    'variante_id'    => $variante->id,
                    'cantidad'       => '0',
                    'costo_promedio' => $costo,
                    'valor'          => '0',
                    'revisar'        => false,
                    'created_at'     => $ahora,
                    'updated_at'     => $ahora,
                ]);
            }
        });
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
     * La presentación de la que descuenta esta (13-oct-2026). El fardo de 24
     * apunta a la Coca suelta; la Coca suelta no apunta a nada.
     *
     * @return BelongsTo<Variante, $this>
     */
    public function base(): BelongsTo
    {
        return $this->belongsTo(Variante::class, 'variante_base_id');
    }

    /**
     * Las presentaciones que descuentan de esta.
     *
     * @return HasMany<Variante, $this>
     */
    public function presentaciones(): HasMany
    {
        return $this->hasMany(Variante::class, 'variante_base_id');
    }

    /**
     * La existencia por tienda (14-dic-2026: el listado de precios muestra el
     * costo y lo que hay sin un query por fila).
     *
     * @return HasMany<Existencia, $this>
     */
    public function existencias(): HasMany
    {
        return $this->hasMany(Existencia::class);
    }

    /**
     * Los empaques activos que usan el código de barras de esta (5-dic-2026):
     * "es un solo producto con sus presentaciones, no hay necesidad de un
     * código para cada una". La arroba y el quintal sin código propio. Al
     * escanear el código de la libra, la caja y la entrada preguntan cuál.
     *
     * Vacío si esta es un empaque, o si cada empaque trae el suyo (el fardo
     * con su código de fábrica entra directo).
     *
     * @return Collection<int, Variante>
     */
    public function empaquesSinCodigoPropio(): Collection
    {
        if ($this->variante_base_id !== null) {
            return new Collection;
        }

        return self::query()
            ->activas()
            ->where('variante_base_id', $this->id)
            ->whereDoesntHave('codigoPrincipal')
            ->orderBy('factor_base')
            ->get();
    }

    /**
     * Cuánto trae esta presentación, con palabras: "12 unidades", "100
     * libras". Null si no es empaque de otra. Necesita `producto.unidad`
     * cargado; si no está, lo carga (un query).
     */
    public function contenidoEnTexto(): ?string
    {
        if ($this->variante_base_id === null) {
            return null;
        }

        $unidad = $this->producto->unidad;

        return $unidad instanceof Unidad
            ? $unidad->enTexto($this->factor_base)
            : Cantidad::formatear($this->factor_base);
    }

    /**
     * La variante que lleva la existencia de esta: ella misma si no tiene
     * base. El kardex siempre se escribe sobre ESTA.
     */
    public function varianteDeExistencia(): Variante
    {
        if ($this->variante_base_id === null) {
            return $this;
        }

        $base = $this->base;

        return $base instanceof Variante ? $base : $this;
    }

    /**
     * Lo que trae si es una caja surtida (6-dic-2026). Vacío en todo lo demás.
     *
     * @return HasMany<VarianteComponente, $this>
     */
    public function componentes(): HasMany
    {
        return $this->hasMany(VarianteComponente::class, 'variante_id')->orderBy('id');
    }

    /**
     * ¿Es una caja surtida? No lleva existencia propia: al venderla sale de
     * cada producto que trae. Usa la relación si ya viene cargada.
     */
    public function esSurtida(): bool
    {
        return $this->relationLoaded('componentes')
            ? $this->componentes->isNotEmpty()
            : $this->componentes()->exists();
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
