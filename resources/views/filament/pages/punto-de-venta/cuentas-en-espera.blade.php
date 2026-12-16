{{--
    CUENTAS EN ESPERA (15-dic-2026): "que se pueda marcar como cuenta en espera
    y se le puedan ir agregando cosas". El botón deja lo de la pantalla a
    nombre de alguien (F8); la lista las retoma con un toque. La × borra la
    cuenta de quien no volvió (pregunta antes: lo que tenía no se cobra).

    Recibe: $cuentas (cuentasEnEspera()), $lineas, $cuentaNombre.
--}}
<button type="button" wire:click="abrirEspera" @disabled($lineas === [])
        class="flex w-full items-center justify-between gap-3 rounded-xl border border-gray-300 bg-white px-5 py-3 text-base font-semibold text-gray-700 shadow-xs transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-40 dark:border-white/15 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10">
    <span class="flex items-center gap-2.5">
        <x-filament::icon icon="heroicon-o-pause-circle" class="size-6 text-gray-400" />
        {{ $cuentaNombre !== null ? 'Volver a poner en espera' : 'Poner en espera' }}
    </span>
    <kbd class="rounded-md border border-gray-200 bg-gray-50 px-2 py-0.5 font-sans text-sm font-bold text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">F8</kbd>
</button>

@if ($cuentas !== [])
    <div class="overflow-hidden rounded-2xl bg-white ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/[0.07]">
        <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-5 py-3 dark:border-white/10">
            <p class="text-sm font-semibold text-gray-950 dark:text-white">Cuentas en espera</p>
            <span class="rounded-md bg-gray-100 px-1.5 py-0.5 text-xs font-semibold text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ count($cuentas) }}</span>
        </div>

        <ul class="max-h-80 divide-y divide-gray-100 overflow-y-auto dark:divide-white/5">
            @foreach ($cuentas as $cuenta)
                <li wire:key="cuenta-{{ $cuenta['id'] }}" class="flex items-center gap-1 px-2 py-1">
                    <button type="button" wire:click="retomarCuenta({{ $cuenta['id'] }})"
                            title="Retomar: sus productos vuelven a la pantalla"
                            class="flex min-w-0 flex-1 items-center justify-between gap-3 rounded-lg px-3 py-2 text-left transition hover:bg-gray-50 dark:hover:bg-white/5">
                        <span class="min-w-0">
                            <span class="block truncate font-semibold text-gray-950 dark:text-white">{{ $cuenta['nombre'] }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">
                                {{ $cuenta['productos'] }} {{ $cuenta['productos'] === 1 ? 'producto' : 'productos' }} · {{ $cuenta['desde'] }}
                            </span>
                        </span>
                        <span class="shrink-0 font-bold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($cuenta['total']) }}</span>
                    </button>
                    <button type="button" wire:click="descartarCuenta({{ $cuenta['id'] }})"
                            wire:confirm="¿Borrar la cuenta de {{ $cuenta['nombre'] }}? Lo que tenía no se cobra."
                            aria-label="Borrar la cuenta de {{ $cuenta['nombre'] }}"
                            class="flex size-9 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-danger-50 hover:text-danger-600 dark:hover:bg-danger-500/10 dark:hover:text-danger-400">
                        <x-filament::icon icon="heroicon-m-x-mark" class="size-5" />
                    </button>
                </li>
            @endforeach
        </ul>
    </div>
@endif
