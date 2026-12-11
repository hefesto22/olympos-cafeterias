<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que una caja surtida sacó del kardex al venderse — SNAPSHOT (§8.4).
 *
 * La caja puede cambiar de reparto mañana; la devolución de la venta de hoy
 * devuelve esto, al costo con que salió.
 *
 * @property int $id
 * @property int $venta_linea_id
 * @property int $variante_id
 * @property string $cantidad Total de la línea entera, no por caja
 * @property string $costo_unitario
 */
class VentaLineaComponente extends Model
{
    protected $table = 'venta_linea_componentes';

    /** @var list<string> */
    protected $fillable = ['venta_linea_id', 'variante_id', 'cantidad', 'costo_unitario'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['cantidad' => 'decimal:3', 'costo_unitario' => 'decimal:4'];
    }

    /**
     * @return BelongsTo<VentaLinea, $this>
     */
    public function linea(): BelongsTo
    {
        return $this->belongsTo(VentaLinea::class, 'venta_linea_id');
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class)->withTrashed();
    }
}
