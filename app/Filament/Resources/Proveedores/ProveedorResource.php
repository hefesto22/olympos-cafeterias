<?php

declare(strict_types=1);

namespace App\Filament\Resources\Proveedores;

use App\Filament\Resources\Entradas\EntradaResource;
use App\Filament\Resources\Proveedores\Pages\ManageProveedores;
use App\Filament\Schemas\Components\RTNField;
use App\Filament\Schemas\Components\TelefonoHondurasField;
use App\Models\Proveedor;
use App\Support\Dinero;
use App\Support\Mayusculas;
use App\Support\Negocio;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Proveedores y lo que se les ha comprado (3-dic-2026, supermercado).
 *
 * "Controlar inventario, proveedores y compras". El catálogo se llena solo
 * —cada nombre nuevo que se escribe en una entrada queda acá—; esta pantalla
 * es para completar el teléfono del vendedor, ver cuánto se le ha comprado a
 * cada uno y llegar a sus entradas.
 *
 * Se gestiona pero NO se borra: un proveedor con compras deja entradas
 * apuntando a él. Se desactiva y deja de aparecer al registrar entradas.
 */
class ProveedorResource extends Resource
{
    protected static ?string $model = Proveedor::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Proveedor';

    protected static ?string $pluralModelLabel = 'Proveedores';

    protected static ?int $navigationSort = 4;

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
        return 'Proveedores';
    }

    /**
     * Lo comprado de verdad: las entradas anuladas no se pagaron.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withCount('compras')
            ->withSum('compras', 'total')
            ->withMax('compras', 'fecha_operacion');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('nombre')
                ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
                ->label('Nombre')
                ->required()
                ->maxLength(150)
                ->unique(ignoreRecord: true)
                ->helperText('Como se le conoce en la tienda. Es lo que sale en cada entrada.')
                ->columnSpanFull(),

            RTNField::make('rtn')
                ->unique(ignoreRecord: true),

            TelefonoHondurasField::make('telefono', 'Teléfono'),

            TextInput::make('contacto')
                ->label('Vendedor o contacto')
                ->maxLength(150)
                ->placeholder('Quién pasa a levantar el pedido'),

            Toggle::make('activo')
                ->label('Proveedor activo')
                ->default(true)
                ->onColor('success')
                ->offColor('danger')
                ->helperText('Inactivo deja de aparecer al registrar entradas. Su historial no cambia.'),

            Textarea::make('notas')
                ->label('Notas')
                ->rows(2)
                ->maxLength(500)
                ->placeholder('Días de visita, plazo de crédito, cuenta para depositar…')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Proveedor')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (Proveedor $record): ?string => collect([$record->contacto, $record->telefono])
                        ->filter()
                        ->implode(' · ') ?: null),

                TextColumn::make('rtn')
                    ->label('RTN')
                    ->searchable()
                    ->fontFamily('mono')
                    ->placeholder('—')
                    ->toggleable()
                    ->formatStateUsing(fn (Proveedor $record): string => $record->rtnFormateado() ?? '—'),

                TextColumn::make('compras_count')
                    ->label('Compras')
                    ->alignCenter()
                    ->sortable()
                    ->badge()
                    ->color('gray'),

                TextColumn::make('compras_sum_total')
                    ->label('Total comprado')
                    ->alignEnd()
                    ->sortable()
                    ->weight('medium')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state ?? 0)),

                TextColumn::make('compras_max_fecha_operacion')
                    ->label('Última compra')
                    ->sortable()
                    ->placeholder('Nunca')
                    ->formatStateUsing(fn (mixed $state): string => Carbon::parse((string) $state)->format('d/m/Y')),

                IconColumn::make('activo')
                    ->label('Activo')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('nombre')
            ->filters([
                TernaryFilter::make('activo')->label('Activo'),
            ])
            ->recordActions([
                Action::make('compras')
                    ->label('Compras')
                    ->icon('heroicon-o-truck')
                    ->color('gray')
                    ->url(fn (Proveedor $record): string => EntradaResource::getUrl('index', [
                        'filters' => ['proveedor_id' => ['value' => $record->id]],
                    ])),
                EditAction::make(),
            ])
            ->emptyStateHeading('Todavía no hay proveedores')
            ->emptyStateDescription('Se agregan solos al registrar una entrada, o con «Nuevo proveedor».')
            ->paginationPageOptions([25, 50, 100]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageProveedores::route('/'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['nombre', 'rtn'];
    }
}
