{{--
    COPIA DE CONSULTA (4-dic-2026)

    Franja fija arriba del panel cuando la instalación es la copia en la nube
    (POS_ESPEJO). Estilos embebidos: el CSS del panel está precompilado
    (§9.A7) y esto no puede depender de una clase que no exista.
--}}
@php
    $ultimo = \App\Support\EspejoDeConsulta::ultimoDato();
@endphp
<div style="background:#1e3a8a;color:#fff;font-size:13px;line-height:1.4;padding:6px 16px;text-align:center;">
    <strong>Copia de consulta</strong>
    — para vender o cambiar algo, en la tienda.
    @if ($ultimo)
        Última venta recibida: {{ $ultimo->translatedFormat('d M, h:i a') }} ({{ $ultimo->diffForHumans() }}).
    @else
        Todavía no llega ninguna venta.
    @endif
</div>
