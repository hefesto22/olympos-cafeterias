{{--
    BUSCADOR DE LA ENTRADA (14-oct-2026)

    Un solo campo para las dos formas de cargar:
      · el lector: dígitos rapidísimo + Enter → agrega la línea o suma uno;
      · el nombre: mientras se escribe aparece la lista («frijoles» encuentra
        el frijol, sin tildes ni plural); ↑ ↓ y Enter, o un clic, la agregan.

    `10*` antes de cualquiera de los dos fija la cantidad, como en la caja.

    LA CAJA DE UN PRODUCTO CON SABORES (6-dic-2026): al escanearla se abre
    «¿Qué traía la caja?» con lo más probable puesto (la de vainilla, todo
    vainilla; la surtida, su reparto). Un botón deja todo de un sabor o en
    partes iguales; Enter agrega una línea por sabor. Tiene que sumar lo que
    traen las cajas.

    EL COMBO (11-dic-2026): al escanearlo se abre «¿Cuánto costó cada
    combo?» con lo que trae y a cuánto se vende cada uno suelto. El costo se
    reparte en esa proporción (lo calcula el servidor: RepartoDeCombo); vacío,
    cada uno entra con su último costo.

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
        caja: null,
        combo: null,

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
            if (r.estado === 'caja') { this.abrirCaja(r.caja); return; }
            if (r.estado === 'combo') { this.abrirCombo(r.combo); return; }
            if (r.estado === 'agregado') { this.$refs.campo.value = ''; this.opciones = []; this.caja = null; this.combo = null; }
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

        abrirCaja(caja) {
            this.opciones = [];
            this.$refs.campo.value = '';
            this.caja = { ...caja, cajasAntes: caja.cajas };
            setTimeout(() => this.$refs.confirmar?.focus(), 60);
        },

        totalCaja() { return (this.caja?.trae ?? 0) * Math.max(1, parseInt(this.caja?.cajas) || 1) },

        sumaCaja() { return (this.caja?.sabores ?? []).reduce((a, s) => a + (parseInt(s.cantidad) || 0), 0) },

        cuadra() { return this.caja !== null && this.sumaCaja() === this.totalCaja() },

        resumenCaja() {
            const falta = this.totalCaja() - this.sumaCaja();
            if (falta === 0) return `✓ ${this.totalCaja()} en total`;
            return falta > 0 ? `Faltan ${falta} de ${this.totalCaja()}` : `Sobran ${-falta}: las cajas traen ${this.totalCaja()}`;
        },

        partesIguales() {
            const n = this.caja.sabores.length, total = this.totalCaja(), parte = Math.floor(total / n);
            let resto = total - parte * n;
            this.caja.sabores.forEach(s => { s.cantidad = parte + (resto-- > 0 ? 1 : 0) });
        },

        solo(id) { this.caja.sabores.forEach(s => { s.cantidad = s.id === id ? this.totalCaja() : 0 }) },

        {{-- Más cajas, el mismo reparto: 8·8·8 por 2 son 16·16·16. --}}
        reescalar() {
            const nuevas = Math.max(1, parseInt(this.caja.cajas) || 1), antes = this.caja.cajasAntes || 1;
            if (nuevas === antes) return;
            this.caja.sabores.forEach(s => { s.cantidad = Math.round((parseInt(s.cantidad) || 0) * nuevas / antes) });
            const mayor = this.caja.sabores.reduce((m, s) => (parseInt(s.cantidad) || 0) > (parseInt(m.cantidad) || 0) ? s : m, this.caja.sabores[0]);
            {{-- Lo que no cuadró por redondeo va al sabor que más trae. --}}
            mayor.cantidad = (parseInt(mayor.cantidad) || 0) + (nuevas * this.caja.trae - this.sumaCaja());
            this.caja.cajasAntes = nuevas;
        },

        async confirmarCaja() {
            if (! this.cuadra() || this.ocupado) return;
            const mapa = {};
            this.caja.sabores.forEach(s => { mapa[s.id] = parseInt(s.cantidad) || 0 });
            this.ocupado = true;
            try {
                const r = await $wire.recibirCaja(this.caja.id, this.caja.cajas, mapa);
                this.mostrar(r);
            } finally { this.ocupado = false; if (this.caja === null) this.foco(); }
        },

        cancelarCaja() { this.caja = null; this.aviso = ''; this.foco(); },

        abrirCombo(combo) {
            this.opciones = [];
            this.$refs.campo.value = '';
            this.caja = null;
            this.combo = { ...combo };
            setTimeout(() => { this.$refs.costoCombo?.focus(); this.$refs.costoCombo?.select(); }, 60);
        },

        async confirmarCombo() {
            if (this.combo === null || this.ocupado) return;
            this.ocupado = true;
            try {
                const r = await $wire.recibirCombo(this.combo.id, this.combo.combos, this.combo.costo);
                this.mostrar(r);
            } finally { this.ocupado = false; if (this.combo === null) this.foco(); }
        },

        cancelarCombo() { this.combo = null; this.aviso = ''; this.foco(); },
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
                placeholder="Escaneá o escribí el producto"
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

    {{-- ¿Qué traía la caja? --}}
    <template x-if="caja">
        <div
            x-on:keydown.escape.prevent.stop="cancelarCaja()"
            class="mt-3 rounded-xl border border-primary-200 bg-primary-50/60 p-4 dark:border-primary-400/20 dark:bg-primary-400/5"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-base font-semibold text-gray-950 dark:text-white">¿Qué traía la caja?</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400" x-text="caja.titulo"></p>
                </div>

                <label class="flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-200">
                    Cajas
                    <input
                        type="number"
                        min="1"
                        step="1"
                        x-model="caja.cajas"
                        x-on:input="reescalar()"
                        x-on:keydown.enter.prevent.stop="confirmarCaja()"
                        class="w-20 rounded-lg border border-gray-300 bg-white py-1.5 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                    />
                </label>
            </div>

            <div class="mt-3 flex flex-wrap gap-2">
                <button
                    type="button"
                    x-on:click="partesIguales()"
                    class="rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-gray-700 shadow-xs ring-1 ring-gray-950/10 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10"
                >Surtida en partes iguales</button>

                <template x-for="sabor in caja.sabores" :key="'solo-' + sabor.id">
                    <button
                        type="button"
                        x-on:click="solo(sabor.id)"
                        x-text="'Solo ' + sabor.nombre"
                        class="rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-gray-700 shadow-xs ring-1 ring-gray-950/10 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10"
                    ></button>
                </template>
            </div>

            <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <template x-for="sabor in caja.sabores" :key="sabor.id">
                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200" x-text="sabor.nombre"></span>
                        <input
                            type="number"
                            min="0"
                            step="1"
                            x-model="sabor.cantidad"
                            x-on:keydown.enter.prevent.stop="confirmarCaja()"
                            class="mt-1 w-full rounded-lg border border-gray-300 bg-white py-1.5 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>
                </template>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                <p
                    class="text-sm font-medium"
                    x-bind:class="cuadra() ? 'text-success-700 dark:text-success-400' : 'text-warning-700 dark:text-warning-400'"
                    x-text="resumenCaja()"
                ></p>

                <div class="flex gap-2">
                    <button
                        type="button"
                        x-on:click="cancelarCaja()"
                        class="rounded-lg px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5"
                    >Cancelar</button>
                    <button
                        type="button"
                        x-ref="confirmar"
                        x-on:click="confirmarCaja()"
                        x-bind:disabled="! cuadra() || ocupado"
                        class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-xs hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"
                    >Agregar a la entrada</button>
                </div>
            </div>
        </div>
    </template>

    {{-- ¿Cuánto costó cada combo? --}}
    <template x-if="combo">
        <div
            x-on:keydown.escape.prevent.stop="cancelarCombo()"
            class="mt-3 rounded-xl border border-primary-200 bg-primary-50/60 p-4 dark:border-primary-400/20 dark:bg-primary-400/5"
        >
            <div>
                <p class="text-base font-semibold text-gray-950 dark:text-white">¿Cuánto costó cada combo?</p>
                <p class="text-sm text-gray-600 dark:text-gray-400" x-text="combo.titulo"></p>
            </div>

            <div class="mt-3 flex flex-wrap items-end gap-4">
                <label class="block">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Combos</span>
                    <input
                        type="number"
                        min="1"
                        step="1"
                        x-model="combo.combos"
                        x-on:keydown.enter.prevent.stop="confirmarCombo()"
                        class="mt-1 block w-24 rounded-lg border border-gray-300 bg-white py-1.5 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                    />
                </label>

                <label class="block">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Costo de cada combo</span>
                    <span class="mt-1 flex items-center rounded-lg border border-gray-300 bg-white focus-within:border-primary-500 focus-within:ring-2 focus-within:ring-primary-500/20 dark:border-white/10 dark:bg-white/5">
                        <span class="ps-3 text-sm text-gray-500 dark:text-gray-400">L</span>
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            x-ref="costoCombo"
                            x-model="combo.costo"
                            x-on:keydown.enter.prevent.stop="confirmarCombo()"
                            placeholder="Como en la factura"
                            class="block w-40 border-0 bg-transparent py-1.5 text-end text-sm tabular-nums shadow-none outline-none focus:border-0 focus:outline-none focus:ring-0 dark:text-white"
                        />
                    </span>
                </label>
            </div>

            <ul class="mt-3 space-y-1 text-sm text-gray-700 dark:text-gray-200">
                <template x-for="(parte, i) in combo.partes" :key="i">
                    <li class="flex flex-wrap gap-x-2">
                        <span class="font-medium tabular-nums" x-text="parte.cantidad"></span>
                        <span x-text="parte.nombre"></span>
                        <span class="text-gray-500 dark:text-gray-400" x-text="parte.precio ? '· se vende a ' + parte.precio : '· sin precio todavía'"></span>
                    </li>
                </template>
            </ul>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                <p
                    class="text-sm"
                    x-bind:class="combo.por_igual ? 'font-medium text-warning-700 dark:text-warning-400' : 'text-gray-600 dark:text-gray-400'"
                    x-text="combo.por_igual
                        ? 'Alguno no tiene precio ni costo: el costo se reparte por igual y la ganancia le pone el precio al registrar.'
                        : 'El costo se reparte según el precio de cada uno suelto.'"
                ></p>

                <div class="flex gap-2">
                    <button
                        type="button"
                        x-on:click="cancelarCombo()"
                        class="rounded-lg px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5"
                    >Cancelar</button>
                    <button
                        type="button"
                        x-on:click="confirmarCombo()"
                        x-bind:disabled="ocupado"
                        class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-xs hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"
                    >Agregar a la entrada</button>
                </div>
            </div>
        </div>
    </template>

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
