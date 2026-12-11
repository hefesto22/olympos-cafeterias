<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ModoVenta;
use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Sucursal de la instalación (ADR-0002).
 *
 * NO es un tenant: es jerarquía de negocio. El catálogo y los precios son
 * globales; lo que es por tienda son las ventas, las cajas, los correlativos
 * y —cuando llegue el bloque 5— las existencias.
 *
 * @property int $id
 * @property string $codigo
 * @property string $nombre
 * @property string $slug
 * @property string|null $rtn
 * @property string|null $telefono
 * @property string|null $whatsapp
 * @property string|null $direccion
 * @property bool $activa
 * @property bool $catalogo_activo
 * @property bool $catalogo_publicar_por_defecto
 * @property bool $indexable
 * @property bool $permitir_existencia_negativa
 * @property string $redondeo_efectivo
 * @property bool $cai_activo
 * @property bool $factura_a_pedido
 * @property int $ancho_ticket
 * @property bool $imprimir_al_cobrar Abre la impresión del ticket al cobrar (5-dic-2026)
 * @property bool $mayusculas Productos, clientes y proveedores en mayúsculas (6-dic-2026)
 * @property ModoVenta $modo_venta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Tienda extends Model
{
    use HasAuditFields;
    use SoftDeletes;

    protected $table = 'tiendas';

    /** @var list<string> */
    protected $fillable = [
        'codigo',
        'nombre',
        'slug',
        'rtn',
        'telefono',
        'whatsapp',
        'direccion',
        'activa',
        'catalogo_activo',
        'catalogo_publicar_por_defecto',
        'indexable',
        'permitir_existencia_negativa',
        'redondeo_efectivo',
        'cai_activo',
        'factura_a_pedido',
        'ancho_ticket',
        'imprimir_al_cobrar',
        'modo_venta',
        'mayusculas',
    ];

    /**
     * Los defaults de Postgres NO llegan al modelo en memoria tras create()
     * (§9.C6). Sin esto, una tienda recién creada devuelve null en
     * `modo_venta` hasta el próximo refresh, y la pantalla de venta no sabe
     * qué dibujar.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'modo_venta'       => 'menu',
        'factura_a_pedido' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'activa'                        => 'boolean',
            'catalogo_activo'               => 'boolean',
            'catalogo_publicar_por_defecto' => 'boolean',
            'indexable'                     => 'boolean',
            'permitir_existencia_negativa'  => 'boolean',
            'cai_activo'                    => 'boolean',
            'factura_a_pedido'              => 'boolean',
            'ancho_ticket'                  => 'integer',
            'imprimir_al_cobrar'            => 'boolean',
            'mayusculas'                    => 'boolean',
            'modo_venta'                    => ModoVenta::class,
            // decimal:2 devuelve string — §8.3 #1 prohíbe float para dinero.
            'redondeo_efectivo' => 'decimal:2',
        ];
    }

    /**
     * Toda tienda nace con su "Caja 1" (5-dic-2026): sin caja no hay turno.
     */
    protected static function booted(): void
    {
        static::created(function (Tienda $tienda): void {
            $tienda->cajas()->create(['nombre' => 'Caja 1']);
        });
    }

    /**
     * @return HasMany<Caja, $this>
     */
    public function cajas(): HasMany
    {
        return $this->hasMany(Caja::class);
    }

    /**
     * @param Builder<Tienda> $query
     *
     * @return Builder<Tienda>
     */
    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activa', true);
    }

    /**
     * ¿La cajera elige, venta por venta, si sale factura con CAI o recibo?
     *
     * Solo tiene sentido con el CAI encendido: sin CAI no hay factura que
     * elegir y todo sale como ticket interno (§8.5).
     */
    public function eligeFacturaPorVenta(): bool
    {
        return $this->cai_activo && $this->factura_a_pedido;
    }

    /**
     * Tiendas con la vitrina pública encendida (§8.6).
     *
     * @param Builder<Tienda> $query
     *
     * @return Builder<Tienda>
     */
    public function scopeConCatalogo(Builder $query): Builder
    {
        return $query->where('activa', true)->where('catalogo_activo', true);
    }
}
