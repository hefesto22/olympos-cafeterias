<?php

declare(strict_types=1);

namespace App\Filament\Resources\TiposProducto\Schemas;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

/**
 * Formulario del tipo de producto (§10).
 *
 * ── La distinción que define el inventario ───────────────────────────────
 * "Genera variante" es la única pregunta que importa acá:
 *
 *   · SÍ  → cada valor multiplica el inventario. Tamaño 8/12/16 oz crea tres
 *           variantes con su propio precio, su propio SKU y su propia
 *           existencia.
 *   · NO  → describe el producto y nada más. "Origen del grano: Copán" no
 *           debe crear una variante por origen.
 *
 * Marcarlo mal es lo que produce catálogos de 400 variantes que nadie
 * mantiene, así que el helperText lo explica con un ejemplo y no con teoría.
 */
class TipoProductoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('tipo')
                ->persistTabInQueryString()
                ->columnSpanFull()
                ->tabs([
                    self::tabIdentificacion(),
                    self::tabAtributos(),
                    self::tabEstado(),
                ]),
        ]);
    }

    private static function tabIdentificacion(): Tab
    {
        return Tab::make('Identificación')
            ->icon('heroicon-o-identification')
            ->schema([
                Section::make('Datos del tipo')
                    ->description('Agrupa productos que se describen con los mismos atributos.')
                    ->icon('heroicon-o-squares-plus')
                    ->aside()
                    ->schema([
                        TextInput::make('nombre')
                            ->label('Nombre')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('Bebida caliente')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (?string $state, Set $set) => $set('slug', Str::slug((string) $state))),

                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Los seeders de perfil lo usan para enganchar extras y no duplicar tipos.'),

                        TextInput::make('orden')
                            ->label('Orden')
                            ->numeric()
                            ->default(0)
                            ->minValue(0)
                            ->required(),
                    ]),
            ]);
    }

    private static function tabAtributos(): Tab
    {
        return Tab::make('Atributos')
            ->icon('heroicon-o-list-bullet')
            ->schema([
                Section::make('Cómo se describe este tipo')
                    ->description('Un atributo que genera variante multiplica el inventario. Uno informativo solo describe. Marcarlo mal es lo que produce catálogos de 400 variantes que nadie mantiene.')
                    ->icon('heroicon-o-rectangle-stack')
                    ->schema([
                        Repeater::make('atributos')
                            ->relationship()
                            ->label('')
                            ->addActionLabel('Agregar atributo')
                            ->orderColumn('orden')
                            ->reorderable()
                            ->itemLabel(fn (array $state): ?string => isset($state['nombre']) ? (string) $state['nombre'] : null)
                            ->collapsible()
                            ->columns(2)
                            ->schema([
                                TextInput::make('nombre')
                                    ->label('Atributo')
                                    ->required()
                                    ->maxLength(255)
                                    ->placeholder('Tamaño'),

                                Toggle::make('genera_variante')
                                    ->label('Genera variante')
                                    ->default(true)
                                    ->onColor('success')
                                    ->helperText('Encendido: cada valor crea una variante con su precio y su SKU. Apagado: solo describe el producto.'),

                                /*
                                 * Repeater simple: una lista de textos y nada
                                 * más. Un repeater completo con un solo campo
                                 * agrega dos clics por valor, y acá se cargan
                                 * cinco o seis seguidos.
                                 */
                                Repeater::make('valores')
                                    ->relationship()
                                    ->label('Valores posibles')
                                    ->simple(
                                        TextInput::make('valor')
                                            ->required()
                                            ->maxLength(255)
                                            ->placeholder('12 oz')
                                    )
                                    ->addActionLabel('Agregar valor')
                                    ->orderColumn('orden')
                                    ->reorderable()
                                    ->columnSpanFull(),
                            ])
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
                            ->label('Tipo activo')
                            ->default(true)
                            ->onColor('success')
                            ->offColor('danger')
                            ->helperText('Apagado deja de ofrecerse al crear productos. Los que ya existen no cambian.'),
                    ]),
            ]);
    }
}
