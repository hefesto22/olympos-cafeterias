<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gastos;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Enums\CategoriaGasto;
use App\Filament\Resources\Gastos\Pages\ManageGastos;
use App\Filament\Schemas\Components\MontoField;
use App\Models\Gasto;
use App\Models\User;
use App\Services\Gastos\GastoService;
use App\Support\Dinero;
use App\Support\Negocio;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Gastos del negocio (13-oct-2026): la luz, el alquiler, el flete.
 *
 * Solo registro: no salen de la caja ni tocan el arqueo. Se anotan para que
 * el reporte diga cuánto quedó de verdad. No se editan: se anulan con motivo.
 *
 * La mercadería no va acá —va por Entradas—: contarla como gasto la restaría
 * dos veces, una al comprarla y otra como costo al venderla.
 */
class GastoResource extends Resource
{
    protected static ?string $model = Gasto::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $modelLabel = 'Gasto';

    protected static ?string $pluralModelLabel = 'Gastos';

    protected static ?int $navigationSort = 4;

    public static function shouldRegisterNavigation(): bool
    {
        return Negocio::actual()->usa('gastos');
    }

    /**
     * Apagado, tampoco se entra escribiendo la dirección (5-dic-2026: en el
     * súper no se usa).
     */
    public static function canAccess(): bool
    {
        return Negocio::actual()->usa('gastos') && parent::canAccess();
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationLabel(): string
    {
        return 'Gastos';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('fecha_operacion')
                ->label('Fecha')
                ->required()
                ->native(false)
                ->displayFormat('d/m/Y')
                ->default(fn (): string => Carbon::today()->toDateString())
                // endOfDay y no today(): el selector guarda la fecha CON la hora en
                // que se abrió la página ("2026-10-14 00:28:39"), y contra
                // las 00:00:00 de hoy la regla rechazaba la fecha de hoy
                // (§9.H #32).
                ->maxDate(fn (): string => Carbon::today()->endOfDay()->toDateTimeString()),
            Select::make('categoria')
                ->label('Categoría')
                ->options(CategoriaGasto::opciones())
                ->required()
                ->native(false),
            TextInput::make('concepto')
                ->label('Concepto')
                ->required()
                ->maxLength(255)
                ->placeholder('Recibo de luz de septiembre')
                ->columnSpanFull(),
            MontoField::make('monto', 'Monto')
                ->required(),
            TextInput::make('pagado_a')
                ->label('Pagado a')
                ->maxLength(255)
                ->placeholder('ENEE'),
            TextInput::make('documento')
                ->label('Factura o recibo')
                ->maxLength(60),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fecha_operacion')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('categoria')
                    ->label('Categoría')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (CategoriaGasto $state): string => $state->etiqueta()),
                TextColumn::make('concepto')
                    ->label('Concepto')
                    ->searchable()
                    ->description(fn (Gasto $record): ?string => $record->pagado_a),
                TextColumn::make('monto')
                    ->label('Monto')
                    ->alignEnd()
                    ->weight('bold')
                    ->color(fn (Gasto $record): ?string => $record->estaAnulado() ? 'gray' : null)
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                    ->summarize(
                        Sum::make()
                            ->label('Suma de lo listado')
                            ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state ?? 0))
                    ),
                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === Gasto::ANULADO ? 'Anulado' : 'Registrado')
                    ->color(fn (string $state): string => $state === Gasto::ANULADO ? 'danger' : 'success')
                    ->description(fn (Gasto $record): ?string => $record->motivo_anulacion),
                TextColumn::make('usuario.name')
                    ->label('Registró')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('fecha_operacion', 'desc')
            ->filters([
                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options([Gasto::REGISTRADO => 'Registrados', Gasto::ANULADO => 'Anulados'])
                    // Arranca en registrados para que la suma de abajo signifique algo.
                    ->default(Gasto::REGISTRADO),
                SelectFilter::make('categoria')
                    ->label('Categoría')
                    ->options(CategoriaGasto::opciones()),
                Filter::make('este_mes')
                    ->label('Este mes')
                    ->query(fn (Builder $query): Builder => $query->where(
                        'fecha_operacion',
                        '>=',
                        Carbon::today()->startOfMonth()->toDateString(),
                    )),
            ])
            ->recordActions([
                Action::make('anular')
                    ->label('Anular')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Gasto $record): bool => ! $record->estaAnulado()
                        && Auth::user()?->can(Permisos::anularGasto()) === true)
                    ->modalHeading('Anular el gasto')
                    ->modalDescription('Queda en el historial con el motivo, y deja de restar en los reportes.')
                    ->schema([
                        Textarea::make('motivo')->label('Motivo')->required()->minLength(5)->maxLength(500)->rows(3),
                    ])
                    ->action(function (Gasto $record, array $data): void {
                        /** @var User $usuario */
                        $usuario = Auth::user();

                        try {
                            app(GastoService::class)->anular($record, $usuario, (string) $data['motivo']);
                        } catch (GrupoOlympoException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Gasto anulado')->success()->send();
                    }),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('usuario:id,name');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageGastos::route('/'),
        ];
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
