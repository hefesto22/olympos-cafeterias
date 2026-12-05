{{--
    CORTE DE CAJA (§8.4)

    El papel que la cajera firma y deja en la caja al cerrar el turno. Mismo
    criterio que el ticket: HTML imprimible y no PDF, diseñado a 58 mm y
    escalado a 80, con los estilos embebidos porque esto sale por una térmica
    y no debe depender de que Vite haya compilado nada.

    La diferencia se imprime CON SIGNO y con la palabra al lado: un "-20.00"
    solo, a las once de la noche, se lee mal.
--}}
@php
    use App\Services\Caja\ArmarCorteService as Corte;
    use App\Support\Dinero;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Corte de caja · {{ $sesion->fecha_operacion->format('d/m/Y') }}</title>
    <style>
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
            font-family: "SFMono-Regular", "Menlo", "Consolas", monospace;
            font-size: {{ $ancho === 58 ? '9.5px' : '11px' }};
            line-height: 1.35;
            color: #000;
            background: #fff;
        }

        .c { text-align: center; }
        .b { font-weight: 700; }
        .sep { border-top: 1px dashed #000; margin: 2mm 0; }
        .fila { display: flex; justify-content: space-between; gap: 2mm; }
        .fila > span:first-child { overflow: hidden; }
        .fila > span:last-child { white-space: nowrap; }
        .grande { font-size: {{ $ancho === 58 ? '13px' : '15px' }}; }
        .legal { margin-top: 2mm; font-size: {{ $ancho === 58 ? '8.5px' : '10px' }}; }
        .firma { margin-top: 10mm; border-top: 1px solid #000; padding-top: 1mm; }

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

    <div class="c b grande">{{ Corte::recortar($sesion->tienda->nombre, $columnas) }}</div>
    <div class="c b">CORTE DE CAJA</div>

    @if ($sesion->tienda->rtn)
        <div class="c legal">RTN: {{ $sesion->tienda->rtn }}</div>
    @endif

    <div class="sep"></div>

    <div class="fila"><span>Caja</span><span class="b">{{ $sesion->caja->nombre }}</span></div>
    <div class="fila"><span>Turno</span><span class="b">#{{ $sesion->id }}</span></div>
    <div class="fila"><span>Día de caja</span><span>{{ $sesion->fecha_operacion->format('d/m/Y') }}</span></div>
    <div class="fila"><span>Abrió</span><span>{{ Corte::recortar($sesion->usuario->name, 16) }}</span></div>
    <div class="fila"><span>Apertura</span><span>{{ $sesion->abierta_en->format('d/m/Y H:i') }}</span></div>

    @if ($sesion->cerrada_en !== null)
        <div class="fila"><span>Cerró</span><span>{{ Corte::recortar($sesion->cerradaPor?->name ?? '—', 16) }}</span></div>
        <div class="fila"><span>Cierre</span><span>{{ $sesion->cerrada_en->format('d/m/Y H:i') }}</span></div>
    @endif

    <div class="sep"></div>

    <div class="fila"><span>Ventas cobradas</span><span class="b">{{ $ventas }}</span></div>
    <div class="fila"><span>Total vendido</span><span class="b">{{ number_format((float) $totalVendido, 2) }}</span></div>

    @if ($anuladas > 0)
        {{-- Un turno con anulaciones es una conversación que hay que tener.
             Esconderlas en un reporte aparte es no tenerla nunca. --}}
        <div class="fila"><span>Anuladas</span><span>{{ $anuladas }} · {{ number_format((float) $totalAnulado, 2) }}</span></div>
    @endif

    <div class="sep"></div>
    <div class="b">POR FORMA DE PAGO</div>

    <div class="fila"><span>Efectivo</span><span>{{ number_format((float) $formas['efectivo'], 2) }}</span></div>
    <div class="fila"><span>Tarjeta</span><span>{{ number_format((float) $formas['tarjeta'], 2) }}</span></div>
    <div class="fila"><span>Sin contacto</span><span>{{ number_format((float) $formas['sin_contacto'], 2) }}</span></div>
    <div class="fila"><span>Transferencia</span><span>{{ number_format((float) $formas['transferencia'], 2) }}</span></div>

    @if (! Dinero::esCero($formas['credito']))
        <div class="fila"><span>Fiado (crédito)</span><span>{{ number_format((float) $formas['credito'], 2) }}</span></div>
    @endif
    @if (! Dinero::esCero($abonosOtros))
        <div class="fila"><span>Abonos transf./depósito</span><span>{{ number_format((float) $abonosOtros, 2) }}</span></div>
    @endif
    @if (! Dinero::esCero($formas['otro']))
        <div class="fila"><span>Otro</span><span>{{ number_format((float) $formas['otro'], 2) }}</span></div>
    @endif

    <div class="sep"></div>
    <div class="b">ARQUEO DE EFECTIVO</div>

    <div class="fila"><span>Fondo inicial</span><span>{{ number_format((float) $sesion->monto_apertura, 2) }}</span></div>
    <div class="fila"><span>Ventas en efectivo</span><span>{{ number_format((float) $formas['efectivo'], 2) }}</span></div>
    @if (! Dinero::esCero($abonosEfectivo))
        <div class="fila"><span>Abonos en efectivo</span><span>{{ number_format((float) $abonosEfectivo, 2) }}</span></div>
    @endif
    @if (($devoluciones ?? 0) > 0)
        <div class="fila"><span>Devoluciones ({{ $devoluciones }})</span><span>-{{ number_format((float) $totalDevuelto, 2) }}</span></div>
    @endif
    <div class="fila b"><span>Esperado</span><span>{{ number_format((float) $esperado, 2) }}</span></div>
    <div class="fila b"><span>Contado</span><span>{{ number_format((float) $contado, 2) }}</span></div>

    <div class="sep"></div>

    {{-- Con signo y con la palabra al lado: un "-20.00" solo, a las once de la
         noche, se lee mal. --}}
    <div class="fila b grande">
        <span>
            @if (Dinero::esCero($diferencia))
                CUADRÓ
            @elseif (Dinero::esNegativo($diferencia))
                FALTANTE
            @else
                SOBRANTE
            @endif
        </span>
        <span>{{ number_format((float) $diferencia, 2) }}</span>
    </div>

    @if ($sesion->notas_cierre)
        <div class="sep"></div>
        <div class="legal">{{ $sesion->notas_cierre }}</div>
    @endif

    <div class="firma legal c">Firma de quien entrega</div>
    <div class="firma legal c">Firma de quien recibe</div>

    <button type="button" class="no-imprimir" onclick="window.print()">Imprimir de nuevo</button>

</body>
</html>
