<?php

declare(strict_types=1);

namespace App\Filament\Resources\Existencias;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Filament\Resources\Kardex\KardexResource;
use App\Models\Existencia;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Inventario\AjustarExistenciaService;
use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\Negocio;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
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
            'variante:id,producto_id,variante_base_id,nombre_variante,sku,precio_venta,tasa_isv,ganancia,existencia_minima',
            'variante.producto:id,nombre,unidad_id,categoria_id,ganancia',
            'variante.producto.unidad:id,nombre,abreviatura',
            // El fardo no tiene fila propia: vive en la de la unidad (§8.2).
            // Con su ganancia: el precio sugerido también lo propone (5-dic-2026).
            'variante.presentaciones:id,producto_id,variante_base_id,nombre_variante,factor_base,precio_venta,tasa_isv,ganancia,activo',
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
                TextColumn::make('cantidad')
                    ->label('Hay')
                    ->alignEnd()
                    ->sortable()
                    ->badge()
                    ->color(fn (Existencia $record): string => self::colorDeCantidad($record))
                    ->icon(fn (Existencia $record): ?string => match (true) {
                        $record->revisar           => 'heroicon-m-exclamation-triangle',
                        $record->estaPorAgotarse() => 'heroicon-m-bell-alert',
                        default                    => null,
                    })
                    ->tooltip(fn (Existencia $record): ?string => match (true) {
                        $record->revisar           => 'Se vendió sin existencia. Contá y ajustá, o registrá la entrada que falta.',
                        $record->estaPorAgotarse() => 'Bajó del mínimo: es hora de pedir.',
                        default                    => null,
                    })
                    ->formatStateUsing(fn (Existencia $record): string => trim(Cantidad::formatear($record->cantidad)
                        .' '.($record->variante->producto->unidad->abreviatura ?? ''))),
                TextColumn::make('variante.existencia_minima')
                    ->label('Mínimo')
                    ->alignEnd()
                    ->color('gray')
                    ->placeholder('—')
                    ->tooltip('Debajo de esto, el escritorio avisa que hay que pedir.')
                    ->formatStateUsing(fn (mixed $state): string => Cantidad::formatear($state)),
                TextColumn::make('variante.precio_venta')
                    ->label('Precio de venta')
                    ->alignEnd()
                    ->weight('medium')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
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
                    ->modalDescription('Escribí lo que contaste en el estante. La diferencia queda en el kardex con tu usuario y el motivo.')
                    ->fillForm(fn (Existencia $record): array => ['contada' => Cantidad::formatear($record->cantidad)])
                    ->schema([
                        TextInput::make('contada')
                            ->label('Lo que hay')
                            ->required()
                            ->numeric()
                            ->minValue(0),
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

                        try {
                            app(AjustarExistenciaService::class)->ajustar(
                                $record->tienda,
                                $record->variante,
                                (string) $data['contada'],
                                $usuario,
                                $motivo,
                            );
                        } catch (GrupoOlympoException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Existencia ajustada')->success()->send();
                    }),

                Action::make('aplicar_sugerido')
                    ->label('Precio sugerido')
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->visible(fn (Existencia $record): bool => self::puedeConfigurarProducto()
                        && app(PrecioSugeridoService::class)->propuestas($record) !== [])
                    ->requiresConfirmation()
                    ->modalHeading(fn (Existencia $record): string => 'Precio de «'.$record->variante->producto->nombre.'»')
                    ->modalDescription(fn (Existencia $record): string => self::cambiosDePrecio($record)
                        .'. Por la ganancia sobre el costo. Acordate de cambiar la etiqueta del estante.')
                    ->modalSubmitActionLabel('Cambiar el precio')
                    ->action(function (Existencia $record): void {
                        /** @var User $usuario */
                        $usuario = Auth::user();
                        app(PrecioSugeridoService::class)->aplicar([$record], $usuario);
                        Notification::make()->title('Precio actualizado')->success()->send();
                    }),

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
     * "Libra L 18.00 → L 19.00 · Arroba L 425.00 → L 450.00": lo que va a
     * cambiar, para que la dueña lo vea antes de aceptar.
     */
    private static function cambiosDePrecio(Existencia $record): string
    {
        $partes = [];

        foreach (app(PrecioSugeridoService::class)->propuestas($record) as $cambio) {
            $partes[] = trim(($cambio['variante']->nombre_variante ?? 'Precio').' '.Dinero::formatear($cambio['antes']).' → '.Dinero::formatear($cambio['precio']));
        }

        return implode(' · ', $partes);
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
