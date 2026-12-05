<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Enums\FormaPago;
use App\Enums\TipoMovimientoCredito;
use App\Models\BrandingSetting;
use App\Models\MovimientoCredito;
use App\Models\PagoVenta;
use App\Models\Venta;
use App\Support\Dinero;
use Illuminate\Support\Facades\Storage;

/**
 * Arma los datos del ticket de venta (§15).
 *
 * ── Por qué el ancho importa tanto ───────────────────────────────────────
 * El papel térmico no tiene margen de error: lo que no entra en la línea, se
 * corta. En 58 mm caben ~32 caracteres monoespaciados; en 80 mm, ~48. La
 * plantilla se diseña a 58 y ESCALA a 80, nunca al revés (§8.7 #9): lo que
 * entra en el angosto entra en el ancho.
 *
 * ── Todo sale del snapshot, no del catálogo ──────────────────────────────
 * La descripción, el precio y la tasa se leen de `venta_lineas`, que se
 * congelaron al cobrar (§8.4). Reimprimir un ticket de la semana pasada debe
 * dar exactamente el mismo papel, aunque el producto ya cueste otra cosa.
 */
final class ArmarTicketService
{
    /** Caracteres por línea en fuente monoespaciada, por ancho de papel. */
    private const COLUMNAS = [58 => 32, 80 => 48];

    /**
     * @return array<string, mixed>
     */
    public function paraVenta(Venta $venta): array
    {
        $venta->loadMissing(['tienda', 'cajero', 'lineas.modificadores', 'pagos']);

        $ancho = (int) ($venta->tienda->ancho_ticket ?? 80);
        $columnas = self::COLUMNAS[$ancho] ?? 48;

        /*
         * El papel dice lo que la clienta ENTREGÓ y el vuelto que se le dio
         * («Efectivo 60.00 · Vuelto 6.00»), aunque en la base el pago guarde
         * lo que quedó en la caja (14-oct-2026). Todo en bcmath: antes el
         * vuelto pasaba por `float` (§8.3 #1).
         */
        $pagado = Dinero::sumar('0', ...$venta->pagos
            ->map(static fn (PagoVenta $p): string => $p->entregado())
            ->all());

        return [
            'venta'    => $venta,
            'ancho'    => $ancho,
            'columnas' => $columnas,
            'pagado'   => Dinero::redondear($pagado),
            // El vuelto solo sale del efectivo (§8.4).
            'vuelto' => $venta->vuelto(),
            /*
             * §8.5: sin número fiscal el documento es un TICKET INTERNO y
             * tiene que decirlo. Prometer crédito fiscal sin CAI es un
             * problema con el SAR, no un detalle de diseño.
             *
             * Se pregunta por el NÚMERO de la venta y no por el toggle de la
             * tienda: el toggle cambia, y una factura emitida hace tres meses
             * sigue siendo una factura aunque hoy el CAI esté apagado. Al
             * revés también: encender el CAI hoy no convierte en fiscales los
             * tickets internos de ayer.
             */
            'esTicketInterno' => ! $venta->esFiscal(),
            'desglose'        => self::desglose($venta),
            'logo'            => self::logo(),
            'fiado'           => self::fiado($venta),
        ];
    }

    /**
     * Lo que se fió en esta venta y cómo quedó la cuenta (5-dic-2026). El
     * saldo sale del movimiento de ESTA venta, no del saldo de hoy: el
     * ticket reimpreso dentro de un mes dice lo mismo que el original.
     *
     * @return array{monto: string, saldo: string|null}|null
     */
    public static function fiado(Venta $venta): ?array
    {
        $monto = Dinero::sumar('0', ...$venta->pagos
            ->filter(static fn (PagoVenta $p): bool => $p->forma_pago === FormaPago::Credito)
            ->map(static fn (PagoVenta $p): string => (string) $p->monto)
            ->all());

        if (Dinero::esCero($monto)) {
            return null;
        }

        $saldo = MovimientoCredito::query()
            ->where('venta_id', $venta->id)
            ->where('tipo', TipoMovimientoCredito::Cargo->value)
            ->value('saldo_resultante');

        return [
            'monto' => Dinero::redondear($monto),
            'saldo' => $saldo === null ? null : Dinero::redondear((string) $saldo),
        ];
    }

    /**
     * El logo de Configuración → Apariencia, listo para el papel (5-dic-2026:
     * "que salga el logo ahí").
     *
     * Va embebido (data URI), no como URL: el ticket se abre en la PC de la
     * tienda, en un celular por IP y en la copia en la nube, y una URL armada
     * con APP_URL se rompe en alguno de los tres. Tampoco depende de
     * storage:link. Si no hay logo o no se puede leer, null: el ticket sale
     * igual, con el nombre de la tienda.
     */
    public static function logo(): ?string
    {
        $ruta = BrandingSetting::current()->logo_path;

        if ($ruta === null || $ruta === '') {
            return null;
        }

        $disco = Storage::disk('public');

        if (! $disco->exists($ruta)) {
            return null;
        }

        $mime = $disco->mimeType($ruta);
        $contenido = $disco->get($ruta);

        if (! is_string($mime) || ! str_starts_with($mime, 'image/') || $contenido === null || $contenido === '') {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($contenido);
    }

    /**
     * El desglose fiscal que pide la factura hondureña: importe exonerado,
     * exento, gravado por tasa e ISV por tasa (13-oct-2026).
     *
     * En la cafetería todo iba al 15 % y alcanzaba con "base + ISV". En una
     * abarrotería la canasta básica va exenta y la cerveza al 18 %: mezclar
     * lo exento dentro de la base imponible hace creer que se cobró impuesto
     * sobre el frijol, y una factura que no separa las tasas no cuadra contra
     * la declaración.
     *
     * Sale de las líneas CONGELADAS (§8.4), igual que el resto del ticket. Las
     * tasas de la ley (15 y 18) aparecen siempre, aunque valgan cero: es la
     * forma que tiene el documento fiscal. Una tasa distinta que viniera en una
     * línea se agrega, no se pierde.
     *
     * No hay exoneraciones en el sistema todavía: el exonerado va en cero.
     *
     * @return array{
     *     exonerado: string,
     *     exento: string,
     *     gravado: string,
     *     tasas: array<int, array{porcentaje: string, base: string, isv: string}>
     * }
     */
    public static function desglose(Venta $venta): array
    {
        $exento = Dinero::n(0);
        $gravado = Dinero::n(0);

        /** @var array<string, array{base: string, isv: string}> $porTasa */
        $porTasa = [];

        foreach ([
            config('honduras.impuestos.isv.tasa_general'),
            config('honduras.impuestos.isv.tasa_alcohol_tabaco'),
        ] as $tasaDeLey) {
            $porTasa[Dinero::redondear($tasaDeLey, 4)] = ['base' => Dinero::n(0), 'isv' => Dinero::n(0)];
        }

        foreach ($venta->lineas as $linea) {
            $tasa = Dinero::redondear($linea->tasa_isv, 4);

            if (Dinero::esCero($tasa)) {
                // Exento: base y total son el mismo número. Va por su total.
                $exento = Dinero::sumar($exento, $linea->total_linea);

                continue;
            }

            $porTasa[$tasa] ??= ['base' => Dinero::n(0), 'isv' => Dinero::n(0)];
            $porTasa[$tasa]['base'] = Dinero::sumar($porTasa[$tasa]['base'], $linea->base);
            $porTasa[$tasa]['isv'] = Dinero::sumar($porTasa[$tasa]['isv'], $linea->isv);
            $gravado = Dinero::sumar($gravado, $linea->base);
        }

        ksort($porTasa, SORT_STRING);

        $tasas = [];

        foreach ($porTasa as $tasa => $montos) {
            $tasas[] = [
                'porcentaje' => rtrim(rtrim(Dinero::redondear(Dinero::multiplicar((string) $tasa, '100')), '0'), '.'),
                'base'       => Dinero::redondear($montos['base']),
                'isv'        => Dinero::redondear($montos['isv']),
            ];
        }

        return [
            'exonerado' => Dinero::redondear(0),
            'exento'    => Dinero::redondear($exento),
            'gravado'   => Dinero::redondear($gravado),
            'tasas'     => $tasas,
        ];
    }

    /**
     * Corta un texto al ancho del papel. No hay elipsis: en un ticket cada
     * carácter cuenta, y "Croissant de manteq…" se lee peor que cortado.
     */
    public static function recortar(string $texto, int $columnas): string
    {
        return mb_strimwidth($texto, 0, $columnas, '');
    }
}
