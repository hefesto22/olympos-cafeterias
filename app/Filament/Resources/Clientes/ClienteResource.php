<?php

declare(strict_types=1);

namespace App\Filament\Resources\Clientes;

use App\Filament\Resources\Clientes\Pages\ManageClientes;
use App\Filament\Schemas\Components\RTNField;
use App\Filament\Schemas\Components\TelefonoHondurasField;
use App\Models\Cliente;
use App\Support\Dinero;
use App\Support\Mayusculas;
use BackedEnum;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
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

/**
 * Clientes con RTN (§8.5).
 *
 * ── Se llenan solos ──────────────────────────────────────────────────────
 * La cajera no viene acá a dar de alta a nadie: cuando alguien pide factura,
 * teclea el RTN en la pantalla de venta y el cliente queda registrado. Esta
 * pantalla existe para lo otro — corregir un nombre mal escrito, completar un
 * teléfono, dar de baja a uno que ya no viene.
 *
 * ── El RTN no se cambia a la ligera ──────────────────────────────────────
 * Es la llave por la que la pantalla de venta reconoce al cliente. Cambiarlo
 * no reescribe las facturas ya emitidas —esas llevan su copia congelada
 * (§8.4)— pero sí hace que la próxima búsqueda no lo encuentre.
 */
class ClienteResource extends Resource
{
    protected static ?string $model = Cliente::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Cliente';

    protected static ?string $pluralModelLabel = 'Clientes';

    protected static ?int $navigationSort = 7;

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        return 'Clientes';
    }

    public static function getBreadcrumb(): string
    {
        return 'Clientes';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('nombre')
                ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
                ->label('Nombre o razón social')
                ->required()
                ->maxLength(255)
                ->helperText('Tal cual tiene que salir impreso en la factura.')
                ->columnSpanFull(),

            RTNField::make('rtn')
                ->unique(ignoreRecord: true)
                ->helperText('14 dígitos. Es la llave por la que la pantalla de venta lo reconoce.'),

            // 16-dic-2026: para fiar basta el nombre; la identidad es opcional.
            TextInput::make('dni')
                ->label('Identidad (DNI)')
                ->placeholder('0801-1990-12345')
                ->maxLength(15)
                ->dehydrateStateUsing(fn (?string $state): ?string => Cliente::normalizarDni($state))
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value !== null && $value !== '' && ! Cliente::dniEsValido((string) $value)) {
                        $fail('La identidad son 13 dígitos. Ejemplo: 0801-1990-12345');
                    }
                })
                ->unique(ignoreRecord: true)
                ->helperText('13 dígitos. Opcional: para fiar basta el nombre, pero con la identidad no se confunde con otro del mismo nombre.'),

            TelefonoHondurasField::make('telefono', 'Teléfono'),

            TextInput::make('correo')
                ->label('Correo')
                ->email()
                ->maxLength(255),

            Toggle::make('activo')
                ->label('Cliente activo')
                ->default(true)
                ->onColor('success')
                ->offColor('danger')
                ->helperText('Inactivo deja de aparecer al buscar en la venta. Sus facturas no cambian.'),

            Textarea::make('notas')
                ->label('Notas')
                ->rows(2)
                ->maxLength(500)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Cliente')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),

                TextColumn::make('rtn')
                    ->label('RTN')
                    ->searchable()
                    ->copyable()
                    ->fontFamily('mono')
                    ->placeholder('Sin RTN')
                    // Formateado para leerlo, copiable en crudo para pegarlo.
                    ->formatStateUsing(fn (Cliente $record): string => $record->rtnFormateado() ?? '—'),

                TextColumn::make('dni')
                    ->label('Identidad')
                    ->searchable()
                    ->fontFamily('mono')
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : Cliente::formatearDni($state)),

                TextColumn::make('telefono')
                    ->label('Teléfono')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('saldo_credito')
                    ->label('Debe')
                    ->alignEnd()
                    ->sortable()
                    ->color(fn (Cliente $record): string => Dinero::comparar($record->saldo_credito, '0') > 0 ? 'danger' : 'gray')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),

                TextColumn::make('ventas_count')
                    ->label('Facturas')
                    ->counts('ventas')
                    ->alignCenter()
                    ->badge(),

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
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageClientes::route('/'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['nombre', 'rtn', 'dni'];
    }
}
