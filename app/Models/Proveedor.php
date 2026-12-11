<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\ValueObjects\RTN;
use App\Enums\EstadoEntrada;
use App\Traits\GuardaEnMayusculas;
use App\Traits\HasAuditFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Quien le vende a la tienda (3-dic-2026, supermercado de Cololaca).
 *
 * Nace solo: la primera vez que se escribe un nombre nuevo en una entrada,
 * RegistrarEntradaService lo agrega al catálogo. Esta tabla existe para tener
 * el historial de compras junto y los datos del vendedor a mano.
 *
 * @property int $id
 * @property string $nombre
 * @property string|null $rtn
 * @property string|null $telefono
 * @property string|null $contacto
 * @property string|null $notas
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Proveedor extends Model
{
    use GuardaEnMayusculas;
    use HasAuditFields;

    protected $table = 'proveedores';

    /** @var list<string> */
    protected $fillable = ['nombre', 'rtn', 'telefono', 'contacto', 'notas', 'activo'];

    /**
     * Default de la base que tiene que existir en memoria tras create() (§9.C6).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /**
     * Espacios de más fuera: "Distribuidora  Occidente " y "Distribuidora
     * Occidente" son el mismo, y el único de la base lo exige.
     */
    public static function limpiarNombre(?string $nombre): string
    {
        return preg_replace('/\s+/u', ' ', trim((string) $nombre)) ?? '';
    }

    /**
     * El que ya existe con ese nombre (sin distinguir mayúsculas), o uno
     * nuevo. Es la única forma en que una entrada crea un proveedor.
     */
    public static function delNombre(string $nombre): self
    {
        $limpio = self::limpiarNombre($nombre);

        $existente = self::query()->whereRaw('lower(btrim(nombre)) = lower(?)', [$limpio])->first();

        return $existente ?? self::create(['nombre' => $limpio]);
    }

    public function rtnFormateado(): ?string
    {
        return $this->rtn === null ? null : (new RTN($this->rtn))->formateado();
    }

    protected function setNombreAttribute(?string $valor): void
    {
        $this->attributes['nombre'] = self::limpiarNombre($valor);
    }

    protected function setRtnAttribute(?string $valor): void
    {
        $this->attributes['rtn'] = Cliente::normalizarRtn($valor);
    }

    /**
     * @return HasMany<Entrada, $this>
     */
    public function entradas(): HasMany
    {
        return $this->hasMany(Entrada::class);
    }

    /**
     * Las compras que cuentan: las anuladas no se pagaron.
     *
     * @return HasMany<Entrada, $this>
     */
    public function compras(): HasMany
    {
        return $this->entradas()->where('estado', EstadoEntrada::Registrada->value);
    }

    /**
     * @param Builder<Proveedor> $query
     *
     * @return Builder<Proveedor>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    /**
     * Lo que se guarda en mayúsculas si la tienda lo pide (6-dic-2026).
     *
     * @return list<string>
     */
    public function camposEnMayusculas(): array
    {
        return ['nombre'];
    }
}
