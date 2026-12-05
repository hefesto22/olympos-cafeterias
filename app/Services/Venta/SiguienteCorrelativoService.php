<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Domain\Exceptions\CorrelativoException;
use App\Enums\TipoCorrelativo;
use App\Models\Correlativo;
use App\Models\Tienda;
use Illuminate\Support\Facades\DB;

/**
 * Entrega el siguiente número de una secuencia (§8.3 #10).
 *
 * ── Por qué FOR UPDATE y no MAX(numero)+1 ────────────────────────────────
 * Con `MAX(numero)+1`, dos transacciones que leen al mismo tiempo ven el mismo
 * máximo y entregan el MISMO número. En un documento fiscal eso no se arregla
 * después: el SAR no acepta dos facturas con el mismo correlativo.
 *
 * `lockForUpdate()` hace que la segunda transacción ESPERE a que la primera
 * termine, y lea el valor ya incrementado.
 *
 * ── Exige estar dentro de una transacción ────────────────────────────────
 * Un lock fuera de transacción se libera al instante y no protege nada. Si el
 * llamador se olvidó del `DB::transaction`, esto falla ruidosamente en vez de
 * fingir que funciona — que es como se descubren los correlativos duplicados
 * tres meses después.
 *
 * ── Un número consumido NUNCA se devuelve ────────────────────────────────
 * Si la venta se anula, el número queda quemado. Un hueco en la numeración se
 * justifica; un número reutilizado, no.
 */
final class SiguienteCorrelativoService
{
    public function tomar(Tienda $tienda, TipoCorrelativo $tipo): string
    {
        if (DB::transactionLevel() === 0) {
            throw CorrelativoException::fueraDeTransaccion();
        }

        /** @var Correlativo|null $correlativo */
        $correlativo = Correlativo::query()
            ->where('tienda_id', $tienda->id)
            ->where('tipo', $tipo)
            ->lockForUpdate()
            ->first();

        if (! $correlativo instanceof Correlativo) {
            throw CorrelativoException::noConfigurado($tienda->nombre, $tipo);
        }

        $numero = $correlativo->ultimo_numero + 1;

        $correlativo->update(['ultimo_numero' => $numero]);

        return $correlativo->formatear($numero);
    }

    /**
     * Crea la secuencia si no existe. Se llama al instalar una tienda, no al
     * vender: si el correlativo no está configurado a la hora de cobrar, es un
     * error de instalación y debe gritarlo.
     */
    public function configurar(
        Tienda $tienda,
        TipoCorrelativo $tipo,
        ?string $prefijo = null,
        int $relleno = 6,
    ): Correlativo {
        return Correlativo::firstOrCreate(
            ['tienda_id' => $tienda->id, 'tipo' => $tipo],
            ['prefijo' => $prefijo ?? $tienda->codigo, 'relleno' => $relleno, 'ultimo_numero' => 0],
        );
    }

    /**
     * Deja una tienda LISTA PARA VENDER: un correlativo por cada tipo.
     *
     * Una tienda sin correlativos no puede cobrar. Se descubrió probando la
     * pantalla de venta: la caja abría, el total se calculaba, y al confirmar
     * salía "la tienda no tiene configurado el correlativo de Ticket interno".
     * El mensaje era correcto — el hueco era que crear una tienda no la dejaba
     * operativa.
     *
     * Por eso vive acá y no en el seeder: la tienda se puede crear desde el
     * panel igual que desde una instalación, y las dos puertas tienen que
     * dejarla en el mismo estado.
     *
     * El prefijo sale del código de la sucursal, así que CENTRO numera
     * CENTRO-000001 y la del mall arranca su propia serie (§8.3 #10).
     */
    public function configurarTodos(Tienda $tienda): void
    {
        foreach (TipoCorrelativo::cases() as $tipo) {
            // La devolución lleva su propio prefijo (4-dic-2026): con el de la
            // tienda, "PRINCIPAL-000012" sería igual a un ticket. El prefijo
            // admite 12 caracteres: «D-» más el código, recortado.
            $prefijo = match ($tipo) {
                TipoCorrelativo::Devolucion => self::prefijoDeDevolucion($tienda->codigo),
                // 5-dic-2026: el recibo de abono tampoco se confunde con un ticket.
                TipoCorrelativo::Abono => 'A-'.mb_substr($tienda->codigo, 0, 10),
                default                => $tienda->codigo,
            };

            $this->configurar($tienda, $tipo, prefijo: $prefijo);
        }
    }

    public static function prefijoDeDevolucion(string $codigoTienda): string
    {
        return 'D-'.mb_substr($codigoTienda, 0, 10);
    }
}
