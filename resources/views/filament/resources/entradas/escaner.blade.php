{{--
    BUSCADOR DE LA ENTRADA (14-oct-2026)

    Un solo campo para las dos formas de cargar:
      · el lector: dígitos rapidísimo + Enter → agrega la línea o suma uno;
      · el nombre: mientras se escribe aparece la lista («frijoles» encuentra
        el frijol, sin tildes ni plural); ↑ ↓ y Enter, o un clic, la agregan.

    `10*` antes de cualquiera de los dos fija la cantidad, como en la caja.

    El input NO va atado con wire:model: el lector teclea más rápido que
    cualquier round-trip, y el Enter tiene que agregar, no guardar la entrada.
    Las sugerencias van por un método #[Renderless]: no redibujan la tabla en
    cada tecla.
--}}
<div
    x-data="{
        opciones: [],
        sel: 0,
        aviso: '',
        error: false,
        ocupado: false,
        temporizador: null,
        pedido: 0,

        foco() { this.$nextTick(() => this.$refs.campo?.focus()) },

        limpio(valor) { return valor.replace(/^\s*\d+(?:[.,]\d+)?\s*\*\s*/, '').trim() },

        escribir(valor) {
            clearTimeout(this.temporizador);
            this.aviso = '';
            const buscado = this.limpio(valor);

            {{-- Solo dígitos: es el lector a medio disparar. No se busca. --}}
            if (buscado.length < 2 || /^\d+$/.test(buscado)) { this.opciones = []; return; }

            this.temporizador = setTimeout(async () => {
                const numero = ++this.pedido;
                const lista = await $wire.sugerencias(valor);
                if (numero === this.pedido) { this.opciones = lista; this.sel = 0; }
            }, 200);
        },

        mostrar(r) {
            this.aviso = r.mensaje ?? '';
            this.error = r.estado === 'error';
            if (r.estado === 'agregado') { this.$refs.campo.value = ''; this.opciones = []; }
            if (r.estado === 'varios') { this.opciones = r.opciones; this.sel = 0; }
            if (r.estado === 'error') { this.opciones = []; this.$refs.campo.select(); }
        },

        async enviar() {
            clearTimeout(this.temporizador);
            this.pedido++;
            if (this.ocupado) return;

            const texto = this.$refs.campo.value.trim();
            if (texto === '') return;
            if (this.opciones.length > 0) return this.elegir(this.opciones[this.sel].id);

            this.ocupado = true;
            try { this.mostrar(await $wire.agregarPorTexto(texto)); } finally { this.ocupado = false; this.foco(); }
        },

        async elegir(id) {
            const texto = this.$refs.campo.value.trim();
            this.ocupado = true;
            try { this.mostrar(await $wire.agregarVariante(id, texto)); } finally { this.ocupado = false; this.foco(); }
        },

        mover(paso) {
            if (this.opciones.length === 0) return;
            this.sel = (this.sel + paso + this.opciones.length) % this.opciones.length;
        },

        cerrar() { this.opciones = []; this.aviso = ''; clearTimeout(this.temporizador); this.pedido++; },
    }"
    x-init="foco()"
    class="olympo-escaner"
>
    <div class="relative">
        <label for="olympo-escaner-campo" class="sr-only">Escaneá o buscá un producto</label>

        <div
            class="flex items-center gap-3 rounded-xl border border-gray-300 bg-white px-4 shadow-xs transition focus-within:border-primary-500 focus-within:ring-4 focus-within:ring-primary-500/15 dark:border-white/10 dark:bg-white/5"
        >
            <x-filament::icon
                icon="heroicon-o-qr-code"
                class="size-6 shrink-0 text-gray-400 dark:text-gray-500"
            />

            <input
                id="olympo-escaner-campo"
                type="text"
                x-ref="campo"
                autocomplete="off"
                spellcheck="false"
                placeholder="Escaneá el empaque o escribí el nombre del producto"
                x-on:input="escribir($event.target.value)"
                x-on:keydown.enter.prevent.stop="enviar()"
                x-on:keydown.arrow-down.prevent="mover(1)"
                x-on:keydown.arrow-up.prevent="mover(-1)"
                x-on:keydown.escape.prevent.stop="cerrar()"
                class="w-full appearance-none border-0 bg-transparent py-3.5 text-base text-gray-950 shadow-none outline-none ring-0 placeholder:text-gray-400 focus:border-0 focus:outline-none focus:ring-0 focus-visible:outline-none dark:text-white dark:placeholder:text-gray-500"
            />

            <x-filament::loading-indicator x-show="ocupado" x-cloak class="size-5 shrink-0 text-gray-400" />

            <span class="hidden shrink-0 items-center gap-1.5 text-xs text-gray-400 sm:flex dark:text-gray-500">
                <kbd class="rounded-md border border-gray-200 bg-gray-50 px-1.5 py-0.5 font-sans font-semibold text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">10*</kbd>
                fija la cantidad
            </span>
        </div>

        {{-- Coincidencias: flotan sobre la tabla, no la empujan. --}}
        <div
            x-show="opciones.length > 0"
            x-cloak
            x-on:click.outside="opciones = []"
            class="absolute inset-x-0 top-full z-30 mt-2 overflow-hidden rounded-xl bg-white shadow-lg ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10"
        >
            <ul class="max-h-80 overflow-y-auto py-1" role="listbox">
                <template x-for="(opcion, i) in opciones" :key="opcion.id">
                    <li role="option" x-bind:aria-selected="sel === i">
                        <button
                            type="button"
                            x-on:click="elegir(opcion.id)"
                            x-on:mouseenter="sel = i"
                            x-bind:class="sel === i
                                ? 'bg-primary-50 text-primary-800 dark:bg-primary-400/10 dark:text-primary-200'
                                : 'text-gray-700 dark:text-gray-200'"
                            class="flex w-full items-center justify-between gap-3 px-4 py-2.5 text-start text-sm"
                        >
                            <span x-text="opcion.etiqueta" class="truncate"></span>
                            <span x-show="sel === i" class="shrink-0 text-xs text-primary-600 dark:text-primary-300">Enter para agregar</span>
                        </button>
                    </li>
                </template>
            </ul>
        </div>
    </div>

    <p
        class="mt-2 min-h-5 text-sm"
        x-bind:class="error ? 'text-danger-600 dark:text-danger-400' : 'text-success-700 dark:text-success-400'"
        aria-live="polite"
    >
        <span x-show="aviso !== ''" x-text="aviso"></span>
        <span x-show="aviso === ''" class="text-gray-500 dark:text-gray-400">
            Cada escaneo agrega el producto o le suma uno si ya está. El costo se llena con el de la última compra.
        </span>
    </p>
</div>
