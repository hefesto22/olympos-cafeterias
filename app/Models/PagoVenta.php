<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FormaPago;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pago de una venta. Pago mixto desde el día uno (§8.4).
 *
 * `monto` es lo que QUEDÓ en la caja: la suma de los pagos es el total de la
 * venta. Lo que la clienta entregó en efectivo va en `recibido`; la
 * diferencia es el vuelto (14-oct-2026, App\Domain\Venta\PagosNetos).
 *
 * @property int $id
 * @property int $venta_id
 * @property FormaPago $forma_pago
 * @property string $monto
 * @property string|null $recibido
 * @property string|null $referencia
 */
class PagoVenta extends Model
{
    protected $table = 'pagos_venta';

    /** @var list<string> */
    protected $fillable = ['venta_id', 'forma_pago', 'monto', 'recibido', 'referencia'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'forma_pago' => FormaPago::class,
            'monto'      => 'decimal:2',
            'recibido'   => 'decimal:2',
        ];
    }

    /**
     * Lo que la clienta puso en la mano de la cajera. Es lo que va en el
     * ticket junto a la forma de pago.
     */
    public function entregado(): string
    {
        return Dinero::redondear($this->recibido ?? $this->monto);
    }

    /**
     * Lo que se le devolvió de ESTE pago. Cero salvo en efectivo.
     */
    public function vuelto(): string
    {
        return Dinero::redondear(Dinero::restar($this->entregado(), $this->monto));
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }
}
