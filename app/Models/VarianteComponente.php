<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que trae una caja surtida (6-dic-2026): «8 de Malteada Vainilla».
 *
 * Es configuración, no histórico: se reescribe al editar la caja. Lo que
 * salió en cada venta queda en VentaLineaComponente.
 *
 * @property int $id
 * @property int $variante_id La caja surtida
 * @property int $componente_id
 * @property string $cantidad
 * @property string|null $medida Tamaño de cada uno (ml o g), para repartir el costo del combo
 * @property-read Variante|null $componente
 */
class VarianteComponente extends Model
{
    protected $table = 'variante_componentes';

    /** @var list<string> */
    protected $fillable = ['variante_id', 'componente_id', 'cantidad', 'medida'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['cantidad' => 'decimal:3', 'medida' => 'decimal:3'];
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function surtida(): BelongsTo
    {
        return $this->belongsTo(Variante::class, 'variante_id');
    }

    /**
     * Con borrados: una caja vieja sigue sabiendo qué traía.
     *
     * @return BelongsTo<Variante, $this>
     */
    public function componente(): BelongsTo
    {
        return $this->belongsTo(Variante::class, 'componente_id')->withTrashed();
    }
}
