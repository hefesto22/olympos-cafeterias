{{--
    REPORTES DEL MENÚ

    Todo lo que se muestra sale de los snapshots congelados al cobrar: el
    margen de marzo sigue siendo el de marzo aunque el proveedor haya subido
    el café en abril.
--}}
<x-filament-panels::page>

    @php
        $resumen = $this->resumen();
        $vendidos = $this->masVendidos();
        $horas = $this->porHora();
        $categorias = $this->porCategoria();
        $margen = $this->margenPorcentual();
    @endphp

    {{-- ── Rango ──────────────────────────────────────────────────────── --}}
    <x-filament::section>
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <label for="desde" class="block text-xs font-medium text-gray-500">Desde</label>
                    <input id="desde" type="date" wire:model.live="desde"
                           class="mt-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900">
                </div>
                <div>
                    <label for="hasta" class="block text-xs font-medium text-gray-500">Hasta</label>
                    <input id="hasta" type="date" wire:model.live="hasta"
                           class="mt-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900">
                </div>
            </div>

            <div class="flex gap-1.5">
                <x-filament::button wire:click="verHoy" color="gray" size="sm">Hoy</x-filament::button>
                <x-filament::button wire:click="verSemana" color="gray" size="sm">7 días</x-filament::button>
                <x-filament::button wire:click="verMes" color="gray" size="sm">Este mes</x-filament::button>
            </div>
        </div>
    </x-filament::section>

    {{-- ── Las cifras ─────────────────────────────────────────────────── --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-filament::section>
            <p class="text-xs uppercase tracking-wider text-gray-400">Vendido</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($resumen['total']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                {{ $resumen['ventas'] }} {{ $resumen['ventas'] === 1 ? 'venta' : 'ventas' }} · {{ $this->rangoLegible() }}
            </p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs uppercase tracking-wider text-gray-400">Ticket promedio</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($resumen['ticket']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">Lo que gasta una clienta por visita</p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs uppercase tracking-wider text-gray-400">Costo de lo vendido</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($resumen['costo']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">Congelado al momento de cada venta</p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs uppercase tracking-wider text-gray-400">Margen bruto</p>
            <p class="mt-1 text-3xl font-bold tabular-nums text-success-600 dark:text-success-400">
                {{ \App\Support\Dinero::formatear($resumen['margen']) }}
            </p>
            {{-- Sobre la BASE y no sobre el total: el ISV es del SAR, no de la
                 cafetería. Contarlo infla el margen un 15 % (§8.3 #2). --}}
            <p class="mt-1 text-xs text-gray-500">
                {{ $margen }}% sobre {{ \App\Support\Dinero::formatear($resumen['base']) }} sin ISV
            </p>
        </x-filament::section>
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        {{-- ── Lo más vendido ─────────────────────────────────────────── --}}
        <div class="lg:col-span-2">
            <x-filament::section>
                <x-slot name="heading">Lo más vendido</x-slot>
                <x-slot name="description">Por unidades. El margen es lo que quedó después del costo de esa venta.</x-slot>

                @forelse ($vendidos as $i => $fila)
                    <div class="flex items-center gap-3 border-b border-gray-100 py-2.5 last:border-0 dark:border-gray-800">
                        <span class="w-6 text-right text-sm tabular-nums text-gray-400">{{ $i + 1 }}</span>
                        <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ $fila['descripcion'] }}</span>
                        <span class="w-16 text-right text-sm font-semibold tabular-nums">{{ $fila['unidades'] }}</span>
                        <span class="w-24 text-right text-sm tabular-nums text-gray-500">
                            {{ \App\Support\Dinero::formatear($fila['total']) }}
                        </span>
                        <span @class([
                            'w-24 text-right text-sm font-medium tabular-nums',
                            'text-success-600 dark:text-success-400' => ! \App\Support\Dinero::esNegativo($fila['margen']),
                            'text-danger-600 dark:text-danger-400' => \App\Support\Dinero::esNegativo($fila['margen']),
                        ])>
                            {{ \App\Support\Dinero::formatear($fila['margen']) }}
                        </span>
                    </div>
                @empty
                    <p class="py-10 text-center text-sm text-gray-400">
                        No hay ventas cobradas en este rango.
                    </p>
                @endforelse
            </x-filament::section>
        </div>

        {{-- ── Por categoría ──────────────────────────────────────────── --}}
        <x-filament::section>
            <x-slot name="heading">Por categoría</x-slot>
            {{-- La categoría se resuelve por la relación, no por un snapshot:
                 mover un producto de categoría reescribe el pasado de esta
                 tabla. Sirve para pensar el menú de hoy, no como respaldo. --}}
            <x-slot name="description">Según la categoría actual del producto.</x-slot>

            @forelse ($categorias as $fila)
                <div class="flex items-center justify-between gap-2 border-b border-gray-100 py-2.5 last:border-0 dark:border-gray-800">
                    <span class="min-w-0 flex-1 truncate text-sm">{{ $fila['categoria'] }}</span>
                    <span class="text-xs tabular-nums text-gray-400">{{ $fila['unidades'] }} u.</span>
                    <span class="text-sm font-semibold tabular-nums">
                        {{ \App\Support\Dinero::formatear($fila['total']) }}
                    </span>
                </div>
            @empty
                <p class="py-10 text-center text-sm text-gray-400">Sin datos.</p>
            @endforelse
        </x-filament::section>
    </div>

    {{-- ── A qué hora se vende ────────────────────────────────────────── --}}
    <x-filament::section>
        <x-slot name="heading">A qué hora se vende</x-slot>
        <x-slot name="description">
            Hora local de Honduras. Es lo que decide a qué hora abrir y cuándo poner a la segunda persona.
        </x-slot>

        @forelse ($horas as $fila)
            <div class="flex items-center gap-3 py-1.5">
                <span class="w-12 shrink-0 text-xs tabular-nums text-gray-500">{{ $fila['etiqueta'] }}</span>

                <div class="h-6 flex-1 overflow-hidden rounded bg-gray-100 dark:bg-gray-800">
                    {{-- Barra relativa a la MEJOR hora: lo que importa es dónde
                         está el pico, no comparar contra un máximo inventado. --}}
                    <div class="h-full rounded bg-primary-500/70" style="width: {{ max($fila['porcentaje'], 2) }}%"></div>
                </div>

                <span class="w-24 shrink-0 text-right text-sm font-medium tabular-nums">
                    {{ \App\Support\Dinero::formatear($fila['total']) }}
                </span>
                <span class="w-20 shrink-0 text-right text-xs tabular-nums text-gray-400">
                    {{ $fila['ventas'] }} {{ $fila['ventas'] === 1 ? 'venta' : 'ventas' }}
                </span>
            </div>
        @empty
            <p class="py-10 text-center text-sm text-gray-400">
                No hay ventas cobradas en este rango.
            </p>
        @endforelse
    </x-filament::section>

</x-filament-panels::page>
