<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Extra aplicado a una línea — SNAPSHOT (D5).
 *
 * El nombre y el cargo sobreviven aunque el modificador se borre del menú.
 *
 * @property int $id
 * @property int $venta_linea_id
 * @property int|null $modificador_id
 * @property string $nombre
 * @property string $precio_extra
 */
class VentaLineaModificador extends Model
{
    protected $table = 'venta_linea_modificadores';

    /** @var list<string> */
    protected $fillable = ['venta_linea_id', 'modificador_id', 'nombre', 'precio_extra'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['precio_extra' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<VentaLinea, $this>
     */
    public function linea(): BelongsTo
    {
        return $this->belongsTo(VentaLinea::class, 'venta_linea_id');
    }
}
