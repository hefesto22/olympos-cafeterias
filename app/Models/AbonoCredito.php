<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FormaAbono;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un abono a la cuenta de crédito de un cliente (5-dic-2026).
 *
 * No se edita: se anula con motivo, y la anulación vuelve a subir el saldo
 * con un movimiento propio. El saldo de antes y de después quedan copiados
 * para que reimprimir el recibo dé siempre el mismo papel.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $cliente_id
 * @property int|null $caja_sesion_id
 * @property int $usuario_id
 * @property string $numero
 * @property Carbon $fecha_operacion
 * @property FormaAbono $forma_pago
 * @property string $monto
 * @property string|null $referencia
 * @property string $saldo_anterior
 * @property string $saldo_despues
 * @property Carbon|null $anulado_en
 * @property int|null $anulado_por
 * @property string|null $motivo_anulacion
 * @property string $idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tienda $tienda
 * @property-read Cliente $cliente
 * @property-read CajaSesion|null $cajaSesion
 * @property-read User $usuario
 * @property-read User|null $anuladoPor
 */
class AbonoCredito extends Model
{
    protected $table = 'abonos_credito';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id', 'cliente_id', 'caja_sesion_id', 'usuario_id', 'numero', 'fecha_operacion',
        'forma_pago', 'monto', 'referencia', 'saldo_anterior', 'saldo_despues',
        'anulado_en', 'anulado_por', 'motivo_anulacion', 'idempotency_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion' => 'date',
            'forma_pago'      => FormaAbono::class,
            'monto'           => 'decimal:2',
            'saldo_anterior'  => 'decimal:2',
            'saldo_despues'   => 'decimal:2',
            'anulado_en'      => 'datetime',
        ];
    }

    public function estaAnulado(): bool
    {
        return $this->anulado_en !== null;
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return BelongsTo<Cliente, $this>
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * @return BelongsTo<CajaSesion, $this>
     */
    public function cajaSesion(): BelongsTo
    {
        return $this->belongsTo(CajaSesion::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }
}
