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
        $controles = $this->controles();
        $cajeros = $this->porCajero();
        $anuladas = $this->anuladas();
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
            <p class="text-xs font-medium text-gray-400">Vendido</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($resumen['total']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                {{ $resumen['ventas'] }} {{ $resumen['ventas'] === 1 ? 'venta' : 'ventas' }} · {{ $this->rangoLegible() }}
            </p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs font-medium text-gray-400">Ticket promedio</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($resumen['ticket']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">Lo que gasta una clienta por visita</p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs font-medium text-gray-400">Costo de lo vendido</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($resumen['costo']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">Congelado al momento de cada venta</p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs font-medium text-gray-400">Margen bruto</p>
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

    {{-- ── Gastos y utilidad (13-oct-2026) ─────────────────────────── --}}
    @if ($this->usaGastos())
        @php
            $gastos = $this->gastos();
            $utilidad = $this->utilidad();
        @endphp

        <div class="grid gap-4 sm:grid-cols-2">
            <x-filament::section>
                <p class="text-xs font-medium text-gray-400">Gastos</p>
                <p class="mt-1 text-3xl font-bold tabular-nums">
                    {{ \App\Support\Dinero::formatear($gastos['total']) }}
                </p>
                <div class="mt-2 space-y-1">
                    @forelse ($gastos['categorias'] as $categoria)
                        <div class="flex justify-between text-xs text-gray-500">
                            <span>{{ $categoria['categoria'] }}</span>
                            <span class="tabular-nums">{{ \App\Support\Dinero::formatear($categoria['total']) }}</span>
                        </div>
                    @empty
                        <p class="text-xs text-gray-500">Sin gastos registrados en este rango.</p>
                    @endforelse
                </div>
            </x-filament::section>

            <x-filament::section>
                <p class="text-xs font-medium text-gray-400">Lo que quedó</p>
                <p @class([
                    'mt-1 text-3xl font-bold tabular-nums',
                    'text-success-600 dark:text-success-400' => ! \App\Support\Dinero::esNegativo($utilidad),
                    'text-danger-600 dark:text-danger-400' => \App\Support\Dinero::esNegativo($utilidad),
                ])>
                    {{ \App\Support\Dinero::formatear($utilidad) }}
                </p>
                <p class="mt-1 text-xs text-gray-500">
                    Margen bruto {{ \App\Support\Dinero::formatear($resumen['margen']) }} − gastos {{ \App\Support\Dinero::formatear($gastos['total']) }}
                </p>
            </x-filament::section>
        </div>
    @endif

    {{-- ── Lo que no entró: descuentos, devoluciones y anuladas ───────── --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-filament::section>
            <p class="text-xs font-medium text-gray-400">Descuentos dados</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($controles['descuentos']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                En {{ $controles['conDescuento'] }} {{ $controles['conDescuento'] === 1 ? 'venta' : 'ventas' }} · ya restados de lo vendido
            </p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs font-medium text-gray-400">Devoluciones</p>
            <p class="mt-1 text-3xl font-bold tabular-nums">
                {{ \App\Support\Dinero::formatear($controles['devuelto']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                {{ $controles['devoluciones'] }} {{ $controles['devoluciones'] === 1 ? 'devolución' : 'devoluciones' }} · efectivo que volvió a la clienta
            </p>
        </x-filament::section>

        <x-filament::section>
            <p class="text-xs font-medium text-gray-400">Ventas anuladas</p>
            <p @class([
                'mt-1 text-3xl font-bold tabular-nums',
                'text-danger-600 dark:text-danger-400' => $controles['anuladas'] > 0,
            ])>
                {{ \App\Support\Dinero::formatear($controles['anulado']) }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                {{ $controles['anuladas'] }} {{ $controles['anuladas'] === 1 ? 'venta anulada' : 'ventas anuladas' }} · no cuentan en nada de esta página
            </p>
        </x-filament::section>
    </div>

    {{-- grid-cols-1 y no solo `grid`: sin columnas explícitas la columna se
         estira al contenido y a 360 px la tarjeta se sale de la pantalla. --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        {{-- ── Lo más vendido ─────────────────────────────────────────── --}}
        <div class="min-w-0 lg:col-span-2">
            <x-filament::section>
                <x-slot name="heading">Lo más vendido</x-slot>
                <x-slot name="description">
                    {{ $this->orden === 'margen' ? 'Por lo que dejó.' : 'Por unidades.' }}
                    El margen es lo que quedó después del costo de esa venta, sin ISV.
                </x-slot>

                {{-- En el cuerpo y no en el encabezado: a 360 px el encabezado
                     no tiene dónde ponerlos y se salen de la pantalla. --}}
                <div class="mb-2 flex gap-1.5">
                    <x-filament::button wire:click="ordenarPor('unidades')" size="xs"
                        :color="$this->orden === 'unidades' ? 'primary' : 'gray'">Por unidades</x-filament::button>
                    <x-filament::button wire:click="ordenarPor('margen')" size="xs"
                        :color="$this->orden === 'margen' ? 'primary' : 'gray'">Por ganancia</x-filament::button>
                </div>

                @forelse ($vendidos as $i => $fila)
                    <div class="flex items-center gap-3 border-b border-gray-100 py-2.5 last:border-0 dark:border-gray-800">
                        <span class="w-6 text-right text-sm tabular-nums text-gray-400">{{ $i + 1 }}</span>
                        <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ $fila['descripcion'] }}</span>
                        <span class="w-16 text-right text-sm font-semibold tabular-nums">{{ $fila['unidades'] }}</span>
                        {{-- El total se esconde en el celular: no cabe, y el margen es lo que se mira. --}}
                        <span class="hidden w-24 text-right text-sm tabular-nums text-gray-500 sm:block">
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

    {{-- ── Por cajera (3-dic-2026) ────────────────────────────────────── --}}
    <x-filament::section>
        <x-slot name="heading">Por cajera</x-slot>
        <x-slot name="description">La anulada cuenta para quien la cobró: lo que se mira es en qué turno pasan las cosas.</x-slot>

        @if ($cajeros === [])
            <p class="py-10 text-center text-sm text-gray-400">No hay ventas en este rango.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[32rem] whitespace-nowrap text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs text-gray-400 dark:border-gray-700">
                            <th class="py-2 font-medium">Cajera</th>
                            <th class="py-2 text-right font-medium">Ventas</th>
                            <th class="py-2 text-right font-medium">Cobrado</th>
                            <th class="py-2 text-right font-medium">Descuentos</th>
                            <th class="py-2 text-right font-medium">Anuladas</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($cajeros as $fila)
                            <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                <td class="py-2.5 font-medium">{{ $fila['cajero'] }}</td>
                                <td class="py-2.5 text-right tabular-nums">{{ $fila['ventas'] }}</td>
                                <td class="py-2.5 text-right font-semibold tabular-nums">{{ \App\Support\Dinero::formatear($fila['total']) }}</td>
                                <td class="py-2.5 text-right tabular-nums text-gray-500">{{ \App\Support\Dinero::formatear($fila['descuentos']) }}</td>
                                <td @class([
                                    'py-2.5 text-right tabular-nums',
                                    'text-danger-600 dark:text-danger-400' => $fila['anuladas'] > 0,
                                    'text-gray-400' => $fila['anuladas'] === 0,
                                ])>
                                    {{ $fila['anuladas'] }} · {{ \App\Support\Dinero::formatear($fila['anulado']) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    {{-- ── Anuladas (3-dic-2026) ──────────────────────────────────────── --}}
    @if ($anuladas !== [])
        <x-filament::section>
            <x-slot name="heading">Anuladas</x-slot>
            <x-slot name="description">Quién la cobró, quién la anuló y por qué. Clic para ver la venta.</x-slot>

            @foreach ($anuladas as $fila)
                <a href="{{ $fila['url'] }}"
                   class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5 border-b border-gray-100 py-2.5 last:border-0 hover:bg-gray-50 dark:border-gray-800 dark:hover:bg-white/5">
                    <span class="w-24 shrink-0 text-sm font-medium tabular-nums">{{ $fila['numero'] }}</span>
                    <span class="w-24 shrink-0 text-right text-sm font-semibold tabular-nums">{{ \App\Support\Dinero::formatear($fila['total']) }}</span>
                    <span class="min-w-0 flex-1 truncate text-sm text-gray-600 dark:text-gray-300">{{ $fila['motivo'] }}</span>
                    <span class="shrink-0 text-xs text-gray-400">
                        cobró {{ $fila['cajero'] }} · anuló {{ $fila['anulo'] }} · {{ $fila['cuando'] }}
                    </span>
                </a>
            @endforeach
        </x-filament::section>
    @endif

</x-filament-panels::page>
