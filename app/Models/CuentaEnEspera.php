<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lo que una clienta va juntando para pagar después (15-dic-2026). NO es una
 * venta: no tiene número, no mueve inventario ni dinero. Es de la tienda, no
 * del turno.
 *
 * @property int $id
 * @property int $tienda_id
 * @property string $nombre
 * @property array<int, array<string, mixed>> $lineas
 * @property string $total
 * @property Carbon $desde
 * @property int|null $creada_por
 * @property int|null $actualizada_por
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tienda $tienda
 */
class CuentaEnEspera extends Model
{
    protected $table = 'cuentas_en_espera';

    /** @var list<string> */
    protected $fillable = ['tienda_id', 'nombre', 'lineas', 'total', 'desde', 'creada_por', 'actualizada_por'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lineas' => 'array',
            'total'  => 'decimal:2',
            'desde'  => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }
}
