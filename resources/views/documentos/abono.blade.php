{{--
    RECIBO DE ABONO A CRÉDITO (5-dic-2026)

    Lo que se lleva el cliente cuando abona a su cuenta. Mismo papel y mismas
    reglas que el ticket (documentos/ticket.blade.php): HTML imprimible en la
    térmica, estilos embebidos, y todo sale del abono congelado — el saldo de
    antes y el de después — para que reimprimir dé el mismo recibo.
--}}
@php
    use App\Models\Cliente;
    use App\Services\Venta\ArmarTicketService as Ticket;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Abono {{ $abono->numero }}</title>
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
        .logo { display: block; margin: 0 auto 2mm; max-width: 70%; max-height: 24mm; filter: grayscale(1); }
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

    @if ($logo)
        <img class="logo" src="{{ $logo }}" alt="">
    @endif

    <div class="c b grande">{{ Ticket::recortar($abono->tienda->nombre, $columnas) }}</div>
    @if ($abono->tienda->telefono)
        <div class="c">Tel: {{ $abono->tienda->telefono }}</div>
    @endif

    <div class="sep"></div>

    <div class="c b">RECIBO DE ABONO</div>
    @if ($abono->estaAnulado())
        <div class="c b">*** ANULADO ***</div>
    @endif

    <div class="sep"></div>

    <div class="fila"><span>Recibo</span><span class="b">{{ $abono->numero }}</span></div>
    <div class="fila"><span>Fecha</span><span>{{ $abono->fecha_operacion->format('d/m/Y') }}</span></div>
    <div class="fila"><span>Hora</span><span>{{ $abono->created_at?->format('H:i') }}</span></div>
    <div class="fila"><span>Recibió</span><span>{{ Ticket::recortar($abono->usuario->name, 16) }}</span></div>

    <div class="sep"></div>

    <div>Cliente: {{ Ticket::recortar($abono->cliente->nombre, $columnas - 9) }}</div>
    @if ($abono->cliente->rtn)
        <div>RTN: {{ $abono->cliente->rtnFormateado() }}</div>
    @elseif ($abono->cliente->dni)
        <div>Identidad: {{ Cliente::formatearDni($abono->cliente->dni) }}</div>
    @endif

    <div class="sep"></div>

    <div class="fila"><span>Debía</span><span>{{ number_format((float) $abono->saldo_anterior, 2) }}</span></div>
    <div class="fila b grande"><span>ABONO</span><span>L {{ number_format((float) $abono->monto, 2) }}</span></div>
    <div class="fila"><span>{{ $abono->forma_pago->etiqueta() }}</span><span>{{ $abono->referencia ?? '' }}</span></div>

    <div class="sep"></div>

    <div class="fila b"><span>Saldo pendiente</span><span>L {{ number_format((float) $abono->saldo_despues, 2) }}</span></div>

    <div class="sep"></div>

    <div class="c legal">¡Gracias por su pago!</div>

    <button type="button" class="no-imprimir" onclick="window.print()">Imprimir de nuevo</button>

</body>
</html>
