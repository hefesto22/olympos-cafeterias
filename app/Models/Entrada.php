<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoEntrada;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Entrada de mercadería (13-oct-2026). La escribe RegistrarEntradaService;
 * registrada no se edita, se anula con motivo (§9.D4).
 *
 * @property int $id
 * @property int $tienda_id
 * @property string $numero
 * @property Carbon $fecha_operacion
 * @property int|null $proveedor_id Del catálogo (3-dic-2026)
 * @property string|null $proveedor Snapshot del nombre al registrar
 * @property string|null $documento_proveedor
 * @property string $total Lo pagado según la factura: la suma de los importes, sin el flete
 * @property string $flete Repartido en el costo de cada línea (10-dic-2026)
 * @property string|null $total_factura El que dice la factura del proveedor, para cuadrar
 * @property EstadoEntrada $estado
 * @property string|null $notas
 * @property int $usuario_id
 * @property Carbon|null $anulada_en
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 * @property-read Tienda $tienda
 * @property-read User $usuario
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Entrada extends Model
{
    protected $table = 'entradas';

    /** @var list<string> */
    protected $fillable = [
        'tienda_id',
        'numero',
        'fecha_operacion',
        'proveedor_id',
        'proveedor',
        'documento_proveedor',
        'total',
        'flete',
        'total_factura',
        'estado',
        'notas',
        'usuario_id',
        'anulada_en',
        'anulada_por',
        'motivo_anulacion',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'estado' => 'registrada',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_operacion' => 'date',
            'total'           => 'decimal:2',
            'flete'           => 'decimal:2',
            'total_factura'   => 'decimal:2',
            'estado'          => EstadoEntrada::class,
            'anulada_en'      => 'datetime',
        ];
    }

    public function estaAnulada(): bool
    {
        return $this->estado === EstadoEntrada::Anulada;
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }

    /**
     * El proveedor del catálogo. Se llama así porque `proveedor` es la columna
     * con el nombre congelado al registrar la entrada (§8.4).
     *
     * @return BelongsTo<Proveedor, $this>
     */
    public function proveedorAsociado(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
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
    public function anuladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    /**
     * @return HasMany<EntradaLinea, $this>
     */
    public function lineas(): HasMany
    {
        return $this->hasMany(EntradaLinea::class);
    }

    /**
     * @return MorphMany<MovimientoInventario, $this>
     */
    public function movimientos(): MorphMany
    {
        return $this->morphMany(MovimientoInventario::class, 'referencia');
    }
}
