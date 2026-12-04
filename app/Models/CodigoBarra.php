<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\ValueObjects\CodigoBarras;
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
     * Se normaliza al GUARDAR, siempre, venga de donde venga: el formulario,
     * un seeder o una importación. Si una sola puerta guardara sin
     * normalizar, ese producto no se encontraría al escanearlo (§9.F3).
     */
    protected static function booted(): void
    {
        static::saving(function (CodigoBarra $codigo): void {
            $codigo->codigo = self::normalizar($codigo->codigo);
        });
    }

    /**
     * Normaliza lo que dispara el lector antes de comparar o guardar (§9.F).
     *
     * Quita espacios y saltos (un lector puede mandar el sufijo Enter según
     * cómo esté configurado) y lleva el UPC-A de 12 dígitos a EAN-13. La
     * regla vive en el Value Object; esto es el atajo del modelo.
     */
    public static function normalizar(string $codigo): string
    {
        return CodigoBarras::normalizar($codigo);
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }
}
