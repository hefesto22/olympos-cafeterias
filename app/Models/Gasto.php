<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CategoriaGasto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un gasto del negocio (13-oct-2026). Lo escribe GastoService; registrado no
 * se edita, se anula con motivo.
 *
 * @property int $id
 * @property int $tienda_id
 * @property Carbon $fecha_operacion
 * @property CategoriaGasto $categoria
 * @property string $concepto
 * @property string $monto
 * @property string|null $pagado_a
 * @property string|null $documento
 * @property string $estado registrado | anulado
 * @property int $usuario_id
 * @property Carbon|null $anulado_en
 * @property int|null $anulado_por
 * @property string|null $motivo_anulacion
 * @property-read Tienda $tienda
 * @property-read User $usuario
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Gasto extends Model
{
    public const REGISTRADO = 'registrado';

    public const ANULADO = 'anulado';

    protected $table = 'gastos';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id',
        'fecha_operacion',
        'categoria',
        'concepto',
        'monto',
        'pagado_a',
        'documento',
        'estado',
        'usuario_id',
        'anulado_en',
        'anulado_por',
        'motivo_anulacion',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'estado' => self::REGISTRADO,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion' => 'date',
            'categoria'       => CategoriaGasto::class,
            'monto'           => 'decimal:2',
            'anulado_en'      => 'datetime',
        ];
    }

    public function estaAnulado(): bool
    {
        return $this->estado === self::ANULADO;
    }

    /**
     * @param Builder<Gasto> $query
     *
     * @return Builder<Gasto>
     */
    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('estado', self::REGISTRADO);
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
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
