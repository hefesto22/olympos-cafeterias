<?php

declare(strict_types=1);

namespace App\Services\Caja;

use App\Models\CajaSesion;
use App\Support\EspejoDeConsulta;
use Illuminate\Support\Carbon;

/**
 * La caja se cierra sola a las 11:59 p. m. (4-dic-2026).
 *
 * Pedido de Mauricio: "la caja se cierra en automático a las 11:59 pm cada
 * noche y dice pendiente de revisión por si olvidaron algo". El programador
 * lo llama cada minuto (routes/console.php) y esto decide:
 *
 *  · Un turno abierto en un día ANTERIOR se cierra ya, con la hora de las
 *    11:59 p. m. de su día. Es el caso de la tienda que apaga la PC de noche:
 *    a las 11:59 no había quién lo cerrara; lo cierra el primer minuto en que
 *    la PC vuelve a prender, pero queda con la hora en que debió cerrarse.
 *  · Desde las 11:59 p. m. de hoy, también los abiertos hoy.
 *
 * El turno queda "pendiente de revisión" (CerrarCajaService::cerrarAutomaticamente).
 * En la copia de consulta de la nube no hace nada: ahí no se escribe.
 */
final class CierreAutomaticoService
{
    public const HORA = '23:59';

    public function __construct(
        private readonly CerrarCajaService $cierres,
    ) {}

    /**
     * @return int Cuántos turnos cerró.
     */
    public function cerrarLasOlvidadas(?Carbon $ahora = null): int
    {
        if (EspejoDeConsulta::activo()) {
            return 0;
        }

        $ahora ??= Carbon::now();
        $limiteDeHoy = $ahora->copy()->setTimeFromTimeString(self::HORA);

        $olvidadas = CajaSesion::query()
            ->abiertas()
            ->when(
                $ahora->lt($limiteDeHoy),
                // Antes de las 11:59: solo las que vienen de días anteriores.
                fn ($q) => $q->where('abierta_en', '<', $ahora->copy()->startOfDay()),
            )
            ->orderBy('id')
            ->get();

        foreach ($olvidadas as $sesion) {
            $cuando = $sesion->abierta_en->copy()
                ->setTimezone((string) config('app.timezone'))
                ->setTimeFromTimeString(self::HORA);

            // Abierta DESPUÉS de las 11:59 de su día (a las 11:59:30): se cierra ahora.
            if ($cuando->lt($sesion->abierta_en)) {
                $cuando = $ahora->copy();
            }

            $this->cierres->cerrarAutomaticamente($sesion, $cuando);
        }

        return $olvidadas->count();
    }
}
