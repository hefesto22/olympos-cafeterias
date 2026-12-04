<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TipoMovimiento;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Un renglón del kardex (§8.4). APPEND-ONLY: un trigger de la base rechaza
 * UPDATE y DELETE. Se corrige con otro movimiento de signo contrario.
 *
 * @property int $id
 * @property int $tienda_id
 * @property int $variante_id
 * @property Carbon $fecha_operacion
 * @property TipoMovimiento $tipo
 * @property string $cantidad Con signo
 * @property string $costo_unitario Por unidad base
 * @property string $valor Con signo
 * @property string $existencia_resultante
 * @property string $valor_resultante
 * @property string $costo_promedio_resultante
 * @property bool $sin_existencia
 * @property string|null $referencia_type
 * @property int|null $referencia_id
 * @property int $usuario_id
 * @property string|null $motivo
 * @property-read Variante $variante
 * @property-read User $usuario
 * @property Carbon|null $created_at
 */
class MovimientoInventario extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'movimientos_inventario';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id',
        'variante_id',
        'fecha_operacion',
        'tipo',
        'cantidad',
        'costo_unitario',
        'valor',
        'existencia_resultante',
        'valor_resultante',
        'costo_promedio_resultante',
        'sin_existencia',
        'referencia_type',
        'referencia_id',
        'usuario_id',
        'motivo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion'           => 'date',
            'tipo'                      => TipoMovimiento::class,
            'cantidad'                  => 'decimal:3',
            'costo_unitario'            => 'decimal:4',
            'valor'                     => 'decimal:2',
            'existencia_resultante'     => 'decimal:3',
            'valor_resultante'          => 'decimal:2',
            'costo_promedio_resultante' => 'decimal:4',
            'sin_existencia'            => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * La venta, la entrada o nada (un ajuste) que explica el movimiento.
     *
     * @return MorphTo<Model, $this>
     */
    public function referencia(): MorphTo
    {
        return $this->morphTo();
    }
}
