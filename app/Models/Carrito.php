<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * El carrito a medio armar de un turno de caja (§8.4).
 *
 * NO es una venta: es lo que la cajera tiene en pantalla. Se reescribe entero
 * con cada toque y desaparece al cobrar. Nada de acá llega a un reporte.
 *
 * @property int $id
 * @property int $caja_sesion_id
 * @property int|null $actualizado_por
 * @property array<int, array<string, mixed>> $lineas
 * @property string|null $cuenta_nombre La cuenta en espera que se retomó (15-dic-2026)
 * @property Carbon|null $cuenta_desde
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Carrito extends Model
{
    protected $table = 'carritos';

    /** @var list<string> */
    protected $fillable = ['caja_sesion_id', 'actualizado_por', 'lineas', 'cuenta_nombre', 'cuenta_desde'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['lineas' => 'array', 'cuenta_desde' => 'datetime'];
    }

    /**
     * @return BelongsTo<CajaSesion, $this>
     */
    public function sesion(): BelongsTo
    {
        return $this->belongsTo(CajaSesion::class, 'caja_sesion_id');
    }
}
