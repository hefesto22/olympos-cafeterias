<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * CAI emitido por el SAR para una tienda (§8.5).
 *
 * Guarda las dos cosas que el SAR autoriza —un RANGO de números y una FECHA
 * LÍMITE— y sabe decir cuándo se acabó cualquiera de las dos. Todo lo que
 * decide si se puede emitir vive acá; el servicio solo lo consulta y toma el
 * número.
 *
 * @property int $id
 * @property int $tienda_id
 * @property string $codigo
 * @property string $establecimiento
 * @property string $punto_emision
 * @property string $tipo_documento
 * @property string $uso factura | nota_credito (4-dic-2026)
 * @property int $rango_desde
 * @property int $rango_hasta
 * @property int $ultimo_emitido
 * @property Carbon $fecha_limite_emision
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Cai extends Model
{
    use HasAuditFields;

    /**
     * Cuántos números tienen que quedar para empezar a avisar.
     *
     * Tramitar un CAI nuevo en el SAR no es instantáneo. Avisar cuando ya no
     * queda ninguno es avisar tarde: la caja se queda sin poder facturar en
     * medio de la mañana.
     */
    public const UMBRAL_AVISO = 50;

    protected $table = 'cais';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id',
        'codigo',
        'establecimiento',
        'punto_emision',
        'tipo_documento',
        'uso',
        'rango_desde',
        'rango_hasta',
        'ultimo_emitido',
        'fecha_limite_emision',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rango_desde'          => 'integer',
            'rango_hasta'          => 'integer',
            'ultimo_emitido'       => 'integer',
            'fecha_limite_emision' => 'date',
            'activo'               => 'boolean',
        ];
    }

    /**
     * El próximo número que se emitiría. No lo consume: solo lo mira.
     */
    public function proximo(): int
    {
        return max($this->ultimo_emitido + 1, $this->rango_desde);
    }

    /**
     * "000-001-01-00000001".
     *
     * Los ocho dígitos del correlativo van con ceros a la izquierda: es el
     * formato que exige el SAR, y un número corto invalida el documento.
     */
    public function numeroFormateado(int $correlativo): string
    {
        return sprintf(
            '%s-%s-%s-%08d',
            $this->establecimiento,
            $this->punto_emision,
            $this->tipo_documento,
            $correlativo,
        );
    }

    public function rangoDesdeFormateado(): string
    {
        return $this->numeroFormateado($this->rango_desde);
    }

    public function rangoHastaFormateado(): string
    {
        return $this->numeroFormateado($this->rango_hasta);
    }

    /**
     * Cuántos documentos quedan por emitir con este CAI.
     */
    public function disponibles(): int
    {
        return max(0, $this->rango_hasta - max($this->ultimo_emitido, $this->rango_desde - 1));
    }

    public function estaAgotado(): bool
    {
        return $this->disponibles() === 0;
    }

    /**
     * La fecha que manda es la de OPERACIÓN de la caja, no el reloj (§7.5).
     * Si la cafetería cierra a la 1 am, esa venta es del día que abrió el
     * turno — y el CAI que la autoriza es el que estaba vigente ese día.
     */
    public function estaVencido(?Carbon $referencia = null): bool
    {
        /*
         * ->copy() antes de tocar nada: el Carbon de Laravel es MUTABLE, y
         * $referencia suele ser `$sesion->fecha_operacion`. Un startOfDay()
         * sin copiar le movería la fecha al objeto del que llama.
         */
        $dia = ($referencia ?? Carbon::today())->copy()->startOfDay();

        return $dia->greaterThan($this->fecha_limite_emision->copy()->startOfDay());
    }

    public function puedeEmitir(?Carbon $referencia = null): bool
    {
        return $this->activo && ! $this->estaAgotado() && ! $this->estaVencido($referencia);
    }

    public function porAgotarse(int $umbral = self::UMBRAL_AVISO): bool
    {
        return ! $this->estaAgotado() && $this->disponibles() <= $umbral;
    }

    public function diasParaVencer(?Carbon $referencia = null): int
    {
        $dia = ($referencia ?? Carbon::today())->copy()->startOfDay();

        // Negativo = ya venció. El signo importa: es la diferencia entre
        // "quedan 3 días" y "venció hace 3 días".
        return (int) $dia->diffInDays($this->fecha_limite_emision->copy()->startOfDay(), false);
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * @return HasMany<Venta, $this>
     */
    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class);
    }

    /**
     * @param Builder<Cai> $query
     *
     * @return Builder<Cai>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }
}
