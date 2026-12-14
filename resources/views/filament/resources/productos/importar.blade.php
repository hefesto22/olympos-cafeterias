{{--
    IMPORTAR PRODUCTOS DESDE EXCEL (11-dic-2026)

    1 · la plantilla (se baja con el botón de arriba), 2 · el archivo. Al
    subirlo se revisa entero y se ve fila por fila: la casilla mala en rojo y
    el porqué. Con un solo error, «Importar» queda apagado y se puede bajar el
    mismo Excel con una columna «Errores» para corregirlo ahí.
--}}
@php
    $revision = $this->revision;
    $columnas = \App\Services\Catalogo\ImportarProductosService::columnas();
    $vista = $revision !== null && $revision['error'] === null ? $this->filasALaVista() : ['filas' => [], 'ocultas' => 0];
    $celda = fn (array $fila, string $clave): string => in_array($clave, $fila['mal'], true)
        ? 'bg-danger-50 font-semibold text-danger-700 dark:bg-danger-400/10 dark:text-danger-300'
        : '';
@endphp

<x-filament-panels::page>
    <div class="space-y-5">
        <div class="grid gap-4 md:grid-cols-2">
            <section class="rounded-xl bg-white p-5 shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <p class="text-base font-bold text-gray-950 dark:text-white">
                    <span class="text-primary-600 dark:text-primary-400">1</span> · La plantilla trae estas columnas
                </p>
                <div class="mt-3 flex flex-wrap gap-1.5">
                    @foreach ($columnas as $titulo)
                        <span class="inline-flex h-7 items-center rounded-full bg-gray-50 px-2.5 text-xs font-semibold text-gray-700 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10">{{ $titulo }}</span>
                    @endforeach
                </div>
                <p class="mt-3 text-xs leading-relaxed text-gray-500 dark:text-gray-400">
                    Bajala con «Bajar plantilla», arriba. Los códigos ya vienen como texto: no se pierden los ceros de adelante.
                    Una fila por producto; la caja o el fardo van en la misma fila. Otra presentación más (el medio cartón): otra fila con el mismo nombre.
                </p>
            </section>

            <section class="rounded-xl bg-white p-5 shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <p class="text-base font-bold text-gray-950 dark:text-white">
                    <span class="text-primary-600 dark:text-primary-400">2</span> · {{ $this->archivo ? 'Archivo subido' : 'Subí el archivo' }}
                </p>

                <div class="mt-3 flex flex-wrap items-center gap-3">
                    @if ($this->archivo)
                        <x-filament::icon icon="heroicon-o-document-text" class="size-9 shrink-0 text-success-600 dark:text-success-400" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-bold text-gray-950 dark:text-white">{{ $this->archivo->getClientOriginalName() }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                @if ($revision !== null && $revision['error'] === null)
                                    {{ $revision['total'] }} {{ $revision['total'] === 1 ? 'fila' : 'filas' }} · revisado
                                @else
                                    Revisando…
                                @endif
                            </p>
                        </div>
                    @endif

                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-gray-700 shadow-xs ring-1 ring-gray-950/10 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10">
                        <x-filament::icon icon="heroicon-o-arrow-up-tray" class="size-4" />
                        <span>{{ $this->archivo ? 'Cambiar archivo' : 'Elegir el Excel' }}</span>
                        <input type="file" wire:model="archivo" accept=".xlsx,.xls,.csv" class="sr-only" />
                    </label>

                    <span wire:loading wire:target="archivo" class="text-sm text-gray-500 dark:text-gray-400">Subiendo y revisando…</span>
                </div>

                @error('archivo')
                    <p class="mt-2 text-sm font-medium text-danger-600 dark:text-danger-400">{{ $message }}</p>
                @enderror
            </section>
        </div>

        @if ($revision !== null && $revision['error'] !== null)
            <div class="rounded-xl bg-danger-50 p-4 text-sm font-medium text-danger-700 ring-1 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-300" role="alert">
                {{ $revision['error'] }}
            </div>
        @elseif ($revision !== null)
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-xl bg-white p-4 shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">En el archivo</p>
                    <p class="text-2xl font-extrabold text-gray-950 dark:text-white">{{ number_format($revision['productos_total']) }} <span class="text-sm font-semibold text-gray-500">{{ $revision['productos_total'] === 1 ? 'producto' : 'productos' }}</span></p>
                    @if ($revision['productos_total'] !== $revision['total'])
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ number_format($revision['total']) }} filas: los sabores van una por fila</p>
                    @endif
                </div>
                <div class="rounded-xl bg-white p-4 shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">Listos</p>
                    <p class="text-2xl font-extrabold text-success-700 dark:text-success-400">{{ number_format($revision['listas']) }}</p>
                </div>
                <div @class([
                    'rounded-xl bg-white p-4 shadow-xs dark:bg-gray-900',
                    'ring-2 ring-danger-300 dark:ring-danger-400/40' => $revision['con_error'] > 0,
                    'ring-1 ring-gray-950/5 dark:ring-white/10' => $revision['con_error'] === 0,
                ])>
                    <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">Con error</p>
                    <p @class(['text-2xl font-extrabold', 'text-danger-700 dark:text-danger-400' => $revision['con_error'] > 0, 'text-gray-950 dark:text-white' => $revision['con_error'] === 0])>{{ number_format($revision['con_error']) }}</p>
                </div>
                <div class="rounded-xl bg-white p-4 shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">Existencia inicial al kardex</p>
                    <p class="mt-1 text-lg font-extrabold text-gray-950 dark:text-white">
                        @if ($revision['con_error'] > 0)
                            <span class="text-sm font-semibold text-gray-500">Se calcula sin errores</span>
                        @else
                            {{ number_format($revision['con_existencia']) }} {{ $revision['con_existencia'] === 1 ? 'fila' : 'filas' }} · {{ \App\Support\Dinero::formatear($revision['valor']) }}
                            <span class="text-xs font-semibold text-gray-500">{{ str_contains($this->etiquetaDeCosto(), 'ISV') ? 'con ISV' : '' }}</span>
                        @endif
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="inline-flex overflow-hidden rounded-lg ring-1 ring-gray-300 dark:ring-white/10">
                    <button type="button" wire:click="$set('soloErrores', false)" @class([
                        'px-3 py-2 text-sm',
                        'bg-primary-50 font-bold text-primary-800 dark:bg-primary-400/10 dark:text-primary-200' => ! $this->soloErrores,
                        'bg-white text-gray-700 dark:bg-white/5 dark:text-gray-200' => $this->soloErrores,
                    ])>Todas · {{ number_format($revision['total']) }}</button>
                    <button type="button" wire:click="$set('soloErrores', true)" @class([
                        'border-s border-gray-300 px-3 py-2 text-sm dark:border-white/10',
                        'bg-primary-50 font-bold text-primary-800 dark:bg-primary-400/10 dark:text-primary-200' => $this->soloErrores,
                        'bg-white text-gray-700 dark:bg-white/5 dark:text-gray-200' => ! $this->soloErrores,
                    ])>Solo con error · {{ number_format($revision['con_error']) }}</button>
                </div>

                @if ($vista['ocultas'] > 0)
                    <span class="text-sm text-gray-500 dark:text-gray-400">Se ven las primeras {{ count($vista['filas']) }}; las otras {{ number_format($vista['ocultas']) }} también se revisaron.</span>
                @endif
            </div>

            <div class="overflow-x-auto rounded-xl bg-white shadow-xs ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10">
                <table class="w-full min-w-[980px] border-separate border-spacing-0 text-sm">
                    <thead>
                        <tr class="bg-gray-50 text-start text-xs font-bold text-gray-600 dark:bg-white/5 dark:text-gray-300">
                            <th scope="col" class="w-[4%] border-b border-gray-200 px-2.5 py-2.5 text-end dark:border-white/10">Fila</th>
                            <th scope="col" class="w-[10%] border-b border-gray-200 px-2.5 py-2.5 text-start dark:border-white/10">Código</th>
                            <th scope="col" class="w-[14%] border-b border-gray-200 px-2.5 py-2.5 text-start dark:border-white/10">Nombre</th>
                            <th scope="col" class="w-[12%] border-b border-gray-200 px-2.5 py-2.5 text-start dark:border-white/10">Categoría</th>
                            <th scope="col" class="w-[11%] border-b border-gray-200 px-2.5 py-2.5 text-start dark:border-white/10">Se vende por</th>
                            <th scope="col" class="w-[5%] border-b border-gray-200 px-2.5 py-2.5 text-start dark:border-white/10">ISV</th>
                            <th scope="col" class="w-[7%] border-b border-gray-200 px-2.5 py-2.5 text-end dark:border-white/10">{{ $this->etiquetaDeCosto() }}</th>
                            <th scope="col" class="w-[6%] border-b border-gray-200 px-2.5 py-2.5 text-end dark:border-white/10">Ganancia</th>
                            <th scope="col" class="w-[6%] border-b border-gray-200 px-2.5 py-2.5 text-end dark:border-white/10">Precio</th>
                            <th scope="col" class="w-[6%] border-b border-gray-200 px-2.5 py-2.5 text-end dark:border-white/10">Existencia</th>
                            <th scope="col" class="w-[17%] border-b border-gray-200 px-2.5 py-2.5 text-start dark:border-white/10">Revisión</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($vista['filas'] as $fila)
                            @php
                                $conError = $fila['errores'] !== [];
                                $base = 'border-b border-gray-100 px-2.5 py-2.5 align-middle dark:border-white/5'.($conError ? ' bg-danger-50/40 dark:bg-danger-400/5' : '');
                                $ver = $fila['ver'];
                            @endphp
                            <tr wire:key="fila-{{ $fila['fila'] }}">
                                <th scope="row" class="{{ $base }} text-end font-normal tabular-nums text-gray-500">{{ $fila['fila'] }}</th>
                                <td class="{{ $base }} {{ $celda($fila, 'codigo') }} font-mono text-xs">
                                    {!! $ver['codigo'] !== '' ? e($ver['codigo']) : '<span class="text-gray-400">sin código</span>' !!}
                                </td>
                                <td class="{{ $base }} {{ $celda($fila, 'nombre') }} {{ $celda($fila, 'sabor') }}">
                                    <span class="block font-semibold text-gray-950 dark:text-white">{{ $ver['nombre'] }}</span>
                                    @if (($ver['sabor'] ?? '') !== '')
                                        <span class="block text-xs text-gray-600 dark:text-gray-400">Sabor u olor: {{ $ver['sabor'] }}</span>
                                    @endif
                                </td>
                                <td class="{{ $base }} {{ $celda($fila, 'categoria') }}">{{ $ver['categoria'] }}</td>
                                <td class="{{ $base }} {{ $celda($fila, 'se_vende_por') }} {{ $celda($fila, 'combo') }} {{ $celda($fila, 'presentacion') }} {{ $celda($fila, 'trae') }} {{ $celda($fila, 'codigo_presentacion') }} {{ $celda($fila, 'precio_presentacion') }} {{ $celda($fila, 'ganancia_presentacion') }} {{ $celda($fila, 'se_vende_presentacion') }} {{ $celda($fila, 'se_compra_por') }}">
                                    <span class="block">{{ $ver['se_vende_por'] !== '' ? $ver['se_vende_por'] : '—' }}</span>
                                    @if (($ver['combo'] ?? '') !== '')
                                        <span @class(['block text-xs', 'text-gray-600 dark:text-gray-400' => ! in_array('combo', $fila['mal'], true)])>{{ $ver['combo'] }}</span>
                                    @endif
                                    @if ($ver['presentacion'] !== '' || $ver['trae'] !== '')
                                        <span class="block text-xs">{{ $ver['presentacion'] !== '' ? $ver['presentacion'] : '—' }}{{ $ver['presentacion'] !== '' && ! str_contains($ver['presentacion'], ' de ') && $ver['trae'] !== '' ? ' de '.$ver['trae'] : '' }}</span>
                                        @if ($ver['precio_presentacion'] !== '')
                                            <span @class(['block text-xs tabular-nums', 'font-semibold text-primary-700 dark:text-primary-400' => in_array('precio_presentacion', $fila['calculado'], true), 'text-gray-500' => ! in_array('precio_presentacion', $fila['calculado'], true)])>L {{ $ver['precio_presentacion'] }}{{ ($ver['ganancia_presentacion'] ?? '') !== '' ? ' · '.$ver['ganancia_presentacion'] : '' }}</span>
                                        @endif
                                        @if ($ver['codigo_presentacion'] !== '')
                                            <span class="block font-mono text-xs text-gray-500">{{ $ver['codigo_presentacion'] }}</span>
                                        @endif
                                        @if (($ver['se_vende_presentacion'] ?? '') === 'solo se compra')
                                            <span class="block text-xs font-semibold text-gray-600 dark:text-gray-300">Solo se compra</span>
                                        @endif
                                        @if (($ver['se_compra_por'] ?? '') !== '')
                                            <span class="block text-xs text-gray-500">{{ $ver['se_compra_por'] }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="{{ $base }} {{ $celda($fila, 'isv') }}">{{ $ver['isv'] !== '' ? $ver['isv'] : '15 %' }}</td>
                                <td @class([$base, $celda($fila, 'costo'), $celda($fila, 'costo_presentacion'), 'text-end tabular-nums', 'font-bold text-primary-700 dark:text-primary-400' => in_array('costo', $fila['calculado'], true)])>{{ $ver['costo'] !== '' ? $ver['costo'] : ($conError && in_array('costo', $fila['mal'], true) ? 'vacío' : '—') }}</td>
                                <td class="{{ $base }} {{ $celda($fila, 'ganancia') }} text-end tabular-nums">{{ $ver['ganancia'] !== '' ? $ver['ganancia'] : '—' }}</td>
                                <td @class([$base, $celda($fila, 'precio'), 'text-end tabular-nums', 'font-bold text-primary-700 dark:text-primary-400' => in_array('precio', $fila['calculado'], true)])>{{ $ver['precio'] !== '' ? $ver['precio'] : '—' }}</td>
                                <td class="{{ $base }} {{ $celda($fila, 'existencia') }} text-end tabular-nums">{{ $ver['existencia'] !== '' ? $ver['existencia'] : '—' }}</td>
                                <td class="{{ $base }}">
                                    @if ($conError)
                                        <span class="inline-flex items-center gap-1 rounded-full bg-danger-50 px-2 py-0.5 text-xs font-bold text-danger-700 ring-1 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-300">✗ Error</span>
                                        @foreach ($fila['errores'] as $error)
                                            <span class="mt-1 block text-xs leading-snug text-gray-700 dark:text-gray-300">{{ $error }}</span>
                                        @endforeach
                                    @else
                                        <span class="inline-flex items-center gap-1 rounded-full bg-success-50 px-2 py-0.5 text-xs font-bold text-success-700 ring-1 ring-success-600/20 dark:bg-success-400/10 dark:text-success-300">✓ Lista</span>
                                    @endif
                                    {{-- Con pérdida o más caro que sueltas (14-dic-2026): se importa igual. --}}
                                    @foreach ($fila['avisos'] as $aviso)
                                        <span class="mt-1 block text-xs font-semibold leading-snug text-warning-700 dark:text-warning-400">⚠ {{ $aviso }}</span>
                                    @endforeach
                                    @foreach ($fila['notas'] as $nota)
                                        <span class="mt-1 block text-xs leading-snug text-gray-500 dark:text-gray-400">{{ $nota }}</span>
                                    @endforeach
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="px-3 py-8 text-center text-sm text-gray-500">Ninguna fila con error.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-x-5 gap-y-3 rounded-xl bg-gray-950 px-5 py-4 text-sm text-gray-200 dark:bg-white/5">
                @if ($revision['con_error'] > 0)
                    <p class="min-w-0 flex-1 leading-relaxed">
                        <strong class="text-danger-300">{{ $revision['con_error'] === 1 ? 'Hay 1 fila con error.' : 'Hay '.number_format($revision['con_error']).' filas con error.' }}</strong>
                        Corregilas en el Excel y volvé a subirlo: no entra nada hasta que todo esté bien.
                    </p>
                @else
                    <p class="min-w-0 flex-1 leading-relaxed">
                        <strong class="text-success-300">Todo listo.</strong>
                        Entran {{ number_format($revision['productos_total']) }} {{ $revision['productos_total'] === 1 ? 'producto' : 'productos' }}{{ $revision['con_existencia'] > 0 ? ' y su existencia, en una entrada «CARGA INICIAL»' : '' }}.
                        @if ($revision['con_aviso'] > 0)
                            <span class="text-warning-300">⚠ {{ $revision['con_aviso'] === 1 ? '1 fila tiene' : number_format($revision['con_aviso']).' filas tienen' }} aviso de precio: entran igual, revisalas.</span>
                        @endif
                    </p>
                @endif

                <div class="flex flex-wrap gap-2">
                    @if ($revision['con_error'] > 0)
                        <button type="button" wire:click="bajarErrores" class="rounded-lg px-4 py-2.5 text-sm font-semibold text-gray-100 ring-1 ring-gray-500 hover:bg-white/5">
                            Bajar el Excel con los errores
                        </button>
                    @endif
                    <button
                        type="button"
                        wire:click="importar"
                        wire:loading.attr="disabled"
                        wire:target="importar"
                        wire:confirm="¿Importar {{ number_format($revision['productos_total']) }} productos? Se crean todos juntos o ninguno."
                        @disabled($revision['con_error'] > 0)
                        class="rounded-lg bg-primary-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-primary-500 disabled:cursor-not-allowed disabled:bg-gray-600 disabled:text-gray-300"
                    >
                        <span wire:loading.remove wire:target="importar">Importar {{ number_format($revision['productos_total']) }} {{ $revision['productos_total'] === 1 ? 'producto' : 'productos' }}</span>
                        <span wire:loading wire:target="importar">Importando…</span>
                    </button>
                </div>
            </div>

            <p class="text-sm leading-relaxed text-gray-600 dark:text-gray-400">
                Al importar, cada producto se crea con su presentación y su existencia entra al kardex en una entrada
                <strong>«CARGA INICIAL»</strong> al costo de la fila (se guarda sin ISV, igual que en las entradas): si algo salió mal, se anula entera.
                Si el precio viene vacío se calcula con la ganancia y se cierra al lempira; los calculados se ven en color.
                Un código de 12 dígitos se completa a 13 con un 0 adelante.
            </p>
        @endif
    </div>
</x-filament-panels::page>
