<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Qué movimiento del kardex tocó qué lote, y cuánto (4-dic-2026).
 * Append-only, como el kardex: una reposición es una fila nueva con
 * `repone_id` apuntando a la salida que devuelve.
 *
 * @property int $id
 * @property int $lote_id
 * @property int $movimiento_inventario_id
 * @property string $cantidad Con signo
 * @property int|null $repone_id
 * @property Carbon|null $created_at
 * @property-read Lote $lote
 * @property-read MovimientoInventario $movimiento
 */
class LoteMovimiento extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'lote_movimientos';

    /** @var list<string> */
    protected $fillable = ['lote_id', 'movimiento_inventario_id', 'cantidad', 'repone_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['cantidad' => 'decimal:3'];
    }

    /**
     * @return BelongsTo<Lote, $this>
     */
    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    /**
     * @return BelongsTo<MovimientoInventario, $this>
     */
    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(MovimientoInventario::class, 'movimiento_inventario_id');
    }
}
