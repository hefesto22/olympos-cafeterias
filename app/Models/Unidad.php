<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Cantidad;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Unidad de medida. Dato sembrado (§1.1).
 *
 * `permite_fraccion` (13-oct-2026): la libra y el kilo se venden con
 * decimales —1.5 lb de frijol—; la unidad, el paquete y el fardo no. La
 * cajera digita el peso; la balanza conectada sigue siendo alcance nuevo.
 *
 * @property int $id
 * @property string $nombre
 * @property string $abreviatura
 * @property bool $permite_fraccion
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Unidad extends Model
{
    protected $table = 'unidades';

    /** @var list<string> */
    protected $fillable = ['nombre', 'abreviatura', 'permite_fraccion'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'permite_fraccion' => 'boolean',
        ];
    }

    /**
     * "1 libra", "100 libras", "12 unidades", "1.5 libras".
     *
     * Para decir cuánto trae una presentación con palabras: "Quintal de 100
     * libras" se entiende en el mostrador; "Quintal ×100" no (14-oct-2026).
     */
    public function enTexto(mixed $cantidad): string
    {
        $numero = Cantidad::formatear($cantidad);
        $nombre = mb_strtolower($this->nombre);

        return $numero.' '.($numero === '1' ? $nombre : self::plural($nombre));
    }

    /**
     * Plural en español de un nombre de unidad. Cubre lo que se siembra
     * (unidad, libra, kilogramo, litro, paquete, docena, par, galón) sin
     * pretender ser un pluralizador general.
     */
    private static function plural(string $palabra): string
    {
        return match (true) {
            $palabra === '', (bool) preg_match('/[sx]$/u', $palabra) => $palabra,
            (bool) preg_match('/[aeiouáéó]$/u', $palabra)            => $palabra.'s',
            (bool) preg_match('/ón$/u', $palabra)                    => mb_substr($palabra, 0, -2).'ones',
            (bool) preg_match('/án$/u', $palabra)                    => mb_substr($palabra, 0, -2).'anes',
            (bool) preg_match('/z$/u', $palabra)                     => mb_substr($palabra, 0, -1).'ces',
            default                                                  => $palabra.'es',
        };
    }

    /**
     * @return HasMany<Producto, $this>
     */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }
}
