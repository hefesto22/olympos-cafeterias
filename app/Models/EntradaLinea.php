<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lo que trajo el proveedor, en la presentación en que lo trajo: 10 fardos a
 * L 300.00 cada uno. El kardex lo convierte a la base (240 Cocas a L 12.50).
 *
 * @property int $id
 * @property int $entrada_id
 * @property int $variante_id
 * @property string $descripcion
 * @property string $cantidad
 * @property string|null $costo_factura Como viene en la factura; null en las de antes del 10-dic-2026
 * @property string $descuento
 * @property string|null $importe Lo pagado por la línea; null en las de antes del 10-dic-2026
 * @property string $flete Su parte del flete de la entrada
 * @property string|null $tasa_isv La que se le quitó al costo; null si se escribió sin ISV
 * @property string $costo_unitario El que entró al kardex
 * @property string $subtotal
 * @property Carbon|null $fecha_vencimiento Solo si el producto controla vencimiento (4-dic-2026)
 * @property string|null $lote
 * @property-read Entrada $entrada
 * @property-read Variante $variante
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EntradaLinea extends Model
{
    protected $table = 'entrada_lineas';

    /** @var list<string> */
    protected $fillable = [
        'entrada_id', 'variante_id', 'descripcion', 'cantidad', 'costo_factura', 'descuento', 'importe', 'flete', 'tasa_isv',
        'costo_unitario', 'subtotal', 'fecha_vencimiento', 'lote',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad'          => 'decimal:3',
            'costo_factura'     => 'decimal:4',
            'descuento'         => 'decimal:2',
            'importe'           => 'decimal:2',
            'flete'             => 'decimal:2',
            'tasa_isv'          => 'decimal:4',
            'costo_unitario'    => 'decimal:4',
            'subtotal'          => 'decimal:2',
            'fecha_vencimiento' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Entrada, $this>
     */
    public function entrada(): BelongsTo
    {
        return $this->belongsTo(Entrada::class);
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }
}
