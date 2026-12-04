{{--
    La marca del panel cuando la tienda no subió un logo (14-oct-2026).

    Arriba a la izquierda va el nombre de LA TIENDA, no el del sistema: la
    dueña abre "Abarrotería La Bendición", no "Olympo POS". El sello lleva el
    ícono del tipo de negocio y el color de marca de Configuración.
--}}
<div class="olympo-marca">
    <span class="olympo-marca-sello" aria-hidden="true">
        <x-filament::icon :icon="$icono" />
    </span>
    <span class="olympo-marca-texto">
        <span class="olympo-marca-nombre">{{ $nombre }}</span>
        <span class="olympo-marca-producto">Olympo POS</span>
    </span>
</div>
