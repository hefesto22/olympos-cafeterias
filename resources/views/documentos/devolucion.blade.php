{{--
    DEVOLUCIÓN · NOTA DE CRÉDITO (4-dic-2026)

    Si la venta fue con factura y hay CAI de notas de crédito vigente, es una
    NOTA DE CRÉDITO con sus datos fiscales. Si no, es una constancia interna y
    lo dice. Mismo papel que el ticket: HTML para la térmica, estilos
    embebidos, 58 mm escalado a 80.
--}}
@php
    use App\Services\Caja\ArmarCorteService as Corte;
    use App\Support\Cantidad;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Devolución {{ $devolucion->numero }}</title>
    <style>
        @page { size: {{ $ancho }}mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body {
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
        @media screen {
            html { background: #e5e7eb; padding: 24px 0; min-height: 100%; }
            body { background: #fff; box-shadow: 0 1px 12px rgba(0, 0, 0, .18); }
        }
        @media print { .no-imprimir { display: none; } }
        .no-imprimir {
            margin-top: 6mm; width: 100%; padding: 3mm;
            font-family: system-ui, sans-serif; font-size: 12px;
            border: 1px solid #000; background: #000; color: #fff; cursor: pointer;
        }
    </style>
</head>
<body onload="window.print()">

    <div class="c b grande">{{ Corte::recortar($tienda->nombre, $columnas) }}</div>
    @if ($tienda->rtn)
        <div class="c legal">RTN: {{ $tienda->rtn }}</div>
    @endif
    @if ($tienda->direccion)
        <div class="c legal">{{ $tienda->direccion }}</div>
    @endif

    <div class="sep"></div>

    @if ($devolucion->esNotaDeCredito())
        <div class="c b">NOTA DE CRÉDITO</div>
        <div class="c b">{{ $devolucion->numero_fiscal }}</div>
        <div class="legal">CAI: {{ $devolucion->cai_codigo }}</div>
        <div class="legal">Rango: {{ $devolucion->cai_rango_desde }} al {{ $devolucion->cai_rango_hasta }}</div>
        <div class="legal">Fecha límite de emisión: {{ $devolucion->cai_fecha_limite?->format('d/m/Y') }}</div>
    @else
        <div class="c b">CONSTANCIA DE DEVOLUCIÓN</div>
        <div class="c legal b">NO VÁLIDO PARA CRÉDITO FISCAL</div>
    @endif

    <div class="sep"></div>

    <div class="fila"><span>Devolución</span><span class="b">{{ $devolucion->numero }}</span></div>
    <div class="fila"><span>Fecha</span><span>{{ $devolucion->fecha_operacion->format('d/m/Y') }} {{ $devolucion->created_at?->setTimezone(config('app.timezone'))->format('H:i') }}</span></div>
    <div class="fila"><span>Venta</span><span>{{ $venta->numero }}</span></div>
    @if ($venta->numero_fiscal)
        <div class="fila"><span>Factura</span><span>{{ $venta->numero_fiscal }}</span></div>
    @endif
    @if ($venta->cliente_nombre)
        <div class="fila"><span>Cliente</span><span>{{ Corte::recortar($venta->cliente_nombre, 22) }}</span></div>
    @endif
    @if ($venta->cliente_dni && ! $venta->cliente_rtn)
        <div class="fila"><span>Identidad</span><span>{{ $venta->cliente_dni }}</span></div>
    @endif
    @if ($venta->cliente_rtn)
        <div class="fila"><span>RTN</span><span>{{ $venta->cliente_rtn }}</span></div>
    @endif

    <div class="sep"></div>

    @foreach ($devolucion->lineas as $linea)
        <div>{{ Corte::recortar($linea->descripcion, $columnas) }}</div>
        <div class="fila">
            <span>{{ Cantidad::formatear($linea->cantidad) }}{{ $linea->al_estante ? '' : ' · dañado' }}</span>
            <span>{{ number_format((float) $linea->total, 2) }}</span>
        </div>
    @endforeach

    <div class="sep"></div>

    <div class="fila"><span>Base</span><span>{{ number_format((float) $devolucion->base_imponible, 2) }}</span></div>
    <div class="fila"><span>ISV</span><span>{{ number_format((float) $devolucion->isv, 2) }}</span></div>
    <div class="fila b grande"><span>DEVUELTO L</span><span>{{ number_format((float) $devolucion->total, 2) }}</span></div>

    @if ((float) $devolucion->a_credito > 0)
        {{-- 5-dic-2026: lo fiado baja la cuenta del cliente; solo el resto sale en efectivo. --}}
        <div class="fila"><span>A su cuenta de crédito</span><span>-{{ number_format((float) $devolucion->a_credito, 2) }}</span></div>
        <div class="fila b"><span>En efectivo</span><span>{{ number_format((float) $devolucion->enEfectivo(), 2) }}</span></div>
    @endif

    <div class="sep"></div>

    <div class="legal">Motivo: {{ $devolucion->motivo }}</div>
    <div class="legal">Atendió: {{ $devolucion->usuario->name }}</div>

    <div class="firma c legal">Recibí conforme</div>

    <button type="button" class="no-imprimir" onclick="window.print()">Imprimir de nuevo</button>
</body>
</html>
