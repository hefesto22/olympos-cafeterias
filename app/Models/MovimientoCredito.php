<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TipoMovimientoCredito;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un renglón de la cuenta de crédito de un cliente (5-dic-2026).
 *
 * Append-only (trigger en la base), como el kardex: lo que se corrige, se
 * corrige con otro renglón de signo contrario. `saldo_resultante` es lo que
 * quedó debiendo después de este renglón.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $cliente_id
 * @property TipoMovimientoCredito $tipo
 * @property string $monto
 * @property string $saldo_resultante
 * @property Carbon $fecha_operacion
 * @property int|null $venta_id
 * @property int|null $abono_id
 * @property int|null $devolucion_id
 * @property int $usuario_id
 * @property string $descripcion
 * @property Carbon $created_at
 * @property-read Cliente $cliente
 * @property-read Venta|null $venta
 * @property-read AbonoCredito|null $abono
 * @property-read Devolucion|null $devolucion
 * @property-read User $usuario
 */
class MovimientoCredito extends Model
{
    protected $table = 'movimientos_credito';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'tienda_id', 'cliente_id', 'tipo', 'monto', 'saldo_resultante', 'fecha_operacion',
        'venta_id', 'abono_id', 'devolucion_id', 'usuario_id', 'descripcion',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo'             => TipoMovimientoCredito::class,
            'monto'            => 'decimal:2',
            'saldo_resultante' => 'decimal:2',
            'fecha_operacion'  => 'date',
            'created_at'       => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Cliente, $this>
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    /**
     * @return BelongsTo<AbonoCredito, $this>
     */
    public function abono(): BelongsTo
    {
        return $this->belongsTo(AbonoCredito::class, 'abono_id');
    }

    /**
     * @return BelongsTo<Devolucion, $this>
     */
    public function devolucion(): BelongsTo
    {
        return $this->belongsTo(Devolucion::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
