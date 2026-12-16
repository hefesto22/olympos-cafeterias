<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoVenta;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Venta (§8.4). `borrador → cobrada → (anulada)`.
 *
 * `cobrada` es append-only: no se edita ni se borra.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $caja_sesion_id
 * @property int $cajero_id
 * @property int|null $cliente_id
 * @property string|null $cliente_nombre
 * @property string|null $cliente_rtn
 * @property string|null $cliente_dni Identidad (13 dígitos) cuando no hay RTN (5-dic-2026)
 * @property string|null $numero
 * @property int|null $cai_id
 * @property string|null $numero_fiscal
 * @property string|null $cai_codigo
 * @property string|null $cai_rango_desde
 * @property string|null $cai_rango_hasta
 * @property Carbon|null $cai_fecha_limite
 * @property Carbon $fecha_operacion
 * @property string $subtotal
 * @property string $descuento
 * @property string $base_imponible
 * @property string $isv
 * @property string $total
 * @property EstadoVenta $estado
 * @property string|null $idempotency_key
 * @property Carbon|null $cobrada_en
 * @property Carbon|null $anulada_en
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 */
class Venta extends Model
{
    protected $table = 'ventas';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id', 'caja_sesion_id', 'cajero_id', 'numero', 'fecha_operacion',
        // §8.5: a nombre de quién se emitió, congelado igual que el CAI.
        'cliente_id', 'cliente_nombre', 'cliente_rtn', 'cliente_dni',
        'subtotal', 'descuento', 'base_imponible', 'isv', 'total', 'estado',
        'idempotency_key', 'cobrada_en', 'anulada_en', 'anulada_por', 'motivo_anulacion',
        // §8.5: el número fiscal y su respaldo, copiados al cobrar. `cai_id`
        // solo traza; el papel se arma con el snapshot (ver la migración).
        'cai_id', 'numero_fiscal', 'cai_codigo', 'cai_rango_desde',
        'cai_rango_hasta', 'cai_fecha_limite',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion'  => 'date',
            'cai_fecha_limite' => 'date',
            'cobrada_en'       => 'datetime',
            'anulada_en'       => 'datetime',
            'subtotal'         => 'decimal:2',
            'descuento'        => 'decimal:2',
            'base_imponible'   => 'decimal:2',
            'isv'              => 'decimal:2',
            'total'            => 'decimal:2',
            'estado'           => EstadoVenta::class,
        ];
    }

    /**
     * El CAI con el que se emitió. Sirve para trazar y reportar — NUNCA para
     * armar el ticket: para eso están las columnas copiadas (§8.4).
     *
     * @return BelongsTo<Cai, $this>
     */
    public function cai(): BelongsTo
    {
        return $this->belongsTo(Cai::class);
    }

    /**
     * Un documento es fiscal si llevó número del CAI. No se pregunta por el
     * toggle de la tienda: ese cambia, y una factura emitida hace tres meses
     * sigue siendo una factura aunque hoy el CAI esté apagado.
     */
    public function esFiscal(): bool
    {
        return $this->numero_fiscal !== null;
    }

    public function esEditable(): bool
    {
        return ! $this->estado->esInmutable();
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return BelongsTo<CajaSesion, $this>
     */
    public function cajaSesion(): BelongsTo
    {
        return $this->belongsTo(CajaSesion::class, 'caja_sesion_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cajero(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cajero_id');
    }

    /**
     * A quién se le facturó. Sirve para buscar el histórico de un cliente —
     * NUNCA para armar el papel: para eso están las columnas copiadas (§8.4).
     *
     * @return BelongsTo<Cliente, $this>
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * ¿Salió a nombre de alguien? Una venta a público general no lleva nada.
     */
    public function esNominativa(): bool
    {
        return $this->cliente_nombre !== null;
    }

    /**
     * Quién anuló. Nullable porque la mayoría de las ventas no se anulan —
     * pero cuando pasa, el nombre importa tanto como el motivo: anular sin
     * usuario es por donde se roba (§8.4).
     *
     * @return BelongsTo<User, $this>
     */
    public function anuladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    /**
     * @return HasMany<VentaLinea, $this>
     */
    public function lineas(): HasMany
    {
        return $this->hasMany(VentaLinea::class)->orderBy('orden');
    }

    /**
     * @return HasMany<Devolucion, $this>
     */
    public function devoluciones(): HasMany
    {
        return $this->hasMany(Devolucion::class);
    }

    /**
     * @return HasMany<PagoVenta, $this>
     */
    public function pagos(): HasMany
    {
        return $this->hasMany(PagoVenta::class);
    }

    /**
     * Las veces que se corrigió cómo se cobró (15-dic-2026).
     *
     * @return HasMany<CorreccionPago, $this>
     */
    public function correccionesPago(): HasMany
    {
        return $this->hasMany(CorreccionPago::class)->orderBy('id');
    }

    /**
     * El vuelto que se dio al cobrar: lo entregado menos lo que quedó en la
     * caja, sumado por pago (14-oct-2026). Sale de los pagos y no de una
     * columna aparte para que no haya dos números que puedan contradecirse.
     */
    public function vuelto(): string
    {
        return Dinero::redondear(Dinero::sumar('0', ...$this->pagos
            ->map(static fn (PagoVenta $pago): string => $pago->vuelto())
            ->all()));
    }

    /**
     * @param Builder<Venta> $query
     *
     * @return Builder<Venta>
     */
    public function scopeCobradas(Builder $query): Builder
    {
        return $query->where('estado', EstadoVenta::Cobrada);
    }

    /**
     * Reportes del día: SIEMPRE por fecha_operacion, nunca por created_at
     * (§7.5). La venta de las 7 pm caería en el día siguiente si el servidor
     * está en UTC.
     *
     * @param Builder<Venta> $query
     *
     * @return Builder<Venta>
     */
    public function scopeDelDia(Builder $query, string $fecha): Builder
    {
        return $query->whereDate('fecha_operacion', $fecha);
    }
}
