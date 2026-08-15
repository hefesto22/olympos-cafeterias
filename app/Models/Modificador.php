<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Modificador concreto: "Leche de almendra +L 20", "Sin azúcar +L 0".
 *
 * `precio_extra` INCLUYE ISV, igual que el precio de la variante (§8.3 #2).
 * El modificador NO tiene tasa propia: hereda la de la variante de la línea.
 * NO descuenta existencia en v1 (consecuencia de C1).
 *
 * @property int $id
 * @property int $grupo_modificador_id
 * @property string $nombre
 * @property string $precio_extra
 * @property int $orden
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Modificador extends Model
{
    use HasAuditFields;

    protected $table = 'modificadores';

    /** @var list<string> */
    protected $fillable = [
        'grupo_modificador_id',
        'nombre',
        'precio_extra',
        'orden',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // decimal:2 devuelve string — §8.3 #1 prohíbe float para dinero.
            'precio_extra' => 'decimal:2',
            'orden'        => 'integer',
            'activo'       => 'boolean',
        ];
    }

    /**
     * Una opción sin cargo, como "sin azúcar": se muestra pero no suma.
     */
    public function esSinCargo(): bool
    {
        $precio = (string) $this->precio_extra;

        // is_numeric() no es defensa paranoica: es lo que le prueba a PHPStan
        // que la cadena que sale del cast decimal:2 sirve para bcmath.
        return is_numeric($precio) && bccomp($precio, '0', 2) === 0;
    }

    /**
     * @return BelongsTo<GrupoModificador, $this>
     */
    public function grupo(): BelongsTo
    {
        return $this->belongsTo(GrupoModificador::class, 'grupo_modificador_id');
    }

    /**
     * @param Builder<Modificador> $query
     *
     * @return Builder<Modificador>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true)->orderBy('orden');
    }
}
