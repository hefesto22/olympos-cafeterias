<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FormaPago;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pago de una venta. Pago mixto desde el día uno (§8.4).
 *
 * @property int $id
 * @property int $venta_id
 * @property FormaPago $forma_pago
 * @property string $monto
 * @property string|null $referencia
 */
class PagoVenta extends Model
{
    protected $table = 'pagos_venta';

    /** @var list<string> */
    protected $fillable = ['venta_id', 'forma_pago', 'monto', 'referencia'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'forma_pago' => FormaPago::class,
            'monto'      => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }
}
