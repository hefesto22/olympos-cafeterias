<?php

declare(strict_types=1);

namespace App\Support;

use App\Filament\Pages\PuntoDeVentaPage;
use App\Models\Venta;
use Illuminate\Support\Carbon;

/**
 * La copia de solo consulta en la nube (4-dic-2026, config pos.espejo).
 *
 * Una sola fuente para "¿esto se puede en la copia?": ver sí, todo lo demás
 * no. Las habilidades llegan de dos formas y las dos se resuelven acá:
 *  · las de las Policies de Filament: `viewAny`, `view`, `create`, `update`…
 *  · los permisos de Shield: `ViewAny:Venta`, `Anular:Venta`,
 *    `View:ReportesPage`, `Ajustar:Existencia`…
 * La pantalla de venta se niega aunque sea "ver": en la copia no se vende.
 */
final class EspejoDeConsulta
{
    private const DE_LECTURA = ['view', 'viewany'];

    public static function activo(): bool
    {
        return (bool) config('pos.espejo');
    }

    public static function permite(string $habilidad): bool
    {
        if (str_contains($habilidad, class_basename(PuntoDeVentaPage::class))) {
            return false;
        }

        $accion = str_contains($habilidad, ':') ? strstr($habilidad, ':', true) : $habilidad;

        return in_array(mb_strtolower((string) $accion), self::DE_LECTURA, true);
    }

    /**
     * Cuándo se cobró la última venta que llegó a la copia: es la forma más
     * honesta de decir qué tan al día está, sin pedirle a la dueña que
     * entienda qué es la replicación.
     */
    public static function ultimoDato(): ?Carbon
    {
        $ultima = Venta::query()->max('cobrada_en');

        return $ultima === null ? null : Carbon::parse((string) $ultima)->setTimezone((string) config('app.timezone'));
    }
}
