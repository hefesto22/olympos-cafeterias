{{--
    PANTALLA DE VENTA (§14)

    Dos formas de vender, y las dos tienen que estar SIEMPRE disponibles:

      · el lector: escanear → escanear → F2 → efectivo → Enter
      · el dedo:   tocar la tarjeta → elegir el tamaño → F2 → Enter

    El menú está siempre en pantalla. El buscador RECORTA la cuadrícula, no
    la reemplaza: obligar a teclear el nombre de cada café antes de poder
    tocarlo es exactamente la fricción que §14 manda eliminar.
--}}
<x-filament-panels::page>

{{--
    Arqueo del turno recién cerrado. Aparece DESPUÉS de contar y no antes:
    ese es todo el punto del cierre a ciegas (§8.4). Se queda en pantalla
    hasta que se abra el siguiente turno, porque es el número que la dueña
    anota o fotografía.
--}}
@if ($cierre !== [])
    {{--
        Bloque abierto y cerrado, NUNCA la forma corta de una sola línea.

        Blade extrae los bloques de PHP con un regex perezoso ANTES de compilar
        nada: arranca en la primera apertura del archivo y termina en el primer
        cierre que encuentre. Con una forma corta suelta acá arriba y un bloque
        cerrado cien líneas más abajo, ese regex se come todo lo del medio y lo
        convierte en PHP crudo. El error que sale —"unexpected token @"— apunta
        a una línea que no tiene nada de malo.

        (Y ojo: tampoco se puede escribir ese regex literal en un comentario
        como este. Blade lo extrae igual: los comentarios se limpian DESPUÉS.)
    --}}
    @php
        $diferencia = $cierre['diferencia'];
        $cuadro = \App\Support\Dinero::esCero($diferencia);
        $faltante = \App\Support\Dinero::esNegativo($diferencia);
    @endphp

    <x-filament::section>
        <x-slot name="heading">Turno cerrado · {{ $cierre['fecha'] }}</x-slot>
        <x-slot name="description">
            Este es el resultado del arqueo. Anotalo antes de abrir el siguiente turno.
        </x-slot>

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <p class="text-xs uppercase tracking-wider text-gray-400">Efectivo esperado</p>
                <p class="text-2xl font-bold tabular-nums">
                    {{ \App\Support\Dinero::formatear($cierre['esperado']) }}
                </p>
                <p class="mt-1 text-xs text-gray-500">
                    Fondo {{ \App\Support\Dinero::formatear($cierre['apertura']) }}
                    + ventas {{ \App\Support\Dinero::formatear($cierre['efectivo']) }}
                </p>
            </div>

            <div>
                <p class="text-xs uppercase tracking-wider text-gray-400">Contado</p>
                <p class="text-2xl font-bold tabular-nums">
                    {{ \App\Support\Dinero::formatear($cierre['contado']) }}
                </p>
                <p class="mt-1 text-xs text-gray-500">
                    Tarjeta del turno: {{ \App\Support\Dinero::formatear($cierre['tarjeta']) }}
                </p>
            </div>

            {{-- Un sobrante importa tanto como un faltante: casi siempre es un
                 cobro que no se registró. Por eso ninguno de los dos se pinta
                 de verde. --}}
            <div @class([
                'rounded-xl p-4',
                'bg-success-50 dark:bg-success-500/10' => $cuadro,
                'bg-danger-50 dark:bg-danger-500/10' => ! $cuadro && $faltante,
                'bg-warning-50 dark:bg-warning-500/10' => ! $cuadro && ! $faltante,
            ])>
                <p @class([
                    'text-xs uppercase tracking-wider',
                    'text-success-700 dark:text-success-400' => $cuadro,
                    'text-danger-700 dark:text-danger-400' => ! $cuadro && $faltante,
                    'text-warning-700 dark:text-warning-400' => ! $cuadro && ! $faltante,
                ])>
                    @if ($cuadro) Cuadró @elseif ($faltante) Faltante @else Sobrante @endif
                </p>
                <p @class([
                    'text-2xl font-bold tabular-nums',
                    'text-success-700 dark:text-success-400' => $cuadro,
                    'text-danger-700 dark:text-danger-400' => ! $cuadro && $faltante,
                    'text-warning-700 dark:text-warning-400' => ! $cuadro && ! $faltante,
                ])>
                    {{ \App\Support\Dinero::formatear($diferencia) }}
                </p>
            </div>
        </div>
    </x-filament::section>
@endif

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
    @php
        // Una sola llamada por render: catalogo() consulta la base, y la
        // cuadrícula y el selector de presentaciones miran lo MISMO.
        $menu = $this->catalogo();
        $totales = $this->totales();

        $elegido = null;

        if ($eligiendo !== null) {
            foreach ($menu as $grupo) {
                foreach ($grupo['productos'] as $tarjeta) {
                    if ($tarjeta['id'] === $eligiendo) {
                        $elegido = $tarjeta;
                        break 2;
                    }
                }
            }
        }
    @endphp

    <div
        x-data="{
            temporizador: null,

            foco() { this.$refs.buscador?.focus(); this.$refs.buscador?.select(); },

            /* El input se vacía desde el navegador porque NO está atado con
               wire:model: es diferido en Livewire 3+ y le peleaba al lector,
               que teclea rapidísimo y manda Enter sin esperar a nadie. */
            limpiar() {
                clearTimeout(this.temporizador);
                if (this.$refs.buscador) this.$refs.buscador.value = '';
                this.foco();
            },

            /* Debounce propio, no el de Alpine: hay que poder CANCELARLO.
               Sin esto, el filtro pendiente llegaba después del Enter y volvía
               a poner el texto que la cajera ya había usado para agregar. */
            filtrar(valor) {
                clearTimeout(this.temporizador);
                this.temporizador = setTimeout(() => $wire.filtrar(valor), 300);
            },

            enter(valor) {
                clearTimeout(this.temporizador);
                $wire.buscar(valor);
            },
        }"
        {{-- Los atajos escuchan en window: §14 pide que la venta completa se
             haga sin tocar el mouse, así que no pueden depender de que un
             campo tenga el foco. --}}
        x-on:keydown.window.prevent.f2="$wire.abrirCobro()"
        x-on:keydown.window.escape="$wire.escapar()"
        x-on:buscador-limpio.window="limpiar()"
        {{-- $nextTick: sin esto el x-init corre antes de que el input exista
             en el DOM y la cajera tiene que hacer clic antes de escanear. --}}
        x-init="$nextTick(() => foco())"
        class="grid gap-4 lg:grid-cols-3"
    >
        {{-- ── Izquierda: buscador y menú ─────────────────────────────── --}}
        <div class="space-y-4 lg:col-span-2">
            <div class="relative">
                <input
                    x-ref="buscador"
                    type="text"
                    autocomplete="off"
                    {{-- autofocus nativo: el x-init de Alpine no logró enfocar
                         al cargar, y §14 dice que la cajera no debería tener
                         que hacer clic antes de escanear. --}}
                    autofocus
                    placeholder="Escaneá el código o escribí para filtrar el menú…"
                    x-on:input="filtrar($event.target.value)"
                    x-on:keydown.enter.prevent="enter($event.target.value)"
                    class="w-full rounded-xl border-gray-300 py-4 pl-12 pr-4 text-lg shadow-sm dark:border-gray-600 dark:bg-gray-900"
                >

                <x-filament::icon
                    icon="heroicon-o-magnifying-glass"
                    class="pointer-events-none absolute left-4 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400"
                />

                @if ($busqueda !== '')
                    <button type="button"
                            x-on:click="limpiar(); $wire.filtrar('')"
                            class="absolute right-3 top-1/2 -translate-y-1/2 rounded-lg px-3 py-1.5 text-sm font-medium text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-800">
                        Ver todo
                    </button>
                @endif
            </div>

            <div wire:loading.class="opacity-50" wire:target="filtrar,buscar" class="space-y-6 transition-opacity">
                @forelse ($menu as $grupo)
                    <div wire:key="cat-{{ $loop->index }}-{{ $grupo['nombre'] }}">
                        <h3 class="mb-3 text-xs font-semibold uppercase tracking-wider text-gray-400">
                            {{ $grupo['nombre'] }}
                        </h3>

                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
                            @foreach ($grupo['productos'] as $tarjeta)
                                {{-- Toda la tarjeta es el botón: en una tablet,
                                     un blanco chico es un pedido equivocado. --}}
                                <button
                                    type="button"
                                    wire:key="prod-{{ $tarjeta['id'] }}"
                                    wire:click="elegirProducto({{ $tarjeta['id'] }})"
                                    class="group relative flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white text-left shadow-sm transition hover:border-primary-500 hover:shadow-md focus:outline-none focus:ring-2 focus:ring-primary-500 active:scale-[.98] dark:border-gray-700 dark:bg-gray-900"
                                >
                                    <div class="relative aspect-[4/3] w-full overflow-hidden bg-gray-100 dark:bg-gray-800">
                                        @if ($tarjeta['imagen'] !== null)
                                            <img src="{{ $tarjeta['imagen'] }}" alt="{{ $tarjeta['nombre'] }}"
                                                 loading="lazy"
                                                 class="h-full w-full object-cover transition group-hover:scale-105">
                                        @else
                                            {{-- Sin foto no se rompe la cuadrícula: la
                                                 inicial mantiene la tarjeta reconocible
                                                 mientras la dueña sube las imágenes. --}}
                                            <div class="flex h-full w-full items-center justify-center text-4xl font-bold text-gray-300 dark:text-gray-600">
                                                {{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($tarjeta['nombre'], 0, 1)) }}
                                            </div>
                                        @endif

                                        @if (count($tarjeta['variantes']) > 1)
                                            <span class="absolute right-2 top-2 rounded-full bg-gray-950/70 px-2 py-0.5 text-xs font-medium text-white">
                                                {{ count($tarjeta['variantes']) }} tamaños
                                            </span>
                                        @endif
                                    </div>

                                    <div class="flex flex-1 flex-col justify-between gap-1 p-3">
                                        <p class="line-clamp-2 text-sm font-medium leading-snug">
                                            {{ $tarjeta['nombre'] }}
                                        </p>
                                        <p class="text-base font-bold tabular-nums text-primary-600 dark:text-primary-400">
                                            @if (count($tarjeta['variantes']) > 1)
                                                <span class="text-xs font-normal text-gray-500">desde</span>
                                            @endif
                                            {{ \App\Support\Dinero::formatear($tarjeta['desde']) }}
                                        </p>
                                    </div>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @empty
                    <div class="rounded-xl border border-dashed border-gray-300 py-16 text-center dark:border-gray-700">
                        @if ($busqueda !== '')
                            <p class="text-gray-500">Nada del menú coincide con «{{ $busqueda }}».</p>
                            <button type="button" x-on:click="limpiar(); $wire.filtrar('')"
                                    class="mt-2 text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">
                                Ver todo el menú
                            </button>
                        @else
                            <p class="text-gray-500">Todavía no hay productos con precio en el menú.</p>
                            <p class="mt-1 text-sm text-gray-400">Cargalos desde Catálogo → Productos.</p>
                        @endif
                    </div>
                @endforelse
            </div>
        </div>

        {{--
            ── Derecha: UNA sola tarjeta que entra sin scrollear ──────────

            Antes eran tres secciones apiladas —carrito, cobro y turno— y al
            abrir el cobro todo se empujaba hacia abajo: la cajera tenía que
            scrollear para llegar al botón de confirmar, con la clienta
            enfrente. Ahora la tarjeta ocupa el alto de la pantalla, lo único
            que scrollea son las líneas, y el pie con el total y el cobro
            queda SIEMPRE a la vista.

            Los datos del turno se fueron al subtítulo de la página: son
            información de referencia, no algo que se mire mientras se cobra.
        --}}
        <div class="lg:sticky lg:top-6 lg:self-start">
            <div class="flex max-h-[calc(100vh-9rem)] flex-col overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">

                {{-- Encabezado --}}
                <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 dark:border-white/10">
                    <h3 class="text-base font-semibold">Venta en curso</h3>

                    @if ($lineas !== [])
                        <button type="button" wire:click="vaciar"
                                class="rounded px-2 py-1 text-xs font-medium text-gray-500 hover:text-danger-600 hover:underline">
                            Vaciar
                        </button>
                    @endif
                </div>

                {{-- Las líneas son lo ÚNICO que scrollea --}}
                <div class="min-h-0 flex-1 overflow-y-auto px-4">
                    @forelse ($lineas as $i => $linea)
                        <div wire:key="linea-{{ $i }}"
                             class="border-b border-gray-100 py-3 last:border-0 dark:border-white/5">
                            <div class="flex items-center gap-2">
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium">{{ $linea['descripcion'] }}</p>
                                    <p class="text-xs tabular-nums text-gray-500">
                                        {{ \App\Support\Dinero::formatear($this->precioDeLinea($i)) }} c/u
                                    </p>
                                </div>

                                <div class="flex items-center gap-0.5">
                                    <x-filament::icon-button icon="heroicon-o-minus" size="sm" color="gray"
                                        wire:click="sumarCantidad({{ $i }}, -1)" label="Quitar uno" />
                                    <span class="w-7 text-center text-base font-semibold tabular-nums">
                                        {{ (int) $linea['cantidad'] }}
                                    </span>
                                    <x-filament::icon-button icon="heroicon-o-plus" size="sm" color="gray"
                                        wire:click="sumarCantidad({{ $i }}, 1)" label="Agregar uno" />
                                </div>

                                <div class="w-20 text-right text-sm font-semibold tabular-nums">
                                    {{ \App\Support\Dinero::formatear($this->totalDeLinea($i)) }}
                                </div>

                                <x-filament::icon-button icon="heroicon-o-trash" size="sm" color="danger"
                                    wire:click="quitar({{ $i }})" label="Quitar del carrito" />
                            </div>

                            {{-- Los extras van a la vista del ticket tal cual se
                                 ven acá: si la clienta pidió leche de almendra,
                                 tiene que poder verificarlo antes de pagar. --}}
                            @if ($linea['modificadores'] !== [])
                                <div class="mt-1.5 flex flex-wrap gap-1">
                                    @foreach ($linea['modificadores'] as $extra)
                                        <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                            {{ $extra['nombre'] }}@unless (\App\Support\Dinero::esCero($extra['precio_extra'])) · +{{ \App\Support\Dinero::formatear($extra['precio_extra']) }}@endunless
                                        </span>
                                    @endforeach
                                </div>
                            @endif

                            @if ($this->admiteExtras($i))
                                <button type="button" wire:click="abrirModificadores({{ $i }})"
                                        class="mt-1.5 text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">
                                    {{ $linea['modificadores'] === [] ? '+ Extras' : 'Cambiar extras' }}
                                </button>
                            @endif
                        </div>
                    @empty
                        <p class="py-10 text-center text-sm text-gray-400">
                            Tocá un producto del menú o escaneá su código.
                        </p>
                    @endforelse
                </div>

                {{-- Pie: SIEMPRE a la vista, pase lo que pase con las líneas --}}
                <div class="border-t border-gray-100 bg-gray-50/60 px-4 py-3 dark:border-white/10 dark:bg-white/[0.02]">
                    <div class="flex items-center justify-between text-xs text-gray-500">
                        <span>Base {{ \App\Support\Dinero::formatear($totales['base']) }}</span>
                        <span>ISV {{ \App\Support\Dinero::formatear($totales['isv']) }}</span>
                    </div>

                    <div class="mt-1 flex items-baseline justify-between">
                        <span class="text-sm text-gray-500">Total</span>
                        <span class="text-3xl font-bold tabular-nums">
                            {{ \App\Support\Dinero::formatear($totales['total']) }}
                        </span>
                    </div>

                    {{-- Un solo botón. Todo el cobro —forma de pago, monto,
                         a nombre de quién y el vuelto— vive en el modal: acá
                         no entra nada más sin empujar algo fuera de la
                         pantalla. --}}
                    <x-filament::button wire:click="abrirCobro" size="lg" icon="heroicon-o-banknotes"
                                        class="mt-3 w-full" :disabled="$lineas === []">
                        Cobrar · F2
                    </x-filament::button>
                </div>
            </div>
        </div>

        {{-- ── Cobro: forma de pago, cliente y vuelto, todo junto ─────── --}}
        @if ($cobrando)
            <div
                class="fixed inset-0 z-50 flex items-end justify-center bg-gray-950/60 p-4 sm:items-center"
                x-on:click.self="$wire.cancelarCobro()"
            >
                <form wire:submit.prevent="cobrar"
                      class="flex max-h-[90vh] w-full max-w-md flex-col overflow-hidden rounded-2xl bg-white shadow-2xl dark:bg-gray-900">

                    <div class="flex items-baseline justify-between gap-3 border-b border-gray-100 px-5 py-4 dark:border-white/10">
                        <div>
                            <p class="text-xs uppercase tracking-wider text-gray-400">Cobrar</p>
                            <p class="text-3xl font-bold tabular-nums">
                                {{ \App\Support\Dinero::formatear($totales['total']) }}
                            </p>
                        </div>
                        <x-filament::icon-button icon="heroicon-o-x-mark" color="gray"
                            wire:click="cancelarCobro" label="Cancelar" />
                    </div>

                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                        {{-- ── Cómo paga ─────────────────────────────────── --}}
                        <div>
                            <p class="mb-1.5 text-xs font-medium text-gray-500">Forma de pago</p>
                            <div class="grid grid-cols-4 gap-1">
                                @foreach (\App\Filament\Pages\PuntoDeVentaPage::FORMAS as $valor => $etiqueta)
                                    <button
                                        type="button"
                                        wire:key="forma-{{ $valor }}"
                                        wire:click="elegirFormaPago('{{ $valor }}')"
                                        @class([
                                            'rounded-lg border px-1 py-2 text-xs font-medium transition',
                                            'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-400' => $formaPago === $valor,
                                            'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-400' => $formaPago !== $valor,
                                        ])
                                    >
                                        {{ $etiqueta }}
                                    </button>
                                @endforeach
                            </div>
                        </div>

                        @if (in_array($formaPago, ['efectivo', 'mixto'], true))
                            <div class="flex items-center gap-2">
                                <label for="efectivo" class="w-24 shrink-0 text-xs text-gray-500">Efectivo</label>
                                <input id="efectivo" type="text" inputmode="decimal" wire:model.live="efectivo" autofocus
                                       class="w-full rounded-lg border-gray-300 py-2 text-right text-xl tabular-nums dark:border-gray-600 dark:bg-gray-900">
                            </div>
                        @endif

                        @if (in_array($formaPago, ['tarjeta', 'mixto'], true))
                            <div class="space-y-1.5">
                                <div class="flex items-center gap-2">
                                    <label for="tarjeta" class="w-24 shrink-0 text-xs text-gray-500">Tarjeta</label>
                                    <input id="tarjeta" type="text" inputmode="decimal" wire:model.live="tarjeta"
                                           @if ($formaPago === 'tarjeta') autofocus @endif
                                           class="w-full rounded-lg border-gray-300 py-2 text-right text-xl tabular-nums dark:border-gray-600 dark:bg-gray-900">
                                </div>
                                <input type="text" wire:model="referenciaTarjeta" maxlength="60"
                                       placeholder="Últimos 4 dígitos (opcional)"
                                       class="w-full rounded-lg border-gray-300 py-1.5 text-xs dark:border-gray-600 dark:bg-gray-900">
                            </div>
                        @endif

                        @if (in_array($formaPago, ['transferencia', 'mixto'], true))
                            <div class="space-y-1.5">
                                <div class="flex items-center gap-2">
                                    <label for="transferencia" class="w-24 shrink-0 text-xs text-gray-500">Transferencia</label>
                                    <input id="transferencia" type="text" inputmode="decimal" wire:model.live="transferencia"
                                           @if ($formaPago === 'transferencia') autofocus @endif
                                           class="w-full rounded-lg border-gray-300 py-2 text-right text-xl tabular-nums dark:border-gray-600 dark:bg-gray-900">
                                </div>
                                <input type="text" wire:model="referenciaTransferencia" maxlength="60"
                                       placeholder="Número de transferencia (opcional)"
                                       class="w-full rounded-lg border-gray-300 py-1.5 text-xs dark:border-gray-600 dark:bg-gray-900">
                            </div>
                        @endif

                        {{-- ── A nombre de quién (§8.5) ──────────────────── --}}
                        <div class="border-t border-gray-100 pt-4 dark:border-white/10">
                            <p class="mb-1.5 text-xs font-medium text-gray-500">A nombre de</p>

                            {{-- Las dos únicas respuestas a la pregunta que la
                                 cajera hace en voz alta. --}}
                            <div class="grid grid-cols-2 gap-1">
                                @foreach (['final' => 'Consumidor final', 'rtn' => 'Con RTN'] as $valor => $etiqueta)
                                    <button
                                        type="button"
                                        wire:key="tipo-cliente-{{ $valor }}"
                                        wire:click="elegirTipoCliente('{{ $valor }}')"
                                        @class([
                                            'rounded-lg border px-2 py-2 text-xs font-medium transition',
                                            'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-400' => $tipoCliente === $valor,
                                            'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-400' => $tipoCliente !== $valor,
                                        ])
                                    >
                                        {{ $etiqueta }}
                                    </button>
                                @endforeach
                            </div>

                            @if ($tipoCliente === 'rtn')
                                {{-- Sin CAI encendido el documento sigue siendo un
                                     ticket interno: llevar RTN no le da crédito
                                     fiscal a nadie, y conviene decirlo antes de
                                     pedir los datos (§8.5). --}}
                                @unless ($this->tienda()->cai_activo)
                                    <p class="mt-2 rounded-lg bg-warning-50 px-2.5 py-1.5 text-xs text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
                                        El CAI está apagado: no da crédito fiscal aunque lleve RTN.
                                    </p>
                                @endunless

                                <div class="mt-2 space-y-2">
                                    <div class="relative">
                                        <input type="text" wire:model="clienteRtn"
                                               x-on:input.debounce.400ms="$wire.buscarCliente($event.target.value)"
                                               placeholder="RTN o nombre del cliente"
                                               class="w-full rounded-lg border-gray-300 py-2 text-sm tabular-nums dark:border-gray-600 dark:bg-gray-900">

                                        @if ($clientesSugeridos !== [])
                                            <ul class="absolute z-20 mt-1 w-full overflow-hidden rounded-lg border border-gray-200 bg-white shadow-lg dark:border-gray-700 dark:bg-gray-900">
                                                @foreach ($clientesSugeridos as $sugerido)
                                                    <li wire:key="cliente-{{ $sugerido['id'] }}">
                                                        <button type="button" wire:click="elegirCliente({{ $sugerido['id'] }})"
                                                                class="flex w-full flex-col px-3 py-2 text-left hover:bg-gray-50 dark:hover:bg-gray-800">
                                                            <span class="text-sm font-medium">{{ $sugerido['nombre'] }}</span>
                                                            @if ($sugerido['rtn'])
                                                                <span class="text-xs tabular-nums text-gray-500">{{ $sugerido['rtn'] }}</span>
                                                            @endif
                                                        </button>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>

                                    <input type="text" wire:model="clienteNombre"
                                           placeholder="Nombre o razón social"
                                           class="w-full rounded-lg border-gray-300 py-2 text-sm dark:border-gray-600 dark:bg-gray-900">

                                    @if ($clienteId !== null)
                                        {{-- Ya estaba guardado: no se vuelve a crear
                                             ni se le pisa el nombre por un dedazo. --}}
                                        <p class="text-xs text-success-600 dark:text-success-400">
                                            Cliente ya registrado · se reutiliza
                                        </p>
                                    @endif
                                </div>
                            @endif

                            @if ($errorCliente !== '')
                                <p class="mt-2 rounded-lg bg-danger-50 px-2.5 py-1.5 text-xs text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                                    {{ $errorCliente }}
                                </p>
                            @endif
                        </div>
                    </div>

                    {{-- Pie del modal: el vuelto y el botón nunca scrollean --}}
                    <div class="space-y-3 border-t border-gray-100 px-5 py-4 dark:border-white/10">
                        {{-- §14: el vuelto es el dato que la cajera lee de reojo
                             con la clienta enfrente. --}}
                        @if (! \App\Support\Dinero::esCero($this->falta()))
                            <div class="flex items-baseline justify-between rounded-lg bg-danger-50 px-3 py-2 dark:bg-danger-500/10">
                                <span class="text-sm font-medium text-danger-700 dark:text-danger-400">Falta</span>
                                <span class="text-2xl font-bold tabular-nums text-danger-700 dark:text-danger-400">
                                    {{ \App\Support\Dinero::formatear($this->falta()) }}
                                </span>
                            </div>
                        @elseif (\App\Support\Dinero::esCero($this->vuelto()))
                            <div class="rounded-lg bg-success-50 px-3 py-2 text-center text-sm font-medium text-success-700 dark:bg-success-500/10 dark:text-success-400">
                                Pago exacto
                            </div>
                        @else
                            <div class="flex items-baseline justify-between rounded-lg bg-success-50 px-3 py-2 dark:bg-success-500/10">
                                <span class="text-sm font-medium text-success-700 dark:text-success-400">Vuelto</span>
                                <span class="text-3xl font-bold tabular-nums text-success-700 dark:text-success-400">
                                    {{ \App\Support\Dinero::formatear($this->vuelto()) }}
                                </span>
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
                    </div>
                </form>
            </div>
        @endif

        {{-- ── Selector de presentaciones ─────────────────────────────── --}}
        @if ($elegido !== null)
            {{--
                Se abre solo cuando el producto tiene MÁS DE UNA presentación:
                con una sola, elegirProducto() la agrega directo. Preguntar
                entre una única opción es fricción pura.
            --}}
            <div
                class="fixed inset-0 z-40 flex items-end justify-center bg-gray-950/60 p-4 sm:items-center"
                {{-- .self de Alpine: tocar el fondo cierra, tocar la
                     tarjeta de adentro no. --}}
                x-on:click.self="$wire.cerrarSeleccion()"
            >
                <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl dark:bg-gray-900">
                    <div class="mb-4 flex items-start justify-between gap-3">
                        <div>
                            <p class="text-xs uppercase tracking-wider text-gray-400">Elegí la presentación</p>
                            <h3 class="text-lg font-semibold">{{ $elegido['nombre'] }}</h3>
                        </div>
                        <x-filament::icon-button icon="heroicon-o-x-mark" color="gray"
                            wire:click="cerrarSeleccion" label="Cerrar" />
                    </div>

                    <div class="grid gap-2">
                        @foreach ($elegido['variantes'] as $variante)
                            <button
                                type="button"
                                wire:key="var-{{ $variante['id'] }}"
                                wire:click="agregar({{ $variante['id'] }})"
                                class="flex items-center justify-between rounded-xl border border-gray-200 px-4 py-4 text-left transition hover:border-primary-500 hover:bg-primary-50 active:scale-[.99] dark:border-gray-700 dark:hover:bg-primary-500/10"
                            >
                                <span class="font-medium">{{ $variante['nombre'] ?: 'Único' }}</span>
                                <span class="text-lg font-bold tabular-nums">
                                    {{ \App\Support\Dinero::formatear($variante['precio']) }}
                                </span>
                            </button>
                        @endforeach
                    </div>

                    <p class="mt-4 text-center text-xs text-gray-400">Esc para cerrar</p>
                </div>
            </div>
        @endif

        {{-- ── Extras de la línea (D5) ────────────────────────────────── --}}
        @if ($modificando !== null && isset($lineas[$modificando]))
            @php
                $grupos = $this->gruposDeLinea();
            @endphp

            <div
                class="fixed inset-0 z-50 flex items-end justify-center bg-gray-950/60 p-4 sm:items-center"
                x-on:click.self="$wire.cerrarModificadores()"
            >
                <div class="flex max-h-[85vh] w-full max-w-md flex-col rounded-2xl bg-white shadow-2xl dark:bg-gray-900">
                    <div class="flex items-start justify-between gap-3 border-b border-gray-100 p-5 dark:border-gray-800">
                        <div class="min-w-0">
                            <p class="text-xs uppercase tracking-wider text-gray-400">Extras</p>
                            <h3 class="truncate text-lg font-semibold">{{ $lineas[$modificando]['descripcion'] }}</h3>
                        </div>
                        <x-filament::icon-button icon="heroicon-o-x-mark" color="gray"
                            wire:click="cerrarModificadores" label="Cerrar" />
                    </div>

                    <div class="flex-1 space-y-5 overflow-y-auto p-5">
                        @forelse ($grupos as $grupo)
                            <div wire:key="grupo-{{ $grupo['id'] }}">
                                <div class="mb-2 flex items-baseline justify-between gap-2">
                                    <h4 class="text-sm font-semibold">{{ $grupo['nombre'] }}</h4>
                                    <span class="shrink-0 text-xs text-gray-400">
                                        @if ($grupo['min'] >= 1)
                                            <span class="font-medium text-danger-600 dark:text-danger-400">Obligatorio</span> ·
                                        @endif
                                        {{ $grupo['multiple'] ? 'hasta '.$grupo['max'] : 'elegí una' }}
                                    </span>
                                </div>

                                <div class="grid gap-1.5">
                                    @foreach ($grupo['opciones'] as $opcion)
                                        @php
                                            $marcado = $this->estaMarcado($grupo['id'], $opcion['id']);
                                        @endphp

                                        <button
                                            type="button"
                                            wire:key="op-{{ $opcion['id'] }}"
                                            wire:click="alternarModificador({{ $grupo['id'] }}, {{ $opcion['id'] }})"
                                            @class([
                                                'flex items-center justify-between gap-3 rounded-xl border px-3 py-3 text-left text-sm transition',
                                                'border-primary-500 bg-primary-50 dark:bg-primary-500/10' => $marcado,
                                                'border-gray-200 hover:border-gray-300 dark:border-gray-700' => ! $marcado,
                                            ])
                                        >
                                            <span class="flex min-w-0 items-center gap-2.5">
                                                {{-- Cuadrado para múltiple, círculo para radio: la
                                                     forma dice cuántas se pueden marcar sin leer. --}}
                                                <span @class([
                                                    'flex h-4 w-4 shrink-0 items-center justify-center border',
                                                    'rounded' => $grupo['multiple'],
                                                    'rounded-full' => ! $grupo['multiple'],
                                                    'border-primary-600 bg-primary-600' => $marcado,
                                                    'border-gray-300 dark:border-gray-600' => ! $marcado,
                                                ])>
                                                    @if ($marcado)
                                                        <x-filament::icon icon="heroicon-m-check" class="h-3 w-3 text-white" />
                                                    @endif
                                                </span>
                                                <span class="truncate">{{ $opcion['nombre'] }}</span>
                                            </span>

                                            <span @class([
                                                'shrink-0 tabular-nums text-xs',
                                                'text-gray-400' => \App\Support\Dinero::esCero($opcion['precio']),
                                                'font-semibold text-gray-700 dark:text-gray-300' => ! \App\Support\Dinero::esCero($opcion['precio']),
                                            ])>
                                                @if (\App\Support\Dinero::esCero($opcion['precio']))
                                                    sin cargo
                                                @else
                                                    +{{ \App\Support\Dinero::formatear($opcion['precio']) }}
                                                @endif
                                            </span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @empty
                            <p class="py-8 text-center text-sm text-gray-400">
                                Este producto no tiene extras configurados.
                            </p>
                        @endforelse
                    </div>

                    <div class="space-y-3 border-t border-gray-100 p-5 dark:border-gray-800">
                        @if ($errorMods !== '')
                            <p class="rounded-lg bg-danger-50 px-3 py-2 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                                {{ $errorMods }}
                            </p>
                        @endif

                        {{-- El precio se mueve mientras marca: si no, el modal no
                             le está diciendo a la cajera lo que va a cobrar. --}}
                        <div class="flex items-baseline justify-between">
                            <span class="text-sm text-gray-500">Precio unitario</span>
                            <span class="text-2xl font-bold tabular-nums">
                                {{ \App\Support\Dinero::formatear($this->precioPrevisto()) }}
                            </span>
                        </div>

                        <div class="flex gap-2">
                            <x-filament::button wire:click="guardarModificadores" size="lg" class="flex-1"
                                                icon="heroicon-o-check">
                                Listo
                            </x-filament::button>
                            <x-filament::button wire:click="cerrarModificadores" color="gray" size="lg">
                                Esc
                            </x-filament::button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endif

</x-filament-panels::page>
