<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Imagen polimórfica del catálogo: cuelga de producto, variante o categoría.
 *
 * El menú digital (D7) las necesita desde el día uno. La ruta pública NO
 * expone nada más que ruta y alt (§9.G).
 *
 * @property int $id
 * @property string $imageable_type
 * @property int $imageable_id
 * @property string $ruta
 * @property string|null $alt
 * @property int $orden
 * @property bool $es_principal
 * @property-read string $url
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Imagen extends Model
{
    protected $table = 'imagenes';

    /** @var list<string> */
    protected $fillable = ['ruta', 'alt', 'orden', 'es_principal'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['es_principal' => 'boolean', 'orden' => 'integer'];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function imageable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * URL pública. La ruta se guarda relativa al disco `public`: guardar una
     * URL absoluta rompe el día que cambie el dominio o se mueva el VPS.
     */
    public function getUrlAttribute(): string
    {
        return Storage::disk('public')->url($this->ruta);
    }
}
