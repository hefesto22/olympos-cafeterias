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
    traen las cajas. El costo de cada caja (11-dic-2026) viene con lo de hoy
    y seleccionado: se escribe el de la factura y se reparte parejo por
    unidad, al centavo (RepartoDeCombo::parejo).

    EL COMBO (11-dic-2026): al escanearlo se abre «¿Cuánto costó cada
    combo?» con lo que trae y a cuánto se vende cada uno suelto. El costo se
    reparte en esa proporción (lo calcula el servidor: RepartoDeCombo); vacío,
    cada uno entra con su último costo.

    EL CÓDIGO QUE NO EXISTE (11-dic-2026): se abre «Producto nuevo» con lo
    básico —nombre, categoría, ISV, si el código es de la unidad o de la caja,
    lo que llegó, costo, ganancia y precio—; «Crear y agregar» lo crea y mete
    la línea. «Ya lo tengo con otro código» le suma el código escaneado a uno
    que ya existe. El precio con ganancia lo calcula el servidor (bcmath).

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
        nuevo: null,
        tNuevo: null,
        empaque: null,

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
            if (r.estado === 'nuevo') { this.abrirNuevo(r.nuevo); return; }
            if (r.estado === 'empaque') { this.abrirEmpaque(r.empaque); return; }
            if (r.estado === 'agregado') { this.$refs.campo.value = ''; this.opciones = []; this.caja = null; this.combo = null; this.nuevo = null; this.empaque = null; }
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
            {{-- Al costo, seleccionado: se escribe el de la factura y Enter agrega. --}}
            setTimeout(() => { this.$refs.costoCaja?.focus(); this.$refs.costoCaja?.select(); }, 60);
        },

        totalCaja() { return (this.caja?.trae ?? 0) * Math.max(1, parseInt(this.caja?.cajas) || 1) },

        sumaCaja() { return (this.caja?.sabores ?? []).reduce((a, s) => a + (parseInt(s.cantidad) || 0), 0) },

        cuadra() { return this.caja !== null && this.sumaCaja() === this.totalCaja() },

        resumenCaja() {
            const falta = this.totalCaja() - this.sumaCaja();
            {{-- Solo para leer de reojo: el reparto al centavo lo hace el servidor. --}}
            const costo = parseFloat(this.caja?.costo);
            const cadaUna = costo > 0 && this.caja.trae > 0 ? ` · L ${(costo / this.caja.trae).toFixed(2)} c/u` : '';
            if (falta === 0) return `✓ ${this.totalCaja()} en total${cadaUna}`;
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
                const r = await $wire.recibirCaja(this.caja.id, this.caja.cajas, mapa, this.caja.costo);
                this.mostrar(r);
            } finally { this.ocupado = false; if (this.caja === null) this.foco(); }
        },

        cancelarCaja() { this.caja = null; this.aviso = ''; this.foco(); },

        abrirCombo(combo) {
            this.opciones = [];
            this.$refs.campo.value = '';
            this.caja = null;
            this.empaque = null;
            this.combo = { ...combo };
            setTimeout(() => { this.$refs.costoCombo?.focus(); this.$refs.costoCombo?.select(); }, 60);
        },

        async confirmarCombo() {
            if (this.combo === null || this.ocupado) return;
            this.ocupado = true;
            try {
                const aMano = this.combo.partes.some((p) => p.manual)
                    ? Object.fromEntries(this.combo.partes.map((p, i) => [p.id, this.costoDeParte(i)]))
                    : null;
                const r = await $wire.recibirCombo(this.combo.id, this.combo.combos, this.combo.costo, aMano);
                this.mostrar(r);
            } finally { this.ocupado = false; if (this.combo === null) this.foco(); }
        },

        cancelarCombo() { this.combo = null; this.aviso = ''; this.foco(); },

        {{-- Lo que le toca a cada uno del costo del combo, mientras se escribe
             (14-dic-2026): según el precio de cada uno suelto, como en el
             servidor. Lo que se escribe a mano manda. --}}
        repartoVivo() {
            const costo = parseFloat(this.combo?.costo);
            if (!this.combo || isNaN(costo) || costo < 0) return [];
            const partes = this.combo.partes;
            const igual = partes.some((p) => !(parseFloat(p.peso) > 0));
            const valores = partes.map((p) => (parseFloat(p.n) || 0) * (igual ? 1 : parseFloat(p.peso)));
            const suma = valores.reduce((a, b) => a + b, 0);
            const montos = valores.map((v) => suma > 0 ? Math.round(costo * v / suma * 100) / 100 : 0);
            const resto = Math.round((costo - montos.reduce((a, b) => a + b, 0)) * 100) / 100;
            const mayor = montos.indexOf(Math.max(...montos));
            if (mayor >= 0) montos[mayor] = Math.round((montos[mayor] + resto) * 100) / 100;
            return montos.map((m, i) => (parseFloat(partes[i].n) > 0 ? m / parseFloat(partes[i].n) : 0));
        },

        costoDeParte(i) {
            const parte = this.combo.partes[i];
            if (parte.manual) return parte.costo;
            const vivo = this.repartoVivo()[i];
            return vivo === undefined ? '' : vivo.toFixed(2);
        },

        sumaDePartes() {
            return this.combo.partes.reduce((a, p, i) => a + (parseFloat(this.costoDeParte(i)) || 0) * (parseFloat(p.n) || 0), 0);
        },

        porMedida() {
            const costo = parseFloat(this.combo?.costo);
            const total = this.combo.partes.reduce((a, p) => a + (parseFloat(p.n) || 0) * (parseFloat(p.peso) || 0), 0);
            return isNaN(costo) || total <= 0 ? '' : (costo / total).toFixed(4).replace(/0+$/, '').replace(/\.$/, '');
        },

        cuadraElCombo() {
            const costo = parseFloat(this.combo?.costo);
            return isNaN(costo) || Math.abs(this.sumaDePartes() - costo) < 0.005;
        },

        {{-- El fardo que se reconoce por su código de 14 dígitos (14-dic-2026). --}}
        abrirEmpaque(e) {
            this.opciones = [];
            this.$refs.campo.value = '';
            this.caja = null;
            this.combo = null;
            this.nuevo = null;
            this.empaque = {
                ...e,
                elegido: e.empaques.includes('Fardo') ? 'Fardo' : (e.empaques[0] ?? ''),
                trae: '', precio: '', gananciaPropia: '', error: '',
            };
            setTimeout(() => (e.sin_codigo.length > 0 ? this.$root.querySelector('[data-primer-empaque=true]') : this.$refs.traeEmpaque)?.focus(), 60);
        },

        async asignarAlEmpaque(id) {
            if (this.empaque === null || this.ocupado) return;
            const e = this.empaque;
            this.ocupado = true;
            e.error = '';
            try {
                const r = await $wire.asignarCodigo(id, e.codigo, e.cantidad);
                if (r.estado === 'error') { e.error = r.mensaje; } else { this.empaque = null; this.mostrar(r); }
            } finally { this.ocupado = false; if (this.empaque === null) this.foco(); }
        },

        async crearEmpaque() {
            if (this.empaque === null || this.ocupado) return;
            const e = this.empaque;
            this.ocupado = true;
            e.error = '';
            try {
                const r = await $wire.crearEmpaque({
                    base_id: e.base_id, codigo: e.codigo, cantidad: e.cantidad, empaque: e.elegido,
                    trae: e.trae, precio: e.precio, ganancia: e.gananciaPropia,
                });
                if (r.estado === 'error') { e.error = r.mensaje; } else { this.empaque = null; this.mostrar(r); }
            } finally { this.ocupado = false; if (this.empaque === null) this.foco(); }
        },

        async otroProducto() {
            if (this.empaque === null || this.ocupado) return;
            const e = this.empaque;
            this.empaque = null;
            this.mostrar(await $wire.productoNuevoCon(e.codigo, e.cantidad));
        },

        cancelarEmpaque() { this.empaque = null; this.aviso = ''; this.foco(); },

        abrirNuevo(n) {
            this.opciones = [];
            this.$refs.campo.value = '';
            this.caja = null;
            this.combo = null;
            this.empaque = null;
            const forma = n.formas[0];
            this.nuevo = {
                ...n,
                nombre: '', categoria: '', forma: forma.nombre, tasa: n.tasa,
                deEmpaque: n.de_empaque && forma.empaques.length > 0,
                empaque: this.empaqueInicial(forma),
                trae: '', codigoUnidad: '', llegaron: n.cantidad, costo: '', ganancia: n.ganancia,
                precio: '', precioEmpaque: '', gananciaEmpaque: '', sug: {}, error: '',
                buscando: false, busqueda: '', resultados: [], sel: 0,
            };
            setTimeout(() => this.$refs.nombreNuevo?.focus(), 60);
        },

        empaqueInicial(forma) { return forma.empaques.includes('Caja') ? 'Caja' : (forma.empaques[0] ?? '') },

        formaNuevo() { return this.nuevo.formas.find(f => f.nombre === this.nuevo.forma) ?? this.nuevo.formas[0] },

        cambiarForma(nombre) {
            this.nuevo.forma = nombre;
            const forma = this.formaNuevo();
            if (! forma.empaques.includes(this.nuevo.empaque)) this.nuevo.empaque = this.empaqueInicial(forma);
            if (forma.empaques.length === 0) this.nuevo.deEmpaque = false;
            this.recalcularNuevo();
        },

        {{-- Caja → cajas, Quintal → quintales, Cartón → cartones. --}}
        plural(palabra) {
            const p = (palabra ?? '').toLowerCase();
            if (/[aeiouáéíóú]$/.test(p)) return p + 's';
            if (/ón$/.test(p)) return p.replace(/ón$/, 'ones');
            if (/[lrndz]$/.test(p)) return p + 'es';
            return p + 's';
        },

        {{-- «de la caja», «del fardo». --}}
        delEmpaque() {
            const p = (this.nuevo?.empaque ?? '').toLowerCase();
            return (/a$/.test(p) ? 'de la ' : 'del ') + p;
        },

        queLlego() { return this.nuevo.deEmpaque ? this.plural(this.nuevo.empaque) : this.plural(this.nuevo.forma) },

        enLaBase() {
            const llegaron = parseFloat(String(this.nuevo.llegaron).replace(',', '.')) || 0;
            const trae = parseFloat(String(this.nuevo.trae).replace(',', '.')) || 0;
            if (! this.nuevo.deEmpaque || llegaron <= 0 || trae <= 0) return '';
            return `= ${Math.round(llegaron * trae * 1000) / 1000} ${this.plural(this.nuevo.forma)}`;
        },

        conGanancia() { return String(this.nuevo?.ganancia ?? '').trim() !== '' },

        {{-- El empaque sale de su ganancia, o de la del producto (14-dic-2026). --}}
        conGananciaDelEmpaque() { return this.conGanancia() || String(this.nuevo?.gananciaEmpaque ?? '').trim() !== '' },

        recalcularNuevo() {
            clearTimeout(this.tNuevo);
            this.tNuevo = setTimeout(async () => {
                const n = this.nuevo;
                if (n === null) return;
                const s = await $wire.preciosDelNuevo(n.costo, n.ganancia, n.tasa, n.trae, n.deEmpaque, n.gananciaEmpaque, n.precio, n.precioEmpaque, n.empaque);
                if (this.nuevo !== n) return;
                n.sug = s;
                if (this.conGanancia()) n.precio = s.precio ?? '';
                if (this.conGananciaDelEmpaque()) n.precioEmpaque = s.empaque ?? '';
            }, 250);
        },

        ayudaPrecio(cerrado, exacto, delEmpaque = false) {
            if (! (delEmpaque ? this.conGananciaDelEmpaque() : this.conGanancia())) return 'Escribilo a mano o poné la ganancia.';
            if (! cerrado) return 'Sale de la ganancia al escribir el costo.';
            return exacto && exacto !== cerrado ? `Sale de la ganancia: ${exacto} cerrado a ${cerrado}` : 'Sale de la ganancia.';
        },

        async crearNuevo() {
            if (this.nuevo === null || this.ocupado) return;
            const n = this.nuevo;
            this.ocupado = true;
            n.error = '';
            try {
                const r = await $wire.crearNuevo({
                    codigo: n.codigo, nombre: n.nombre, categoria: n.categoria, forma: n.forma, tasa: n.tasa,
                    de_empaque: n.deEmpaque, empaque: n.empaque, trae: n.trae, codigo_unidad: n.codigoUnidad,
                    llegaron: n.llegaron, costo: n.costo, ganancia: n.ganancia, precio: n.precio, precio_empaque: n.precioEmpaque,
                    ganancia_empaque: n.gananciaEmpaque,
                });
                if (r.estado === 'error') { n.error = r.mensaje; } else { this.nuevo = null; this.mostrar(r); }
            } finally { this.ocupado = false; if (this.nuevo === null) this.foco(); }
        },

        cancelarNuevo() { this.nuevo = null; this.aviso = ''; this.foco(); },

        abrirBusqueda() {
            this.nuevo.buscando = true;
            this.nuevo.error = '';
            setTimeout(() => this.$refs.buscarExistente?.focus(), 60);
        },

        buscarExistente(valor) {
            clearTimeout(this.temporizador);
            const n = this.nuevo;
            if (valor.trim().length < 2) { n.resultados = []; return; }
            this.temporizador = setTimeout(async () => {
                const lista = await $wire.sugerencias(valor);
                if (this.nuevo === n) { n.resultados = lista; n.sel = 0; }
            }, 200);
        },

        async asignar(id) {
            if (this.nuevo === null || this.ocupado) return;
            const n = this.nuevo;
            this.ocupado = true;
            n.error = '';
            try {
                const r = await $wire.asignarCodigo(id, n.codigo, String(n.llegaron || '1'));
                if (r.estado === 'error') { n.error = r.mensaje; } else { this.nuevo = null; this.mostrar(r); }
            } finally { this.ocupado = false; if (this.nuevo === null) this.foco(); }
        },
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

                <div class="flex flex-wrap items-end gap-4">
                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Cajas</span>
                        <input
                            type="number"
                            min="1"
                            step="1"
                            x-model="caja.cajas"
                            x-on:input="reescalar()"
                            x-on:keydown.enter.prevent.stop="confirmarCaja()"
                            class="mt-1 block w-24 rounded-lg border border-gray-300 bg-white py-1.5 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>

                    {{-- Lo que dice la factura por caja: se reparte parejo entre lo que trae. --}}
                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">
                            Costo de cada caja
                            <span class="text-gray-500 dark:text-gray-400" x-text="caja.isv ? '· ' + caja.isv : ''"></span>
                        </span>
                        <span class="mt-1 flex items-center rounded-lg border border-gray-300 bg-white focus-within:border-primary-500 focus-within:ring-2 focus-within:ring-primary-500/20 dark:border-white/10 dark:bg-white/5">
                            <span class="ps-3 text-sm text-gray-500 dark:text-gray-400">L</span>
                            <input
                                type="number"
                                min="0"
                                step="0.01"
                                x-ref="costoCaja"
                                x-model="caja.costo"
                                x-on:keydown.enter.prevent.stop="confirmarCaja()"
                                placeholder="Como en la factura"
                                class="block w-40 border-0 bg-transparent py-1.5 text-end text-sm tabular-nums shadow-none outline-none focus:border-0 focus:outline-none focus:ring-0 dark:text-white"
                            />
                        </span>
                    </label>
                </div>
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
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">
                        Costo de cada combo
                        <span class="text-gray-500 dark:text-gray-400" x-text="combo.isv ? '· ' + combo.isv : ''"></span>
                    </span>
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

            <ul class="mt-3 space-y-2 text-sm text-gray-700 dark:text-gray-200">
                <template x-for="(parte, i) in combo.partes" :key="i">
                    <li class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span class="font-medium tabular-nums" x-text="parte.cantidad"></span>
                        <span x-text="parte.nombre"></span>
                        <span class="text-gray-500 dark:text-gray-400" x-text="(parte.tamano ? '· tamaño ' + parte.tamano : (parte.precio ? '· se vende a ' + parte.precio : '· sin precio todavía')) + (parte.isv ? ' · ' + parte.isv : '')"></span>
                        <span class="ml-auto flex items-center gap-2">
                            <span class="text-gray-500 dark:text-gray-400">sale a</span>
                            <span class="flex items-center rounded-lg border border-gray-300 bg-white focus-within:border-primary-500 dark:border-white/10 dark:bg-white/5">
                                <span class="ps-3 text-sm text-gray-500 dark:text-gray-400">L</span>
                                <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    x-bind:value="costoDeParte(i)"
                                    x-on:input="parte.costo = $event.target.value; parte.manual = true"
                                    x-on:keydown.enter.prevent.stop="confirmarCombo()"
                                    class="block w-28 border-0 bg-transparent py-1 text-end text-sm tabular-nums shadow-none outline-none focus:border-0 focus:outline-none focus:ring-0 dark:text-white"
                                />
                            </span>
                            <span class="text-gray-500 dark:text-gray-400">c/u</span>
                        </span>
                    </li>
                </template>
            </ul>

            <p class="mt-2 text-sm" x-show="combo.costo !== '' && !cuadraElCombo()">
                <span class="font-medium text-danger-600 dark:text-danger-400" x-text="'Lo de cada uno suma L ' + sumaDePartes().toFixed(2) + ' y el combo costó L ' + parseFloat(combo.costo).toFixed(2) + '. Tiene que dar lo mismo.'"></span>
                <button type="button" class="ml-auto font-semibold text-primary-600 hover:underline dark:text-primary-400" x-on:click="combo.partes.forEach((p) => { p.manual = false; p.costo = '' })">Volver a repartir solo</button>
            </p>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                <p
                    class="text-sm"
                    x-bind:class="combo.por_igual ? 'font-medium text-warning-700 dark:text-warning-400' : 'text-gray-600 dark:text-gray-400'"
                    x-text="combo.por_tamano
                        ? 'El costo se reparte según el tamaño de cada uno' + (combo.costo !== '' && porMedida() ? ': sale a L ' + porMedida() + ' cada ml o g.' : '.') + ' Si querés otra cuenta, cambiá lo de cada uno.'
                        : combo.por_igual
                        ? 'Alguno no tiene precio ni costo: el costo se reparte por igual y la ganancia le pone el precio al registrar.'
                        : 'El costo se reparte según el precio de cada uno suelto. Si querés otra cuenta, cambiá lo de cada uno: tiene que sumar lo del combo.'"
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

    {{-- El fardo que se reconoce: su código lleva adentro el de la unidad. --}}
    <template x-if="empaque">
        <div
            x-on:keydown.escape.prevent.stop="cancelarEmpaque()"
            class="mt-3 rounded-xl border border-primary-200 bg-primary-50/60 p-4 dark:border-primary-400/20 dark:bg-primary-400/5"
        >
            <div>
                <p class="text-base font-semibold text-gray-950 dark:text-white">
                    El código <span class="tabular-nums" x-text="empaque.codigo"></span> es de un empaque de <span x-text="empaque.producto"></span>
                </p>
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    Lleva adentro el código de <span x-text="empaque.unidad"></span><span x-show="empaque.costo_unidad" x-text="' (' + empaque.costo_unidad + ' c/u)'"></span>. ¿Cuál empaque es?
                </p>
            </div>

            <div class="mt-3 flex flex-wrap gap-2" x-show="empaque.sin_codigo.length > 0">
                <template x-for="(opcion, i) in empaque.sin_codigo" :key="opcion.id">
                    <button
                        type="button"
                        x-on:click="asignarAlEmpaque(opcion.id)"
                        x-bind:data-primer-empaque="i === 0"
                        x-bind:disabled="ocupado"
                        class="rounded-lg bg-primary-600 px-3 py-2 text-sm font-semibold text-white shadow-xs hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"
                        x-text="'Es ' + opcion.etiqueta.replace(empaque.producto + ' · ', '') + ': ponerle este código'"
                    ></button>
                </template>
            </div>

            <div class="mt-4" x-show="empaque.empaques.length > 0">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-200" x-text="empaque.sin_codigo.length > 0 ? 'O es un empaque que todavía no tiene:' : 'Todavía no tiene empaques. Creálo con este código:'"></p>
                <div class="mt-2 flex flex-wrap items-end gap-4">
                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Empaque</span>
                        <select
                            x-model="empaque.elegido"
                            class="mt-1 block w-36 rounded-lg border border-gray-300 bg-white py-1.5 text-sm dark:border-white/10 dark:bg-white/5 dark:text-white"
                        >
                            <template x-for="nombre in empaque.empaques" :key="nombre">
                                <option x-bind:value="nombre" x-text="nombre" x-bind:selected="nombre === empaque.elegido"></option>
                            </template>
                        </select>
                    </label>

                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Trae</span>
                        <input
                            type="number"
                            min="2"
                            step="1"
                            x-ref="traeEmpaque"
                            x-model="empaque.trae"
                            x-on:keydown.enter.prevent.stop="crearEmpaque()"
                            placeholder="24"
                            class="mt-1 block w-24 rounded-lg border border-gray-300 bg-white py-1.5 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>

                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Ganancia %</span>
                        <input
                            type="text"
                            inputmode="decimal"
                            x-model="empaque.gananciaPropia"
                            x-on:keydown.enter.prevent.stop="crearEmpaque()"
                            x-bind:placeholder="empaque.ganancia !== '' ? 'La misma: ' + empaque.ganancia + ' %' : 'Sin ganancia'"
                            class="mt-1 block w-36 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>

                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Precio</span>
                        <span class="mt-1 flex items-center rounded-lg border border-gray-300 bg-white focus-within:border-primary-500 focus-within:ring-2 focus-within:ring-primary-500/20 dark:border-white/10 dark:bg-white/5">
                            <span class="ps-3 text-sm text-gray-500 dark:text-gray-400">L</span>
                            <input
                                type="text"
                                inputmode="decimal"
                                x-model="empaque.precio"
                                x-on:keydown.enter.prevent.stop="crearEmpaque()"
                                x-bind:placeholder="(empaque.gananciaPropia !== '' || empaque.ganancia !== '') && empaque.costo_unidad ? 'Sale de la ganancia' : 'Escribilo'"
                                class="block w-36 border-0 bg-transparent py-1.5 pe-3 text-end text-sm tabular-nums shadow-none outline-none focus:border-0 focus:outline-none focus:ring-0 dark:text-white"
                            />
                        </span>
                    </label>
                </div>
            </div>

            <p x-show="empaque.error !== ''" x-text="empaque.error" class="mt-3 text-sm font-medium text-danger-600 dark:text-danger-400" role="alert"></p>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                <button
                    type="button"
                    x-on:click="otroProducto()"
                    class="text-sm font-medium text-primary-700 hover:underline dark:text-primary-400"
                >No, es de otro producto</button>

                <div class="flex gap-2">
                    <button
                        type="button"
                        x-on:click="cancelarEmpaque()"
                        class="rounded-lg px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5"
                    >Cancelar</button>
                    <button
                        type="button"
                        x-show="empaque.empaques.length > 0"
                        x-on:click="crearEmpaque()"
                        x-bind:disabled="ocupado"
                        class="rounded-lg bg-white px-4 py-2 text-sm font-semibold text-primary-700 shadow-xs ring-1 ring-gray-300 hover:bg-primary-50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-white/5 dark:text-primary-300"
                        x-text="'Crear ' + (empaque.elegido || 'el empaque').toLowerCase() + ' y agregar ' + empaque.cantidad"
                    ></button>
                </div>
            </div>
        </div>
    </template>

    {{-- Producto nuevo: el código no existe. --}}
    <template x-if="nuevo">
        <div
            x-on:keydown.escape.prevent.stop="nuevo.buscando ? (nuevo.buscando = false) : cancelarNuevo()"
            class="mt-3 rounded-xl border border-primary-200 bg-primary-50/60 p-4 dark:border-primary-400/20 dark:bg-primary-400/5"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <p class="text-base font-semibold text-gray-950 dark:text-white">Producto nuevo</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        El código <strong class="tabular-nums text-gray-950 dark:text-white" x-text="nuevo.codigo"></strong>
                        no está en el catálogo. Llenalo acá y la entrada sigue donde iba.
                    </p>
                </div>

                <button
                    type="button"
                    x-show="nuevo.puede_asignar && ! nuevo.buscando"
                    x-on:click="abrirBusqueda()"
                    class="rounded-lg bg-white px-3 py-2 text-sm font-medium text-gray-700 shadow-xs ring-1 ring-gray-950/10 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10"
                >Ya lo tengo con otro código: agregárselo</button>
            </div>

            {{-- Ya existe: se busca y se le suma el código. --}}
            <div x-show="nuevo.buscando" class="mt-4">
                <label class="block">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">¿A cuál se le agrega este código?</span>
                    <input
                        type="text"
                        x-ref="buscarExistente"
                        x-model="nuevo.busqueda"
                        x-on:input="buscarExistente($event.target.value)"
                        x-on:keydown.enter.prevent.stop="nuevo.resultados.length > 0 && asignar(nuevo.resultados[nuevo.sel].id)"
                        x-on:keydown.arrow-down.prevent="nuevo.resultados.length > 0 && (nuevo.sel = (nuevo.sel + 1) % nuevo.resultados.length)"
                        x-on:keydown.arrow-up.prevent="nuevo.resultados.length > 0 && (nuevo.sel = (nuevo.sel - 1 + nuevo.resultados.length) % nuevo.resultados.length)"
                        placeholder="Escribí el nombre del producto"
                        autocomplete="off"
                        class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-white/5 dark:text-white"
                    />
                </label>

                <ul class="mt-2 overflow-hidden rounded-lg bg-white ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10" x-show="nuevo.resultados.length > 0">
                    <template x-for="(opcion, i) in nuevo.resultados" :key="opcion.id">
                        <li>
                            <button
                                type="button"
                                x-on:click="asignar(opcion.id)"
                                x-on:mouseenter="nuevo.sel = i"
                                x-bind:class="nuevo.sel === i ? 'bg-primary-50 text-primary-800 dark:bg-primary-400/10 dark:text-primary-200' : 'text-gray-700 dark:text-gray-200'"
                                class="flex w-full items-center justify-between gap-3 px-4 py-2.5 text-start text-sm"
                            >
                                <span x-text="opcion.etiqueta" class="truncate"></span>
                                <span x-show="nuevo.sel === i" class="shrink-0 text-xs text-primary-600 dark:text-primary-300">Enter para agregarle el código</span>
                            </button>
                        </li>
                    </template>
                </ul>

                <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-gray-600 dark:text-gray-400">El código queda como otro código de esa presentación y la línea entra a la entrada.</p>
                    <button
                        type="button"
                        x-on:click="nuevo.buscando = false"
                        class="rounded-lg px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5"
                    >Volver a producto nuevo</button>
                </div>
            </div>

            {{-- Crear con lo básico. --}}
            <div x-show="! nuevo.buscando" class="mt-4 space-y-4">
                <div class="grid gap-3 md:grid-cols-3">
                    <label class="block md:col-span-2">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Nombre</span>
                        <input
                            type="text"
                            x-ref="nombreNuevo"
                            x-model="nuevo.nombre"
                            x-on:keydown.enter.prevent.stop="crearNuevo()"
                            placeholder="Ej: GALLETA MARÍA 200 G"
                            autocomplete="off"
                            @if (\App\Support\Mayusculas::activas()) style="text-transform: uppercase" @endif
                            class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>

                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Categoría</span>
                        <select
                            x-model="nuevo.categoria"
                            class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900 dark:text-white"
                        >
                            <option value="">Elegí…</option>
                            <template x-for="categoria in nuevo.categorias" :key="categoria.id">
                                <option x-bind:value="categoria.id" x-text="categoria.nombre"></option>
                            </template>
                        </select>
                    </label>
                </div>

                <div class="flex flex-wrap items-end gap-x-5 gap-y-3">
                    <div>
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">ISV</span>
                        <div class="mt-1 flex overflow-hidden rounded-lg ring-1 ring-gray-300 dark:ring-white/10">
                            <template x-for="tasa in nuevo.tasas" :key="tasa.valor">
                                <button
                                    type="button"
                                    x-on:click="nuevo.tasa = tasa.valor; recalcularNuevo()"
                                    x-bind:aria-pressed="nuevo.tasa === tasa.valor"
                                    x-bind:class="nuevo.tasa === tasa.valor ? 'bg-primary-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200'"
                                    class="px-3 py-2 text-sm font-semibold"
                                    x-text="tasa.etiqueta"
                                ></button>
                            </template>
                        </div>
                    </div>

                    <div x-show="nuevo.formas.length > 1">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Se vende por</span>
                        <div class="mt-1 flex overflow-hidden rounded-lg ring-1 ring-gray-300 dark:ring-white/10">
                            <template x-for="forma in nuevo.formas" :key="forma.nombre">
                                <button
                                    type="button"
                                    x-on:click="cambiarForma(forma.nombre)"
                                    x-bind:aria-pressed="nuevo.forma === forma.nombre"
                                    x-bind:class="nuevo.forma === forma.nombre ? 'bg-primary-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200'"
                                    class="px-3 py-2 text-sm font-semibold"
                                    x-text="forma.nombre"
                                ></button>
                            </template>
                        </div>
                    </div>

                    <div x-show="formaNuevo().empaques.length > 0">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Este código es de</span>
                        <div class="mt-1 flex flex-wrap items-center gap-2">
                            <div class="flex overflow-hidden rounded-lg ring-1 ring-gray-300 dark:ring-white/10">
                                <button
                                    type="button"
                                    x-on:click="nuevo.deEmpaque = false; recalcularNuevo()"
                                    x-bind:aria-pressed="! nuevo.deEmpaque"
                                    x-bind:class="! nuevo.deEmpaque ? 'bg-primary-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200'"
                                    class="px-3 py-2 text-sm font-semibold"
                                    x-text="'Una ' + nuevo.forma.toLowerCase()"
                                ></button>
                                <button
                                    type="button"
                                    x-on:click="nuevo.deEmpaque = true; recalcularNuevo()"
                                    x-bind:aria-pressed="nuevo.deEmpaque"
                                    x-bind:class="nuevo.deEmpaque ? 'bg-primary-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200'"
                                    class="px-3 py-2 text-sm font-semibold"
                                >Un empaque</button>
                            </div>

                            <template x-if="nuevo.deEmpaque">
                                <div class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
                                    <select
                                        x-model="nuevo.empaque"
                                        aria-label="Qué empaque es"
                                        class="rounded-lg border border-gray-300 bg-white py-2 ps-3 pe-8 text-sm font-semibold text-gray-950 dark:border-white/10 dark:bg-gray-900 dark:text-white"
                                    >
                                        <template x-for="empaque in formaNuevo().empaques" :key="empaque">
                                            <option x-bind:value="empaque" x-text="empaque"></option>
                                        </template>
                                    </select>
                                    <span>de</span>
                                    <input
                                        type="text"
                                        inputmode="decimal"
                                        x-model="nuevo.trae"
                                        x-on:input="recalcularNuevo()"
                                        x-on:keydown.enter.prevent.stop="crearNuevo()"
                                        aria-label="Cuántas trae"
                                        placeholder="24"
                                        class="w-20 rounded-lg border border-gray-300 bg-white px-3 py-2 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                                    />
                                    <span x-text="plural(nuevo.forma)"></span>
                                </div>
                            </template>
                        </div>
                    </div>

                    <label class="block min-w-56 flex-1" x-show="nuevo.deEmpaque">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200" x-text="'Código de la ' + nuevo.forma.toLowerCase()"></span>
                        <span class="text-xs text-gray-500 dark:text-gray-400"> si trae el suyo</span>
                        <input
                            type="text"
                            x-model="nuevo.codigoUnidad"
                            x-on:keydown.enter.prevent.stop
                            placeholder="Escanealo o dejalo vacío"
                            autocomplete="off"
                            class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>
                </div>

                <div class="grid gap-3 border-t border-dashed border-primary-200 pt-4 sm:grid-cols-2 lg:grid-cols-5 dark:border-primary-400/20">
                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Llegaron</span>
                        <span class="mt-1 flex items-center gap-2">
                            <input
                                type="text"
                                inputmode="decimal"
                                x-model="nuevo.llegaron"
                                x-on:keydown.enter.prevent.stop="crearNuevo()"
                                class="block w-24 rounded-lg border border-gray-300 bg-white px-3 py-2 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                            />
                            <span class="text-sm text-gray-600 dark:text-gray-400" x-text="queLlego()"></span>
                        </span>
                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400" x-text="enLaBase()"></span>
                    </label>

                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200" x-text="nuevo.costo_etiqueta + ' de cada ' + (nuevo.deEmpaque ? nuevo.empaque.toLowerCase() : nuevo.forma.toLowerCase())"></span>
                        <span class="mt-1 flex items-center rounded-lg border border-gray-300 bg-white focus-within:border-primary-500 focus-within:ring-2 focus-within:ring-primary-500/20 dark:border-white/10 dark:bg-white/5">
                            <span class="ps-3 text-sm text-gray-500 dark:text-gray-400">L</span>
                            <input
                                type="text"
                                inputmode="decimal"
                                x-model="nuevo.costo"
                                x-on:input="recalcularNuevo()"
                                x-on:keydown.enter.prevent.stop="crearNuevo()"
                                placeholder="Como en la factura"
                                class="block w-full border-0 bg-transparent py-2 pe-3 text-end text-sm tabular-nums shadow-none outline-none focus:border-0 focus:outline-none focus:ring-0 dark:text-white"
                            />
                        </span>
                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400" x-show="nuevo.deEmpaque && nuevo.sug.unidad" x-text="'= ' + nuevo.sug.unidad + ' la ' + nuevo.forma.toLowerCase()"></span>
                    </label>

                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Ganancia %</span>
                        <input
                            type="text"
                            inputmode="decimal"
                            x-model="nuevo.ganancia"
                            x-on:input="recalcularNuevo()"
                            x-on:keydown.enter.prevent.stop="crearNuevo()"
                            placeholder="Sin ganancia"
                            class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>

                    <label class="block">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200" x-text="'Precio de la ' + nuevo.forma.toLowerCase()"></span>
                        <span class="mt-1 flex items-center rounded-lg border border-gray-300 bg-white dark:border-white/10 dark:bg-white/5" x-bind:class="conGanancia() ? 'bg-gray-50 dark:bg-white/0' : ''">
                            <span class="ps-3 text-sm text-gray-500 dark:text-gray-400">L</span>
                            <input
                                type="text"
                                inputmode="decimal"
                                x-model="nuevo.precio"
                                x-bind:readonly="conGanancia()"
                                x-on:input="recalcularNuevo()"
                                x-on:keydown.enter.prevent.stop="crearNuevo()"
                                class="block w-full border-0 bg-transparent py-2 pe-3 text-end text-sm font-semibold tabular-nums shadow-none outline-none focus:border-0 focus:outline-none focus:ring-0 dark:text-white"
                            />
                        </span>
                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400" x-text="ayudaPrecio(nuevo.sug.precio, nuevo.sug.precio_exacto)"></span>
                    </label>

                    {{-- Su propia ganancia: el paquete de promoción al 12 y la unidad al 15. --}}
                    <label class="block" x-show="nuevo.deEmpaque">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200" x-text="'Ganancia ' + delEmpaque() + ' %'"></span>
                        <input
                            type="text"
                            inputmode="decimal"
                            x-model="nuevo.gananciaEmpaque"
                            x-on:input="recalcularNuevo()"
                            x-on:keydown.enter.prevent.stop="crearNuevo()"
                            x-bind:placeholder="conGanancia() ? 'La misma: ' + nuevo.ganancia + ' %' : 'Sin ganancia'"
                            class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-end text-sm tabular-nums dark:border-white/10 dark:bg-white/5 dark:text-white"
                        />
                    </label>

                    <label class="block" x-show="nuevo.deEmpaque">
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-200" x-text="'Precio ' + delEmpaque() + (nuevo.trae ? ' de ' + nuevo.trae : '')"></span>
                        <span class="mt-1 flex items-center rounded-lg border border-gray-300 bg-white dark:border-white/10 dark:bg-white/5" x-bind:class="conGananciaDelEmpaque() ? 'bg-gray-50 dark:bg-white/0' : ''">
                            <span class="ps-3 text-sm text-gray-500 dark:text-gray-400">L</span>
                            <input
                                type="text"
                                inputmode="decimal"
                                x-model="nuevo.precioEmpaque"
                                x-bind:readonly="conGananciaDelEmpaque()"
                                x-on:input="recalcularNuevo()"
                                x-on:keydown.enter.prevent.stop="crearNuevo()"
                                class="block w-full border-0 bg-transparent py-2 pe-3 text-end text-sm font-semibold tabular-nums shadow-none outline-none focus:border-0 focus:outline-none focus:ring-0 dark:text-white"
                            />
                        </span>
                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400" x-text="ayudaPrecio(nuevo.sug.empaque, nuevo.sug.empaque_exacto, true)"></span>
                    </label>
                </div>

                {{-- Con pérdida o más caro que sueltas (14-dic-2026): avisa, no frena. --}}
                <template x-if="(nuevo.sug.avisos ?? []).length > 0">
                    <div class="space-y-1 rounded-lg bg-warning-50 px-3 py-2 text-sm font-medium text-warning-700 ring-1 ring-inset ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400" role="status">
                        <template x-for="aviso in nuevo.sug.avisos" :key="aviso">
                            <p x-text="'⚠ ' + aviso"></p>
                        </template>
                    </div>
                </template>

                <p x-show="nuevo.error !== ''" x-text="nuevo.error" class="text-sm font-medium text-danger-600 dark:text-danger-400" role="alert"></p>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="min-w-0 flex-1 text-sm text-gray-600 dark:text-gray-400">Se crea con lo básico. La foto, los sabores y otros códigos se completan después en Catálogo → Productos.</p>

                    <div class="flex gap-2">
                        <button
                            type="button"
                            x-on:click="cancelarNuevo()"
                            class="rounded-lg px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5"
                        >Cancelar</button>
                        <button
                            type="button"
                            x-on:click="crearNuevo()"
                            x-bind:disabled="ocupado"
                            class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-xs hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"
                            x-text="'Crear y agregar ' + (nuevo.llegaron || '1') + ' ' + queLlego()"
                        ></button>
                    </div>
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
