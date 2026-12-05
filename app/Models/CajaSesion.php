<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoCajaSesion;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Sesión (turno) de caja (§8.4).
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $caja_id Puesto de cobro (5-dic-2026)
 * @property int $usuario_id
 * @property Carbon $fecha_operacion
 * @property Carbon $abierta_en
 * @property Carbon|null $cerrada_en
 * @property string $monto_apertura
 * @property string $total_efectivo
 * @property string $total_tarjeta
 * @property string $total_sin_contacto
 * @property string $total_transferencia
 * @property string $total_otro
 * @property string $total_devuelto Efectivo que salió por devoluciones (4-dic-2026)
 * @property string $total_credito Vendido al crédito: no es efectivo (5-dic-2026)
 * @property string $total_abonos_efectivo Abonos en efectivo: entran al arqueo (5-dic-2026)
 * @property string $total_abonos_otros Abonos por transferencia o depósito (5-dic-2026)
 * @property bool $cerrada_automaticamente La cerró el sistema a las 11:59 p. m. (4-dic-2026)
 * @property string|null $monto_contado
 * @property string|null $diferencia
 * @property EstadoCajaSesion $estado
 * @property int|null $cerrada_por
 * @property string|null $notas_cierre
 */
class CajaSesion extends Model
{
    protected $table = 'caja_sesiones';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id',
        'caja_id',
        'usuario_id',
        'fecha_operacion',
        'abierta_en',
        'cerrada_en',
        'monto_apertura',
        'total_efectivo',
        'total_tarjeta',
        'total_sin_contacto',
        'total_transferencia',
        'total_otro',
        'total_devuelto',
        'total_credito',
        'total_abonos_efectivo',
        'total_abonos_otros',
        'cerrada_automaticamente',
        'monto_contado',
        'diferencia',
        'estado',
        'cerrada_por',
        'notas_cierre',
    ];

    /**
     * decimal:2 devuelve STRING — §8.3 #1 prohíbe float para dinero.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion'         => 'date',
            'abierta_en'              => 'datetime',
            'cerrada_en'              => 'datetime',
            'monto_apertura'          => 'decimal:2',
            'total_efectivo'          => 'decimal:2',
            'total_tarjeta'           => 'decimal:2',
            'total_sin_contacto'      => 'decimal:2',
            'total_transferencia'     => 'decimal:2',
            'total_otro'              => 'decimal:2',
            'total_devuelto'          => 'decimal:2',
            'total_credito'           => 'decimal:2',
            'total_abonos_efectivo'   => 'decimal:2',
            'total_abonos_otros'      => 'decimal:2',
            'cerrada_automaticamente' => 'boolean',
            'monto_contado'           => 'decimal:2',
            'diferencia'              => 'decimal:2',
            'estado'                  => EstadoCajaSesion::class,
        ];
    }

    public function estaAbierta(): bool
    {
        return $this->estado === EstadoCajaSesion::Abierta;
    }

    /**
     * La cerró el sistema y falta contar el efectivo (4-dic-2026).
     */
    public function estaPorRevisar(): bool
    {
        return $this->estado === EstadoCajaSesion::PorRevisar;
    }

    /**
     * Lo que DEBERÍA haber en efectivo: fondo inicial más las ventas en
     * efectivo. Es el número que la cajera NO ve hasta después de contar.
     */
    public function efectivoEsperado(): string
    {
        // Menos lo devuelto (4-dic-2026): ese efectivo salió por el mostrador.
        // Más los abonos en efectivo (5-dic-2026): ese entró.
        return Dinero::redondear(Dinero::restar(
            Dinero::sumar($this->monto_apertura, $this->total_efectivo, $this->total_abonos_efectivo ?? '0'),
            $this->total_devuelto ?? '0',
        ));
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return BelongsTo<Caja, $this>
     */
    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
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
    public function cerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }

    /**
     * @return HasMany<Venta, $this>
     */
    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class);
    }

    /**
     * @param Builder<CajaSesion> $query
     *
     * @return Builder<CajaSesion>
     */
    public function scopeAbiertas(Builder $query): Builder
    {
        return $query->where('estado', EstadoCajaSesion::Abierta);
    }

    /**
     * Cerradas por el sistema y sin contar (4-dic-2026).
     *
     * @param Builder<CajaSesion> $query
     *
     * @return Builder<CajaSesion>
     */
    public function scopePorRevisar(Builder $query): Builder
    {
        return $query->where('estado', EstadoCajaSesion::PorRevisar);
    }
}
