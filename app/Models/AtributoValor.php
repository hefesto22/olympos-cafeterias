<?php

declare(strict_types=1);

namespace App\Models;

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
}
