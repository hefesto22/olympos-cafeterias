<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\GuardaEnMayusculas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Valor concreto de un atributo: "12 oz", "Negro", "Talla M".
 *
 * @property int $id
 * @property int $atributo_id
 * @property string $valor
 * @property int $orden
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AtributoValor extends Model
{
    use GuardaEnMayusculas;

    protected $table = 'atributo_valores';

    /** @var list<string> */
    protected $fillable = ['atributo_id', 'valor', 'orden'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['orden' => 'integer'];
    }

    /**
     * @return BelongsTo<Atributo, $this>
     */
    public function atributo(): BelongsTo
    {
        return $this->belongsTo(Atributo::class);
    }

    /**
     * @return BelongsToMany<Variante, $this>
     */
    public function variantes(): BelongsToMany
    {
        return $this->belongsToMany(Variante::class, 'variante_valores');
    }

    /**
     * Para los perfiles de rubro: crea el valor o le pone su orden si ya
     * existe, sin importar mayúsculas (6-dic-2026). Con la tienda en
     * mayúsculas «Unidad» se guarda «UNIDAD»; volver a sembrar no puede
     * crear un segundo.
     */
    public static function sembrar(int $atributoId, string $valor, int $orden): self
    {
        $existente = self::query()
            ->where('atributo_id', $atributoId)
            ->whereRaw('lower(valor) = ?', [mb_strtolower($valor, 'UTF-8')])
            ->first();

        if ($existente instanceof self) {
            $existente->update(['orden' => $orden]);

            return $existente;
        }

        return self::query()->create(['atributo_id' => $atributoId, 'valor' => $valor, 'orden' => $orden]);
    }

    /**
     * Lo que se guarda en mayúsculas si la tienda lo pide (6-dic-2026).
     *
     * @return list<string>
     */
    public function camposEnMayusculas(): array
    {
        return ['valor'];
    }
}
