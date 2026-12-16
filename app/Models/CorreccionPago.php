<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una venta a la que se le corrigió cómo se cobró (15-dic-2026): "puso
 * efectivo pero era a crédito". Append-only (trigger en la base).
 *
 * @property int $id
 * @property int $venta_id
 * @property int $caja_sesion_id
 * @property int $usuario_id
 * @property list<array{forma_pago: string, monto: string, referencia: string|null}> $antes
 * @property list<array{forma_pago: string, monto: string, referencia: string|null}> $despues
 * @property string $motivo
 * @property Carbon $created_at
 * @property-read Venta $venta
 * @property-read User $usuario
 */
class CorreccionPago extends Model
{
    protected $table = 'correcciones_pago';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['venta_id', 'caja_sesion_id', 'usuario_id', 'antes', 'despues', 'motivo'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'antes'      => 'array',
            'despues'    => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
