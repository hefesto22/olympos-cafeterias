<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\ValueObjects\RTN;
use App\Traits\GuardaEnMayusculas;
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
 * @property string|null $dni Identidad, 13 dígitos (5-dic-2026)
 * @property string $saldo_credito Lo que debe (5-dic-2026). Materializado
 * @property string|null $telefono
 * @property string|null $correo
 * @property string|null $notas
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Cliente extends Model
{
    use GuardaEnMayusculas;
    use HasAuditFields;

    protected $table = 'clientes';

    /** @var list<string> */
    protected $fillable = ['nombre', 'rtn', 'dni', 'telefono', 'correo', 'notas', 'activo'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['activo' => 'boolean', 'saldo_credito' => 'decimal:2'];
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
     * La identidad en 13 dígitos o null (5-dic-2026). Igual que el RTN: se
     * teclea con guiones y se guarda limpia.
     */
    public static function normalizarDni(?string $dni): ?string
    {
        $limpio = preg_replace('/\D/', '', (string) $dni) ?? '';

        return $limpio === '' ? null : $limpio;
    }

    public static function dniEsValido(?string $dni): bool
    {
        return preg_match('/^\d{13}$/', (string) self::normalizarDni($dni)) === 1;
    }

    /**
     * "0801-1990-12345" — como viene impresa en la tarjeta de identidad.
     */
    public static function formatearDni(string $dni): string
    {
        return substr($dni, 0, 4).'-'.substr($dni, 4, 4).'-'.substr($dni, 8);
    }

    /**
     * Lo que identifica al cliente en papel: el RTN o la identidad.
     */
    public function identificacion(): ?string
    {
        if ($this->rtn !== null) {
            return 'RTN '.$this->rtnFormateado();
        }

        return $this->dni !== null ? 'Identidad '.self::formatearDni($this->dni) : null;
    }

    /**
     * Para fiar basta el nombre (16-dic-2026: "que pueda ser solo el nombre,
     * la identidad opcional"; antes, 5-dic-2026, pedía identidad o RTN).
     */
    public function puedeComprarAlCredito(): bool
    {
        return trim($this->nombre) !== '';
    }

    /**
     * El cliente de ese nombre, sin importar mayúsculas: con solo el nombre,
     * así se reconoce a quien ya tiene cuenta (16-dic-2026). El más viejo
     * primero: si hubiera dos iguales, siempre cae en la misma cuenta.
     *
     * @param Builder<self> $query
     *
     * @return Builder<self>
     */
    public function scopeConNombre(Builder $query, string $nombre): Builder
    {
        return $query->whereRaw('lower(nombre) = lower(?)', [trim($nombre)])->orderBy('id');
    }

    /**
     * @return HasMany<MovimientoCredito, $this>
     */
    public function movimientosCredito(): HasMany
    {
        return $this->hasMany(MovimientoCredito::class);
    }

    /**
     * @return HasMany<AbonoCredito, $this>
     */
    public function abonos(): HasMany
    {
        return $this->hasMany(AbonoCredito::class);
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
