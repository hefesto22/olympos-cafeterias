<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Código de barras de una variante (§8.2 · §9.F).
 *
 * Tabla aparte, no columna: una variante puede tener el EAN del fabricante y
 * el interno de la tienda a la vez. `codigo` es único GLOBAL — un código que
 * apunta a dos variantes es el origen de los faltantes de inventario.
 *
 * @property int $id
 * @property int $variante_id
 * @property string $codigo
 * @property string $tipo
 * @property bool $es_principal
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CodigoBarra extends Model
{
    public const TIPOS = ['ean13', 'ean8', 'upca', 'code128', 'interno'];

    protected $table = 'codigos_barra';

    /** @var list<string> */
    protected $fillable = ['variante_id', 'codigo', 'tipo', 'es_principal'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['es_principal' => 'boolean'];
    }

    /**
     * Normaliza lo que dispara el lector antes de comparar o guardar (§9.F).
     *
     * Un lector puede mandar espacios, saltos de línea o un sufijo Enter según
     * cómo esté configurado. Guardar sin normalizar significa que el mismo
     * producto físico no se encuentra al escanearlo desde otro equipo.
     */
    public static function normalizar(string $codigo): string
    {
        return trim(preg_replace('/\s+/', '', $codigo) ?? '');
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }
}
