<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TipoCorrelativo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Secuencia de numeración por tienda y tipo (§8.3 #10).
 *
 * @property int $id
 * @property int $tienda_id
 * @property TipoCorrelativo $tipo
 * @property string|null $prefijo
 * @property int $ultimo_numero
 * @property int $relleno
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Correlativo extends Model
{
    protected $table = 'correlativos';

    /** @var list<string> */
    protected $fillable = ['tienda_id', 'tipo', 'prefijo', 'ultimo_numero', 'relleno'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo'          => TipoCorrelativo::class,
            'ultimo_numero' => 'integer',
            'relleno'       => 'integer',
        ];
    }

    /**
     * Formatea un número con su prefijo y relleno: 123 → "CENTRO-000123".
     */
    public function formatear(int $numero): string
    {
        $relleno = str_pad((string) $numero, $this->relleno, '0', STR_PAD_LEFT);

        return $this->prefijo !== null && $this->prefijo !== ''
            ? "{$this->prefijo}-{$relleno}"
            : $relleno;
    }

    /**
     * @return BelongsTo<Tienda, $this>
     */
    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class);
    }
}
