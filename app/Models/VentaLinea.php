<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Dinero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Línea de venta — SNAPSHOT INMUTABLE (§8.4).
 *
 * @property int $id
 * @property int $venta_id
 * @property int $variante_id
 * @property string $descripcion
 * @property string|null $codigo_barra_usado
 * @property string $cantidad
 * @property string $precio_unitario
 * @property string $descuento
 * @property string $tasa_isv
 * @property string $base
 * @property string $isv
 * @property string $total_linea
 * @property string $costo_unitario
 * @property int $orden
 */
class VentaLinea extends Model
{
    protected $table = 'venta_lineas';

    /** @var list<string> */
    protected $fillable = [
        'venta_id', 'variante_id', 'descripcion', 'codigo_barra_usado',
        'cantidad', 'precio_unitario', 'descuento', 'tasa_isv',
        'base', 'isv', 'total_linea', 'costo_unitario', 'orden',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad'        => 'decimal:3',
            'precio_unitario' => 'decimal:2',
            'descuento'       => 'decimal:2',
            'tasa_isv'        => 'decimal:4',
            'base'            => 'decimal:2',
            'isv'             => 'decimal:2',
            'total_linea'     => 'decimal:2',
            'costo_unitario'  => 'decimal:4',
            'orden'           => 'integer',
        ];
    }

    /**
     * Margen congelado de esta línea: lo que se cobró menos lo que costó.
     * Usa los snapshots, no el catálogo actual — ese es el punto.
     */
    public function margen(): string
    {
        $costoTotal = Dinero::multiplicar($this->costo_unitario, $this->cantidad);

        return Dinero::redondear(Dinero::restar($this->base, $costoTotal));
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }

    /**
     * @return HasMany<DevolucionLinea, $this>
     */
    public function devoluciones(): HasMany
    {
        return $this->hasMany(DevolucionLinea::class);
    }

    /**
     * Lo que ya se devolvió de esta línea (4-dic-2026).
     */
    public function cantidadDevuelta(): string
    {
        return Dinero::redondear((string) $this->devoluciones()->sum('cantidad'), 3);
    }

    /**
     * Lo que todavía se puede devolver.
     */
    public function cantidadDevolvible(): string
    {
        return Dinero::redondear(Dinero::restar($this->cantidad, $this->cantidadDevuelta()), 3);
    }

    /**
     * @return HasMany<VentaLineaModificador, $this>
     */
    public function modificadores(): HasMany
    {
        return $this->hasMany(VentaLineaModificador::class, 'venta_linea_id');
    }

    /**
     * Lo que sacó del kardex una caja surtida (6-dic-2026), congelado.
     *
     * @return HasMany<VentaLineaComponente, $this>
     */
    public function componentes(): HasMany
    {
        return $this->hasMany(VentaLineaComponente::class, 'venta_linea_id');
    }
}
