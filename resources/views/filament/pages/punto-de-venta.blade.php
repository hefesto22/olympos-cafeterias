{{--
    PANTALLA DE VENTA (§14)

    Dos formas de vender, y las dos tienen que estar SIEMPRE disponibles:

      · el lector: escanear → escanear → F2 → efectivo → Enter
      · el dedo:   tocar la tarjeta → elegir el tamaño → F2 → Enter

    El menú está siempre en pantalla. El buscador RECORTA la cuadrícula, no
    la reemplaza: obligar a teclear el nombre de cada café antes de poder
    tocarlo es exactamente la fricción que §14 manda eliminar.

    MODO ESCÁNER (tiendas.modo_venta, 13-oct-2026): con miles de productos
    empacados no hay cuadrícula. El lector manda; por nombre se ve una lista
    corta que se recorre con ↑ ↓ y Enter. `3*` o `1.5*` antes del producto
    fija la cantidad.
--}}
<x-filament-panels::page>

{{--
    SIN CAJA ABIERTA (rediseño 5-dic-2026): una columna centrada con, en orden,
    el arqueo del turno recién cerrado (aparece DESPUÉS de contar, §8.4), los
    turnos que se cerraron solos y falta contar, y abrir la caja con el fondo
    OBLIGATORIO: sin valor precargado, se escribe lo que se contó.
--}}
@if ($this->sesion() === null)
    <div class="mx-auto w-full max-w-2xl space-y-5">
        @if ($cierre !== [])
            {{-- Bloque abierto y cerrado, nunca la forma corta (ver lección de Blade). --}}
            @php
                $diferencia = $cierre['diferencia'];
                $cuadro = \App\Support\Dinero::esCero($diferencia);
                $faltante = \App\Support\Dinero::esNegativo($diferencia);
                $devuelto = $cierre['devuelto'] ?? '0.00';
                $monto = \App\Support\Dinero::formatear(ltrim($diferencia, '-'));
            @endphp

            <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-6 py-4 dark:border-white/5">
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            Turno #{{ $cierre['numero'] }} cerrado · {{ $cierre['fecha'] }}
                        </p>
                        <p class="text-base font-semibold text-gray-950 dark:text-white">Resultado del arqueo</p>
                    </div>
                    <x-filament::button color="gray" icon="heroicon-o-printer" size="sm"
                        x-on:click="$dispatch('imprimir-documento', { url: '{{ route('caja.corte', (int) $cierre['numero']) }}' })">
                        Imprimir corte
                    </x-filament::button>
                </div>

                {{-- Un sobrante importa tanto como un faltante: ninguno va en verde. --}}
                <div @class([
                    'flex items-center gap-4 px-6 py-5',
                    'bg-success-50 dark:bg-success-500/10' => $cuadro,
                    'bg-danger-50 dark:bg-danger-500/10' => ! $cuadro && $faltante,
                    'bg-warning-50 dark:bg-warning-500/10' => ! $cuadro && ! $faltante,
                ])>
                    <div @class([
                        'flex size-12 shrink-0 items-center justify-center rounded-full',
                        'bg-success-100 text-success-700 dark:bg-success-500/20 dark:text-success-400' => $cuadro,
                        'bg-danger-100 text-danger-700 dark:bg-danger-500/20 dark:text-danger-400' => ! $cuadro && $faltante,
                        'bg-warning-100 text-warning-700 dark:bg-warning-500/20 dark:text-warning-400' => ! $cuadro && ! $faltante,
                    ])>
                        <x-filament::icon :icon="$cuadro ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'" class="size-7" />
                    </div>
                    <div>
                        <p @class([
                            'text-3xl font-bold tabular-nums',
                            'text-success-700 dark:text-success-400' => $cuadro,
                            'text-danger-700 dark:text-danger-400' => ! $cuadro && $faltante,
                            'text-warning-700 dark:text-warning-400' => ! $cuadro && ! $faltante,
                        ])>
                            @if ($cuadro) Cuadró exacto @elseif ($faltante) Faltan {{ $monto }} @else Sobran {{ $monto }} @endif
                        </p>
                        <p class="text-sm text-gray-600 dark:text-gray-300">
                            @if ($cuadro)
                                El efectivo del cajón es el que el sistema esperaba.
                            @else
                                Anotalo o imprimí el corte antes de abrir el siguiente turno.
                            @endif
                        </p>
                    </div>
                </div>

                <dl class="grid grid-cols-1 divide-y divide-gray-100 sm:grid-cols-3 sm:divide-x sm:divide-y-0 dark:divide-white/5">
                    <div class="px-6 py-4">
                        <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">Efectivo esperado</dt>
                        <dd class="mt-1 text-xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($cierre['esperado']) }}</dd>
                        <dd class="mt-1 text-xs text-gray-500">
                            Fondo {{ \App\Support\Dinero::formatear($cierre['apertura']) }}
                            + ventas {{ \App\Support\Dinero::formatear($cierre['efectivo']) }}
                            @if (! \App\Support\Dinero::esCero($devuelto))
                                − devoluciones {{ \App\Support\Dinero::formatear($devuelto) }}
                            @endif
                        </dd>
                    </div>
                    <div class="px-6 py-4">
                        <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">Contado</dt>
                        <dd class="mt-1 text-xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($cierre['contado']) }}</dd>
                    </div>
                    <div class="px-6 py-4">
                        <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">Tarjeta del turno</dt>
                        <dd class="mt-1 text-xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($cierre['tarjeta']) }}</dd>
                    </div>
                </dl>
            </div>
        @endif

        {{-- Turnos que se cerraron solos a las 11:59 p. m. (4-dic-2026). --}}
        @foreach ($this->turnosPorRevisar() as $pendiente)
            <div class="flex flex-wrap items-center gap-4 rounded-2xl bg-white px-5 py-4 shadow-sm ring-1 ring-danger-200 dark:bg-gray-900 dark:ring-danger-500/30">
                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-danger-50 text-danger-600 dark:bg-danger-500/10 dark:text-danger-400">
                    <x-filament::icon icon="heroicon-o-clock" class="size-6" />
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-gray-950 dark:text-white">
                        {{ $pendiente['caja'] }} · turno #{{ $pendiente['id'] }} del {{ $pendiente['dia'] }}: pendiente de revisión
                    </p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        Se cerró solo a las 11:59 p. m. y falta contar ese efectivo.
                    </p>
                </div>
                <x-filament::button tag="a" color="danger" size="sm" icon="heroicon-o-calculator"
                    :href="\App\Filament\Resources\CajaSesiones\CajaSesionResource::getUrl('view', ['record' => $pendiente['id']])">
                    Contarlo
                </x-filament::button>
            </div>
        @endforeach

        {{-- Abrir la caja: el fondo es obligatorio y no viene precargado. --}}
        <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 sm:p-8 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-center gap-4">
                <div class="flex size-12 shrink-0 items-center justify-center rounded-full bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-filament::icon icon="heroicon-o-lock-open" class="size-6" />
                </div>
                <div>
                    <h2 class="text-xl font-bold text-gray-950 dark:text-white">Abrí la caja para empezar</h2>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ \Illuminate\Support\Str::ucfirst(now()->translatedFormat('l j \d\e F')) }} · {{ auth()->user()?->name }}
                    </p>
                </div>
            </div>

            {{-- Varias cajas (5-dic-2026): cada una con su cajón y su corte.
                 Quien la abre responde por ella hasta cerrarla y cuadrarla. --}}
            @php
                $cajas = $this->cajasDeLaTienda();
                $hayLibre = collect($cajas)->contains(fn (array $c): bool => $c['ocupada'] === null);
            @endphp

            @if (count($cajas) > 1)
                <div class="mt-5">
                    <p class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">¿Qué caja vas a abrir?</p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach ($cajas as $opcion)
                            @php $libre = $opcion['ocupada'] === null; @endphp
                            <button type="button" wire:key="caja-{{ $opcion['id'] }}" wire:click="elegirCaja({{ $opcion['id'] }})"
                                    @disabled(! $libre)
                                    @class([
                                        'flex items-center gap-3 rounded-xl border-2 px-4 py-3 text-left transition',
                                        'border-primary-500 bg-primary-50 dark:bg-primary-500/10' => $libre && $cajaId === $opcion['id'],
                                        'border-gray-200 hover:border-gray-300 hover:bg-gray-50 dark:border-white/10 dark:hover:bg-white/5' => $libre && $cajaId !== $opcion['id'],
                                        'cursor-not-allowed border-gray-100 bg-gray-50 opacity-70 dark:border-white/5 dark:bg-white/5' => ! $libre,
                                    ])>
                                <x-filament::icon :icon="$libre ? 'heroicon-o-computer-desktop' : 'heroicon-o-lock-closed'"
                                    :class="\Illuminate\Support\Arr::toCssClasses(['size-6 shrink-0', 'text-primary-600 dark:text-primary-400' => $libre && $cajaId === $opcion['id'], 'text-gray-400' => ! ($libre && $cajaId === $opcion['id'])])" />
                                <span class="min-w-0">
                                    <span class="block text-sm font-semibold text-gray-950 dark:text-white">{{ $opcion['nombre'] }}</span>
                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400">
                                        {{ $libre ? 'Libre' : 'Abierta por '.$opcion['ocupada'] }}
                                    </span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                    @error('cajaId')
                        <p class="mt-2 text-sm font-medium text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror
                </div>
            @endif

            {{-- El administrador cierra el turno de otra persona (5-dic-2026). --}}
            @if ($this->puedeAdministrarCajas())
                @foreach (collect($cajas)->whereNotNull('turno') as $ocupada)
                    <div wire:key="ocupada-{{ $ocupada['id'] }}" class="mt-3 flex flex-wrap items-center gap-3 rounded-xl bg-gray-50 px-4 py-2.5 text-sm dark:bg-white/5">
                        <x-filament::icon icon="heroicon-o-lock-open" class="size-5 shrink-0 text-success-600" />
                        <span class="min-w-0 flex-1 text-gray-700 dark:text-gray-300">
                            {{ $ocupada['nombre'] }} abierta por {{ $ocupada['ocupada'] }}
                        </span>
                        <a href="{{ \App\Filament\Resources\CajaSesiones\CajaSesionResource::getUrl('view', ['record' => $ocupada['turno']]) }}"
                           class="shrink-0 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 shadow-sm ring-1 ring-gray-200 hover:bg-gray-50 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10">
                            Cerrar ese turno
                        </a>
                    </div>
                @endforeach
            @endif

            @if (! $hayLibre)
                <div class="mt-5 flex items-start gap-3 rounded-xl bg-warning-50 px-4 py-3 ring-1 ring-warning-200 dark:bg-warning-500/10 dark:ring-warning-500/30">
                    <x-filament::icon icon="heroicon-o-lock-closed" class="mt-0.5 size-5 shrink-0 text-warning-600 dark:text-warning-400" />
                    <p class="text-sm text-warning-800 dark:text-warning-300">
                        @if (count($cajas) === 1)
                            La {{ $cajas[0]['nombre'] }} está abierta por {{ $cajas[0]['ocupada'] }}.
                            Para vender acá, primero tiene que cerrarla con su conteo: cada quien responde por su turno.
                        @elseif (count($cajas) === 0)
                            Esta tienda no tiene cajas activas. La dueña las agrega en Configuración → Cajas.
                        @else
                            Todas las cajas están abiertas. Para vender, alguien tiene que cerrar la suya con su conteo.
                        @endif
                    </p>
                </div>
            @else
            {{-- Lo que quedó contado en el último cierre (5-dic-2026): si nadie
                 retiró el efectivo, es con lo que abre. Se toca y se llena. --}}
            @php $ultimo = $this->ultimoContado(); @endphp
            @if ($ultimo !== null && ! \App\Support\Dinero::esCero($ultimo['monto']))
                <div class="mt-5 flex flex-wrap items-center gap-3 rounded-xl bg-primary-50 px-4 py-3 dark:bg-primary-500/10">
                    <x-filament::icon icon="heroicon-o-banknotes" class="size-6 shrink-0 text-primary-600 dark:text-primary-400" />
                    <p class="min-w-0 flex-1 text-sm text-gray-700 dark:text-gray-300">
                        En el último cierre (turno #{{ $ultimo['turno'] }} · {{ $ultimo['dia'] }}) quedaron
                        <strong class="tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($ultimo['monto']) }}</strong>
                        en el cajón. Si nadie los retiró, abrí con ese monto.
                    </p>
                    <button type="button"
                            wire:click="$set('montoApertura', '{{ $ultimo['monto'] }}')"
                            x-on:click="$nextTick(() => document.getElementById('apertura')?.focus())"
                            class="shrink-0 rounded-lg bg-white px-3 py-1.5 text-sm font-semibold text-primary-700 shadow-sm ring-1 ring-primary-200 hover:bg-primary-50 dark:bg-white/10 dark:text-primary-300 dark:ring-primary-500/30">
                        Usar {{ \App\Support\Dinero::formatear($ultimo['monto']) }}
                    </button>
                </div>
            @endif

            <form wire:submit="abrirCaja" novalidate class="mt-6 space-y-4">
                <div>
                    <label for="apertura" class="block text-sm font-semibold text-gray-950 dark:text-white">
                        ¿Con cuánto efectivo abrís la caja? <span class="text-danger-600">*</span>
                    </label>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Contá los billetes y monedas del cajón y escribí el total. Al cerrar, el arqueo se hace contra este número.
                    </p>

                    <div @class([
                        'mt-3 flex items-center overflow-hidden rounded-xl bg-white ring-2 transition focus-within:ring-primary-500 dark:bg-gray-950',
                        'ring-danger-500' => $errors->has('montoApertura'),
                        'ring-gray-200 dark:ring-white/10' => ! $errors->has('montoApertura'),
                    ])>
                        <span class="pl-5 text-2xl font-semibold text-gray-400">L</span>
                        <input id="apertura" type="text" inputmode="decimal" autocomplete="off"
                               wire:model="montoApertura" placeholder="0.00"
                               x-data x-init="$nextTick(() => $el.focus())"
                               class="w-full border-0 bg-transparent px-3 py-4 text-3xl font-bold tabular-nums text-gray-950 shadow-none outline-none placeholder:text-gray-300 focus:border-0 focus:shadow-none focus:outline-none focus:ring-0 dark:text-white dark:placeholder:text-gray-600">
                    </div>

                    @error('montoApertura')
                        <p class="mt-2 flex items-center gap-1.5 text-sm font-medium text-danger-600 dark:text-danger-400">
                            <x-filament::icon icon="heroicon-m-exclamation-circle" class="size-4" />
                            {{ $message }}
                        </p>
                    @enderror
                </div>

                <x-filament::button type="submit" size="xl" icon="heroicon-o-lock-open" class="w-full">
                    Abrir caja
                </x-filament::button>
            </form>
            @endif
        </div>
    </div>
@else
    @php
        // Una sola llamada por render: catalogo() consulta la base, y la
        // cuadrícula y el selector de presentaciones miran lo MISMO.
        //
        // En modo escáner NO se consulta: cargar 3,000 productos con sus
        // fotos en cada escaneo es exactamente lo que rompe §1.5.
        $modoEscaner = $this->modoEscaner();
        $menu = $modoEscaner ? [] : $this->catalogo();
        $resultados = $modoEscaner ? $this->resultados() : [];
        $totales = $this->totales();
        $cuentas = $this->cuentasEnEspera();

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

            /* Fila marcada en la lista del modo escáner (−1 = ninguna). */
            sel: -1,

            /* Con el selector de presentación abierto el foco es suyo: si
               volviera al buscador, el Enter de la cajera haría una búsqueda
               en vez de elegir. */
            foco() {
                if (document.querySelector('[data-selector-presentacion]')) return;
                this.$refs.buscador?.focus();
                this.$refs.buscador?.select();
            },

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
                this.sel = -1;
                this.temporizador = setTimeout(() => $wire.filtrar(valor), 300);
            },

            /* ↑ ↓ sobre la lista del modo escáner: la venta sigue sin mouse. */
            mover(paso) {
                const filas = this.$refs.resultados?.querySelectorAll('[data-variante]') ?? [];
                if (filas.length === 0) return;
                this.sel = Math.max(0, Math.min(filas.length - 1, this.sel + paso));
                filas[this.sel].scrollIntoView({ block: 'nearest' });
            },

            enter(valor) {
                clearTimeout(this.temporizador);
                const filas = this.$refs.resultados?.querySelectorAll('[data-variante]') ?? [];

                /* Con una fila marcada, Enter la agrega. Sin fila marcada es
                   el disparo del lector o una búsqueda: va al servidor. */
                if (this.sel >= 0 && filas[this.sel]) {
                    const id = Number(filas[this.sel].dataset.variante);
                    this.sel = -1;
                    $wire.agregar(id);
                    return;
                }

                $wire.buscar(valor);
            },

            /* ── La pistola, esté donde esté el cursor (4-dic-2026) ──────
               «No importa si el cursor no está en el buscador: si se escanea
               en esta ventana, lo agrega». El lector teclea muy rápido (menos
               de 60 ms entre teclas) y termina con Enter:
                 · cursor en un botón o en la página → la tecla se manda al
                   buscador (sea la pistola o una persona escribiendo);
                 · cursor en la cantidad de una línea → si llega una ráfaga
                   con Enter, es la pistola: la cantidad vuelve a como estaba
                   y el código va al buscador. Escribir 12 a mano sigue igual;
                 · cualquier otro campo o un modal abierto (el cobro, el cierre)
                   → no se toca nada. */
            pistola: { texto: '', ultima: 0, campo: null, antes: '' },

            soltarPistola() { this.pistola = { texto: '', ultima: 0, campo: null, antes: '' }; },

            hayModal() { return document.querySelector('.fi-modal-open, [data-sin-lector]') !== null; },

            tecla(e) {
                const buscador = this.$refs.buscador;
                if (!buscador || e.target === buscador || e.ctrlKey || e.metaKey || e.altKey || this.hayModal()) return;

                const t = e.target;
                const esCampo = t instanceof HTMLElement && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName));
                if (esCampo && !t.hasAttribute('data-cantidad')) return;

                const p = this.pistola;
                const ahora = performance.now();

                if (e.key === 'Enter') {
                    if (p.campo && p.texto.length >= 4 && ahora - p.ultima < 100) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        const codigo = p.texto;
                        p.campo.value = p.antes;
                        this.soltarPistola();
                        this.limpiar();
                        $wire.buscar(codigo);
                        return;
                    }
                    this.soltarPistola();
                    return;
                }

                if (e.key.length !== 1) return;

                if (!esCampo) {
                    /* Nadie recibe la tecla (un botón, la página): se pasa el
                       foco al buscador y la tecla cae ahí. La barra espaciadora
                       sobre un botón lo sigue apretando. */
                    if (e.key === ' ') return;
                    buscador.focus();
                    buscador.select();
                    return;
                }

                /* En la cantidad: una tecla lenta es una persona; las rápidas
                   seguidas son la pistola. Se guarda cómo estaba el campo
                   antes de la primera, para devolverlo si era la pistola. */
                if (p.campo !== t || ahora - p.ultima > 60) {
                    this.pistola = { texto: '', ultima: 0, campo: t, antes: t.value };
                }
                this.pistola.texto += e.key;
                this.pistola.ultima = ahora;
            },
        }"
        {{-- Los atajos escuchan en window: §14 pide que la venta completa se
             haga sin tocar el mouse, así que no pueden depender de que un
             campo tenga el foco. --}}
        x-on:keydown.window.prevent.f2="$wire.abrirCobro()"
        x-on:keydown.window.prevent.f4="foco()"
        x-on:keydown.window.prevent.f8="$wire.abrirEspera()"
        x-on:keydown.window.escape="$wire.escapar()"
        {{-- En CAPTURA: corre antes que el Enter del campo de cantidad, que si
             no confirmaría el código de barras como cantidad (4-dic-2026). --}}
        x-on:keydown.window.capture="tecla($event)"
        x-on:buscador-limpio.window="limpiar()"
        {{-- $nextTick: sin esto el x-init corre antes de que el input exista
             en el DOM y la cajera tiene que hacer clic antes de escanear. --}}
        x-init="$nextTick(() => foco())"
        @class([
            'grid items-start gap-5',
            'lg:grid-cols-[minmax(0,1fr)_22rem] 2xl:grid-cols-[minmax(0,1fr)_25rem]' => $modoEscaner,
            'lg:grid-cols-3' => ! $modoEscaner,
        ])
    >
        {{-- ── Izquierda: buscador y menú ─────────────────────────────── --}}
        <div @class(['min-w-0 space-y-4', 'lg:col-span-2' => ! $modoEscaner])>
            <div class="relative">
                {{-- El campo vive dentro de un marco que toma el color de la
                     marca al enfocarse: el anillo azul del navegador no era
                     de esta pantalla. --}}
                <div class="flex items-center gap-3 rounded-2xl border border-gray-300 bg-white px-5 shadow-xs transition focus-within:border-primary-500 focus-within:ring-4 focus-within:ring-primary-500/15 dark:border-white/10 dark:bg-gray-900">
                    <x-filament::icon
                        :icon="$modoEscaner ? 'heroicon-o-qr-code' : 'heroicon-o-magnifying-glass'"
                        class="size-6 shrink-0 text-gray-400 dark:text-gray-500"
                    />

                    <input
                        x-ref="buscador"
                        type="text"
                        autocomplete="off"
                        spellcheck="false"
                        {{-- autofocus nativo: el x-init de Alpine no logró enfocar
                             al cargar, y §14 dice que la cajera no debería tener
                             que hacer clic antes de escanear. --}}
                        autofocus
                        placeholder="{{ $modoEscaner ? 'Escaneá el código o escribí el nombre' : 'Escaneá el código o escribí para filtrar el menú' }}"
                        x-on:input="filtrar($event.target.value)"
                        x-on:keydown.enter.prevent="enter($event.target.value)"
                        x-on:keydown.arrow-down.prevent="mover(1)"
                        x-on:keydown.arrow-up.prevent="mover(-1)"
                        class="w-full appearance-none border-0 bg-transparent py-4 text-lg text-gray-950 shadow-none outline-none ring-0 placeholder:text-gray-400 focus:border-0 focus:outline-none focus:ring-0 dark:text-white dark:placeholder:text-gray-500"
                    >

                    @if ($busqueda !== '')
                        <button type="button"
                                x-on:click="limpiar(); $wire.filtrar('')"
                                class="shrink-0 rounded-lg px-3 py-1.5 text-sm font-medium text-gray-500 hover:bg-gray-100 dark:hover:bg-white/5">
                            {{ $modoEscaner ? 'Limpiar' : 'Ver todo' }}
                        </button>
                    @else
                        <kbd class="hidden shrink-0 rounded-md border border-gray-200 bg-gray-50 px-2 py-0.5 font-sans text-xs font-semibold text-gray-500 sm:inline dark:border-white/10 dark:bg-white/5 dark:text-gray-400">F4</kbd>
                    @endif
                </div>

                {{-- Modo escáner: los resultados FLOTAN sobre el carrito. Antes
                     lo empujaban hacia abajo y la cajera perdía de vista la
                     línea que acababa de escanear. Esc los cierra. --}}
                @if ($modoEscaner && mb_strlen($busqueda) >= 2)
                    <div wire:loading.class="opacity-60" wire:target="filtrar,buscar"
                         class="absolute inset-x-0 top-full z-30 mt-2 overflow-hidden rounded-xl bg-white shadow-xl ring-1 ring-gray-950/10 transition-opacity dark:bg-gray-900 dark:ring-white/10">
                        @if ($resultados !== [])
                            <div x-ref="resultados" class="max-h-[60vh] divide-y divide-gray-100 overflow-y-auto dark:divide-white/5">
                                @foreach ($resultados as $resultado)
                                    <button
                                        type="button"
                                        wire:key="res-{{ $resultado['id'] }}"
                                        data-variante="{{ $resultado['id'] }}"
                                        wire:click="agregar({{ $resultado['id'] }})"
                                        x-bind:class="sel === {{ $loop->index }} ? 'bg-primary-50 dark:bg-primary-500/10' : ''"
                                        class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left transition hover:bg-gray-50 dark:hover:bg-white/5"
                                    >
                                        <span class="min-w-0">
                                            <span class="block truncate font-medium">{{ $resultado['nombre'] }}</span>
                                            <span class="block text-xs tabular-nums text-gray-500">
                                                {{ $resultado['codigo'] ?? ($resultado['empaque'] ? 'Usa el código del producto' : 'Sin código de barras') }}
                                                @if ($resultado['fraccion'])
                                                    · se vende por {{ $resultado['unidad'] }}
                                                @endif
                                            </span>
                                        </span>
                                        <span class="shrink-0 text-lg font-bold tabular-nums">
                                            {{ \App\Support\Dinero::formatear($resultado['precio']) }}
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                            <p class="border-t border-gray-100 bg-gray-50 px-4 py-2 text-xs text-gray-500 dark:border-white/5 dark:bg-white/5">
                                <strong>↑ ↓</strong> elegir · <strong>Enter</strong> agregar · <strong>Esc</strong> cerrar · hasta 12 resultados
                            </p>
                        @else
                            <p class="px-4 py-6 text-center text-sm text-gray-500">Nada coincide con «{{ $busqueda }}».</p>
                        @endif
                    </div>
                @endif
            </div>

            {{-- La cantidad escrita antes del producto queda a la vista hasta
                 que se use: si no, la cajera no sabe por qué la línea entró
                 con 3 en vez de 1. --}}
            @if ($cantidadPendiente !== null)
                <div class="flex items-center justify-between gap-3 rounded-xl bg-primary-50 px-4 py-2.5 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300">
                    <span class="text-sm">
                        Cantidad <strong class="text-lg tabular-nums">× {{ \App\Support\Cantidad::formatear($cantidadPendiente) }}</strong>
                        para el próximo producto
                    </span>
                    <span class="text-xs">Esc cancela</span>
                </div>
            @endif

            @if ($modoEscaner)
                {{--
                    ── Modo escáner: el CARRITO es la pantalla ──────────────
                    En una abarrotería una venta tiene 20 o 30 líneas: el
                    carrito ocupa el ancho y la línea que tocó el último
                    escaneo se resalta y se trae a la vista.

                    Las columnas se leen como el ticket: producto, precio,
                    cantidad, total. El aviso de existencia va debajo del
                    nombre, donde se mira, y no en una notificación que se
                    va sola (14-oct-2026).

                    5-dic-2026: en la laptop del mostrador (≈1200 px, con el
                    menú a la izquierda y el total a la derecha) las columnas
                    se comían el nombre del producto. Ahí, y en el celular, el
                    nombre va arriba a todo el ancho y debajo precio, cantidad
                    y total. En una pantalla grande, todo en un renglón.
                --}}
                @php
                    $avisos = $this->avisosDeExistencia();
                    // Clases escritas enteras: Tailwind solo compila las que ve literales.
                    $columnas = 'grid grid-cols-[minmax(0,1fr)_8.75rem_6rem_2.25rem] sm:grid-cols-[minmax(0,1fr)_6.5rem_9.5rem_7rem_2.5rem] '
                        .'lg:grid-cols-[minmax(0,1fr)_8.75rem_6rem_2.25rem] 2xl:grid-cols-[minmax(0,1fr)_6.5rem_9.5rem_7rem_2.5rem] items-center gap-x-3 gap-y-1';
                @endphp

                <div class="flex min-h-[22rem] flex-col overflow-hidden rounded-2xl bg-white ring-1 ring-gray-200 lg:h-[calc(100dvh-16.5rem)] dark:bg-gray-900 dark:ring-white/[0.07]">
                    {{-- 15-dic-2026: la cuenta en espera que se retomó. --}}
                    @if ($cuentaNombre !== null)
                        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-gray-200 bg-warning-50 px-5 py-2.5 text-warning-700 dark:border-white/10 dark:bg-warning-500/10 dark:text-warning-300">
                            <span class="flex items-center gap-2 text-sm">
                                <x-filament::icon icon="heroicon-m-pause-circle" class="size-5" />
                                Cuenta de <strong>{{ $cuentaNombre }}</strong>
                                @if ($cuentaDesde !== null)
                                    · {{ \App\Filament\Pages\PuntoDeVentaPage::desdeEnTexto(\Illuminate\Support\Carbon::parse($cuentaDesde)) }}
                                @endif
                            </span>
                            <span class="text-xs">Agregá lo que traiga · F8 la vuelve a poner en espera · F2 la cobra</span>
                        </div>
                    @endif
                    <div class="{{ $columnas }} border-b border-gray-200 bg-gray-50 px-5 py-2.5 text-xs font-semibold text-gray-500 dark:border-white/10 dark:bg-white/[0.03] dark:text-gray-400">
                        <span>Producto</span>
                        <span class="hidden text-right sm:block lg:hidden 2xl:block">Precio</span>
                        <span class="text-center">Cantidad</span>
                        <span class="text-right">Total</span>
                        <span></span>
                    </div>

                    <div class="min-h-0 flex-1 divide-y divide-gray-100 overflow-y-auto dark:divide-white/5">
                        @forelse ($lineas as $i => $linea)
                            @php
                                $porPeso = ($linea['fraccion'] ?? false) && ($linea['unidad'] ?? '') !== '';
                                $esLaUltima = $resaltada === $i;
                            @endphp
                            <div wire:key="linea-{{ $i }}{{ $esLaUltima ? '-'.$toques : '' }}"
                                 {{-- Corre cuando la fila es nueva o la acaba de
                                      tocar un escaneo (su clave cambia): queda a
                                      la vista sin que la cajera scrollee. --}}
                                 x-init="$el.scrollIntoView({ block: 'nearest' })"
                                 @class([
                                     $columnas,
                                     'relative px-5 py-3',
                                     'bg-primary-50/70 dark:bg-primary-400/[0.06]' => $esLaUltima,
                                 ])>
                                @if ($esLaUltima)
                                    <span class="absolute inset-y-0 start-0 w-1 bg-primary-500" aria-hidden="true"></span>
                                @endif

                                <div class="col-span-4 min-w-0 sm:col-span-1 lg:col-span-4 2xl:col-span-1">
                                    <p class="truncate text-[0.95rem] font-semibold text-gray-950 dark:text-white">{{ $linea['descripcion'] }}</p>
                                    @if (filled($linea['codigo'] ?? null))
                                        <p class="mt-0.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $linea['codigo'] }}</p>
                                    @endif
                                    @isset($avisos[$i])
                                        <p @class([
                                            'mt-1 inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium',
                                            'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-300' => $avisos[$i]['bloquea'],
                                            'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-300' => ! $avisos[$i]['bloquea'],
                                        ])>
                                            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-3.5" />
                                            {{ $avisos[$i]['texto'] }}
                                        </p>
                                    @endisset
                                </div>

                                <div class="text-sm tabular-nums text-gray-600 sm:text-right lg:text-left 2xl:text-right dark:text-gray-300">
                                    {{ \App\Support\Dinero::formatear($this->precioDeLinea($i)) }}
                                    <span class="text-xs text-gray-400 sm:block lg:inline 2xl:block">{{ $porPeso ? 'la '.$linea['unidad'] : 'c/u' }}</span>
                                </div>

                                {{-- Se escribe encima: 1.5 lb de frijol, o 12 Cocas sin
                                     tocar el + doce veces. Enter o salir lo confirma. --}}
                                <div class="flex justify-center">
                                    <div class="inline-flex items-center rounded-lg border border-gray-200 bg-white dark:border-white/10 dark:bg-white/5">
                                        <button type="button" wire:click="sumarCantidad({{ $i }}, -1)" aria-label="Quitar uno"
                                                class="flex size-9 items-center justify-center rounded-s-lg text-gray-500 hover:bg-gray-100 hover:text-gray-900 dark:hover:bg-white/10 dark:hover:text-white">
                                            <x-filament::icon icon="heroicon-m-minus" class="size-4" />
                                        </button>
                                        <input
                                            type="text"
                                            inputmode="decimal"
                                            wire:key="cant-{{ $i }}-{{ $linea['cantidad'] }}"
                                            value="{{ \App\Support\Cantidad::formatear($linea['cantidad']) }}"
                                            x-on:change="$wire.fijarCantidad({{ $i }}, $event.target.value)"
                                            x-on:keydown.enter.prevent="$event.target.blur()"
                                            data-cantidad
                                            aria-label="Cantidad"
                                            class="w-11 border-0 border-x border-gray-200 bg-transparent px-0 py-1.5 text-center text-base font-bold tabular-nums text-gray-950 focus:ring-0 dark:border-white/10 dark:text-white"
                                        >
                                        <button type="button" wire:click="sumarCantidad({{ $i }}, 1)" aria-label="Agregar uno"
                                                class="flex size-9 items-center justify-center rounded-e-lg text-gray-500 hover:bg-gray-100 hover:text-gray-900 dark:hover:bg-white/10 dark:hover:text-white">
                                            <x-filament::icon icon="heroicon-m-plus" class="size-4" />
                                        </button>
                                    </div>
                                    @if ($porPeso)
                                        <span class="ms-1.5 self-center text-xs font-medium text-gray-500">{{ $linea['unidad'] }}</span>
                                    @endif
                                </div>

                                <div class="text-right text-base font-bold tabular-nums text-gray-950 dark:text-white">
                                    {{ \App\Support\Dinero::formatear($this->totalDeLinea($i)) }}
                                </div>

                                <button type="button" wire:click="quitar({{ $i }})" aria-label="Quitar del carrito"
                                        class="flex size-9 items-center justify-center justify-self-end rounded-lg text-gray-400 hover:bg-danger-50 hover:text-danger-600 dark:hover:bg-danger-500/10 dark:hover:text-danger-400">
                                    <x-filament::icon icon="heroicon-m-x-mark" class="size-5" />
                                </button>
                            </div>
                        @empty
                            <div class="flex flex-1 flex-col items-center justify-center px-6 py-14 text-center">
                                <div class="flex size-16 items-center justify-center rounded-2xl bg-primary-50 text-primary-600 dark:bg-primary-400/10 dark:text-primary-300">
                                    <x-filament::icon icon="heroicon-o-qr-code" class="size-8" />
                                </div>
                                <p class="mt-4 text-lg font-semibold text-gray-950 dark:text-white">Escaneá y listo.</p>
                                <p class="mt-1 max-w-sm text-sm text-gray-500 dark:text-gray-400">
                                    O escribí dos letras del nombre y elegí con las flechas. Sin tildes ni plural: «frijoles» encuentra el frijol.
                                </p>

                                <dl class="mt-8 grid w-full max-w-xl grid-cols-2 gap-3 text-left text-sm sm:grid-cols-4">
                                    @foreach ([
                                        ['3*', 'antes del código: entran tres'],
                                        ['1.5*', 'y el nombre: libra y media'],
                                        ['F2', 'cobra la venta'],
                                        ['Esc', 'cancela o cierra'],
                                    ] as [$tecla, $que])
                                        <div class="rounded-xl border border-gray-200 px-3 py-2.5 dark:border-white/10">
                                            <dt><kbd class="rounded-md bg-gray-100 px-1.5 py-0.5 font-sans text-xs font-bold text-gray-700 dark:bg-white/10 dark:text-gray-200">{{ $tecla }}</kbd></dt>
                                            <dd class="mt-1.5 text-xs text-gray-500 dark:text-gray-400">{{ $que }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </div>
                        @endforelse
                    </div>

                    @if ($lineas !== [])
                        <div class="flex items-center justify-between gap-3 border-t border-gray-200 px-5 py-2.5 text-sm dark:border-white/10">
                            <span class="text-gray-500 dark:text-gray-400">
                                {{ count($lineas) }} {{ count($lineas) === 1 ? 'producto' : 'productos' }} en la venta
                            </span>
                            <button type="button" wire:click="vaciar"
                                    @if ($cuentaNombre !== null) wire:confirm="Esto borra la cuenta de {{ $cuentaNombre }}. Para guardarla, usá «Poner en espera» (F8). ¿Vaciar igual?" @endif
                                    class="rounded-lg px-2.5 py-1 text-sm font-medium text-gray-500 hover:bg-danger-50 hover:text-danger-600 dark:hover:bg-danger-500/10 dark:hover:text-danger-400">
                                Vaciar la venta
                            </button>
                        </div>
                    @endif
                </div>
            @else
            <div wire:loading.class="opacity-50" wire:target="filtrar,buscar" class="space-y-6 transition-opacity">
                @forelse ($menu as $grupo)
                    <div wire:key="cat-{{ $loop->index }}-{{ $grupo['nombre'] }}">
                        <h3 class="mb-3 text-xs font-semibold text-gray-400">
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
            @endif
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
        @if ($modoEscaner)
            {{-- Modo escáner: a la derecha solo lo que se lee de reojo. --}}
            <div class="space-y-4 lg:sticky lg:top-24">
                <div class="overflow-hidden rounded-2xl bg-white ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/[0.07]">
                    <div class="px-6 pt-6">
                        <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Total a cobrar</p>
                        <p class="mt-1 text-[2.75rem] font-extrabold leading-none tracking-tight tabular-nums text-gray-950 2xl:text-6xl dark:text-white">
                            {{ \App\Support\Dinero::formatear($totales['total']) }}
                        </p>
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                            {{ count($lineas) }} {{ count($lineas) === 1 ? 'producto' : 'productos' }}
                        </p>
                    </div>

                    <dl class="mx-6 mt-5 space-y-2 border-t border-gray-100 pt-4 text-sm tabular-nums dark:border-white/10">
                        @unless (\App\Support\Dinero::esCero($totales['exento']))
                            <div class="flex justify-between">
                                <dt class="text-gray-500 dark:text-gray-400">Exento</dt>
                                <dd class="font-medium text-gray-700 dark:text-gray-200">{{ \App\Support\Dinero::formatear($totales['exento']) }}</dd>
                            </div>
                        @endunless
                        <div class="flex justify-between">
                            <dt class="text-gray-500 dark:text-gray-400">Gravado</dt>
                            <dd class="font-medium text-gray-700 dark:text-gray-200">{{ \App\Support\Dinero::formatear($totales['base']) }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-gray-500 dark:text-gray-400">ISV</dt>
                            <dd class="font-medium text-gray-700 dark:text-gray-200">{{ \App\Support\Dinero::formatear($totales['isv']) }}</dd>
                        </div>
                    </dl>

                    <div class="p-6">
                        <button type="button" wire:click="abrirCobro" @disabled($lineas === [])
                                class="flex w-full items-center justify-between gap-3 rounded-xl bg-primary-600 px-5 py-4 text-lg font-bold text-white shadow-sm transition hover:bg-primary-500 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-500/30 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-primary-500 dark:text-gray-950 dark:hover:bg-primary-400">
                            <span class="flex items-center gap-2.5">
                                <x-filament::icon icon="heroicon-o-banknotes" class="size-6" />
                                Cobrar
                            </span>
                            <kbd class="rounded-md bg-white/20 px-2 py-0.5 font-sans text-sm font-bold dark:bg-gray-950/15">F2</kbd>
                        </button>
                    </div>
                </div>

                @include('filament.pages.punto-de-venta.cuentas-en-espera')

                <div class="hidden rounded-2xl border border-dashed border-gray-300 px-5 py-4 text-xs text-gray-500 lg:block dark:border-white/10 dark:text-gray-400">
                    <p class="mb-2 font-semibold text-gray-600 dark:text-gray-300">Atajos</p>
                    <ul class="space-y-1.5">
                        <li class="flex justify-between"><span>Buscar o escanear</span><kbd class="font-sans font-semibold">F4</kbd></li>
                        <li class="flex justify-between"><span>Cobrar</span><kbd class="font-sans font-semibold">F2</kbd></li>
                        <li class="flex justify-between"><span>Poner en espera</span><kbd class="font-sans font-semibold">F8</kbd></li>
                        <li class="flex justify-between"><span>Fijar la cantidad</span><kbd class="font-sans font-semibold">3*</kbd></li>
                        <li class="flex justify-between"><span>Cancelar o cerrar</span><kbd class="font-sans font-semibold">Esc</kbd></li>
                    </ul>
                </div>
            </div>
        @else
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
                                    {{-- Se escribe encima: 1.5 lb de frijol, o 12 Cocas
                                         sin tocar el + doce veces. Enter o salir del
                                         campo lo confirma. --}}
                                    <input
                                        type="text"
                                        inputmode="decimal"
                                        wire:key="cant-{{ $i }}-{{ $linea['cantidad'] }}"
                                        value="{{ \App\Support\Cantidad::formatear($linea['cantidad']) }}"
                                        x-on:change="$wire.fijarCantidad({{ $i }}, $event.target.value)"
                                        x-on:keydown.enter.prevent="$event.target.blur()"
                                        data-cantidad
                                        aria-label="Cantidad"
                                        class="w-12 rounded-md border-transparent bg-transparent px-1 py-0.5 text-center text-base font-semibold tabular-nums hover:border-gray-300 focus:border-primary-500 dark:hover:border-gray-600"
                                    >
                                    @if (($linea['fraccion'] ?? false) && ($linea['unidad'] ?? '') !== '')
                                        <span class="text-xs text-gray-500">{{ $linea['unidad'] }}</span>
                                    @endif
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
                            {{ $modoEscaner ? 'Escaneá el primer producto.' : 'Tocá un producto del menú o escaneá su código.' }}
                        </p>
                    @endforelse
                </div>

                {{-- Pie: SIEMPRE a la vista, pase lo que pase con las líneas --}}
                <div class="border-t border-gray-100 bg-gray-50/60 px-4 py-3 dark:border-white/10 dark:bg-white/[0.02]">
                    <div class="flex items-center justify-between gap-2 text-xs text-gray-500">
                        @unless (\App\Support\Dinero::esCero($totales['exento']))
                            <span>Exento {{ \App\Support\Dinero::formatear($totales['exento']) }}</span>
                        @endunless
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

            <div class="mt-4 space-y-4">
                @if ($cuentaNombre !== null)
                    <p class="rounded-xl bg-warning-50 px-4 py-2.5 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-300">
                        Cuenta de <strong>{{ $cuentaNombre }}</strong>
                    </p>
                @endif
                @include('filament.pages.punto-de-venta.cuentas-en-espera')
            </div>
        </div>
        @endif

        {{-- ── Cobro (rediseño 5-dic-2026) ─────────────────────────────
             Forma de pago → monto → documento → a nombre de quién → vuelto.
             Sin referencias de tarjeta ni de transferencia: no se usaban.
             Mixto pregunta primero CON QUÉ paga y solo esas piden monto. --}}
        {{--
            ── ¿Qué presentación? (5-dic-2026) ─────────────────────────────
            Un solo código para la libra, la arroba y el quintal: al
            escanearlo se pregunta cuál, con la principal marcada. Enter la
            agrega; el número o ↑ ↓ eligen otra; Esc cancela.

            Si la cajera escanea el siguiente producto sin elegir, se queda la
            marcada y el código nuevo sigue su camino: ningún escaneo se
            pierde. Y el doble disparo del lector (el mismo código enseguida)
            no cuenta como elección.
        --}}
        @if ($presentaciones !== null)
            @php
                $opcionesPresentacion = $presentaciones['opciones'];
            @endphp
            <div
                data-sin-lector
                data-selector-presentacion
                wire:key="presentaciones-{{ $presentaciones['codigo'] }}-{{ count($lineas) }}-{{ $toques }}"
                class="fixed inset-0 z-50 flex items-end justify-center bg-gray-950/60 p-4 backdrop-blur-sm sm:items-center"
                x-on:click.self="$wire.escapar()"
                x-data="{
                    sel: 0,
                    total: {{ count($opcionesPresentacion) }},
                    codigo: @js($presentaciones['codigo']),
                    abierto: performance.now(),
                    rafaga: '',
                    ultima: 0,
                    temporizador: null,
                    enviado: false,

                    elegir(indice, siguiente = '') {
                        if (this.enviado) return;
                        this.enviado = true;
                        clearTimeout(this.temporizador);
                        $wire.elegirPresentacion(indice, siguiente);
                    },

                    tecla(e) {
                        if (e.ctrlKey || e.metaKey || e.altKey) return;
                        const ahora = performance.now();

                        if (e.key === 'ArrowDown' || e.key === 'ArrowRight') { e.preventDefault(); this.sel = (this.sel + 1) % this.total; return; }
                        if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') { e.preventDefault(); this.sel = (this.sel - 1 + this.total) % this.total; return; }

                        if (e.key === 'Enter') {
                            e.preventDefault();
                            const rafaga = this.rafaga.length >= 4 && ahora - this.ultima < 100 ? this.rafaga : '';
                            this.rafaga = '';
                            if (rafaga !== '' && rafaga === this.codigo && ahora - this.abierto < 400) return;
                            this.elegir(this.sel, rafaga);
                            return;
                        }

                        if (e.key.length !== 1) return;
                        e.preventDefault();

                        /* Una tecla sola es una persona eligiendo el número;
                           varias seguidas son el lector y esperan su Enter. */
                        if (ahora - this.ultima > 60) this.rafaga = '';
                        this.rafaga += e.key;
                        this.ultima = ahora;
                        clearTimeout(this.temporizador);
                        this.temporizador = setTimeout(() => {
                            const n = this.rafaga.length === 1 ? Number(this.rafaga) : 0;
                            this.rafaga = '';
                            if (n >= 1 && n <= this.total) this.elegir(n - 1);
                        }, 150);
                    },
                }"
                x-init="$nextTick(() => document.activeElement?.blur())"
                x-on:keydown.window="tecla($event)"
            >
                <div class="w-full max-w-md overflow-hidden rounded-3xl bg-white shadow-2xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <div class="flex items-start justify-between gap-3 bg-gray-50 px-6 py-5 dark:bg-white/5">
                        <div class="min-w-0">
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">¿Qué presentación?</p>
                            <p class="mt-1 truncate text-xl font-bold text-gray-950 dark:text-white">{{ $presentaciones['producto'] }}</p>
                            @if ($cantidadPendiente !== null)
                                <p class="mt-0.5 text-sm font-semibold text-primary-600 dark:text-primary-400">× {{ \App\Support\Cantidad::formatear($cantidadPendiente) }}</p>
                            @endif
                        </div>
                        <button type="button" x-on:click="$wire.escapar()"
                                class="rounded-lg p-1.5 text-gray-400 transition hover:bg-gray-200/60 hover:text-gray-600 dark:hover:bg-white/10"
                                aria-label="Cancelar">
                            <x-filament::icon icon="heroicon-m-x-mark" class="size-5" />
                        </button>
                    </div>

                    <div class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($opcionesPresentacion as $indice => $opcion)
                            <button
                                type="button"
                                wire:key="presentacion-{{ $opcion['id'] }}"
                                data-presentacion="{{ $opcion['id'] }}"
                                x-on:click="elegir({{ $indice }})"
                                x-on:mouseenter="sel = {{ $indice }}"
                                x-bind:class="sel === {{ $indice }} ? 'bg-primary-50 ring-2 ring-inset ring-primary-500 dark:bg-primary-500/10' : ''"
                                class="flex w-full items-center gap-4 px-6 py-4 text-left transition"
                            >
                                <kbd class="flex size-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white font-sans text-base font-bold text-gray-600 shadow-xs dark:border-white/10 dark:bg-white/5 dark:text-gray-300">{{ $indice + 1 }}</kbd>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-lg font-semibold text-gray-950 dark:text-white">{{ $opcion['nombre'] }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">
                                        {{ $opcion['contenido'] !== null ? 'trae '.$opcion['contenido'] : 'la principal' }}
                                    </span>
                                </span>
                                <span class="shrink-0 text-xl font-bold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($opcion['precio']) }}</span>
                            </button>
                        @endforeach
                    </div>

                    <p class="border-t border-gray-100 bg-gray-50 px-6 py-2.5 text-xs text-gray-500 dark:border-white/5 dark:bg-white/5 dark:text-gray-400">
                        <strong>Enter</strong> agrega la marcada · <strong>1–{{ count($opcionesPresentacion) }}</strong> o <strong>↑ ↓</strong> eligen · <strong>Esc</strong> cancela
                    </p>
                </div>
            </div>
        @endif

        {{-- ── ¿A nombre de quién? (cuentas en espera, 15-dic-2026) ─────
             Enter guarda; tocar una cuenta de la lista le agrega lo de la
             pantalla a esa. data-sin-lector: lo que se teclea va al nombre,
             no al buscador. --}}
        @if ($poniendoEnEspera)
            <div
                data-sin-lector
                class="fixed inset-0 z-50 flex items-end justify-center bg-gray-950/60 p-4 backdrop-blur-sm sm:items-center"
                x-on:click.self="$wire.cancelarEspera()"
            >
                <form wire:submit.prevent="ponerEnEspera"
                      class="flex max-h-[94vh] w-full max-w-xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <div class="flex items-start justify-between gap-3 bg-gray-50 px-6 py-5 dark:bg-white/5">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Poner en espera</p>
                            <p class="mt-1 text-4xl font-extrabold tracking-tight tabular-nums text-gray-950 dark:text-white">
                                {{ \App\Support\Dinero::formatear($totales['total']) }}
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                {{ count($lineas) === 1 ? '1 producto' : count($lineas).' productos' }} · la caja queda libre para la siguiente
                            </p>
                        </div>
                        <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" size="lg"
                            wire:click="cancelarEspera" label="Cancelar" />
                    </div>

                    <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-6 py-5">
                        <label class="block">
                            <span class="mb-2 block text-sm font-semibold text-gray-950 dark:text-white">¿A nombre de quién?</span>
                            <input type="text"
                                   wire:model="nombreDeCuenta"
                                   x-init="$nextTick(() => $el.focus())"
                                   maxlength="80"
                                   autocomplete="off"
                                   placeholder="Ejemplo: DOÑA MARÍA"
                                   class="block w-full rounded-xl border border-gray-300 bg-white px-4 py-3 text-base text-gray-950 shadow-sm outline-none transition placeholder:text-gray-400 focus:border-primary-500 focus:ring-4 focus:ring-primary-500/15 dark:border-white/15 dark:bg-white/5 dark:text-white"
                                   @style(['text-transform: uppercase' => $this->enMayusculas()])>
                        </label>

                        @if ($cuentas !== [])
                            <div>
                                <p class="mb-2 text-sm text-gray-500 dark:text-gray-400">O agregalo a una que ya está:</p>
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($cuentas as $cuenta)
                                        <button type="button"
                                                wire:key="agregar-a-{{ $cuenta['id'] }}"
                                                wire:click="ponerEnEspera(@js($cuenta['nombre']))"
                                                class="rounded-xl border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/5">
                                            {{ $cuenta['nombre'] }}
                                            <span class="font-normal tabular-nums text-gray-500">· {{ \App\Support\Dinero::formatear($cuenta['total']) }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>

                    <div class="flex items-center gap-3 border-t border-gray-100 px-6 py-4 dark:border-white/10">
                        <button type="submit"
                                class="flex flex-1 items-center justify-center gap-2.5 rounded-xl bg-primary-600 px-5 py-3.5 text-base font-bold text-white shadow-sm transition hover:bg-primary-500 dark:bg-primary-500 dark:text-gray-950 dark:hover:bg-primary-400">
                            <x-filament::icon icon="heroicon-o-pause-circle" class="size-6" />
                            Poner en espera
                        </button>
                        <button type="button" wire:click="cancelarEspera"
                                class="rounded-xl px-4 py-3.5 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5">
                            Cancelar
                        </button>
                    </div>
                </form>
            </div>
        @endif

        @if ($cobrando)
            @php
                $campo = 'block w-full rounded-xl border border-gray-300 bg-white px-4 py-3 text-base text-gray-950 shadow-sm outline-none transition placeholder:text-gray-400 focus:border-primary-500 focus:ring-4 focus:ring-primary-500/15 dark:border-white/15 dark:bg-white/5 dark:text-white';
                $iconos = [
                    'efectivo' => 'heroicon-o-banknotes',
                    'tarjeta' => 'heroicon-o-credit-card',
                    'sin_contacto' => 'heroicon-o-wifi',
                    'transferencia' => 'heroicon-o-arrows-right-left',
                    'credito' => 'heroicon-o-book-open',
                    'mixto' => 'heroicon-o-squares-plus',
                ];
                $exige = $this->exigeIdentificacion();
                $fiado = $this->usaCredito();
                $emiteDocumento = $documento === 'factura' || ! $this->tienda()->eligeFacturaPorVenta() || $fiado;
                $saldoCliente = $fiado ? $this->saldoDelCliente() : null;
            @endphp
            <div
                data-sin-lector
                class="fixed inset-0 z-50 flex items-end justify-center bg-gray-950/60 p-4 backdrop-blur-sm sm:items-center"
                x-on:click.self="$wire.cancelarCobro()"
            >
                <form wire:submit.prevent="cobrar"
                      class="flex max-h-[94vh] w-full max-w-xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">

                    {{-- Encabezado --}}
                    <div class="flex items-start justify-between gap-3 bg-gray-50 px-6 py-5 dark:bg-white/5">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Total a cobrar</p>
                            <p class="mt-1 text-4xl font-extrabold tracking-tight tabular-nums text-gray-950 dark:text-white">
                                {{ \App\Support\Dinero::formatear($totales['total']) }}
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                {{ count($lineas) === 1 ? '1 producto' : count($lineas).' productos' }}
                            </p>
                        </div>
                        <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" size="lg"
                            wire:click="cancelarCobro" label="Cancelar" />
                    </div>

                    <div class="min-h-0 flex-1 space-y-6 overflow-y-auto px-6 py-5">
                        {{-- ── 1. Forma de pago ─────────────────────────── --}}
                        <section>
                            <p class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">Forma de pago</p>
                            <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
                                @foreach (\App\Filament\Pages\PuntoDeVentaPage::FORMAS as $valor => $etiqueta)
                                    <button
                                        type="button"
                                        wire:key="forma-{{ $valor }}"
                                        wire:click="elegirFormaPago('{{ $valor }}')"
                                        @class([
                                            'flex min-h-20 flex-col items-center justify-center gap-1.5 rounded-2xl border-2 px-1 py-3 text-center text-xs font-semibold leading-tight transition',
                                            'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $formaPago === $valor,
                                            'border-gray-200 bg-white text-gray-700 hover:border-gray-300 hover:bg-gray-50 dark:border-white/10 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5' => $formaPago !== $valor,
                                        ])
                                    >
                                        <x-filament::icon :icon="$iconos[$valor]" :class="\Illuminate\Support\Arr::toCssClasses(['size-6', 'rotate-90' => $valor === 'sin_contacto'])" />
                                        {{ $etiqueta }}
                                    </button>
                                @endforeach
                            </div>
                        </section>

                        {{-- ── 2. Monto ─────────────────────────────────── --}}
                        @if ($formaPago === 'efectivo')
                            <section>
                                <label for="efectivo" class="mb-2 block text-sm font-semibold text-gray-950 dark:text-white">¿Con cuánto paga?</label>
                                <div class="flex items-center overflow-hidden rounded-2xl border-2 border-gray-200 bg-white transition focus-within:border-primary-500 dark:border-white/10 dark:bg-white/5">
                                    <span class="pl-5 text-2xl font-semibold text-gray-400">L</span>
                                    <input id="efectivo" type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.250ms="efectivo"
                                           x-init="$nextTick(() => { $el.focus(); $el.select(); })"
                                           x-on:focus="$event.target.select()"
                                           class="w-full border-0 bg-transparent px-3 py-3 text-right text-3xl font-bold tabular-nums text-gray-950 shadow-none outline-none focus:border-0 focus:shadow-none focus:outline-none focus:ring-0 dark:text-white">
                                </div>

                                {{-- Billetes de un toque (14-oct-2026). --}}
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    @foreach ($this->billetesSugeridos() as $billete)
                                        <button type="button" wire:key="billete-{{ $billete }}"
                                                wire:click="$set('efectivo', '{{ $billete }}')"
                                                @class([
                                                    'rounded-full border px-3.5 py-1.5 text-sm font-semibold tabular-nums transition',
                                                    'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => \App\Support\Dinero::comparar($efectivo, $billete) === 0,
                                                    'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-transparent dark:text-gray-200 dark:hover:bg-white/5' => \App\Support\Dinero::comparar($efectivo, $billete) !== 0,
                                                ])>
                                            {{ $loop->first ? 'Exacto' : \App\Support\Dinero::formatear($billete) }}
                                        </button>
                                    @endforeach
                                </div>
                            </section>
                        @elseif ($formaPago === 'mixto')
                            <section>
                                <p class="text-sm font-semibold text-gray-950 dark:text-white">¿Con qué paga?</p>
                                <p class="mb-2 text-xs text-gray-500">Tocá las formas que va a combinar.</p>
                                <div class="grid grid-cols-2 gap-2">
                                    @foreach (\App\Filament\Pages\PuntoDeVentaPage::COMBINABLES as $valor => $etiqueta)
                                        @php $marcada = in_array($valor, $mixtas, true); @endphp
                                        <button type="button" wire:key="mixta-{{ $valor }}" wire:click="alternarMixta('{{ $valor }}')"
                                                @class([
                                                    'flex items-center gap-2 rounded-xl border-2 px-3 py-2.5 text-sm font-semibold transition',
                                                    'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $marcada,
                                                    'border-gray-200 text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/5' => ! $marcada,
                                                ])>
                                            <x-filament::icon :icon="$marcada ? 'heroicon-s-check-circle' : $iconos[$valor]" :class="\Illuminate\Support\Arr::toCssClasses(['size-5 shrink-0', 'rotate-90' => $valor === 'sin_contacto' && ! $marcada])" />
                                            {{ $etiqueta }}
                                        </button>
                                    @endforeach
                                </div>

                                @if ($mixtas !== [])
                                    <div class="mt-4 divide-y divide-gray-100 overflow-hidden rounded-2xl border border-gray-200 dark:divide-white/5 dark:border-white/10">
                                        @foreach ($mixtas as $forma)
                                            @php $modelo = $forma === 'sin_contacto' ? 'sinContacto' : $forma; @endphp
                                            <div wire:key="monto-{{ $forma }}" class="flex items-center gap-3 bg-white px-4 py-3 dark:bg-transparent">
                                                <x-filament::icon :icon="$iconos[$forma]" :class="\Illuminate\Support\Arr::toCssClasses(['size-5 shrink-0 text-gray-400', 'rotate-90' => $forma === 'sin_contacto'])" />
                                                <label for="monto-{{ $forma }}" class="w-28 shrink-0 text-sm font-medium text-gray-700 dark:text-gray-300">
                                                    {{ \App\Filament\Pages\PuntoDeVentaPage::COMBINABLES[$forma] }}
                                                </label>
                                                <div class="flex flex-1 items-center rounded-xl border border-gray-300 bg-white focus-within:border-primary-500 focus-within:ring-4 focus-within:ring-primary-500/15 dark:border-white/15 dark:bg-white/5">
                                                    <span class="pl-3 text-sm font-semibold text-gray-400">L</span>
                                                    <input id="monto-{{ $forma }}" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00"
                                                           wire:model.live.debounce.250ms="{{ $modelo }}"
                                                           x-init="$nextTick(() => $el.focus())"
                                                           class="w-full border-0 bg-transparent px-2 py-2 text-right text-lg font-bold tabular-nums text-gray-950 shadow-none outline-none focus:border-0 focus:shadow-none focus:outline-none focus:ring-0 dark:text-white">
                                                </div>
                                                <button type="button" wire:click="completarCon('{{ $forma }}')"
                                                        class="shrink-0 rounded-lg px-2 py-1 text-xs font-semibold text-primary-600 hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-500/10">
                                                    Lo que falta
                                                </button>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </section>
                        @else
                            {{-- Tarjeta, sin contacto o transferencia: monto EXACTO,
                                 no hay vuelto sobre ellas (§8.4). --}}
                            <section class="flex items-center gap-4 rounded-2xl bg-gray-50 px-5 py-4 dark:bg-white/5"
                                     x-init="$nextTick(() => document.querySelector('[data-confirmar-cobro]')?.focus())">
                                <div class="flex size-11 shrink-0 items-center justify-center rounded-full bg-white text-primary-600 shadow-sm dark:bg-white/10 dark:text-primary-400">
                                    <x-filament::icon :icon="$iconos[$formaPago]" :class="\Illuminate\Support\Arr::toCssClasses(['size-6', 'rotate-90' => $formaPago === 'sin_contacto'])" />
                                </div>
                                <div class="flex-1">
                                    @if ($formaPago === 'credito')
                                        <p class="text-sm text-gray-600 dark:text-gray-300">
                                            Se <strong class="text-gray-950 dark:text-white">fía</strong> a la cuenta del cliente
                                        </p>
                                        <p class="text-xs text-gray-500">Pedile el nombre completo; la identidad es opcional. Si paga una parte, usá Mixto.</p>
                                    @else
                                        <p class="text-sm text-gray-600 dark:text-gray-300">
                                            Se cobra con <strong class="text-gray-950 dark:text-white">{{ \App\Filament\Pages\PuntoDeVentaPage::COMBINABLES[$formaPago] ?? '' }}</strong>
                                        </p>
                                        <p class="text-xs text-gray-500">Por el monto exacto. Pasá la tarjeta o confirmá la transferencia antes de confirmar.</p>
                                    @endif
                                </div>
                                <p class="text-xl font-bold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($totales['total']) }}</p>
                            </section>
                        @endif

                        {{-- ── 3. Factura o recibo (13-oct-2026) ─────────── --}}
                        @if ($this->tienda()->eligeFacturaPorVenta())
                            <section>
                                <p class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">Documento</p>
                                <div class="grid grid-cols-2 gap-1 rounded-2xl bg-gray-100 p-1 dark:bg-white/5">
                                    @foreach (['recibo' => 'Recibo', 'factura' => 'Factura con CAI'] as $valor => $etiqueta)
                                        <button type="button" wire:key="documento-{{ $valor }}" wire:click="elegirDocumento('{{ $valor }}')"
                                                @class([
                                                    'rounded-xl px-2 py-2.5 text-sm font-semibold transition',
                                                    'bg-white text-gray-950 shadow-sm dark:bg-gray-800 dark:text-white' => $documento === $valor,
                                                    'text-gray-500 hover:text-gray-700 dark:text-gray-400' => $documento !== $valor,
                                                ])>
                                            {{ $etiqueta }}
                                        </button>
                                    @endforeach
                                </div>
                            </section>
                        @endif

                        {{-- ── 4. A nombre de quién (§8.5) ───────────────── --}}
                        @if ($emiteDocumento)
                            <section>
                                <p class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">A nombre de</p>
                                <div class="grid grid-cols-3 gap-1 rounded-2xl bg-gray-100 p-1 dark:bg-white/5">
                                    @foreach (['final' => 'Consumidor final', 'rtn' => 'Con RTN', 'dni' => 'Con identidad'] as $valor => $etiqueta)
                                        @php $bloqueado = $valor === 'final' && ($exige || $fiado); @endphp
                                        <button type="button" wire:key="tipo-cliente-{{ $valor }}" wire:click="elegirTipoCliente('{{ $valor }}')"
                                                @disabled($bloqueado)
                                                @class([
                                                    'rounded-xl px-2 py-2.5 text-sm font-semibold transition',
                                                    'bg-white text-gray-950 shadow-sm dark:bg-gray-800 dark:text-white' => $tipoCliente === $valor,
                                                    'text-gray-500 hover:text-gray-700 dark:text-gray-400' => $tipoCliente !== $valor && ! $bloqueado,
                                                    'cursor-not-allowed text-gray-300 line-through dark:text-gray-600' => $bloqueado,
                                                ])>
                                            {{ $etiqueta }}
                                        </button>
                                    @endforeach
                                </div>

                                @if ($fiado)
                                    <p class="mt-2 flex items-start gap-1.5 text-xs text-warning-700 dark:text-warning-400">
                                        <x-filament::icon icon="heroicon-m-book-open" class="mt-px size-4 shrink-0" />
                                        {{ \App\Filament\Pages\PuntoDeVentaPage::TEXTO_CREDITO }}
                                    </p>
                                @endif

                                @if ($exige)
                                    <p class="mt-2 flex items-start gap-1.5 text-xs text-warning-700 dark:text-warning-400">
                                        <x-filament::icon icon="heroicon-m-information-circle" class="mt-px size-4 shrink-0" />
                                        Factura de más de {{ \App\Support\Dinero::formatear($this->umbralIdentificacion()) }}: lleva RTN o identidad de quien compra.
                                    </p>
                                @endif

                                @if ($tipoCliente === 'rtn')
                                    @unless ($this->tienda()->cai_activo)
                                        <p class="mt-2 rounded-lg bg-warning-50 px-3 py-2 text-xs text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
                                            El CAI está apagado: no da crédito fiscal aunque lleve RTN.
                                        </p>
                                    @endunless

                                    <div class="mt-3 grid gap-3">
                                        <div class="relative">
                                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">RTN</label>
                                            <input type="text" wire:model="clienteRtn" inputmode="numeric" autocomplete="off"
                                                   x-on:input.debounce.400ms="$wire.buscarCliente($event.target.value)"
                                                   placeholder="14 dígitos, o buscá por nombre"
                                                   class="{{ $campo }} tabular-nums">

                                            @if ($clientesSugeridos !== [])
                                                <ul class="absolute z-20 mt-1 w-full overflow-hidden rounded-xl border border-gray-200 bg-white shadow-lg dark:border-white/10 dark:bg-gray-900">
                                                    @foreach ($clientesSugeridos as $sugerido)
                                                        <li wire:key="cliente-{{ $sugerido['id'] }}">
                                                            <button type="button" wire:click="elegirCliente({{ $sugerido['id'] }})"
                                                                    class="flex w-full flex-col px-4 py-2.5 text-left hover:bg-gray-50 dark:hover:bg-white/5">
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

                                        <div>
                                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Nombre o razón social</label>
                                            <input type="text" wire:model="clienteNombre" autocomplete="off" class="{{ $campo }}" @style(['text-transform: uppercase' => $this->enMayusculas()])>
                                        </div>

                                        @if ($clienteId !== null)
                                            <p class="flex items-center gap-1.5 text-xs text-success-600 dark:text-success-400">
                                                <x-filament::icon icon="heroicon-m-check-circle" class="size-4" />
                                                Cliente ya registrado: se reutiliza
                                            </p>
                                        @endif
                                    </div>
                                @elseif ($tipoCliente === 'dni')
                                    <div class="mt-3 grid gap-3 sm:grid-cols-5">
                                        <div class="sm:col-span-2">
                                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Identidad (DNI){{ $fiado && ! $exige ? ' · opcional' : '' }}</label>
                                            <input type="text" wire:model="clienteDni" inputmode="numeric" autocomplete="off" maxlength="15"
                                                   x-on:input.debounce.400ms="$wire.buscarPorDni($event.target.value)"
                                                   placeholder="0801-1990-12345" class="{{ $campo }} tabular-nums">
                                        </div>
                                        <div class="sm:col-span-3">
                                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Nombre completo</label>
                                            <input type="text" wire:model="clienteNombre" autocomplete="off" class="{{ $campo }}" @style(['text-transform: uppercase' => $this->enMayusculas()])
                                                   @if ($fiado) x-on:change="$wire.buscarPorNombre($event.target.value)" @endif>
                                        </div>
                                    </div>
                                @endif

                                @if ($saldoCliente !== null)
                                    {{-- 5-dic-2026: antes de fiarle más, la cajera ve cuánto debe. --}}
                                    <p @class([
                                        'mt-3 flex items-center justify-between rounded-xl px-3 py-2 text-sm font-semibold',
                                        'bg-warning-50 text-warning-800 dark:bg-warning-500/10 dark:text-warning-300' => \App\Support\Dinero::comparar($saldoCliente, '0') > 0,
                                        'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400' => \App\Support\Dinero::comparar($saldoCliente, '0') <= 0,
                                    ])>
                                        <span>{{ \App\Support\Dinero::comparar($saldoCliente, '0') > 0 ? 'Ya debe' : 'No debe nada' }}</span>
                                        <span class="tabular-nums">{{ \App\Support\Dinero::formatear($saldoCliente) }}</span>
                                    </p>
                                @endif

                                @if ($errorCliente !== '')
                                    <p class="mt-3 flex items-start gap-1.5 rounded-xl bg-danger-50 px-3 py-2 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                                        <x-filament::icon icon="heroicon-m-exclamation-circle" class="mt-0.5 size-4 shrink-0" />
                                        {{ $errorCliente }}
                                    </p>
                                @endif
                            </section>
                        @endif
                    </div>

                    {{-- Pie: el vuelto y el botón nunca scrollean (§14). --}}
                    <div class="space-y-3 border-t border-gray-100 px-6 py-5 dark:border-white/10">
                        @if (! \App\Support\Dinero::esCero($this->falta()))
                            <div class="flex items-center justify-between rounded-2xl bg-danger-50 px-4 py-3 dark:bg-danger-500/10">
                                <span class="text-sm font-semibold text-danger-700 dark:text-danger-400">Falta</span>
                                <span class="text-2xl font-bold tabular-nums text-danger-700 dark:text-danger-400">
                                    {{ \App\Support\Dinero::formatear($this->falta()) }}
                                </span>
                            </div>
                        @elseif (\App\Support\Dinero::esCero($this->vuelto()))
                            <div class="flex items-center justify-center gap-2 rounded-2xl bg-success-50 px-4 py-3 text-sm font-semibold text-success-700 dark:bg-success-500/10 dark:text-success-400">
                                <x-filament::icon icon="heroicon-m-check-circle" class="size-5" />
                                Pago exacto
                            </div>
                        @else
                            <div class="flex items-center justify-between rounded-2xl bg-success-50 px-4 py-3 dark:bg-success-500/10">
                                <span class="text-sm font-semibold text-success-700 dark:text-success-400">Vuelto</span>
                                <span class="text-4xl font-extrabold tabular-nums text-success-700 dark:text-success-400">
                                    {{ \App\Support\Dinero::formatear($this->vuelto()) }}
                                </span>
                            </div>
                        @endif

                        <div class="flex gap-2">
                            <x-filament::button type="submit" size="xl" class="flex-1" icon="heroicon-o-check" data-confirmar-cobro
                                                :disabled="! \App\Support\Dinero::esCero($this->falta())">
                                Confirmar · Enter
                            </x-filament::button>
                            <x-filament::button wire:click="cancelarCobro" color="gray" size="xl">
                                Esc
                            </x-filament::button>
                        </div>
                    </div>
                </form>
            </div>
        @endif

        {{-- ── Cierre de caja (rediseño 5-dic-2026) ────────────────────
             5-dic-2026: muestra con cuánto abrió y cuánto debe haber, y la
             diferencia mientras escribe (antes era a ciegas, §8.4). El conteo por billete es opcional y suma solo, en el
             navegador (en centavos enteros, sin decimales de punto flotante). --}}
        @if ($cerrando)
            @php
                $turno = $this->sesion();
                $resumenCierre = $this->resumenDelTurno();
                $esperadoCentavos = (int) bcmul($resumenCierre['esperado'] ?? '0', '100', 0);
                $campoCierre = 'block w-full rounded-xl border border-gray-300 bg-white px-4 py-3 text-base text-gray-950 shadow-sm outline-none transition placeholder:text-gray-400 focus:border-primary-500 focus:ring-4 focus:ring-primary-500/15 dark:border-white/15 dark:bg-white/5 dark:text-white';
            @endphp
            <div
                data-sin-lector
                class="fixed inset-0 z-50 flex items-end justify-center bg-gray-950/60 p-4 backdrop-blur-sm sm:items-center"
                x-on:click.self="$wire.cancelarCierre()"
            >
                <form wire:submit.prevent="confirmarCierre"
                      x-data="{
                          billetes: [500, 200, 100, 50, 20, 10, 5, 2, 1],
                          cant: {},
                          monedas: '',
                          porBillete: false,
                          esperado: {{ $esperadoCentavos }},
                          escrito: '',
                          leer(t) {
                              const limpio = String(t).replace(/^\s*L\.?\s*/i, '').replace(/[,\s]/g, '');
                              const m = limpio.match(/^(\d+)(?:\.(\d{0,2}))?$/);
                              return m ? parseInt(m[1], 10) * 100 + parseInt(((m[2] || '') + '00').slice(0, 2), 10) : null;
                          },
                          dif() { const c = this.leer(this.escrito); return c === null ? null : c - this.esperado; },
                          centavos() {
                              let total = 0;
                              for (const b of this.billetes) { total += (parseInt(this.cant[b], 10) || 0) * b * 100; }
                              const m = String(this.monedas).replace(',', '.').match(/^\d+(\.\d{0,2})?$/);
                              if (m) { const [ent, dec = ''] = m[0].split('.'); total += parseInt(ent, 10) * 100 + parseInt((dec + '00').slice(0, 2), 10); }
                              return total;
                          },
                          texto(c) { return 'L ' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                          pasar() { this.escrito = (this.centavos() / 100).toFixed(2); $wire.montoContado = this.escrito; },
                      }"
                      class="flex max-h-[94vh] w-full max-w-xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">

                    {{-- Encabezado --}}
                    <div class="flex items-start justify-between gap-3 bg-gray-50 px-6 py-5 dark:bg-white/5">
                        <div class="flex items-center gap-4">
                            <div class="flex size-12 shrink-0 items-center justify-center rounded-full bg-white text-primary-600 shadow-sm dark:bg-white/10 dark:text-primary-400">
                                <x-filament::icon icon="heroicon-o-lock-closed" class="size-6" />
                            </div>
                            <div>
                                <p class="text-xl font-bold text-gray-950 dark:text-white">Cerrar caja</p>
                                @if ($turno !== null)
                                    <p class="text-sm text-gray-500 dark:text-gray-400">
                                        {{ $turno->caja->nombre }} · turno #{{ $turno->id }} · {{ $turno->usuario->name }} · desde {{ $turno->abierta_en->format('d/m H:i') }}
                                    </p>
                                @endif
                            </div>
                        </div>
                        <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" size="lg"
                            wire:click="cancelarCierre" label="Cancelar" />
                    </div>

                    <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-6 py-5">
                        {{-- Un carrito armado es una venta que nadie cobró. --}}
                        @if ($lineas !== [])
                            <div class="flex flex-wrap items-center gap-3 rounded-2xl bg-warning-50 px-4 py-3 ring-1 ring-warning-200 dark:bg-warning-500/10 dark:ring-warning-500/30">
                                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-6 shrink-0 text-warning-600 dark:text-warning-400" />
                                <p class="min-w-0 flex-1 text-sm text-warning-800 dark:text-warning-300">
                                    Hay una venta a medio armar ({{ count($lineas) === 1 ? '1 producto' : count($lineas).' productos' }}).
                                    Cobrala o vaciala antes de cerrar.
                                </p>
                                <button type="button" wire:click="vaciar"
                                        class="shrink-0 rounded-lg bg-white px-3 py-1.5 text-sm font-semibold text-warning-700 shadow-sm ring-1 ring-warning-200 hover:bg-warning-50 dark:bg-white/10 dark:text-warning-300 dark:ring-warning-500/30">
                                    Vaciar la venta
                                </button>
                            </div>
                        @endif

                        {{-- 5-dic-2026: la cajera ve con cuánto abrió y cuánto DEBE
                             haber, para que le cuadre (decisión de Mauricio). La
                             diferencia se guarda igual en el corte. --}}
                        @if ($resumenCierre !== null)
                            <div class="overflow-hidden rounded-2xl ring-1 ring-gray-200 dark:ring-white/10">
                                <dl class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                                    <div class="flex items-center justify-between px-4 py-2.5">
                                        <dt class="text-gray-600 dark:text-gray-300">Abrió con</dt>
                                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($resumenCierre['fondo']) }}</dd>
                                    </div>
                                    <div class="flex items-center justify-between px-4 py-2.5">
                                        <dt class="text-gray-600 dark:text-gray-300">+ Ventas en efectivo</dt>
                                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($resumenCierre['efectivo']) }}</dd>
                                    </div>
                                    @if (! \App\Support\Dinero::esCero($resumenCierre['abonos_efectivo']))
                                        <div class="flex items-center justify-between px-4 py-2.5">
                                            <dt class="text-gray-600 dark:text-gray-300">+ Abonos de crédito en efectivo</dt>
                                            <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ \App\Support\Dinero::formatear($resumenCierre['abonos_efectivo']) }}</dd>
                                        </div>
                                    @endif
                                    @if (! \App\Support\Dinero::esCero($resumenCierre['devuelto']))
                                        <div class="flex items-center justify-between px-4 py-2.5">
                                            <dt class="text-gray-600 dark:text-gray-300">− Devoluciones en efectivo</dt>
                                            <dd class="font-semibold tabular-nums text-danger-600 dark:text-danger-400">{{ \App\Support\Dinero::formatear($resumenCierre['devuelto']) }}</dd>
                                        </div>
                                    @endif
                                    <div class="flex items-center justify-between bg-primary-50 px-4 py-3 dark:bg-primary-500/10">
                                        <dt class="font-semibold text-primary-800 dark:text-primary-300">Debe haber en el cajón</dt>
                                        <dd class="text-2xl font-extrabold tabular-nums text-primary-800 dark:text-primary-300">{{ \App\Support\Dinero::formatear($resumenCierre['esperado']) }}</dd>
                                    </div>
                                </dl>
                                @php
                                    $fueraDelCajon = array_filter([
                                        'Tarjeta' => $resumenCierre['tarjeta'],
                                        'Sin contacto' => $resumenCierre['sin_contacto'],
                                        'Transferencia' => $resumenCierre['transferencia'],
                                        'Fiado' => $resumenCierre['credito'],
                                        'Abonos por transferencia o depósito' => $resumenCierre['abonos_otros'],
                                    ], fn (string $monto): bool => ! \App\Support\Dinero::esCero($monto));
                                @endphp
                                @if ($fueraDelCajon !== [])
                                    <p class="border-t border-gray-100 bg-gray-50 px-4 py-2 text-xs text-gray-500 dark:border-white/5 dark:bg-white/5 dark:text-gray-400">
                                        No van en el cajón:
                                        @foreach ($fueraDelCajon as $forma => $monto)
                                            {{ $forma }} {{ \App\Support\Dinero::formatear($monto) }}@if (! $loop->last) · @endif
                                        @endforeach
                                    </p>
                                @endif
                            </div>
                        @endif

                        <section>
                            <div class="mb-2 flex items-center justify-between gap-3">
                                <label for="contado" class="text-sm font-semibold text-gray-950 dark:text-white">
                                    ¿Cuánto efectivo hay en el cajón? <span class="text-danger-600">*</span>
                                </label>
                                <button type="button" x-on:click="porBillete = ! porBillete; if (porBillete) pasar()"
                                        class="shrink-0 rounded-lg px-2 py-1 text-xs font-semibold text-primary-600 hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-500/10"
                                        x-text="porBillete ? 'Escribir el total' : 'Contar por billete'"></button>
                            </div>

                            <div @class([
                                'flex items-center overflow-hidden rounded-2xl border-2 bg-white transition focus-within:border-primary-500 dark:bg-white/5',
                                'border-danger-500' => $errors->has('montoContado'),
                                'border-gray-200 dark:border-white/10' => ! $errors->has('montoContado'),
                            ])>
                                <span class="pl-5 text-2xl font-semibold text-gray-400">L</span>
                                <input id="contado" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00"
                                       wire:model="montoContado"
                                       x-on:input="escrito = $event.target.value"
                                       x-bind:readonly="porBillete"
                                       x-init="$nextTick(() => $el.focus())"
                                       class="w-full border-0 bg-transparent px-3 py-3 text-right text-3xl font-bold tabular-nums text-gray-950 shadow-none outline-none placeholder:text-gray-300 focus:border-0 focus:shadow-none focus:outline-none focus:ring-0 dark:text-white dark:placeholder:text-gray-600">
                            </div>

                            {{-- Cómo va contra lo que debe haber, mientras escribe. --}}
                            <template x-if="dif() !== null">
                                <p class="mt-2 flex items-center justify-between rounded-xl px-4 py-2 text-sm font-semibold"
                                   x-bind:class="dif() === 0 ? 'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400' : (dif() < 0 ? 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400' : 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400')">
                                    <span x-text="dif() === 0 ? 'Cuadra exacto' : (dif() < 0 ? 'Faltan' : 'Sobran')"></span>
                                    <span class="tabular-nums" x-show="dif() !== 0" x-text="texto(Math.abs(dif()))"></span>
                                </p>
                            </template>

                            @error('montoContado')
                                <p class="mt-2 flex items-center gap-1.5 text-sm font-medium text-danger-600 dark:text-danger-400">
                                    <x-filament::icon icon="heroicon-m-exclamation-circle" class="size-4" />
                                    {{ $message }}
                                </p>
                            @enderror

                            {{-- Conteo por billete: cuántos de cada uno. --}}
                            <div x-show="porBillete" x-cloak class="mt-3 rounded-2xl border border-gray-200 p-3 dark:border-white/10">
                                <div class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                                    <template x-for="b in billetes" :key="b">
                                        <div class="flex items-center gap-2">
                                            <span class="w-16 shrink-0 text-right text-sm font-semibold tabular-nums text-gray-700 dark:text-gray-300" x-text="'L ' + b"></span>
                                            <span class="text-gray-400">×</span>
                                            <input type="text" inputmode="numeric" autocomplete="off" placeholder="0"
                                                   x-model="cant[b]" x-on:input="pasar()"
                                                   class="w-20 rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-right text-sm tabular-nums outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/15 dark:border-white/15 dark:bg-white/5">
                                            <span class="flex-1 text-right text-xs tabular-nums text-gray-500" x-text="texto((parseInt(cant[b], 10) || 0) * b * 100)"></span>
                                        </div>
                                    </template>
                                    <div class="flex items-center gap-2">
                                        <span class="w-16 shrink-0 text-right text-sm font-semibold text-gray-700 dark:text-gray-300">Monedas</span>
                                        <span class="text-gray-400">L</span>
                                        <input type="text" inputmode="decimal" autocomplete="off" placeholder="0.00"
                                               x-model="monedas" x-on:input="pasar()"
                                               class="w-20 rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-right text-sm tabular-nums outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/15 dark:border-white/15 dark:bg-white/5">
                                    </div>
                                </div>
                                <div class="mt-3 flex items-center justify-between border-t border-gray-100 pt-3 text-sm dark:border-white/10">
                                    <span class="font-medium text-gray-600 dark:text-gray-300">Total contado</span>
                                    <span class="text-lg font-bold tabular-nums text-gray-950 dark:text-white" x-text="texto(centavos())"></span>
                                </div>
                            </div>
                        </section>

                        <section>
                            <label for="notas-cierre" class="mb-1 block text-sm font-semibold text-gray-950 dark:text-white">
                                Notas <span class="font-normal text-gray-400">(opcional)</span>
                            </label>
                            <textarea id="notas-cierre" wire:model="notasCierre" rows="2" maxlength="500"
                                      placeholder="Algo que explique una diferencia: un vuelto mal dado, un gasto pagado de la caja…"
                                      class="{{ $campoCierre }} resize-none"></textarea>
                        </section>
                    </div>

                    <div class="flex gap-2 border-t border-gray-100 px-6 py-5 dark:border-white/10">
                        <x-filament::button type="submit" size="xl" class="flex-1" icon="heroicon-o-lock-closed"
                                            :disabled="$lineas !== []">
                            Cerrar el turno
                        </x-filament::button>
                        <x-filament::button wire:click="cancelarCierre" color="gray" size="xl">
                            Cancelar
                        </x-filament::button>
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
                            <p class="text-xs font-medium text-gray-400">Elegí la presentación</p>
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
                            <p class="text-xs font-medium text-gray-400">Extras</p>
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
