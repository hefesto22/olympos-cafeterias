<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\ValueObjects\RTN;
use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Quien compra con factura (§8.5).
 *
 * Se guarda una vez y se reusa: el contador que viene a almorzar todos los
 * martes no debería dictar catorce dígitos cada vez.
 *
 * @property int $id
 * @property string $nombre
 * @property string|null $rtn
 * @property string|null $telefono
 * @property string|null $correo
 * @property string|null $notas
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Cliente extends Model
{
    use HasAuditFields;

    protected $table = 'clientes';

    /** @var list<string> */
    protected $fillable = ['nombre', 'rtn', 'telefono', 'correo', 'notas', 'activo'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /**
     * Deja el RTN en catorce dígitos o en null.
     *
     * La cajera lo teclea como se lo dictan: con guiones, con espacios, a
     * veces con un guion de más. Normalizar acá —y no en cada pantalla— es lo
     * que hace que buscar por RTN encuentre al cliente que ya existe en vez de
     * crear un duplicado con otro formato.
     */
    public static function normalizarRtn(?string $rtn): ?string
    {
        if ($rtn === null) {
            return null;
        }

        $limpio = preg_replace('/\D/', '', $rtn) ?? '';

        return $limpio === '' ? null : $limpio;
    }

    public static function rtnEsValido(?string $rtn): bool
    {
        $limpio = self::normalizarRtn($rtn);

        return $limpio !== null && preg_match(RTN::REGEX, $limpio) === 1;
    }

    /**
     * "0801-1998-501234" — como se lee en voz alta y como va en el papel.
     */
    public function rtnFormateado(): ?string
    {
        if ($this->rtn === null) {
            return null;
        }

        return (new RTN($this->rtn))->formateado();
    }

    /**
     * @return HasMany<Venta, $this>
     */
    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class);
    }

    /**
     * @param Builder<Cliente> $query
     *
     * @return Builder<Cliente>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }
}
