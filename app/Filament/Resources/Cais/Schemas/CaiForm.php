<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cais\Schemas;

use App\Models\Cai;
use App\Models\Tienda;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Formulario del CAI.
 *
 * Todo lo de acá se COPIA de la resolución del SAR. El formulario valida el
 * formato para que un dedazo no llegue al papel —un CAI mal transcrito
 * invalida cada factura que se imprima con él— pero no completa nada solo:
 * inventarle un rango a un documento fiscal no es una comodidad, es un
 * problema.
 *
 * 5-dic-2026, rediseño ("más estético, funcional y rápido; que se puedan
 * facturas y notas de crédito"):
 *   · Arriba se elige el documento con dos botones grandes. El código del
 *     tipo sale solo, del Acuerdo 481-2017 del SAR: factura 01, nota de
 *     crédito 07. Antes se escribía a mano y una nota de crédito con «01»
 *     chocaba con la numeración de las facturas.
 *   · Con una sola tienda no se pregunta la tienda.
 *   · El CAI se escribe con los guiones puestos solos y en mayúsculas.
 *   · Debajo de la numeración se ve cómo va a quedar el primer y el último
 *     número, y cuántos documentos autoriza: el error se ve antes de guardar.
 */
class CaiForm
{
    /**
     * Código del tipo de documento según el Acuerdo 481-2017 del SAR
     * (art. 10: factura «01»; art. 25: nota de crédito «07»).
     *
     * @var array<string, string>
     */
    public const TIPO_POR_USO = [
        'factura'      => '01',
        'nota_credito' => '07',
    ];

    /** @var array<string, string> */
    public const USOS = [
        'factura'      => 'Factura',
        'nota_credito' => 'Nota de crédito',
    ];

    public static function configure(Schema $schema): Schema
    {
        // Una sola columna: en dos, el modal partía cada sección a la mitad y
        // el número de documento no cabía.
        return $schema->columns(1)->components([
            // Sin tarjeta: dos botones y un interruptor no necesitan marco.
            Grid::make(['default' => 1, 'md' => 3])
                ->schema([
                    /*
                     * El SAR autoriza un CAI por TIPO de documento (4-dic-2026):
                     * las notas de crédito de las devoluciones salen de su propio
                     * rango, no del de las facturas.
                     */
                    ToggleButtons::make('uso')
                        ->label('Documento')
                        ->options(self::USOS)
                        ->icons([
                            'factura'      => 'heroicon-o-receipt-percent',
                            'nota_credito' => 'heroicon-o-arrow-uturn-left',
                        ])
                        ->colors(['factura' => 'primary', 'nota_credito' => 'warning'])
                        ->inline()
                        ->default('factura')
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set, mixed $state): void {
                            $set('tipo_documento', self::TIPO_POR_USO[is_string($state) ? $state : 'factura'] ?? '01');
                        })
                        ->columnSpan(['default' => 1, 'md' => 2]),

                    Toggle::make('activo')
                        ->label('Activo')
                        ->default(true)
                        ->onColor('success')
                        ->inline(false)
                        // Lo hace cumplir un índice único parcial en la base:
                        // dos CAI activos serían dos series corriendo a la vez
                        // y números repetidos ante el SAR.
                        ->hintIcon('heroicon-o-information-circle', tooltip: 'Uno activo por tipo de documento. Los vencidos se guardan apagados para poder reimprimir.'),

                    Select::make('tienda_id')
                        ->label('Tienda')
                        ->options(fn (): array => Tienda::query()->orderBy('nombre')->pluck('nombre', 'id')->all())
                        ->default(fn (): ?int => Tienda::query()->count() === 1 ? (int) Tienda::query()->value('id') : null)
                        ->required()
                        ->searchable()
                        // Con una sola tienda no hay nada que elegir; el valor
                        // viaja igual.
                        ->hidden(fn (): bool => Tienda::query()->count() <= 1)
                        ->dehydratedWhenHidden()
                        ->hintIcon('heroicon-o-information-circle', tooltip: 'Cada sucursal tiene su propio CAI y su propio punto de emisión.')
                        ->columnSpanFull(),
                ]),

            Section::make('Autorización del SAR')
                ->icon('heroicon-o-document-check')
                ->description('Copiala tal cual está en la resolución.')
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextInput::make('codigo')
                        ->label('CAI')
                        ->required()
                        ->maxLength(37)
                        ->placeholder('A1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-01')
                        // Los guiones se ponen solos y se guarda en mayúsculas:
                        // se escribe de corrido, como viene en el papel.
                        ->mask('******-******-******-******-******-**')
                        ->extraInputAttributes(['class' => 'font-mono uppercase tracking-wider'])
                        ->dehydrateStateUsing(fn (?string $state): ?string => $state === null ? null : mb_strtoupper(trim($state)))
                        ->rules(['regex:/^[A-Fa-f0-9]{6}-[A-Fa-f0-9]{6}-[A-Fa-f0-9]{6}-[A-Fa-f0-9]{6}-[A-Fa-f0-9]{6}-[A-Fa-f0-9]{2}$/'])
                        ->validationMessages([
                            'regex' => 'Revisá el CAI: son 32 caracteres (0-9 y A-F) en grupos de 6: XXXXXX-XXXXXX-XXXXXX-XXXXXX-XXXXXX-XX.',
                        ])
                        ->columnSpan(['default' => 1, 'md' => 2]),

                    DatePicker::make('fecha_limite_emision')
                        ->label('Fecha límite de emisión')
                        ->required()
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->live()
                        ->hint(fn (Get $get): ?string => self::venceEn($get('fecha_limite_emision')))
                        ->hintColor(fn (Get $get): string => self::diasParaVencer($get('fecha_limite_emision')) < 30 ? 'danger' : 'gray'),
                ]),

            Section::make('Numeración')
                ->icon('heroicon-o-hashtag')
                ->columns(['default' => 2, 'md' => 3])
                ->schema([
                    TextInput::make('establecimiento')
                        ->label('Establecimiento')
                        ->required()
                        ->length(3)
                        ->mask('999')
                        ->placeholder('000')
                        ->rules(['regex:/^[0-9]{3}$/'])
                        ->extraInputAttributes(['class' => 'font-mono'])
                        ->live(onBlur: true),

                    TextInput::make('punto_emision')
                        ->label('Punto de emisión')
                        ->required()
                        ->length(3)
                        ->mask('999')
                        ->placeholder('001')
                        ->rules(['regex:/^[0-9]{3}$/'])
                        ->extraInputAttributes(['class' => 'font-mono'])
                        ->hintIcon('heroicon-o-information-circle', tooltip: 'La caja. Dos cajas del mismo local llevan puntos distintos.')
                        ->live(onBlur: true),

                    // El tipo sale del documento elegido arriba: no se escribe.
                    Hidden::make('tipo_documento')
                        ->default('01'),
                    Text::make(fn (Get $get): HtmlString => self::tipoEnTexto($get)),

                    Grid::make(['default' => 3])
                        ->columnSpanFull()
                        ->schema([
                            TextInput::make('rango_desde')
                                ->label('Desde')
                                ->numeric()
                                ->required()
                                ->minValue(1)
                                ->default(1)
                                ->live(onBlur: true),

                            TextInput::make('rango_hasta')
                                ->label('Hasta')
                                ->numeric()
                                ->required()
                                ->minValue(1)
                                ->gte('rango_desde')
                                ->live(onBlur: true),

                            TextInput::make('ultimo_emitido')
                                ->label('Último emitido')
                                ->numeric()
                                ->required()
                                ->minValue(0)
                                ->default(0)
                                ->hintIcon('heroicon-o-information-circle', tooltip: '0 si el CAI está sin estrenar. Solo se toca al migrar desde otro sistema.')
                                ->live(onBlur: true),
                        ]),

                    Text::make(fn (Get $get): HtmlString => self::vistaPrevia($get))
                        ->columnSpanFull(),
                ]),
        ]);
    }

    /**
     * «01 · Factura»: el código del tipo, a la vista y sin poder tocarlo.
     */
    private static function tipoEnTexto(Get $get): HtmlString
    {
        $uso = is_string($get('uso')) ? $get('uso') : 'factura';
        $tipo = is_string($get('tipo_documento')) && $get('tipo_documento') !== '' ? $get('tipo_documento') : (self::TIPO_POR_USO[$uso] ?? '01');

        return new HtmlString(
            '<span class="block text-sm font-medium text-gray-950 dark:text-white">Tipo de documento</span>'
            .'<span class="mt-2 inline-flex items-center gap-2 rounded-lg bg-gray-100 px-3 py-2 text-sm dark:bg-white/5">'
            .'<span class="font-mono font-semibold">'.e($tipo).'</span>'
            .'<span class="text-gray-500 dark:text-gray-400">'.e(self::USOS[$uso] ?? 'Factura').'</span>'
            .'</span>'
        );
    }

    /**
     * El primer y el último número que va a imprimir este CAI, y cuántos
     * autoriza. Se ve mientras se escribe: un rango mal copiado salta aquí y
     * no en el SAR.
     */
    private static function vistaPrevia(Get $get): HtmlString
    {
        $establecimiento = self::segmento($get('establecimiento'), 3, '000');
        $punto = self::segmento($get('punto_emision'), 3, '001');
        $uso = is_string($get('uso')) ? $get('uso') : 'factura';
        $tipo = is_string($get('tipo_documento')) && $get('tipo_documento') !== '' ? $get('tipo_documento') : (self::TIPO_POR_USO[$uso] ?? '01');
        $desde = is_numeric($get('rango_desde')) ? max(1, (int) $get('rango_desde')) : 1;
        $hasta = is_numeric($get('rango_hasta')) ? (int) $get('rango_hasta') : null;
        $ultimo = is_numeric($get('ultimo_emitido')) ? (int) $get('ultimo_emitido') : 0;

        $numero = static fn (int $correlativo): string => sprintf('%s-%s-%s-%08d', $establecimiento, $punto, $tipo, $correlativo);

        if ($hasta === null || $hasta < $desde) {
            return new HtmlString(
                '<div class="w-full rounded-xl border border-dashed border-gray-300 px-4 py-3 text-sm text-gray-500 dark:border-white/15 dark:text-gray-400">'
                .'Escribí el rango y acá se ve cómo quedan los números.</div>'
            );
        }

        $autoriza = $hasta - $desde + 1;
        $siguiente = max($desde, $ultimo + 1);
        $quedan = max(0, $hasta - $siguiente + 1);

        return new HtmlString(
            '<div class="grid w-full gap-3 rounded-xl bg-gray-50 px-4 py-3 ring-1 ring-gray-950/5 sm:grid-cols-3 dark:bg-white/5 dark:ring-white/10">'
            .self::dato('Primero', $numero($desde), true)
            .self::dato('Último', $numero($hasta), true)
            .self::dato('Próximo a emitir', $quedan > 0 ? $numero($siguiente) : 'Agotado', $quedan > 0)
            .'<div class="text-xs text-gray-500 sm:col-span-3 dark:text-gray-400">Autoriza '.e(number_format($autoriza)).' '.($autoriza === 1 ? 'documento' : 'documentos')
            .' · quedan '.e(number_format($quedan)).'.</div>'
            .'</div>'
        );
    }

    private static function dato(string $etiqueta, string $valor, bool $mono = false): string
    {
        return '<div class="min-w-0"><div class="text-xs text-gray-500 dark:text-gray-400">'.e($etiqueta).'</div>'
            .'<div class="truncate text-sm font-semibold text-gray-950 dark:text-white'.($mono ? ' font-mono' : '').'">'.e($valor).'</div></div>';
    }

    private static function segmento(mixed $valor, int $largo, string $porDefecto): string
    {
        $texto = is_scalar($valor) ? preg_replace('/\D/', '', (string) $valor) ?? '' : '';

        return $texto === '' ? $porDefecto : str_pad(substr($texto, 0, $largo), $largo, '0', STR_PAD_LEFT);
    }

    private static function diasParaVencer(mixed $fecha): int
    {
        if (! is_string($fecha) || $fecha === '') {
            return PHP_INT_MAX;
        }

        return (int) Carbon::today()->diffInDays(Carbon::parse($fecha)->startOfDay(), false);
    }

    /**
     * «Vence en 180 días», «Vence hoy», «Ya venció».
     */
    private static function venceEn(mixed $fecha): ?string
    {
        if (! is_string($fecha) || $fecha === '') {
            return null;
        }

        $dias = self::diasParaVencer($fecha);

        return match (true) {
            $dias < 0   => 'Ya venció',
            $dias === 0 => 'Vence hoy',
            $dias === 1 => 'Vence mañana',
            default     => 'Vence en '.$dias.' días',
        };
    }

    /**
     * Resumen legible del estado de un CAI, para el listado y los avisos.
     */
    public static function estado(Cai $cai): string
    {
        if ($cai->estaVencido()) {
            return 'Vencido el '.$cai->fecha_limite_emision->format('d/m/Y');
        }

        if ($cai->estaAgotado()) {
            return 'Agotado — no quedan números';
        }

        return $cai->disponibles().' disponibles · vence en '.$cai->diasParaVencer().' días';
    }
}
