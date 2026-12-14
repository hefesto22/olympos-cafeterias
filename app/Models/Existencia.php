<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Existencia materializada de una variante BASE en una tienda (§8.3 #5).
 *
 * Solo la escribe KardexService, dentro de la misma transacción que el
 * movimiento que la explica. Nada más la toca: ni un Resource, ni un seeder.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $variante_id
 * @property string $cantidad
 * @property string $costo_promedio
 * @property string $valor
 * @property bool $revisar
 * @property-read Tienda $tienda
 * @property-read Variante $variante
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Existencia extends Model
{
    protected $table = 'existencias';

    /** @var list<string> */
    protected $fillable = ['tienda_id', 'variante_id', 'cantidad', 'costo_promedio', 'valor', 'revisar'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad'       => 'decimal:3',
            'costo_promedio' => 'decimal:4',
            'valor'          => 'decimal:2',
            'revisar'        => 'boolean',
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
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }

    /**
     * Lo que hay que mirar: se vendió sin existencia o quedó en negativo.
     *
     * @param Builder<Existencia> $query
     *
     * @return Builder<Existencia>
     */
    public function scopePorRevisar(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('revisar', true)->orWhere('cantidad', '<', 0));
    }

    /**
     * Se vende con pérdida (14-dic-2026): la unidad o alguna de sus
     * presentaciones tiene un precio que no cubre el costo promedio con ISV.
     * El mismo criterio que `AvisosDePrecio::conPerdida`, en SQL: precio y
     * costo con ISV, al centavo. Sin costo todavía no avisa.
     *
     * @param Builder<Existencia> $query
     *
     * @return Builder<Existencia>
     */
    public function scopeConPerdida(Builder $query): Builder
    {
        return $query
            ->where('existencias.costo_promedio', '>', 0)
            ->whereExists(fn (QueryBuilder $sub) => $sub->selectRaw('1')
                ->from('variantes as vp')
                ->where(fn (QueryBuilder $q) => $q->whereColumn('vp.id', 'existencias.variante_id')->orWhereColumn('vp.variante_base_id', 'existencias.variante_id'))
                ->where('vp.activo', true)
                ->whereNull('vp.deleted_at')
                ->where('vp.precio_venta', '>', 0)
                ->whereRaw('vp.precio_venta < round(existencias.costo_promedio * vp.factor_base * (1 + vp.tasa_isv), 2)'));
    }

    /*
    |--------------------------------------------------------------------------
    | Agotados y por agotarse (3-dic-2026)
    |--------------------------------------------------------------------------
    | Tres estados que NO se pisan, para que ningún aviso cuente dos veces la
    | misma fila: por revisar (vendido sin existencia o en negativo), agotado
    | (en cero exacto) y por agotarse (debajo del mínimo de la variante).
    | Lo inactivo no avisa: lo que ya no se vende no hay que pedirlo.
    */

    /**
     * Se terminó: hay que pedir.
     *
     * @param Builder<Existencia> $query
     *
     * @return Builder<Existencia>
     */
    public function scopeAgotadas(Builder $query): Builder
    {
        return $query
            ->where('revisar', false)
            ->where('cantidad', '=', 0)
            ->whereHas('variante', self::seVende(...));
    }

    /**
     * Todavía hay, pero ya bajó del mínimo que fijó la dueña.
     *
     * @param Builder<Existencia> $query
     *
     * @return Builder<Existencia>
     */
    public function scopePorAgotarse(Builder $query): Builder
    {
        return $query
            ->where('revisar', false)
            ->where('cantidad', '>', 0)
            ->whereHas('variante', fn (Builder $variante) => self::seVende($variante)
                ->whereNotNull('variantes.existencia_minima')
                ->whereColumn('existencias.cantidad', '<=', 'variantes.existencia_minima'));
    }

    /**
     * Si esta fila está debajo de su mínimo (para pintarla en la tabla sin
     * otra consulta: la variante ya viene cargada).
     */
    public function estaPorAgotarse(): bool
    {
        $minimo = $this->variante->existencia_minima;

        return $minimo !== null
            && ! $this->revisar
            && Dinero::comparar($this->cantidad, '0') > 0
            && Dinero::comparar($this->cantidad, $minimo) <= 0;
    }

    /**
     * @param Builder<Model> $variante
     *
     * @return Builder<Model>
     */
    private static function seVende(Builder $variante): Builder
    {
        return $variante->where('variantes.activo', true)
            ->whereHas('producto', fn (Builder $producto) => $producto->where('productos.activo', true));
    }
}
