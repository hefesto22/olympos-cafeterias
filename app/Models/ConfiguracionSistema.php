<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Configuración de la instalación que se elige desde el panel. Una sola fila.
 *
 * La escribe CambiarNegocioService y nadie más: guardar otro negocio sin
 * sembrar su perfil dejaría módulos visibles sin los datos que necesitan.
 *
 * @property int $id
 * @property string|null $negocio
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConfiguracionSistema extends Model
{
    protected $table = 'configuracion_sistema';

    /** @var list<string> */
    protected $fillable = ['negocio'];

    public static function fila(): self
    {
        return self::query()->orderBy('id')->firstOrNew();
    }
}
