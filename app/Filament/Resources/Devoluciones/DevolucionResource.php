<?php

declare(strict_types=1);

namespace App\Filament\Resources\Devoluciones;

use App\Filament\Resources\Devoluciones\Pages\ManageDevoluciones;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\Devolucion;
use App\Support\Dinero;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Devoluciones y notas de crédito (4-dic-2026). Solo lectura: se hacen
 * desde el detalle de la venta y no se editan ni se anulan. Esta lista es
 * para encontrarlas y reimprimir el comprobante.
 */
class DevolucionResource extends Resource
{
    protected static ?string $model = Devolucion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $modelLabel = 'Devolución';

    protected static ?string $pluralModelLabel = 'Devoluciones';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationLabel(): string
    {
        return 'Devoluciones';
    }

    public static function getBreadcrumb(): string
    {
        return 'Devoluciones';
    }

    public static function getEloquentQuery(): Builder
    {
        $usuario = auth()->user();

        return parent::getEloquentQuery()
            ->with([
                'venta:id,numero,numero_fiscal',
                'usuario:id,name',
            ])
            // 5-dic-2026: la cajera ve las devoluciones que hizo ella.
            ->when(
                $usuario !== null && ! $usuario->can(Permisos::revisarCaja()),
                fn (Builder $q) => $q->where('usuario_id', $usuario?->id),
            );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('numero')
                    ->label('Número')
                    ->searchable()
                    ->weight('medium')
                    ->description(fn (Devolucion $record): ?string => $record->numero_fiscal === null ? null : 'NC '.$record->numero_fiscal),
                TextColumn::make('fecha_operacion')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('venta.numero')
                    ->label('Venta')
                    ->url(fn (Devolucion $record): string => VentaResource::getUrl('view', ['record' => $record->venta_id])),
                TextColumn::make('total')
                    ->label('Devuelto')
                    ->alignEnd()
                    ->weight('bold')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                TextColumn::make('motivo')
                    ->label('Motivo')
                    ->limit(40)
                    ->wrap(),
                TextColumn::make('usuario.name')
                    ->label('Atendió'),
            ])
            ->filters([
                Filter::make('notas_de_credito')
                    ->label('Solo notas de crédito')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('numero_fiscal')),
            ])
            ->recordActions([
                Action::make('imprimir')
                    ->label('Reimprimir')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->dispatch('imprimir-documento', fn (Devolucion $record): array => [
                        'url' => route('venta.devolucion', $record),
                    ]),
            ])
            ->emptyStateHeading('Sin devoluciones')
            ->emptyStateDescription('Se devuelve desde el detalle de la venta: Ventas → Ver → Devolver productos.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDevoluciones::route('/'),
        ];
    }
}
