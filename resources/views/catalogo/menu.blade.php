{{--
    MENÚ DIGITAL PÚBLICO (§8.6 · §9.G · D7)

    Server-rendered puro: SIN Livewire, SIN Filament, SIN sesión (§9.G.5).
    Lo abren desconocidos desde un enlace de WhatsApp y no debe poder tumbar
    el panel donde está trabajando la cajera.

    Los datos llegan como ARREGLOS PLANOS desde ArmarMenuPublicoService. El
    costo y la existencia no están en la estructura: no es que la vista tenga
    cuidado, es que el dato no viaja hasta acá (§9.G.2).

    El pedido se arma EN EL CLIENTE y no se guarda nada (§9.G.8 · §9.G.11).
--}}
<!DOCTYPE html>
<html lang="es" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @unless($indexable)
        {{-- §9.G.10: el toggle es de la dueña, no nuestro. --}}
        <meta name="robots" content="noindex, nofollow">
    @endunless
    <title>{{ $menu['tienda']['nombre'] }} — {{ Str::ucfirst($catalogo) }}</title>
    <meta name="description" content="{{ Str::ucfirst($catalogo) }} de {{ $menu['tienda']['nombre'] }}">
    @vite(['resources/css/app.css'])
</head>
<body class="bg-stone-50 text-stone-900 antialiased">

<header class="sticky top-0 z-20 border-b border-stone-200 bg-stone-50/90 backdrop-blur">
    <div class="mx-auto max-w-3xl px-4 py-4">
        <h1 class="text-2xl font-semibold tracking-tight">{{ $menu['tienda']['nombre'] }}</h1>
        @if($menu['tienda']['direccion'])
            <p class="mt-0.5 text-sm text-stone-500">{{ $menu['tienda']['direccion'] }}</p>
        @endif
    </div>

    @if(count($menu['categorias']) > 1)
        <nav class="mx-auto max-w-3xl overflow-x-auto px-4 pb-3" aria-label="Categorías">
            <ul class="flex gap-2 whitespace-nowrap">
                @foreach($menu['categorias'] as $categoria)
                    <li>
                        <a href="#cat-{{ $categoria['slug'] }}"
                           class="inline-block rounded-full border border-stone-300 px-4 py-2 text-sm text-stone-700 hover:border-stone-900 hover:text-stone-900">
                            {{ $categoria['nombre'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>
    @endif
</header>

<main class="mx-auto max-w-3xl px-4 pb-40 pt-6">
    @forelse($menu['categorias'] as $categoria)
        <section id="cat-{{ $categoria['slug'] }}" class="mb-10 scroll-mt-32">
            <h2 class="mb-4 text-lg font-semibold uppercase tracking-wide text-stone-500">
                {{ $categoria['nombre'] }}
            </h2>

            <ul class="space-y-4">
                @foreach($categoria['productos'] as $producto)
                    <li class="overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-sm">
                        <article class="flex gap-4 p-4">
                            @if($producto['imagenes'] !== [])
                                {{--
                                    §9.G.7: la clienta abre esto con datos móviles.
                                    Las imágenes ya salen en WebP y reducidas a 1200 px
                                    desde ImageOptimizer. `loading="lazy"` evita bajar
                                    las 40 fotos del menú de un golpe, y el
                                    aspect-ratio fijo evita que la página salte
                                    mientras cargan.
                                --}}
                                <img src="{{ $producto['imagenes'][0]['url'] }}"
                                     alt="{{ $producto['imagenes'][0]['alt'] }}"
                                     loading="lazy"
                                     decoding="async"
                                     class="h-24 w-24 shrink-0 rounded-xl object-cover sm:h-28 sm:w-28">
                            @endif

                            <div class="min-w-0 flex-1">
                                <h3 class="font-medium leading-tight">{{ $producto['nombre'] }}</h3>

                                @if($producto['descripcion'])
                                    <p class="mt-1 text-sm leading-snug text-stone-500">
                                        {{ $producto['descripcion'] }}
                                    </p>
                                @endif

                                <div class="mt-3 flex flex-wrap gap-2">
                                    @foreach($producto['variantes'] as $variante)
                                        {{--
                                            Botón de 44 px de alto mínimo (D6): esto se
                                            toca con el pulgar en un celular, no con
                                            un mouse.
                                        --}}
                                        <button type="button"
                                                class="js-agregar min-h-11 rounded-lg border border-stone-300 px-3 py-2 text-left text-sm transition hover:border-stone-900 hover:bg-stone-900 hover:text-white"
                                                data-producto="{{ $producto['nombre'] }}"
                                                data-variante="{{ $variante['nombre'] ?? '' }}"
                                                data-precio="{{ $variante['precio'] }}">
                                            @if($variante['nombre'])
                                                <span class="block text-xs opacity-70">{{ $variante['nombre'] }}</span>
                                            @endif
                                            <span class="font-medium">L {{ number_format((float) $variante['precio'], 2) }}</span>
                                        </button>
                                    @endforeach
                                </div>

                                @foreach($producto['modificadores'] as $grupo)
                                    <p class="mt-2 text-xs text-stone-400">
                                        <span class="font-medium text-stone-500">{{ $grupo['nombre'] }}:</span>
                                        {{ collect($grupo['opciones'])->map(fn ($o) => (float) $o['precio_extra'] > 0
                                            ? $o['nombre'].' +L '.number_format((float) $o['precio_extra'], 2)
                                            : $o['nombre'])->implode(' · ') }}
                                    </p>
                                @endforeach
                            </div>
                        </article>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <p class="py-16 text-center text-stone-400">Este {{ $catalogo }} todavía no tiene productos publicados.</p>
    @endforelse
</main>

@if($menu['tienda']['whatsapp'])
    {{-- Barra del pedido. Aparece sola cuando hay algo seleccionado. --}}
    <div id="barra-pedido" class="fixed inset-x-0 bottom-0 z-30 hidden border-t border-stone-200 bg-white shadow-[0_-4px_20px_rgba(0,0,0,0.08)]">
        <div class="mx-auto max-w-3xl px-4 py-3">
            <ul id="lista-pedido" class="mb-3 max-h-40 space-y-1 overflow-y-auto text-sm"></ul>

            <div class="flex items-center gap-3">
                <div class="flex-1">
                    <p class="text-xs text-stone-500">Total estimado</p>
                    <p id="total-pedido" class="text-lg font-semibold">L 0.00</p>
                </div>
                <button type="button" id="vaciar-pedido"
                        class="min-h-11 rounded-lg px-3 text-sm text-stone-500 hover:text-stone-900">
                    Vaciar
                </button>
                <a id="enviar-whatsapp" href="#" target="_blank" rel="noopener"
                   class="min-h-11 rounded-lg bg-emerald-600 px-5 py-3 font-medium text-white hover:bg-emerald-700">
                    Pedir por WhatsApp
                </a>
            </div>
        </div>
    </div>

    <script>
        /*
         * §9.G.8 — El pedido se arma EN EL CLIENTE y no se guarda nada.
         * §9.G.11 — El catálogo nunca escribe en la base de operación.
         *
         * Vanilla JS a propósito: esta página no carga Livewire ni Alpine
         * (§9.G.5). Son 40 líneas; meter un framework para esto sería pagar
         * 40 KB de datos móviles por nada.
         */
        (() => {
            const WHATSAPP = @json(preg_replace('/\D+/', '', (string) $menu['tienda']['whatsapp']));
            const TIENDA = @json($menu['tienda']['nombre']);
            const lineas = new Map();

            const barra = document.getElementById('barra-pedido');
            const lista = document.getElementById('lista-pedido');
            const total = document.getElementById('total-pedido');
            const enviar = document.getElementById('enviar-whatsapp');

            const money = (n) => 'L ' + n.toLocaleString('es-HN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

            function pintar() {
                lista.innerHTML = '';
                let suma = 0;

                for (const [clave, linea] of lineas) {
                    suma += linea.precio * linea.cantidad;

                    const li = document.createElement('li');
                    li.className = 'flex items-center justify-between gap-2';
                    li.innerHTML =
                        '<span class="truncate">' + linea.cantidad + '× ' + linea.etiqueta + '</span>' +
                        '<span class="flex items-center gap-2 shrink-0">' +
                        '<span class="tabular-nums">' + money(linea.precio * linea.cantidad) + '</span>' +
                        '<button type="button" class="px-2 text-stone-400 hover:text-red-600" aria-label="Quitar">&times;</button>' +
                        '</span>';
                    li.querySelector('button').addEventListener('click', () => {
                        lineas.delete(clave);
                        pintar();
                    });
                    lista.appendChild(li);
                }

                total.textContent = money(suma);
                barra.classList.toggle('hidden', lineas.size === 0);
                document.body.style.paddingBottom = lineas.size ? '10rem' : '';

                const detalle = [...lineas.values()]
                    .map((l) => '• ' + l.cantidad + 'x ' + l.etiqueta + ' — ' + money(l.precio * l.cantidad))
                    .join('\n');

                const mensaje =
                    'Hola ' + TIENDA + ', quiero pedir:\n\n' + detalle +
                    '\n\nTotal estimado: ' + money(suma) +
                    '\n\n{{ Str::ucfirst($catalogo) }}: ' + window.location.href;

                enviar.href = 'https://wa.me/' + WHATSAPP + '?text=' + encodeURIComponent(mensaje);
            }

            document.querySelectorAll('.js-agregar').forEach((boton) => {
                boton.addEventListener('click', () => {
                    const { producto, variante, precio } = boton.dataset;
                    const etiqueta = variante ? producto + ' (' + variante + ')' : producto;
                    const actual = lineas.get(etiqueta);

                    lineas.set(etiqueta, {
                        etiqueta,
                        precio: parseFloat(precio),
                        cantidad: actual ? actual.cantidad + 1 : 1,
                    });

                    pintar();
                });
            });

            document.getElementById('vaciar-pedido').addEventListener('click', () => {
                lineas.clear();
                pintar();
            });
        })();
    </script>
@endif

<footer class="border-t border-stone-200 py-8 text-center text-xs text-stone-400">
    <p>{{ $menu['tienda']['nombre'] }}</p>
    @if($menu['tienda']['telefono'])
        <p class="mt-1">{{ $menu['tienda']['telefono'] }}</p>
    @endif
</footer>

</body>
</html>
