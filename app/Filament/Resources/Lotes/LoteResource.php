<?php

declare(strict_types=1);

namespace App\Filament\Resources\Lotes;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Lotes\Pages\ManageLotes;
use App\Models\Lote;
use App\Models\User;
use App\Services\Inventario\LotesService;
use App\Support\Cantidad;
use App\Support\Negocio;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Vencimientos (4-dic-2026, supermercado).
 *
 * "Controlar vencimientos y productos dañados". Cada fila es un lote que
 * entró con fecha: cuánto queda y cuándo vence. Arranca mostrando lo que
 * vence en los próximos 30 días y lo ya vencido, que es lo que hay que ir a
 * buscar al estante.
 *
 * Los lotes no se crean ni se editan acá: nacen de una entrada y los mueve
 * el kardex (FEFO). Lo único que se hace es DAR DE BAJA lo vencido o dañado,
 * que sale como ajuste con motivo y queda en el kardex.
 */
class LoteResource extends Resource
{
    protected static ?string $model = Lote::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?string $modelLabel = 'Lote';

    protected static ?string $pluralModelLabel = 'Vencimientos';

    protected static ?int $navigationSort = 3;

    /** @var array<string, string> */
    public const MOTIVOS = [
        'Vencido'                   => 'Vencido',
        'Dañado'                    => 'Dañado',
        'Retirado por el proveedor' => 'Retirado por el proveedor',
    ];

    public static function shouldRegisterNavigation(): bool
    {
        return Negocio::actual()->usa('inventario') && parent::shouldRegisterNavigation();
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Inventario';
    }

    public static function getNavigationLabel(): string
    {
        return 'Vencimientos';
    }

    public static function getBreadcrumb(): string
    {
        return 'Vencimientos';
    }

    /**
     * Lo vencido más lo que vence en 30 días: lo que hay que ir a ver.
     */
    public static function getNavigationBadge(): ?string
    {
        $cuantos = Lote::query()->vencidos()->count() + Lote::query()->porVencer()->count();

        return $cuantos > 0 ? (string) $cuantos : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return Lote::query()->vencidos()->exists() ? 'danger' : 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'variante:id,producto_id,nombre_variante',
            'variante.producto:id,nombre',
            'entrada:id,numero',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('fecha_vencimiento')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('variante.producto.nombre')
                    ->label('Producto')
                    ->searchable()
                    ->description(fn (Lote $record): ?string => $record->variante->nombre_variante),
                TextColumn::make('fecha_vencimiento')
                    ->label('Vence')
                    ->date('d/m/Y')
                    ->sortable()
                    ->badge()
                    ->color(fn (Lote $record): string => match (true) {
                        $record->estaVencido()                           => 'danger',
                        $record->diasParaVencer() <= Lote::DIAS_DE_AVISO => 'warning',
                        default                                          => 'gray',
                    })
                    ->description(fn (Lote $record): string => self::cuandoVence($record)),
                TextColumn::make('restante')
                    ->label('Quedan')
                    ->alignEnd()
                    ->formatStateUsing(fn (Lote $record): string => Cantidad::formatear($record->restante).' de '.Cantidad::formatear($record->cantidad_inicial)),
                TextColumn::make('codigo')
                    ->label('Lote')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('entrada.numero')
                    ->label('Entrada')
                    ->placeholder('—'),
            ])
            ->filters([
                Filter::make('a_revisar')
                    ->label('Vencidos y por vencer (30 días)')
                    ->default()
                    ->query(fn (Builder $query): Builder => $query
                        ->where('restante', '>', 0)
                        ->where('fecha_vencimiento', '<=', Carbon::today()->addDays(Lote::DIAS_DE_AVISO)->toDateString())),
                Filter::make('vencidos')
                    ->label('Solo vencidos')
                    ->query(fn (Builder $query): Builder => $query->where('restante', '>', 0)->where('fecha_vencimiento', '<', Carbon::today()->toDateString())),
                Filter::make('con_restante')
                    ->label('Con existencia')
                    ->query(fn (Builder $query): Builder => $query->where('restante', '>', 0)),
            ])
            ->recordActions([
                Action::make('dar_de_baja')
                    ->label('Dar de baja')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (Lote $record): bool => $record->tieneRestante()
                        && Auth::user()?->can(Permisos::ajustarExistencia()) === true)
                    ->modalHeading(fn (Lote $record): string => 'Dar de baja «'.$record->variante->producto->nombre.'»')
                    ->modalDescription('Sale del inventario como ajuste, al costo promedio, con tu usuario y el motivo. No se puede deshacer.')
                    ->fillForm(fn (Lote $record): array => [
                        'cantidad' => Cantidad::formatear($record->restante),
                        'motivo'   => $record->estaVencido() ? 'Vencido' : 'Dañado',
                    ])
                    ->schema([
                        TextInput::make('cantidad')
                            ->label('Cuánto sale')
                            ->required()
                            ->numeric()
                            ->minValue(0.001),
                        Select::make('motivo')
                            ->label('Motivo')
                            ->options(self::MOTIVOS)
                            ->required()
                            ->native(false),
                        Textarea::make('detalle')
                            ->label('Detalle')
                            ->rows(2)
                            ->maxLength(500)
                            ->placeholder('Opcional'),
                    ])
                    ->action(function (Lote $record, array $data): void {
                        /** @var User $usuario */
                        $usuario = Auth::user();
                        $detalle = trim((string) ($data['detalle'] ?? ''));
                        $motivo = (string) $data['motivo'].($detalle === '' ? '' : ': '.$detalle);

                        try {
                            app(LotesService::class)->darDeBaja($record, $usuario, $motivo, (string) $data['cantidad']);
                        } catch (GrupoOlympoException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Dado de baja')->success()->send();
                    }),
            ])
            ->emptyStateHeading('Nada por vencer')
            ->emptyStateDescription('Los lotes aparecen al registrar una entrada de un producto que controla vencimiento.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLotes::route('/'),
        ];
    }

    private static function cuandoVence(Lote $lote): string
    {
        $dias = $lote->diasParaVencer();

        return match (true) {
            $dias < -1   => 'Venció hace '.abs($dias).' días',
            $dias === -1 => 'Venció ayer',
            $dias === 0  => 'Vence hoy',
            $dias === 1  => 'Vence mañana',
            default      => 'En '.$dias.' días',
        };
    }
}
