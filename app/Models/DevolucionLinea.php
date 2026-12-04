<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lo que se devolvió de una línea de la venta (4-dic-2026). Montos
 * congelados al devolver, igual que la línea de venta (§8.4).
 *
 * @property int $id
 * @property int $devolucion_id
 * @property int $venta_linea_id
 * @property int $variante_id
 * @property string $descripcion
 * @property string $cantidad
 * @property string $tasa_isv
 * @property string $base
 * @property string $isv
 * @property string $total
 * @property string $costo_unitario
 * @property bool $al_estante
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Devolucion $devolucion
 * @property-read VentaLinea $ventaLinea
 */
class DevolucionLinea extends Model
{
    protected $table = 'devolucion_lineas';

    /** @var list<string> */
    protected $fillable = [
        'devolucion_id', 'venta_linea_id', 'variante_id', 'descripcion', 'cantidad', 'tasa_isv',
        'base', 'isv', 'total', 'costo_unitario', 'al_estante',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad'       => 'decimal:3',
            'tasa_isv'       => 'decimal:4',
            'base'           => 'decimal:2',
            'isv'            => 'decimal:2',
            'total'          => 'decimal:2',
            'costo_unitario' => 'decimal:4',
            'al_estante'     => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Devolucion, $this>
     */
    public function devolucion(): BelongsTo
    {
        return $this->belongsTo(Devolucion::class);
    }

    /**
     * @return BelongsTo<VentaLinea, $this>
     */
    public function ventaLinea(): BelongsTo
    {
        return $this->belongsTo(VentaLinea::class);
    }
}
