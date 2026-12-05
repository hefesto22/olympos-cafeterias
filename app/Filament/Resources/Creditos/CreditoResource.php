<?php

declare(strict_types=1);

namespace App\Filament\Resources\Creditos;

use App\Filament\Resources\Creditos\Actions\AbonarAction;
use App\Filament\Resources\Creditos\Pages\ListCreditos;
use App\Filament\Resources\Creditos\Pages\ViewCredito;
use App\Filament\Resources\Creditos\RelationManagers\MovimientosRelationManager;
use App\Models\Cliente;
use App\Support\Dinero;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Operación → Créditos (5-dic-2026): quién debe cuánto, su estado de cuenta
 * y los abonos.
 *
 * Mauricio: "que en clientes esté crédito; cuando se le da fiado al cliente,
 * que tenga para abonos". Va aparte de Configuración → Clientes porque la
 * usa la cajera todos los días, y porque lo que ve acá —saldos— lo controla
 * un permiso propio (Ver:Credito), no el de editar clientes.
 *
 * No se crea ni se edita nada desde acá: el fiado nace en la caja y el saldo
 * solo lo mueve CreditoService.
 */
class CreditoResource extends Resource
{
    protected static ?string $model = Cliente::class;

    protected static ?string $slug = 'creditos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Cuenta de crédito';

    protected static ?string $pluralModelLabel = 'Créditos';

    protected static ?int $navigationSort = 3;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationLabel(): string
    {
        return 'Créditos';
    }

    public static function getBreadcrumb(): string
    {
        return 'Créditos';
    }

    // ── Permisos: uno propio, no los del recurso de clientes ─────────────

    public static function canViewAny(): bool
    {
        return Auth::user()?->can(Permisos::verCredito()) ?? false;
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * Solo quien alguna vez compró al crédito: los clientes de factura que
     * nunca fiaron no tienen nada que hacer acá.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('movimientosCredito')
            ->withMax('movimientosCredito', 'fecha_operacion');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cuenta')
                ->columns(4)
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('nombre')->label('Cliente')->weight('bold'),
                    TextEntry::make('identificacion')
                        ->label('Identificación')
                        ->state(fn (Cliente $record): string => $record->identificacion() ?? '—'),
                    TextEntry::make('telefono')->label('Teléfono')->placeholder('—'),
                    TextEntry::make('saldo_credito')
                        ->label('Debe')
                        ->size('lg')
                        ->weight('bold')
                        ->color(fn (Cliente $record): string => Dinero::comparar($record->saldo_credito, '0') > 0 ? 'danger' : 'success')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::comparar($state, '0') < 0
                            ? 'A favor '.Dinero::formatear(Dinero::multiplicar((string) $state, '-1'))
                            : Dinero::formatear($state)),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Cliente')
                    ->searchable(['nombre', 'dni', 'rtn'])
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (Cliente $record): ?string => $record->identificacion()),

                TextColumn::make('telefono')
                    ->label('Teléfono')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('movimientos_credito_max_fecha_operacion')
                    ->label('Último movimiento')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('saldo_credito')
                    ->label('Debe')
                    ->sortable()
                    ->alignEnd()
                    ->weight('bold')
                    ->color(fn (Cliente $record): string => Dinero::comparar($record->saldo_credito, '0') > 0 ? 'danger' : 'gray')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::comparar($state, '0') < 0
                        ? 'A favor '.Dinero::formatear(Dinero::multiplicar((string) $state, '-1'))
                        : Dinero::formatear($state)),
            ])
            ->defaultSort('saldo_credito', 'desc')
            ->filters([
                Filter::make('con_saldo')
                    ->label('Solo los que deben')
                    ->default()
                    ->query(fn (Builder $query): Builder => $query->where('saldo_credito', '>', 0)),
            ])
            ->recordActions([
                AbonarAction::make(),
                ViewAction::make()->label('Estado de cuenta'),
            ])
            ->emptyStateHeading('Nadie debe nada')
            ->emptyStateDescription('Lo fiado aparece acá cuando en la caja se cobra con "Crédito".')
            ->paginationPageOptions([25, 50, 100]);
    }

    public static function getRelations(): array
    {
        return [
            MovimientosRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCreditos::route('/'),
            'view'  => ViewCredito::route('/{record}'),
        ];
    }
}
