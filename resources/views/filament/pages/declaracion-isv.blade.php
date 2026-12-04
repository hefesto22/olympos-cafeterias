{{--
    DECLARACIÓN DE ISV DEL MES

    Todo sale de los snapshots congelados al cobrar (§8.4). Se recalcula en
    cada visita: no cierra el período ni presenta nada ante el SAR.
--}}
<x-filament-panels::page>

    @php
        $d = $this->declaracion();
        $enCurso = $this->esMesEnCurso();
    @endphp

    {{-- ── Período ────────────────────────────────────────────────────── --}}
    <x-filament::section>
        <x-slot name="heading">Período a declarar</x-slot>
        <x-slot name="description">
            El mes en curso se puede consultar como avance, pero no está cerrado hasta que termine.
        </x-slot>

        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="anio" class="block text-xs font-medium text-gray-500">Año</label>
                <select id="anio" wire:model.live="anio"
                        class="mt-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900">
                    @foreach ($this->aniosDisponibles() as $valor => $etiqueta)
                        <option value="{{ $valor }}">{{ $etiqueta }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="mes" class="block text-xs font-medium text-gray-500">Mes</label>
                <select id="mes" wire:model.live="mes"
                        class="mt-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900">
                    @foreach ($this->mesesDisponibles() as $valor => $etiqueta)
                        <option value="{{ $valor }}">{{ $etiqueta }}</option>
                    @endforeach
                </select>
            </div>

            <x-filament::icon-button icon="heroicon-o-chevron-left" color="gray" size="lg"
                wire:click="mesAnterior" label="Mes anterior" />
            <x-filament::icon-button icon="heroicon-o-chevron-right" color="gray" size="lg"
                wire:click="mesSiguiente" label="Mes siguiente" />

            <div class="ml-auto">
                <x-filament::button wire:click="exportar" icon="heroicon-o-arrow-down-tray" color="success">
                    Excel para el contador
                </x-filament::button>
            </div>
        </div>

        @if ($enCurso)
            <p class="mt-4 rounded-lg bg-warning-50 px-3 py-2 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
                Este mes todavía no termina: lo que ves es el acumulado hasta hoy.
            </p>
        @endif
    </x-filament::section>

    {{-- ── Lo que se vendió ───────────────────────────────────────────── --}}
    <x-filament::section>
        <x-slot name="heading">{{ $d['etiqueta'] }}</x-slot>
        <x-slot name="description">
            Del {{ \Illuminate\Support\Carbon::parse($d['desde'])->format('d/m/Y') }}
            al {{ \Illuminate\Support\Carbon::parse($d['hasta'])->format('d/m/Y') }}.
            Solo documentos cobrados.
        </x-slot>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <p class="text-xs font-medium text-gray-400">Documentos</p>
                <p class="mt-1 text-3xl font-bold tabular-nums">{{ $d['ventas'] }}</p>
            </div>

            <div>
                <p class="text-xs font-medium text-gray-400">Total vendido</p>
                <p class="mt-1 text-3xl font-bold tabular-nums">
                    {{ \App\Support\Dinero::formatear($d['total']) }}
                </p>
                {{-- Solo lo facturado con CAI le da crédito fiscal a la
                     clienta: el contador necesita ver los dos por separado. --}}
                <p class="mt-1 text-xs text-gray-500">
                    Con factura {{ \App\Support\Dinero::formatear($d['facturado']) }} ·
                    ticket interno {{ \App\Support\Dinero::formatear($d['ticketInterno']) }}
                </p>
            </div>

            <div>
                <p class="text-xs font-medium text-gray-400">Exento</p>
                <p class="mt-1 text-3xl font-bold tabular-nums">
                    {{ \App\Support\Dinero::formatear($d['exento']) }}
                </p>
            </div>

            <div>
                <p class="text-xs font-medium text-gray-400">Gravado</p>
                <p class="mt-1 text-3xl font-bold tabular-nums">
                    {{ \App\Support\Dinero::formatear($d['gravado']) }}
                </p>
                <p class="mt-1 text-xs text-gray-500">Sin ISV</p>
            </div>
        </div>
    </x-filament::section>

    {{-- ── La liquidación ─────────────────────────────────────────────── --}}
    <x-filament::section>
        <x-slot name="heading">Cuánto hay que pagar</x-slot>

        {{-- El desglose sale por TASA y no en dos columnas fijas: Honduras
             tiene 15 % general y 18 % para alcohol y tabaco, y la declaración
             los separa. --}}
        @foreach ($d['porTasa'] as $tramo)
            <div class="flex items-center justify-between border-b border-gray-100 py-2 text-sm dark:border-gray-800">
                <span class="text-gray-500">
                    Gravado al {{ $tramo['porcentaje'] }}
                    <span class="ml-2 tabular-nums text-gray-400">
                        {{ \App\Support\Dinero::formatear($tramo['base']) }}
                    </span>
                </span>
                <span class="font-medium tabular-nums">
                    {{ \App\Support\Dinero::formatear($tramo['isv']) }}
                </span>
            </div>
        @endforeach

        <div class="mt-4 space-y-2 border-t border-gray-200 pt-4 dark:border-gray-700">
            <div class="flex justify-between text-sm">
                <span class="text-gray-500">ISV débito (ventas)</span>
                <span class="font-medium tabular-nums">{{ \App\Support\Dinero::formatear($d['isvDebito']) }}</span>
            </div>

            {{-- Devoluciones del mes (4-dic-2026): ese ISV ya no se le debe al SAR. --}}
            <div class="flex justify-between text-sm">
                <span class="text-gray-500">
                    − ISV de devoluciones
                    <span class="ml-1 text-xs text-gray-400">{{ $d['devoluciones'] }} · {{ \App\Support\Dinero::formatear($d['totalDevuelto']) }} devuelto</span>
                </span>
                <span class="font-medium tabular-nums">{{ \App\Support\Dinero::formatear($d['isvDevuelto']) }}</span>
            </div>

            {{-- Explícito en cero y con su nota: todavía no hay módulo de
                 compras. Esconder la línea le haría creer al contador que el
                 dato ya está considerado. --}}
            <div class="flex justify-between text-sm">
                <span class="text-gray-500">
                    − ISV crédito (compras)
                    <span class="ml-1 text-xs text-gray-400">sin módulo de compras: lo carga el contador</span>
                </span>
                <span class="font-medium tabular-nums">{{ \App\Support\Dinero::formatear($d['isvCredito']) }}</span>
            </div>

            <div class="flex items-baseline justify-between border-t border-gray-200 pt-3 dark:border-gray-700">
                <span class="text-base font-semibold">ISV a pagar</span>
                <span class="text-4xl font-bold tabular-nums text-primary-600 dark:text-primary-400">
                    {{ \App\Support\Dinero::formatear($d['aPagar']) }}
                </span>
            </div>
        </div>

        @if ($d['anuladas'] > 0)
            {{-- El SAR pide los números anulados: un hueco en la numeración
                 hay que justificarlo. No suman al ISV, pero se informan. --}}
            <p class="mt-4 rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                {{ $d['anuladas'] }} {{ $d['anuladas'] === 1 ? 'documento anulado' : 'documentos anulados' }}
                por {{ \App\Support\Dinero::formatear($d['totalAnulado']) }}.
                No suman al ISV, pero van en el libro de ventas con su motivo.
            </p>
        @endif

        <p class="mt-4 text-xs text-gray-400">
            Este resumen NO es una declaración presentada ante el SAR: es el insumo para prepararla.
            Los números se recalculan cada vez, así que anular una venta de este mes los cambia.
        </p>
    </x-filament::section>

</x-filament-panels::page>
