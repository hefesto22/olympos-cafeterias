<?php

declare(strict_types=1);

namespace App\Filament\Resources\Existencias;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Filament\Resources\Kardex\KardexResource;
use App\Filament\Resources\Productos\Actions\ActualizarPreciosAction;
use App\Models\Existencia;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Inventario\AjustarExistenciaService;
use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\EnPresentaciones;
use App\Support\Negocio;
use App\Support\Permisos;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use WeakMap;

/**
 * Lo que hay en el estante, por producto (13-oct-2026).
 *
 * SOLO LECTURA más una acción: ajustar a lo contado, con motivo. La existencia
 * no se edita a mano nunca — el número sale del kardex (§8.3 #5), y cambiarlo
 * sin movimiento es exactamente cómo deja de cuadrar.
 *
 * Muestra precio, costo, margen y valor: por eso es de la dueña y no de la
 * cajera (§9.E7). 13-oct-2026: Mauricio pidió ver el precio de venta junto al
 * costo ("el costo es importante, dejémoslo").
 */
class ExistenciaResource extends Resource
{
    protected static ?string $model = Existencia::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $modelLabel = 'Existencia';

    protected static ?string $pluralModelLabel = 'Existencias';

    protected static ?int $navigationSort = 2;

    /** @var WeakMap<Existencia, Collection<int, Existencia>>|null */
    private static ?WeakMap $sabores = null;

    /** Motivos de ajuste: lo que la dueña va a querer filtrar el día que algo no cuadre. */
    public const MOTIVOS = [
        'Conteo físico' => 'Conteo físico',
        'Merma'         => 'Merma (se dañó, se venció)',
        'Robo'          => 'Robo o faltante',
        'Consumo'       => 'Consumo de la tienda',
        'Corrección'    => 'Corrección de una carga anterior',
    ];

    public static function shouldRegisterNavigation(): bool
    {
        return Negocio::actual()->usa('inventario');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Inventario';
    }

    public static function getNavigationLabel(): string
    {
        return 'Existencias';
    }

    /**
     * Cuántas hay que revisar, en la barra lateral: es lo primero que la dueña
     * tiene que ver en la mañana.
     */
    public static function getNavigationBadge(): ?string
    {
        if (! Negocio::actual()->usa('inventario')) {
            return null;
        }

        // Lo que hay que mirar: vendido sin existencia, agotado o debajo del
        // mínimo (3-dic-2026). Los tres scopes no se pisan: no cuenta doble.
        $atencion = Existencia::query()->porRevisar()->count()
            + Existencia::query()->agotadas()->count()
            + Existencia::query()->porAgotarse()->count();

        return $atencion > 0 ? (string) $atencion : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'variante:id,producto_id,variante_base_id,nombre_variante,sku,precio_venta,tasa_isv,ganancia,existencia_minima,activo,se_vende',
            'variante.producto:id,nombre,unidad_id,categoria_id,ganancia',
            'variante.producto.unidad:id,nombre,abreviatura,permite_fraccion',
            // El fardo no tiene fila propia: vive en la de la unidad (§8.2).
            // Con su ganancia: el precio sugerido también lo propone (5-dic-2026).
            'variante.presentaciones:id,producto_id,variante_base_id,nombre_variante,factor_base,precio_venta,tasa_isv,ganancia,activo,se_vende',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('variante.producto.nombre')
                    ->label('Producto')
                    ->searchable()
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (Existencia $record): ?string => self::detalleDeVariante($record)),
                // 14-dic-2026: "debe de manejarse según qué presentaciones
                // tenga": «24 cajas · 2 unidades» y debajo el total.
                TextColumn::make('cantidad')
                    ->label('Hay')
                    ->alignEnd()
                    ->sortable()
                    ->html()
                    ->tooltip(fn (Existencia $record): ?string => match (true) {
                        $record->revisar           => 'Se vendió sin existencia. Contá y ajustá, o registrá la entrada que falta.',
                        $record->estaPorAgotarse() => 'Bajó del mínimo: es hora de pedir.',
                        default                    => null,
                    })
                    ->formatStateUsing(fn (Existencia $record): HtmlString => self::hay($record)),
                TextColumn::make('variante.existencia_minima')
                    ->label('Mínimo')
                    ->alignEnd()
                    ->color('gray')
                    ->placeholder('—')
                    ->tooltip('Debajo de esto, el escritorio avisa que hay que pedir.')
                    ->formatStateUsing(fn (mixed $state): string => Cantidad::formatear($state)),
                // El de cada presentación que se vende, como en Productos.
                TextColumn::make('precios')
                    ->label('Precio de venta')
                    ->alignEnd()
                    ->state(fn (Existencia $record): HtmlString => self::precios($record))
                    ->html()
                    ->description(fn (Existencia $record): ?string => self::textoDePrecio($record)),
                // 10-dic-2026: se escribe con ISV y se guarda sin él; acá se
                // ve lo guardado, y el nombre lo dice.
                TextColumn::make('costo_promedio')
                    ->label(fn (): string => Negocio::actual()->costoConIsv() ? 'Costo sin ISV' : 'Costo')
                    ->alignEnd()
                    ->color('gray')
                    ->tooltip(fn (): string => Negocio::actual()->costoConIsv()
                        ? 'Promedio de lo que se pagó en las entradas, sin el ISV: el margen se mide contra el precio sin ISV. Se recalcula con cada entrada.'
                        : 'Promedio de lo que se pagó en las entradas. Se recalcula con cada entrada.')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatearCosto($state)),
                TextColumn::make('valor')
                    ->label(fn (): string => Negocio::actual()->costoConIsv() ? 'Valor sin ISV' : 'Valor al costo')
                    ->alignEnd()
                    ->sortable()
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                    ->summarize(
                        Sum::make()
                            ->label('Inventario listado')
                            ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state ?? 0))
                    ),
            ])
            ->defaultSort('valor', 'desc')
            ->filters([
                Filter::make('por_revisar')
                    ->label('Solo lo que hay que revisar')
                    ->query(fn (Builder $query): Builder => $query->where(
                        fn (Builder $q) => $q->where('revisar', true)->orWhere('cantidad', '<', 0)
                    )),
                Filter::make('agotados')
                    ->label('Agotados')
                    ->query(fn (Builder $query): Builder => $query->whereIn('existencias.id', Existencia::query()->agotadas()->select('id'))),
                Filter::make('por_agotarse')
                    ->label('Por agotarse (debajo del mínimo)')
                    ->query(fn (Builder $query): Builder => $query->whereIn('existencias.id', Existencia::query()->porAgotarse()->select('id'))),
                Filter::make('debajo_del_sugerido')
                    ->label('Precio debajo del sugerido')
                    ->query(fn (Builder $query): Builder => $query->whereIn('existencias.id', self::debajoDelSugerido())),
                // 14-dic-2026: peor que debajo del sugerido, el precio ni
                // siquiera cubre lo que costó.
                Filter::make('con_perdida')
                    ->label('Se vende con pérdida')
                    ->query(fn (Builder $query): Builder => $query->whereIn('existencias.id', Existencia::query()->conPerdida()->select('existencias.id'))),
            ])
            ->recordActions([
                Action::make('ajustar')
                    ->label('Ajustar')
                    ->icon('heroicon-o-scale')
                    ->color('warning')
                    ->visible(fn (): bool => Auth::user()?->can(Permisos::ajustarExistencia()) === true)
                    ->modalHeading(fn (Existencia $record): string => 'Ajustar «'.$record->variante->producto->nombre.'»')
                    ->modalDescription(fn (Existencia $record): string => self::sabores($record)->count() > 1
                        ? 'Escribí lo que contaste de cada uno. Si todos tienen lo mismo, escribilo una vez en «Igual para todos». La diferencia queda en el kardex con tu usuario y el motivo.'
                        : 'Escribí lo que contaste en el estante, por presentación. El total sale solo; la diferencia queda en el kardex con tu usuario y el motivo.')
                    ->modalWidth(fn (Existencia $record): string => self::sabores($record)->count() > 1 ? '3xl' : '2xl')
                    ->fillForm(fn (Existencia $record): array => self::sabores($record)->count() > 1
                        ? self::conteoDeSabores($record)
                        : self::conteoActual($record))
                    ->schema(fn (Existencia $record): array => [
                        ...(self::sabores($record)->count() > 1
                            ? [
                                ...self::filasDeSabores($record),
                                Text::make(fn (Get $get): HtmlString => self::resumenDeSabores($record, $get))->extraAttributes(['class' => 'block w-full']),
                            ]
                            : [
                                Grid::make(['default' => 2, 'md' => min(4, count(self::presentacionesDe($record)) + 1)])
                                    ->schema(self::camposDeConteo($record)),
                                Text::make(fn (Get $get): HtmlString => self::resumenDeConteo($record, $get))->extraAttributes(['class' => 'block w-full']),
                            ]),
                        Select::make('motivo')
                            ->label('Motivo')
                            ->options(self::MOTIVOS)
                            ->required()
                            ->native(false),
                        Textarea::make('detalle')
                            ->label('Detalle')
                            ->rows(2)
                            ->maxLength(500)
                            ->placeholder('Opcional: qué pasó'),
                    ])
                    ->action(function (Existencia $record, array $data): void {
                        /** @var User $usuario */
                        $usuario = Auth::user();
                        $detalle = trim((string) ($data['detalle'] ?? ''));
                        $motivo = (string) $data['motivo'].($detalle === '' ? '' : ': '.$detalle);
                        $contadas = self::contadas($record, $data);

                        if ($contadas === null) {
                            Notification::make()->title('Revisá los números: van sin letras ni signo menos.')->danger()->send();

                            return;
                        }

                        try {
                            $ajustadas = DB::transaction(function () use ($contadas, $usuario, $motivo): int {
                                $ajustadas = 0;

                                foreach ($contadas as [$existencia, $contada]) {
                                    $movimiento = app(AjustarExistenciaService::class)->ajustar(
                                        $existencia->tienda,
                                        $existencia->variante,
                                        $contada,
                                        $usuario,
                                        $motivo,
                                    );

                                    $ajustadas += $movimiento === null ? 0 : 1;
                                }

                                return $ajustadas;
                            });
                        } catch (GrupoOlympoException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title(match (true) {
                                count($contadas) === 1 => 'Existencia ajustada',
                                $ajustadas === 0       => 'Todo cuadraba: no hubo que ajustar nada',
                                $ajustadas === 1       => '1 ajustado',
                                default                => "{$ajustadas} ajustados",
                            })
                            ->success()
                            ->send();
                    }),

                // 14-dic-2026: la misma tabla de precios que Productos.
                ActualizarPreciosAction::deExistencia(),

                Action::make('minimo')
                    ->label('Mínimo')
                    ->icon('heroicon-o-bell-alert')
                    ->color('gray')
                    ->visible(fn (): bool => self::puedeConfigurarProducto())
                    ->modalHeading(fn (Existencia $record): string => 'Mínimo de «'.$record->variante->producto->nombre.'»')
                    ->modalDescription('Cuando el estante baje de esta cantidad, el escritorio avisa que hay que pedir.')
                    ->modalWidth('md')
                    ->fillForm(fn (Existencia $record): array => [
                        'minimo' => $record->variante->existencia_minima === null ? null : Cantidad::formatear($record->variante->existencia_minima),
                    ])
                    ->schema(fn (Existencia $record): array => [self::campoMinimo($record)])
                    ->action(function (Existencia $record, array $data): void {
                        self::guardarMinimo([$record], $data['minimo'] ?? null);
                        Notification::make()->title('Mínimo guardado')->success()->send();
                    }),

                Action::make('kardex')
                    ->label('Kardex')
                    ->icon('heroicon-o-list-bullet')
                    ->color('gray')
                    ->url(fn (Existencia $record): string => KardexResource::getUrl('index', [
                        'filters' => ['variante_id' => ['value' => $record->variante_id]],
                    ])),
            ])
            ->toolbarActions([
                BulkAction::make('aplicar_sugerido')
                    ->label('Aplicar precio sugerido')
                    ->icon('heroicon-o-sparkles')
                    ->visible(fn (): bool => self::puedeConfigurarProducto())
                    ->requiresConfirmation()
                    ->modalHeading('Aplicar el precio sugerido a los marcados')
                    ->modalDescription('Cada uno pasa al precio que da su ganancia sobre el costo, con sus presentaciones (arroba, quintal, fardo). Los que no tienen ganancia o ya están en su precio no cambian. Acordate de cambiar las etiquetas.')
                    ->modalSubmitActionLabel('Cambiar los precios')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        /** @var User $usuario */
                        $usuario = Auth::user();
                        /** @var Collection<int, Existencia> $records */
                        $cambiados = app(PrecioSugeridoService::class)->aplicar($records, $usuario);
                        Notification::make()
                            ->title($cambiados === 1 ? '1 precio actualizado' : "{$cambiados} precios actualizados")
                            ->success()
                            ->send();
                    }),
                // Al arrancar, la dueña fija el mínimo de muchos de un jalón:
                // filtrar por categoría, marcar y listo.
                BulkAction::make('fijar_minimo')
                    ->label('Fijar mínimo')
                    ->icon('heroicon-o-bell-alert')
                    ->visible(fn (): bool => self::puedeConfigurarProducto())
                    ->modalHeading('Fijar el mínimo de los productos marcados')
                    ->modalDescription('Va en la unidad en que se cuenta cada producto. Vacío = sin aviso.')
                    ->modalWidth('md')
                    ->schema([self::campoMinimo(null)])
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data): void {
                        /** @var Collection<int, Existencia> $records */
                        self::guardarMinimo($records->all(), $data['minimo'] ?? null);
                        Notification::make()->title('Mínimo guardado en '.$records->count().' productos')->success()->send();
                    }),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    /**
     * Fijar el mínimo es configurar el producto: lo puede quien edita
     * productos, no la cajera.
     */
    private static function puedeConfigurarProducto(): bool
    {
        return Auth::user()?->can('Update:Producto') === true;
    }

    private static function campoMinimo(?Existencia $record): TextInput
    {
        $unidad = $record?->variante->producto->unidad;

        return TextInput::make('minimo')
            ->label($unidad instanceof Unidad ? 'Mínimo, en '.mb_strtolower($unidad->nombre) : 'Mínimo')
            ->numeric()
            ->minValue(0)
            ->placeholder('Sin aviso')
            ->helperText('Ejemplo: 12. Dejalo vacío para que no avise.')
            ->autofocus();
    }

    /**
     * El mínimo vive en la variante BASE: el fardo se cuenta en unidades.
     *
     * @param array<int, Existencia> $existencias
     */
    private static function guardarMinimo(array $existencias, mixed $valor): void
    {
        $texto = trim((string) $valor);
        $minimo = $texto === '' ? null : Cantidad::leer($texto);

        foreach ($existencias as $existencia) {
            $existencia->variante->update(['existencia_minima' => $minimo]);
        }
    }

    /**
     * "Unidad · también Fardo de 24 unidades". Se vende por presentación, pero
     * se cuenta por unidad: la dueña tiene que saber que esos 48 incluyen los
     * fardos. (14-oct-2026: antes decía "Fardo ×24" y no se entendía.)
     */
    private static function detalleDeVariante(Existencia $record): ?string
    {
        $partes = array_filter([$record->variante->nombre_variante]);
        $unidad = $record->variante->producto->unidad;

        $presentaciones = $record->variante->presentaciones
            ->map(fn (Variante $p): string => ($p->nombre_variante ?? 'Presentación').' de '
                .($unidad instanceof Unidad ? $unidad->enTexto($p->factor_base) : Cantidad::formatear($p->factor_base)))
            ->all();

        if ($presentaciones !== []) {
            $partes[] = 'también '.implode(', ', $presentaciones);
        }

        return $partes === [] ? null : implode(' · ', $partes);
    }

    private static function colorDeCantidad(Existencia $record): string
    {
        if (Dinero::esNegativo($record->cantidad)) {
            return 'danger';
        }

        if ($record->revisar || Dinero::esCero($record->cantidad) || $record->estaPorAgotarse()) {
            return 'warning';
        }

        return 'success';
    }

    /**
     * Las presentaciones de esa unidad, de la más grande a la más chica.
     *
     * @return list<array{id: int, nombre: string, factor: numeric-string}>
     */
    private static function presentacionesDe(Existencia $record): array
    {
        return EnPresentaciones::de($record->variante, $record->variante->presentaciones);
    }

    /** «24 cajas · 2 unidades», debajo «= 290 unidades» y el aviso. */
    private static function hay(Existencia $record): HtmlString
    {
        $unidad = $record->variante->producto->unidad;
        $texto = EnPresentaciones::enTexto($record->cantidad, self::presentacionesDe($record), $unidad);
        $total = EnPresentaciones::deLaUnidad($record->cantidad, $unidad);
        $color = match (self::colorDeCantidad($record)) {
            'danger'  => 'text-danger-600 dark:text-danger-400',
            'warning' => 'text-warning-600 dark:text-warning-400',
            default   => 'text-gray-950 dark:text-white',
        };
        $aviso = match (true) {
            $record->revisar           => 'Revisar: se vendió sin existencia',
            $record->estaPorAgotarse() => 'Bajo el mínimo',
            default                    => null,
        };

        return new HtmlString('<span class="block text-end">'
            .'<span class="block font-semibold tabular-nums '.$color.'">'.e($texto).'</span>'
            .($texto !== $total ? '<span class="block text-xs tabular-nums text-gray-500 dark:text-gray-400">= '.e($total).'</span>' : '')
            .($aviso !== null ? '<span class="block text-xs font-semibold text-warning-600 dark:text-warning-400">'.e($aviso).'</span>' : '')
            .'</span>');
    }

    /** Una línea por presentación que se vende: «UNIDAD L 30.00 / CAJA L 340.00». */
    private static function precios(Existencia $record): HtmlString
    {
        $base = $record->variante;
        $nombres = [];

        foreach (self::presentacionesDe($record) as $presentacion) {
            $nombres[$presentacion['id']] = $presentacion['nombre'];
        }

        $vendidas = $base->presentaciones
            ->filter(static fn (Variante $v): bool => (bool) $v->activo && (bool) $v->se_vende && isset($nombres[$v->id]))
            ->sortBy(static fn (Variante $v): float => (float) $v->factor_base)
            ->all();

        if ((bool) $base->se_vende) {
            array_unshift($vendidas, $base);
        }

        $lineas = [];

        foreach ($vendidas as $variante) {
            $nombre = $variante->id === $base->id ? ($base->producto->unidad->nombre ?? 'Unidad') : $nombres[$variante->id];
            $precio = (string) $variante->precio_venta;

            $lineas[] = '<span class="flex items-baseline justify-end gap-2 leading-7">'
                .'<span class="font-mono text-xs font-semibold text-gray-500 dark:text-gray-400">'.e(mb_strtoupper($nombre)).'</span>'
                .(Dinero::comparar($precio, '0') > 0
                    ? '<span class="font-semibold tabular-nums text-gray-950 dark:text-white">'.e(Dinero::formatear($precio)).'</span>'
                    : '<span class="text-danger-600 dark:text-danger-400">sin precio</span>')
                .'</span>';
        }

        return new HtmlString($lineas === [] ? '<span class="text-gray-400">no se vende</span>' : implode('', $lineas));
    }

    /**
     * Lo que dice el sistema, repartido en las casillas: si contó lo mismo,
     * solo cambia la que no cuadra.
     *
     * @return array<string, mixed>
     */
    private static function conteoActual(Existencia $record): array
    {
        [$cuantas, $sueltas] = EnPresentaciones::repartir($record->cantidad, self::presentacionesDe($record));

        return [
            'cuantas' => array_map(Cantidad::formatear(...), $cuantas),
            'sueltas' => Dinero::esNegativo($sueltas) ? '0' : Cantidad::formatear($sueltas),
        ];
    }

    /**
     * Una casilla por presentación (cajas de 12, fardos de 24) y las sueltas.
     *
     * @return list<TextInput>
     */
    private static function camposDeConteo(Existencia $record): array
    {
        $presentaciones = self::presentacionesDe($record);
        $unidad = $record->variante->producto->unidad;
        $deLaUnidad = EnPresentaciones::nombre($unidad instanceof Unidad ? $unidad->nombre : 'Unidad', '2');
        $campos = [];

        foreach ($presentaciones as $presentacion) {
            $campos[] = TextInput::make("cuantas.{$presentacion['id']}")
                ->label(Str::ucfirst(EnPresentaciones::nombre($presentacion['nombre'], '2')).' de '.Cantidad::formatear($presentacion['factor']))
                ->integer()
                ->minValue(0)
                ->placeholder('0')
                ->live(debounce: 400);
        }

        $sueltas = TextInput::make('sueltas')
            ->label($presentaciones === [] ? 'Lo que hay, en '.$deLaUnidad : 'Sueltas, en '.$deLaUnidad)
            ->numeric()
            ->minValue(0)
            ->placeholder('0')
            ->live(debounce: 400);

        $campos[] = $unidad instanceof Unidad && $unidad->permite_fraccion ? $sueltas : $sueltas->integer();

        return $campos;
    }

    /** «Contaste 288 unidades · El sistema dice 290: faltan 2 (L 37.50 al costo)». */
    private static function resumenDeConteo(Existencia $record, Get $get): HtmlString
    {
        $cuantas = $get('cuantas');
        $total = EnPresentaciones::total(self::presentacionesDe($record), is_array($cuantas) ? $cuantas : [], $get('sueltas'));

        if ($total === null) {
            return new HtmlString('<span class="text-sm text-danger-600 dark:text-danger-400">Revisá los números: van sin letras ni signo menos.</span>');
        }

        $unidad = $record->variante->producto->unidad;
        $diferencia = Dinero::restar($total, $record->cantidad);
        $valor = Dinero::formatear(Dinero::multiplicar(ltrim(Dinero::redondear($diferencia, 3), '-'), $record->costo_promedio));
        [$texto, $color] = match (Dinero::comparar($diferencia, '0', 3)) {
            0       => ['Cuadra con el sistema.', 'text-success-600 dark:text-success-400'],
            1       => ['Sobran '.EnPresentaciones::deLaUnidad(ltrim($diferencia, '-'), $unidad)." ({$valor} al costo).", 'text-warning-600 dark:text-warning-400'],
            default => ['Faltan '.EnPresentaciones::deLaUnidad(ltrim($diferencia, '-'), $unidad)." ({$valor} al costo).", 'text-danger-600 dark:text-danger-400'],
        };

        return new HtmlString('<div class="rounded-lg bg-gray-50 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">'
            .'<div class="flex items-baseline justify-between gap-2"><span class="text-sm text-gray-600 dark:text-gray-300">Contaste</span>'
            .'<b class="text-lg tabular-nums text-gray-950 dark:text-white">'.e(EnPresentaciones::deLaUnidad($total, $unidad)).'</b></div>'
            .'<div class="mt-1 text-sm '.$color.'">El sistema dice '.e(EnPresentaciones::deLaUnidad($record->cantidad, $unidad)).'. '.e($texto).'</div>'
            .'</div>');
    }

    /**
     * Los sabores del mismo producto, en la misma tienda (15-dic-2026: "solo
     * hay una caja, o sea 8 unidades para cada una; ahora hay que ir
     * presentación por presentación"). Con uno solo, es el mismo renglón.
     *
     * @return Collection<int, Existencia>
     */
    private static function sabores(Existencia $record): Collection
    {
        self::$sabores ??= new WeakMap;

        if (isset(self::$sabores[$record])) {
            return self::$sabores[$record];
        }

        $base = $record->variante;
        $sabores = new Collection([$record]);

        if ($base->variante_base_id === null) {
            $delProducto = Existencia::query()
                ->with([
                    'variante:id,producto_id,variante_base_id,nombre_variante,activo',
                    'variante.producto:id,nombre,unidad_id',
                    'variante.producto.unidad:id,nombre,abreviatura,permite_fraccion',
                    'variante.presentaciones:id,producto_id,variante_base_id,nombre_variante,factor_base,activo',
                ])
                ->where('tienda_id', $record->tienda_id)
                ->whereHas('variante', fn (Builder $q): Builder => $q
                    ->where('producto_id', $base->producto_id)
                    ->whereNull('variante_base_id')
                    ->where('activo', true))
                ->get()
                ->sortBy(fn (Existencia $e): string => (string) $e->variante->nombre_variante)
                ->values();

            if ($delProducto->count() > 1 && $delProducto->contains('id', $record->id)) {
                $sabores = $delProducto;
            }
        }

        return self::$sabores[$record] = $sabores;
    }

    /**
     * Lo que dice el sistema de cada sabor, repartido en sus casillas.
     *
     * @return array<string, mixed>
     */
    private static function conteoDeSabores(Existencia $record): array
    {
        $datos = ['s' => []];

        foreach (self::sabores($record) as $sabor) {
            $datos['s'][$sabor->id] = self::conteoActual($sabor);
        }

        return $datos;
    }

    /**
     * Un renglón por sabor y, arriba, «Igual para todos»: lo que se escribe
     * ahí se copia a todos los renglones, casillas vacías como cero.
     *
     * @return list<Grid>
     */
    private static function filasDeSabores(Existencia $record): array
    {
        $sabores = self::sabores($record);
        $molde = self::presentacionesDe($sabores->first() ?? $record);
        $unidad = $record->variante->producto->unidad;
        $columnas = ['default' => 2, 'md' => min(4, count($molde) + 2)];
        $copiar = static function (Set $set, Get $get) use ($sabores, $molde): void {
            $todos = $get('todos');
            $todos = is_array($todos) ? $todos : [];

            foreach ($sabores as $sabor) {
                foreach (self::presentacionesDe($sabor) as $i => $presentacion) {
                    $igual = isset($molde[$i]) && Dinero::comparar($molde[$i]['factor'], $presentacion['factor'], 3) === 0;
                    $valor = $igual ? trim((string) ($todos['cuantas'][$i] ?? '')) : '';
                    $set("s.{$sabor->id}.cuantas.{$presentacion['id']}", $valor === '' ? '0' : $valor);
                }

                $sueltas = trim((string) ($todos['sueltas'] ?? ''));
                $set("s.{$sabor->id}.sueltas", $sueltas === '' ? '0' : $sueltas);
            }
        };

        $filas = [
            Grid::make($columnas)
                ->schema([
                    Text::make(new HtmlString('<span class="block text-sm font-semibold text-primary-600 dark:text-primary-400">Igual para todos</span>'
                        .'<span class="block text-xs text-gray-500 dark:text-gray-400">Se copia a cada uno</span>'))
                        ->columnSpan(['default' => 2, 'md' => 1]),
                    ...self::casillas('todos', $molde, $unidad, [], $copiar),
                ])
                ->extraAttributes(['class' => 'rounded-lg bg-primary-50 p-3 ring-1 ring-primary-600/10 dark:bg-primary-400/10 dark:ring-primary-400/20']),
        ];

        foreach ($sabores as $sabor) {
            $presentaciones = self::presentacionesDe($sabor);
            $hay = EnPresentaciones::enTexto($sabor->cantidad, $presentaciones, $unidad);

            $filas[] = Grid::make($columnas)
                ->schema([
                    Text::make(new HtmlString('<span class="block text-sm font-semibold text-gray-950 dark:text-white">'.e((string) ($sabor->variante->nombre_variante ?? $sabor->variante->producto->nombre)).'</span>'
                        .'<span class="block text-xs text-gray-500 dark:text-gray-400">Hay '.e($hay).'</span>'))
                        ->columnSpan(['default' => 2, 'md' => 1]),
                    ...self::casillas("s.{$sabor->id}", $presentaciones, $unidad, array_column($presentaciones, 'id')),
                ]);
        }

        return $filas;
    }

    /**
     * Las casillas de un renglón: una por presentación y las sueltas, con el
     * nombre adentro («cajas», «unidades») para que se entienda en el celular.
     *
     * @param list<array{id: int, nombre: string, factor: numeric-string}> $presentaciones
     * @param list<int> $ids por presentación; vacío = por posición («Igual para todos»)
     *
     * @return list<TextInput>
     */
    private static function casillas(string $prefijo, array $presentaciones, ?Unidad $unidad, array $ids, ?Closure $alCambiar = null): array
    {
        $campos = [];

        foreach ($presentaciones as $i => $presentacion) {
            $nombre = EnPresentaciones::nombre($presentacion['nombre'], '2').' de '.Cantidad::formatear($presentacion['factor']);
            $campos[] = TextInput::make("{$prefijo}.cuantas.".($ids[$i] ?? $i))
                ->hiddenLabel()
                ->validationAttribute($nombre)
                ->suffix($nombre)
                ->integer()
                ->minValue(0)
                ->placeholder('0')
                ->live(debounce: 400)
                ->afterStateUpdated($alCambiar);
        }

        $deLaUnidad = EnPresentaciones::nombre($unidad instanceof Unidad ? $unidad->nombre : 'Unidad', '2');
        $sueltas = TextInput::make("{$prefijo}.sueltas")
            ->hiddenLabel()
            ->validationAttribute($deLaUnidad)
            ->suffix($deLaUnidad)
            ->numeric()
            ->minValue(0)
            ->placeholder('0')
            ->live(debounce: 400)
            ->afterStateUpdated($alCambiar);

        $campos[] = $unidad instanceof Unidad && $unidad->permite_fraccion ? $sueltas : $sueltas->integer();

        return $campos;
    }

    /** Un renglón por sabor con su diferencia, y el total. */
    private static function resumenDeSabores(Existencia $record, Get $get): HtmlString
    {
        $unidad = $record->variante->producto->unidad;
        $escrito = $get('s');
        $escrito = is_array($escrito) ? $escrito : [];
        $contado = '0';
        $sistema = '0';
        $valor = '0';
        $renglones = '';

        foreach (self::sabores($record) as $sabor) {
            $suyo = is_array($escrito[$sabor->id] ?? null) ? $escrito[$sabor->id] : [];
            $total = EnPresentaciones::total(self::presentacionesDe($sabor), is_array($suyo['cuantas'] ?? null) ? $suyo['cuantas'] : [], $suyo['sueltas'] ?? null);

            if ($total === null) {
                return new HtmlString('<span class="text-sm text-danger-600 dark:text-danger-400">Revisá los números de '.e((string) $sabor->variante->nombre_variante).': van sin letras ni signo menos.</span>');
            }

            $diferencia = Dinero::restar($total, $sabor->cantidad);
            $contado = Dinero::sumar($contado, $total);
            $sistema = Dinero::sumar($sistema, $sabor->cantidad);
            $valor = Dinero::sumar($valor, Dinero::multiplicar($diferencia, $sabor->costo_promedio));
            [$texto, $color] = self::textoDeDiferencia($diferencia, $unidad);
            $renglones .= '<div class="flex items-baseline justify-between gap-2 text-sm">'
                .'<span class="text-gray-600 dark:text-gray-300">'.e((string) $sabor->variante->nombre_variante).'</span>'
                .'<span class="'.$color.'">'.e($texto).'</span></div>';
        }

        [$texto, $color] = self::textoDeDiferencia(Dinero::restar($contado, $sistema), $unidad);
        $alCosto = Dinero::esCero(Dinero::redondear($valor)) ? '' : ' ('.Dinero::formatear(ltrim(Dinero::redondear($valor), '-')).' al costo)';

        return new HtmlString('<div class="rounded-lg bg-gray-50 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">'
            .$renglones
            .'<div class="mt-2 flex items-baseline justify-between gap-2 border-t border-gray-200 pt-2 dark:border-white/10">'
            .'<span class="text-sm text-gray-600 dark:text-gray-300">Contaste <b class="text-lg tabular-nums text-gray-950 dark:text-white">'.e(EnPresentaciones::deLaUnidad($contado, $unidad)).'</b>'
            .' · el sistema dice '.e(EnPresentaciones::deLaUnidad($sistema, $unidad)).'</span>'
            .'<span class="text-sm font-semibold '.$color.'">'.e($texto.$alCosto).'</span></div>'
            .'</div>');
    }

    /**
     * @return array{0: string, 1: string} el texto y su color
     */
    private static function textoDeDiferencia(string $diferencia, ?Unidad $unidad): array
    {
        return match (Dinero::comparar($diferencia, '0', 3)) {
            0       => ['Cuadra', 'text-success-600 dark:text-success-400'],
            1       => ['Sobran '.EnPresentaciones::deLaUnidad(ltrim($diferencia, '-'), $unidad), 'text-warning-600 dark:text-warning-400'],
            default => ['Faltan '.EnPresentaciones::deLaUnidad(ltrim($diferencia, '-'), $unidad), 'text-danger-600 dark:text-danger-400'],
        };
    }

    /**
     * Lo contado de cada renglón, en la unidad. Null si algún número no se
     * puede leer: no se ajusta ninguno a medias.
     *
     * @param array<string, mixed> $data
     *
     * @return list<array{0: Existencia, 1: string}>|null
     */
    private static function contadas(Existencia $record, array $data): ?array
    {
        $sabores = self::sabores($record);

        if ($sabores->count() === 1) {
            $contada = EnPresentaciones::total(self::presentacionesDe($record), (array) ($data['cuantas'] ?? []), $data['sueltas'] ?? null);

            return $contada === null ? null : [[$record, $contada]];
        }

        $escrito = is_array($data['s'] ?? null) ? $data['s'] : [];
        $contadas = [];

        foreach ($sabores as $sabor) {
            $suyo = is_array($escrito[$sabor->id] ?? null) ? $escrito[$sabor->id] : [];
            $contada = EnPresentaciones::total(self::presentacionesDe($sabor), is_array($suyo['cuantas'] ?? null) ? $suyo['cuantas'] : [], $suyo['sueltas'] ?? null);

            if ($contada === null) {
                return null;
            }

            $contadas[] = [$sabor, $contada];
        }

        return $contadas;
    }

    /**
     * "Margen 31 % · sugerido L 55.50": el margen de hoy y, si la ganancia
     * configurada da otro precio, cuál (3-dic-2026).
     */
    private static function textoDePrecio(Existencia $record): ?string
    {
        $partes = array_filter([
            self::margenTexto($record),
            ($sugerido = app(PrecioSugeridoService::class)->propuesta($record)) !== null
                ? 'sugerido '.Dinero::formatear($sugerido)
                : null,
        ]);

        return $partes === [] ? null : implode(' · ', $partes);
    }

    /**
     * Las filas cuyo precio quedó debajo de lo que da su ganancia: la compra
     * llegó más cara y el precio del estante se quedó en el de antes.
     */
    private static function debajoDelSugerido(): QueryBuilder
    {
        return DB::table('existencias as e')
            ->join('variantes as v', 'v.id', '=', 'e.variante_id')
            ->join('productos as p', 'p.id', '=', 'v.producto_id')
            ->whereRaw('coalesce(v.ganancia, p.ganancia) IS NOT NULL')
            ->where('e.costo_promedio', '>', 0)
            ->whereRaw('v.precio_venta < e.costo_promedio * (1 + coalesce(v.ganancia, p.ganancia) / 100) * (1 + v.tasa_isv)')
            ->select('e.id');
    }

    /**
     * Margen sobre el precio SIN ISV: el impuesto es del SAR, no de la tienda.
     * Sin costo todavía (nunca entró mercadería) no se muestra: un 100 % de
     * margen falso es peor que nada.
     */
    private static function margenTexto(Existencia $record): ?string
    {
        $precio = $record->variante->precio_venta;

        if (Dinero::esCero($record->costo_promedio) || Dinero::comparar($precio, '0') <= 0) {
            return null;
        }

        $base = Dinero::dividir($precio, Dinero::sumar('1', $record->variante->tasa_isv));
        $margen = Dinero::multiplicar(Dinero::dividir(Dinero::restar($base, $record->costo_promedio), $base), '100');

        return 'Margen '.rtrim(rtrim(Dinero::redondear($margen, 1), '0'), '.').' %';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExistencias::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        // La existencia nace de una entrada o de un ajuste, nunca de un formulario.
        return false;
    }

    public static function canEdit(mixed $record): bool
    {
        return false;
    }

    public static function canDelete(mixed $record): bool
    {
        return false;
    }
}
