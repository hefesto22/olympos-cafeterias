{{--
    SISTEMA → TIPO DE NEGOCIO

    Una tarjeta por negocio de config/pos.php. La que está en uso va marcada
    y sin botón; las demás se eligen con una confirmación. Todo pasa por
    CambiarNegocioService, igual que `php artisan pos:instalar`.
--}}
<x-filament-panels::page>

    <div class="grid gap-6 md:grid-cols-2">
        @foreach ($this->negocios() as $negocio)
            <div @class([
                'flex flex-col rounded-xl bg-white p-6 shadow-sm ring-1 dark:bg-gray-900',
                'ring-2 ring-primary-500 dark:ring-primary-400' => $negocio['en_uso'],
                'ring-gray-950/5 dark:ring-white/10' => ! $negocio['en_uso'],
            ])>

                {{-- ── Encabezado ─────────────────────────────────────── --}}
                <div class="flex items-start gap-4">
                    <div @class([
                        'flex h-12 w-12 shrink-0 items-center justify-center rounded-xl',
                        'bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400' => $negocio['en_uso'],
                        'bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-400' => ! $negocio['en_uso'],
                    ])>
                        <x-filament::icon :icon="$negocio['icono']" class="h-7 w-7" />
                    </div>

                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $negocio['nombre'] }}</h2>

                            @if ($negocio['en_uso'])
                                <x-filament::badge color="primary" icon="heroicon-m-check-circle">En uso</x-filament::badge>
                            @endif
                        </div>

                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $negocio['descripcion'] }}</p>
                    </div>
                </div>

                {{-- ── Cómo cobra la caja ─────────────────────────────── --}}
                <div class="mt-5 rounded-lg bg-gray-50 px-4 py-3 dark:bg-white/5">
                    <p class="text-xs font-medium text-gray-400">Caja</p>
                    <p class="mt-0.5 text-sm font-medium text-gray-950 dark:text-white">{{ $negocio['caja'] }}</p>
                </div>

                {{-- ── Qué trae ───────────────────────────────────────── --}}
                <ul class="mt-4 space-y-2 text-sm">
                    @foreach ($negocio['rasgos'] as $rasgo)
                        <li class="flex items-center gap-2.5">
                            @if ($rasgo['encendido'])
                                <x-filament::icon icon="heroicon-m-check-circle" class="h-5 w-5 shrink-0 text-success-500" />
                                <span class="text-gray-700 dark:text-gray-200">{{ $rasgo['etiqueta'] }}</span>
                            @else
                                <x-filament::icon icon="heroicon-m-minus-circle" class="h-5 w-5 shrink-0 text-gray-300 dark:text-gray-600" />
                                <span class="text-gray-400 line-through decoration-gray-300 dark:text-gray-500 dark:decoration-gray-600">{{ $rasgo['etiqueta'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>

                {{-- ── Acción ─────────────────────────────────────────── --}}
                <div class="mt-6 flex flex-1 items-end">
                    @if ($negocio['en_uso'])
                        <p class="text-sm text-gray-500 dark:text-gray-400">Esta es la configuración actual de la instalación.</p>
                    @else
                        {{ ($this->usarAction)(['negocio' => $negocio['clave']]) }}
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    <x-filament::section icon="heroicon-o-information-circle" compact>
        <x-slot name="heading">Qué pasa al cambiar</x-slot>

        <ul class="list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
            <li>El menú del panel muestra u oculta Inventario, Gastos y Extras según el negocio.</li>
            <li>Se siembran las categorías, unidades y tipos de producto del negocio. Lo que ya existe no se duplica ni se borra.</li>
            <li>Los valores de cada tienda (forma de cobrar, vitrina, factura a pedido) se pueden seguir ajustando en Configuración → Tiendas.</li>
            <li>Mejor hacerlo con las cajas cerradas: la pantalla de venta cambia de forma en la próxima recarga.</li>
        </ul>
    </x-filament::section>
</x-filament-panels::page>
