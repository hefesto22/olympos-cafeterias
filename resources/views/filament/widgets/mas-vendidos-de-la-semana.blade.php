{{--
    Lo que se movió en los últimos siete días. Sin margen: eso vive en
    Reportes del menú, que está detrás de su propio permiso.
--}}
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Lo más vendido de la semana</x-slot>
        <x-slot name="description">Últimos 7 días, por unidades.</x-slot>

        @php
            $filas = $this->masVendidos();
        @endphp

        @forelse ($filas as $i => $fila)
            <div class="flex items-center gap-3 border-b border-gray-100 py-2.5 last:border-0 dark:border-white/5">
                <span class="w-5 text-right text-sm tabular-nums text-gray-400">{{ $i + 1 }}</span>
                <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ $fila['descripcion'] }}</span>
                <span class="w-16 text-right text-sm font-semibold tabular-nums">{{ $fila['unidades'] }}</span>
                <span class="w-28 text-right text-sm tabular-nums text-gray-500">
                    {{ \App\Support\Dinero::formatear($fila['total']) }}
                </span>
            </div>
        @empty
            <p class="py-8 text-center text-sm text-gray-400">
                Todavía no hay ventas cobradas esta semana.
            </p>
        @endforelse
    </x-filament::section>
</x-filament-widgets::widget>
