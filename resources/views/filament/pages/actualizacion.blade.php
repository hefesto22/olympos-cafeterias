{{--
    SISTEMA → ACTUALIZACIÓN (5-dic-2026)

    Lee lo que dejó el actualizador de Windows (estado.json) y le pide
    "instalar ahora". Mientras instala, Apache se detiene: la página deja de
    consultar al servidor y se recarga sola cuando /up vuelve a responder.
--}}
@php($datos = $this->datos())

<x-filament-panels::page>
    <div
        @if (! $instalando) wire:poll.15s @endif
        class="max-w-2xl rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
    >
        @if ($instalando)
            <div
                class="flex items-start gap-4"
                x-data="{ cayo: false, inicio: Date.now() }"
                x-init="
                    const revisar = async () => {
                        try {
                            const respuesta = await fetch('/up', { cache: 'no-store' });
                            if (respuesta.ok && (cayo || Date.now() - inicio > 240000)) { window.location.reload(); return; }
                            if (! respuesta.ok) { cayo = true; }
                        } catch (e) { cayo = true; }
                        setTimeout(revisar, 5000);
                    };
                    setTimeout(revisar, 5000);
                "
            >
                <x-filament::loading-indicator class="h-8 w-8 shrink-0 text-primary-600" />
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Instalando la versión nueva…</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        Primero se hace un respaldo; después el sistema se detiene unos 2 minutos.
                        Esta página se recarga sola cuando vuelva. No apagues la PC.
                    </p>
                </div>
            </div>
        @else
            <dl class="grid gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Versión instalada</dt>
                    <dd class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ $datos['instalada'] }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Versión nueva</dt>
                    <dd class="mt-1">
                        @if ($datos['nueva'] !== null)
                            <x-filament::badge color="success" icon="heroicon-m-sparkles" size="lg">{{ $datos['nueva'] }}</x-filament::badge>
                        @elseif ($datos['configurado'])
                            <x-filament::badge color="gray" icon="heroicon-m-check-circle" size="lg">Está al día</x-filament::badge>
                        @else
                            <x-filament::badge color="warning" icon="heroicon-m-exclamation-triangle" size="lg">Sin revisar todavía</x-filament::badge>
                        @endif
                    </dd>
                </div>
            </dl>

            @if ($datos['mensaje'] !== '' || $datos['revisado'] !== '')
                <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                    {{ $datos['mensaje'] }}@if ($datos['revisado'] !== '') · Revisado el {{ $datos['revisado'] }}@endif
                </p>
            @endif

            @if ($datos['nueva'] !== null && $datos['turno_abierto'])
                <p class="mt-4 rounded-lg bg-warning-50 px-3 py-2 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
                    Hay un turno de caja abierto. Para instalar ahora hay que cerrarlo; si no, se instala sola esta noche.
                </p>
            @endif

            <div class="mt-6 flex flex-wrap gap-3">
                {{ $this->instalarAction }}
                {{ $this->buscarAction }}
            </div>
        @endif
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
