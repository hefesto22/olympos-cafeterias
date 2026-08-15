{{--
    PANTALLA DE VENTA (§14)

    El flujo manda: escanear → escanear → escanear → F2 → efectivo → Enter.
    Por eso el foco vuelve SIEMPRE al buscador después de cada acción, y los
    atajos escuchan en window: la cajera nunca debería tener que hacer clic
    en un campo antes de escanear.
--}}
<x-filament-panels::page>

@if ($this->sesion() === null)
    {{-- Sin caja abierta no se cobra (§8.4). Estado vacío que guía al primer
         paso, no un mensaje de error. --}}
    <x-filament::section>
        <x-slot name="heading">Abrí la caja para empezar</x-slot>
        <x-slot name="description">
            Sin un turno abierto no se puede cobrar. Escribí el fondo con el que arrancás
            el día: es contra ese número que se hace el arqueo al cerrar.
        </x-slot>

        <div class="flex flex-wrap items-end gap-4">
            <div>
                <label for="apertura" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                    Fondo inicial
                </label>
                <input id="apertura" type="text" inputmode="decimal" wire:model="montoApertura"
                       class="mt-1 w-40 rounded-lg border-gray-300 text-lg tabular-nums dark:border-gray-600 dark:bg-gray-900">
            </div>

            <x-filament::button wire:click="abrirCaja" icon="heroicon-o-lock-open" size="lg">
                Abrir caja
            </x-filament::button>
        </div>
    </x-filament::section>
@else
    <div
        x-data="{
            /* Los atajos escuchan en window: §14 pide que la venta completa se
               haga sin tocar el mouse, así que no pueden depender de que un
               campo tenga el foco. */
            foco() { this.$refs.buscador?.focus(); this.$refs.buscador?.select(); },
        }"
        x-on:keydown.window.prevent.f2="$wire.abrirCobro()"
        x-on:keydown.window.escape="$wire.cancelarCobro()"
        x-on:venta-lista.window="foco()"
        {{-- $nextTick: sin esto el x-init corre antes de que el input exista
             en el DOM y la cajera tiene que hacer clic antes de escanear —
             justo lo que §14 dice que no debe pasar. --}}
        x-init="$nextTick(() => foco())"
        class="grid gap-4 lg:grid-cols-3"
    >
        {{-- ── Izquierda: buscador y carrito ─────────────────────────── --}}
        <div class="space-y-4 lg:col-span-2">
            <x-filament::section>
                {{--
                    Sin wire:model a proposito: es DIFERIDO en Livewire 3+, y el
                    servidor recibia la propiedad vacia al enviar. El valor va
                    como argumento de la llamada.

                    Se limpia el input ANTES de esperar la respuesta: §14 pide
                    que agregar se sienta instantaneo (<300 ms percibidos), y
                    el lector ya esta disparando el siguiente codigo.
                --}}
                <input
                    x-ref="buscador"
                    type="text"
                    autocomplete="off"
                    {{-- autofocus nativo: el x-init de Alpine no logró enfocar
                         al cargar, y §14 dice que la cajera no debería tener
                         que hacer clic antes de escanear. --}}
                    autofocus
                    placeholder="Escaneá el código o escribí el nombre…"
                    x-on:keydown.enter.prevent="
                        const texto = $event.target.value;
                        $event.target.value = '';
                        $wire.buscar(texto).then(() => foco());
                    "
                    class="w-full rounded-xl border-gray-300 px-4 py-4 text-xl dark:border-gray-600 dark:bg-gray-900"
                >

                @if ($sugerencias !== [])
                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($sugerencias as $s)
                            <li>
                                <button type="button" wire:click="agregar({{ $s['id'] }})"
                                        class="flex w-full items-center justify-between px-2 py-3 text-left hover:bg-gray-50 dark:hover:bg-gray-800">
                                    <span>{{ $s['etiqueta'] }}</span>
                                    <span class="tabular-nums text-gray-500">{{ $s['precio'] }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-filament::section>

            <x-filament::section>
                <x-slot name="heading">Venta en curso</x-slot>

                @forelse ($lineas as $i => $linea)
                    <div class="flex items-center gap-3 border-b border-gray-100 py-3 last:border-0 dark:border-gray-800">
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium">{{ $linea['descripcion'] }}</p>
                            <p class="text-sm text-gray-500 tabular-nums">
                                {{ \App\Support\Dinero::formatear($linea['precio']) }} c/u
                            </p>
                        </div>

                        <div class="flex items-center gap-1">
                            <x-filament::icon-button icon="heroicon-o-minus" size="sm" color="gray"
                                wire:click="sumarCantidad({{ $i }}, -1)" label="Quitar uno" />
                            <span class="w-10 text-center text-lg font-semibold tabular-nums">
                                {{ (int) $linea['cantidad'] }}
                            </span>
                            <x-filament::icon-button icon="heroicon-o-plus" size="sm" color="gray"
                                wire:click="sumarCantidad({{ $i }}, 1)" label="Agregar uno" />
                        </div>

                        <div class="w-28 text-right text-lg font-semibold tabular-nums">
                            {{ \App\Support\Dinero::formatear(\App\Support\Dinero::multiplicar($linea['precio'], $linea['cantidad'])) }}
                        </div>

                        <x-filament::icon-button icon="heroicon-o-trash" size="sm" color="danger"
                            wire:click="quitar({{ $i }})" label="Quitar del carrito" />
                    </div>
                @empty
                    <p class="py-10 text-center text-gray-400">
                        Escaneá el primer producto para empezar.
                    </p>
                @endforelse
            </x-filament::section>
        </div>

        {{-- ── Derecha: totales y cobro ───────────────────────────────── --}}
        <div class="space-y-4">
            <x-filament::section>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between text-gray-500">
                        <dt>Base imponible</dt>
                        <dd class="tabular-nums">{{ \App\Support\Dinero::formatear($this->totales()['base']) }}</dd>
                    </div>
                    <div class="flex justify-between text-gray-500">
                        <dt>ISV</dt>
                        <dd class="tabular-nums">{{ \App\Support\Dinero::formatear($this->totales()['isv']) }}</dd>
                    </div>
                </dl>

                <div class="mt-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                    <p class="text-sm text-gray-500">Total a pagar</p>
                    <p class="text-4xl font-bold tabular-nums">
                        {{ \App\Support\Dinero::formatear($this->totales()['total']) }}
                    </p>
                </div>

                @unless ($cobrando)
                    <div class="mt-4 flex gap-2">
                        <x-filament::button wire:click="abrirCobro" size="lg" class="flex-1"
                                            icon="heroicon-o-banknotes"
                                            :disabled="$lineas === []">
                            Cobrar · F2
                        </x-filament::button>

                        @if ($lineas !== [])
                            <x-filament::button wire:click="vaciar" color="gray" size="lg" icon="heroicon-o-x-mark"
                                                label="Vaciar" />
                        @endif
                    </div>
                @endunless
            </x-filament::section>

            @if ($cobrando)
                <x-filament::section>
                    <x-slot name="heading">Cobro</x-slot>
                    <x-slot name="description">Pago mixto: dejá en cero lo que no se use.</x-slot>

                    <form wire:submit.prevent="cobrar" class="space-y-4">
                        <div>
                            <label for="efectivo" class="block text-sm font-medium">Efectivo</label>
                            <input id="efectivo" type="text" inputmode="decimal" wire:model.live="efectivo" autofocus
                                   class="mt-1 w-full rounded-lg border-gray-300 py-3 text-2xl tabular-nums dark:border-gray-600 dark:bg-gray-900">
                        </div>

                        <div>
                            <label for="tarjeta" class="block text-sm font-medium">Tarjeta</label>
                            <input id="tarjeta" type="text" inputmode="decimal" wire:model.live="tarjeta"
                                   class="mt-1 w-full rounded-lg border-gray-300 py-3 text-2xl tabular-nums dark:border-gray-600 dark:bg-gray-900">
                        </div>

                        {{-- §14: el vuelto se muestra GRANDE. Es el dato que la
                             cajera lee de reojo con la clienta enfrente. --}}
                        @if (! \App\Support\Dinero::esCero($this->falta()))
                            <div class="rounded-xl bg-danger-50 p-4 text-center dark:bg-danger-500/10">
                                <p class="text-sm text-danger-700 dark:text-danger-400">Falta</p>
                                <p class="text-3xl font-bold tabular-nums text-danger-700 dark:text-danger-400">
                                    {{ \App\Support\Dinero::formatear($this->falta()) }}
                                </p>
                            </div>
                        @else
                            <div class="rounded-xl bg-success-50 p-4 text-center dark:bg-success-500/10">
                                <p class="text-sm text-success-700 dark:text-success-400">Vuelto</p>
                                <p class="text-5xl font-bold tabular-nums text-success-700 dark:text-success-400">
                                    {{ \App\Support\Dinero::formatear($this->vuelto()) }}
                                </p>
                            </div>
                        @endif

                        <div class="flex gap-2">
                            <x-filament::button type="submit" size="lg" class="flex-1" icon="heroicon-o-check"
                                                :disabled="! \App\Support\Dinero::esCero($this->falta())">
                                Confirmar · Enter
                            </x-filament::button>
                            <x-filament::button wire:click="cancelarCobro" color="gray" size="lg">
                                Esc
                            </x-filament::button>
                        </div>
                    </form>
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">Turno</x-slot>
                <p class="text-sm text-gray-500">
                    Abierto por {{ $this->sesion()->usuario->name }} ·
                    fondo {{ \App\Support\Dinero::formatear($this->sesion()->monto_apertura) }}
                </p>
                <p class="mt-1 text-sm text-gray-500">
                    Día de caja: {{ $this->sesion()->fecha_operacion->format('d/m/Y') }}
                </p>
            </x-filament::section>
        </div>
    </div>
@endif

</x-filament-panels::page>
