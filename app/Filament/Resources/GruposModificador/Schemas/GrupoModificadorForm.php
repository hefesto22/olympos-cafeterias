<?php

declare(strict_types=1);

namespace App\Filament\Resources\GruposModificador\Schemas;

use App\Filament\Schemas\Components\MontoField;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

/**
 * Formulario del grupo de extras (§10).
 *
 * Las tres decisiones que importan y por qué están donde están:
 *
 * 1. Las OPCIONES se editan en una tabla dentro del mismo formulario. Subir
 *    la leche de almendra de 20 a 25 tiene que ser un campo, no una
 *    navegación.
 * 2. El ALCANCE es una lista de tipos de producto, no de productos. Es lo que
 *    hace que enganchar "Tipo de leche" una vez alcance para todo el café.
 * 3. Las REGLAS (mínimo y máximo) definen cómo se pinta el grupo en la venta:
 *    máximo 1 se comporta como radio, más de 1 como casillas. El mínimo lo
 *    vuelve obligatorio y abre el modal solo al agregar el producto.
 */
class GrupoModificadorForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('grupo')
                ->persistTabInQueryString()
                ->columnSpanFull()
                ->tabs([
                    self::tabIdentificacion(),
                    self::tabOpciones(),
                    self::tabAlcance(),
                    self::tabEstado(),
                ]),
        ]);
    }

    private static function tabIdentificacion(): Tab
    {
        return Tab::make('Identificación')
            ->icon('heroicon-o-identification')
            ->schema([
                Section::make('Datos del grupo')
                    ->description('El título que la cajera lee arriba de las opciones.')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->aside()
                    ->schema([
                        TextInput::make('nombre')
                            ->label('Nombre')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('Tipo de leche')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (?string $state, Set $set) => $set('slug', Str::slug((string) $state))),

                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Identificador interno. Los seeders de perfil lo usan para no duplicar grupos.'),

                        TextInput::make('orden')
                            ->label('Orden')
                            ->numeric()
                            ->default(0)
                            ->minValue(0)
                            ->required()
                            ->helperText('Menor primero. Es el orden en que aparecen los grupos en el modal de la venta.'),
                    ]),

                Section::make('Reglas de selección')
                    ->description('Cuántas opciones puede marcar la cajera. Define también cómo se dibuja el grupo.')
                    ->icon('heroicon-o-check-circle')
                    ->aside()
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('min_selecciones')
                                ->label('Mínimo')
                                ->numeric()
                                ->default(0)
                                ->minValue(0)
                                ->required()
                                ->helperText('1 o más lo vuelve obligatorio: el modal se abre solo al agregar el producto.'),

                            TextInput::make('max_selecciones')
                                ->label('Máximo')
                                ->numeric()
                                ->default(1)
                                ->minValue(1)
                                ->required()
                                // El máximo lo hace cumplir el servidor en la
                                // pantalla de venta, no la vista: si viniera
                                // del cliente, se saltaría manipulando el DOM.
                                ->helperText('1 se pinta como radio (elegí una). Más de 1, como casillas.'),
                        ]),
                    ]),
            ]);
    }

    private static function tabOpciones(): Tab
    {
        return Tab::make('Opciones')
            ->icon('heroicon-o-list-bullet')
            ->schema([
                Section::make('Lo que la clienta puede pedir')
                    ->description('El precio INCLUYE ISV, igual que el del producto (§8.3 #2). El extra no tiene tasa propia: hereda la de la bebida.')
                    ->icon('heroicon-o-currency-dollar')
                    ->schema([
                        Repeater::make('modificadores')
                            ->relationship()
                            ->label('')
                            ->addActionLabel('Agregar opción')
                            ->orderColumn('orden')
                            ->reorderable()
                            ->defaultItems(1)
                            ->table([
                                TableColumn::make('Opción'),
                                TableColumn::make('Cargo extra')->width('12rem'),
                                TableColumn::make('Activa')->width('6rem')->alignCenter(),
                            ])
                            ->schema([
                                TextInput::make('nombre')
                                    ->label('Opción')
                                    ->required()
                                    ->maxLength(255)
                                    ->placeholder('Leche de almendra'),

                                MontoField::make('precio_extra', 'Cargo extra')
                                    ->default('0.00'),

                                Toggle::make('activo')
                                    ->label('Activa')
                                    ->default(true)
                                    ->inline(false),
                            ])
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function tabAlcance(): Tab
    {
        return Tab::make('Alcance')
            ->icon('heroicon-o-link')
            ->schema([
                Section::make('A qué tipos de producto se ofrece')
                    ->description('Se engancha al TIPO, no al producto: marcar "bebida caliente" alcanza para los 30 cafés del menú, y para los que se carguen mañana.')
                    ->icon('heroicon-o-squares-plus')
                    ->schema([
                        CheckboxList::make('tiposProducto')
                            ->relationship('tiposProducto', 'nombre')
                            ->label('')
                            ->bulkToggleable()
                            ->columns(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function tabEstado(): Tab
    {
        return Tab::make('Estado')
            ->icon('heroicon-o-power')
            ->schema([
                Section::make('Disponibilidad')
                    ->icon('heroicon-o-power')
                    ->aside()
                    ->schema([
                        Toggle::make('activo')
                            ->label('Grupo activo')
                            ->default(true)
                            ->onColor('success')
                            ->offColor('danger')
                            ->helperText('Apagado deja de ofrecerse en la pantalla de venta. Las ventas viejas conservan los extras que ya cobraron (§8.4).'),
                    ]),
            ]);
    }
}
