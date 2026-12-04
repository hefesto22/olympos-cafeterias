<x-filament-panels::page>
    @php($vitrinas = $this->getVitrinas())
    @php($catalogo = \App\Support\Negocio::actual()->texto('catalogo'))

    @forelse($vitrinas as $vitrina)
        <x-filament::section>
            <x-slot name="heading">{{ $vitrina['tienda']->nombre }}</x-slot>
            <x-slot name="description">
                Este es el enlace que la clienta abre desde WhatsApp. Es estable:
                si cambia, los adhesivos ya impresos quedan muertos.
            </x-slot>

            <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                <div class="mx-auto w-56 shrink-0 rounded-xl bg-white p-3 sm:mx-0">
                    {!! $vitrina['qr'] !!}
                </div>

                <div class="min-w-0 flex-1 space-y-4">
                    <div>
                        <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Enlace público</p>
                        <a href="{{ $vitrina['url'] }}" target="_blank" rel="noopener"
                           class="break-all text-primary-600 hover:underline dark:text-primary-400">
                            {{ $vitrina['url'] }}
                        </a>
                    </div>

                    <div class="flex flex-wrap gap-3">
                        <x-filament::button
                            tag="a"
                            href="{{ route('catalogo.qr', $vitrina['tienda']) }}"
                            target="_blank"
                            icon="heroicon-o-printer">
                            Imprimir QR
                        </x-filament::button>

                        <x-filament::button
                            tag="a"
                            href="{{ $vitrina['url'] }}"
                            target="_blank"
                            color="gray"
                            icon="heroicon-o-arrow-top-right-on-square">
                            Ver el {{ $catalogo }}
                        </x-filament::button>
                    </div>

                    @unless($vitrina['tienda']->indexable)
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            El {{ $catalogo }} está <strong>fuera de los buscadores</strong>. Solo lo ve
                            quien tenga el enlace o escanee el QR.
                        </p>
                    @endunless

                    @unless($vitrina['tienda']->whatsapp)
                        <p class="text-sm text-warning-600 dark:text-warning-400">
                            Sin número de WhatsApp configurado: el {{ $catalogo }} se ve, pero la clienta
                            no puede enviar su pedido.
                        </p>
                    @endunless
                </div>
            </div>
        </x-filament::section>
    @empty
        <x-filament::section>
            <p class="text-gray-500 dark:text-gray-400">
                Ninguna tienda tiene la vitrina encendida todavía.
            </p>
        </x-filament::section>
    @endforelse
</x-filament-panels::page>
