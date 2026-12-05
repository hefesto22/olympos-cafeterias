<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Dinero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una devolución de parte (o todo) de una venta cobrada (4-dic-2026).
 *
 * Append-only como la venta: no se edita ni se anula. El efectivo salió de
 * la caja del turno `caja_sesion_id`; si la venta fue con factura, el
 * `numero_fiscal` es el de la NOTA DE CRÉDITO, con su CAI congelado.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $venta_id
 * @property int $caja_sesion_id
 * @property int $usuario_id
 * @property string $numero
 * @property Carbon $fecha_operacion
 * @property string $motivo
 * @property string $base_imponible
 * @property string $isv
 * @property string $total
 * @property string $costo_repuesto
 * @property string $a_credito Lo que bajó el saldo del cliente en vez de salir en efectivo (5-dic-2026)
 * @property int|null $cai_id
 * @property string|null $numero_fiscal
 * @property string|null $cai_codigo
 * @property string|null $cai_rango_desde
 * @property string|null $cai_rango_hasta
 * @property Carbon|null $cai_fecha_limite
 * @property string $idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tienda $tienda
 * @property-read Venta $venta
 * @property-read CajaSesion $cajaSesion
 * @property-read User $usuario
 */
class Devolucion extends Model
{
    protected $table = 'devoluciones';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id', 'venta_id', 'caja_sesion_id', 'usuario_id', 'numero', 'fecha_operacion', 'motivo',
        'base_imponible', 'isv', 'total', 'costo_repuesto', 'a_credito',
        'cai_id', 'numero_fiscal', 'cai_codigo', 'cai_rango_desde', 'cai_rango_hasta', 'cai_fecha_limite',
        'idempotency_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion'  => 'date',
            'cai_fecha_limite' => 'date',
            'base_imponible'   => 'decimal:2',
            'isv'              => 'decimal:2',
            'total'            => 'decimal:2',
            'a_credito'        => 'decimal:2',
            'costo_repuesto'   => 'decimal:2',
        ];
    }

    public function esNotaDeCredito(): bool
    {
        return $this->numero_fiscal !== null;
    }

    /**
     * Lo que salió en efectivo de la caja: el total menos lo que bajó el
     * saldo de crédito del cliente (5-dic-2026).
     */
    public function enEfectivo(): string
    {
        return Dinero::redondear(Dinero::restar($this->total, $this->a_credito ?? '0'));
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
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
     * @return HasMany<DevolucionLinea, $this>
     */
    public function lineas(): HasMany
    {
        return $this->hasMany(DevolucionLinea::class)->orderBy('id');
    }
}
