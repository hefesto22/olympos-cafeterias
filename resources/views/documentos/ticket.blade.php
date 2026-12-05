{{--
    TICKET DE VENTA (§15)

    Vista HTML imprimible, NO un PDF. Razón: el ticket sale cientos de veces al
    día y Browsershot arranca un Chrome headless por documento — uno o dos
    segundos cada vez. El cajón monedero se abre igual, porque ese pulso lo
    manda el driver de la impresora al imprimir, no el navegador (§14).

    Diseñado a 58 mm y escalado a 80: lo que entra en el angosto entra en el
    ancho, nunca al revés (§8.7 #9).

    Estilos embebidos a propósito: esto se imprime en una térmica, no se ve en
    la app, y no debe depender de que Vite haya compilado nada.
--}}
@php
    use App\Services\Venta\ArmarTicketService as Ticket;
    use App\Support\Dinero;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Ticket {{ $venta->numero }}</title>
    <style>
        /* El ancho real del papel. `auto` de alto: el rollo no tiene página. */
        @page { size: {{ $ancho }}mm auto; margin: 0; }

        * { box-sizing: border-box; }

        body {
            /*
             * `auto` a los lados, no 0.
             *
             * En la térmica el papel mide justo el ancho del ticket, así que
             * el auto vale cero y no cambia nada. Pero cuando se imprime a una
             * hoja normal —o al "Guardar como PDF" con el que se prueba— el
             * ticket queda centrado en vez de pegado al borde izquierdo.
             */
            margin: 0 auto;
            padding: 3mm;
            width: {{ $ancho }}mm;
            /* Monoespaciada: es lo único que hace predecible el corte de línea
               en una térmica. */
            font-family: "SFMono-Regular", "Menlo", "Consolas", monospace;
            font-size: {{ $ancho === 58 ? '9.5px' : '11px' }};
            line-height: 1.35;
            color: #000;
            background: #fff;
        }

        .c { text-align: center; }
        .r { text-align: right; }
        .b { font-weight: 700; }
        .sep { border-top: 1px dashed #000; margin: 2mm 0; }
        .fila { display: flex; justify-content: space-between; gap: 2mm; }
        .fila > span:first-child { overflow: hidden; }
        .fila > span:last-child { white-space: nowrap; }
        .mod { padding-left: 2mm; }
        .grande { font-size: {{ $ancho === 58 ? '13px' : '15px' }}; }
        .legal { margin-top: 2mm; font-size: {{ $ancho === 58 ? '8.5px' : '10px' }}; }
        /* La térmica solo imprime negro: en gris el driver tramará el color
           en vez de dejar manchas. Alto acotado para no gastar rollo. */
        .logo { display: block; margin: 0 auto 2mm; max-width: 70%; max-height: 24mm; filter: grayscale(1); }

        /*
         * En pantalla se ve como lo que es: una tira de papel sobre una mesa.
         * Nada de esto llega a la impresora.
         */
        @media screen {
            html {
                background: #e5e7eb;
                padding: 24px 0;
                min-height: 100%;
            }
            body {
                background: #fff;
                box-shadow: 0 1px 12px rgba(0, 0, 0, .18);
            }
        }

        @media print {
            .no-imprimir { display: none; }
        }
        .no-imprimir {
            margin-top: 6mm; width: 100%; padding: 3mm;
            font-family: system-ui, sans-serif; font-size: 12px;
            border: 1px solid #000; background: #000; color: #fff; cursor: pointer;
        }
    </style>
</head>
<body onload="window.print()">

    {{-- onload espera a que la imagen cargue: el logo nunca sale a medias. --}}
    @if ($logo)
        <img class="logo" src="{{ $logo }}" alt="">
    @endif

    <div class="c b grande">{{ Ticket::recortar($venta->tienda->nombre, $columnas) }}</div>

    @if ($venta->tienda->direccion)
        <div class="c">{{ Ticket::recortar($venta->tienda->direccion, $columnas) }}</div>
    @endif
    @if ($venta->tienda->telefono)
        <div class="c">Tel: {{ $venta->tienda->telefono }}</div>
    @endif
    @if ($venta->tienda->rtn)
        <div class="c">RTN: {{ $venta->tienda->rtn }}</div>
    @endif

    <div class="sep"></div>

    @if ($venta->esFiscal())
        {{-- El SAR exige el CAI, el número de la factura, el rango autorizado
             y la fecha límite de emisión. Todo sale del snapshot congelado al
             cobrar: reimprimir tiene que dar el mismo papel (§8.4 · §8.5). --}}
        <div class="c b">FACTURA</div>
        <div class="fila"><span>No.</span><span class="b">{{ $venta->numero_fiscal }}</span></div>
        <div class="c legal">CAI: {{ $venta->cai_codigo }}</div>
        <div class="c legal">Rango autorizado</div>
        <div class="c legal">{{ $venta->cai_rango_desde }} a {{ $venta->cai_rango_hasta }}</div>
        <div class="c legal">Fecha límite de emisión: {{ $venta->cai_fecha_limite?->format('d/m/Y') }}</div>
        <div class="sep"></div>
    @endif

    <div class="fila"><span>Ticket</span><span class="b">{{ $venta->numero }}</span></div>
    <div class="fila"><span>Fecha</span><span>{{ $venta->fecha_operacion->format('d/m/Y') }}</span></div>
    <div class="fila"><span>Hora</span><span>{{ $venta->cobrada_en?->format('H:i') }}</span></div>
    <div class="fila"><span>Cajero</span><span>{{ Ticket::recortar($venta->cajero->name, 16) }}</span></div>

    @if ($venta->esNominativa())
        {{-- Sale del snapshot congelado al cobrar (§8.4): si la empresa cambia
             de razón social, la reimpresión sigue diciendo a nombre de quién
             se emitió ese día. --}}
        <div class="sep"></div>
        <div>Cliente: {{ Ticket::recortar($venta->cliente_nombre ?? '', $columnas - 9) }}</div>
        @if ($venta->cliente_rtn)
            <div>RTN: {{ $venta->cliente_rtn }}</div>
        @elseif ($venta->cliente_dni)
            <div>Identidad: {{ substr($venta->cliente_dni, 0, 4) }}-{{ substr($venta->cliente_dni, 4, 4) }}-{{ substr($venta->cliente_dni, 8) }}</div>
        @endif
    @elseif ($venta->esFiscal())
        {{-- Una FACTURA siempre sale a nombre de alguien. Sin RTN, ese alguien
             es Consumidor Final, y así tiene que decirlo el papel. Un ticket
             interno no lo necesita, por eso va en el @elseif. --}}
        <div class="sep"></div>
        <div>Cliente: Consumidor Final</div>
    @endif

    <div class="sep"></div>

    @foreach ($venta->lineas as $linea)
        {{-- Descripción en su propia línea: en 58 mm no cabe junto al monto. --}}
        <div>{{ Ticket::recortar($linea->descripcion, $columnas) }}</div>
        <div class="fila">
            <span>{{ \App\Support\Cantidad::formatear($linea->cantidad) }} x {{ number_format((float) $linea->precio_unitario, 2) }}</span>
            <span class="b">{{ number_format((float) $linea->total_linea, 2) }}</span>
        </div>

        @foreach ($linea->modificadores as $mod)
            <div class="fila mod">
                <span>+ {{ Ticket::recortar($mod->nombre, $columnas - 10) }}</span>
                <span>{{ Dinero::esCero($mod->precio_extra) ? '' : number_format((float) $mod->precio_extra, 2) }}</span>
            </div>
        @endforeach
    @endforeach

    <div class="sep"></div>

    {{-- §8.3 #2: el precio de lista YA trae el ISV. El desglose va hacia atrás
         y se muestra para que la clienta pueda verificarlo. --}}
    <div class="fila"><span>Subtotal</span><span>{{ number_format((float) $venta->subtotal, 2) }}</span></div>

    @if (! Dinero::esCero($venta->descuento))
        <div class="fila"><span>Descuento</span><span>-{{ number_format((float) $venta->descuento, 2) }}</span></div>
    @endif

    @if ($esTicketInterno)
        {{-- Ticket interno: lo justo para que la clienta verifique. Lo exento
             se separa solo si lo hay, para no meterlo en la base. --}}
        @unless (Dinero::esCero($desglose['exento']))
            <div class="fila"><span>Importe exento</span><span>{{ number_format((float) $desglose['exento'], 2) }}</span></div>
        @endunless
        <div class="fila"><span>Base imponible</span><span>{{ number_format((float) $desglose['gravado'], 2) }}</span></div>
        <div class="fila"><span>ISV</span><span>{{ number_format((float) $venta->isv, 2) }}</span></div>
    @else
        {{-- FACTURA: el desglose completo que pide el SAR, con las tasas de
             ley aunque valgan cero (13-oct-2026). --}}
        <div class="fila"><span>Importe exonerado</span><span>{{ number_format((float) $desglose['exonerado'], 2) }}</span></div>
        <div class="fila"><span>Importe exento</span><span>{{ number_format((float) $desglose['exento'], 2) }}</span></div>
        @foreach ($desglose['tasas'] as $tasa)
            <div class="fila"><span>Importe gravado {{ $tasa['porcentaje'] }}%</span><span>{{ number_format((float) $tasa['base'], 2) }}</span></div>
        @endforeach
        @foreach ($desglose['tasas'] as $tasa)
            <div class="fila"><span>ISV {{ $tasa['porcentaje'] }}%</span><span>{{ number_format((float) $tasa['isv'], 2) }}</span></div>
        @endforeach
    @endif

    <div class="sep"></div>

    <div class="fila b grande"><span>TOTAL</span><span>L {{ number_format((float) $venta->total, 2) }}</span></div>

    <div class="sep"></div>

    @foreach ($venta->pagos as $pago)
        <div class="fila">
            <span>{{ $pago->forma_pago->etiqueta() }}</span>
            {{-- Lo que entregó, no lo que quedó en la caja (14-oct-2026). --}}
            <span>{{ number_format((float) $pago->entregado(), 2) }}</span>
        </div>
    @endforeach

    @if (! Dinero::esCero($vuelto))
        <div class="fila b"><span>Vuelto</span><span>{{ number_format((float) $vuelto, 2) }}</span></div>
    @endif

    @if ($fiado !== null)
        {{-- FIADO (5-dic-2026): cómo quedó la cuenta y la firma de quien se
             lleva la mercadería. El saldo es el de ESTA venta: reimprimir
             dice lo mismo. --}}
        <div class="sep"></div>
        @if ($fiado['saldo'] !== null)
            <div class="fila b"><span>Saldo de su cuenta</span><span>L {{ number_format((float) $fiado['saldo'], 2) }}</span></div>
        @endif
        <div style="margin-top: 10mm; border-top: 1px solid #000;"></div>
        <div class="c legal">Firma de quien recibe al crédito</div>
    @endif

    <div class="sep"></div>

    @if ($esTicketInterno)
        {{-- §8.5: sin número fiscal el documento NO da crédito fiscal, y tiene
             que decirlo. Prometer lo contrario es un problema con el SAR. --}}
        <div class="c b legal">NO VÁLIDO PARA CRÉDITO FISCAL</div>
    @else
        {{-- Leyenda obligatoria en el documento fiscal. --}}
        <div class="c legal">Original: Cliente — Copia: Obligado tributario</div>
    @endif

    <div class="c legal">¡Gracias por su compra!</div>

    <button type="button" class="no-imprimir" onclick="window.print()">Imprimir de nuevo</button>

</body>
</html>
