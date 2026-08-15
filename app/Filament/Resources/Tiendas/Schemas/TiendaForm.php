<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tiendas\Schemas;

use App\Filament\Schemas\Components\MontoField;
use App\Filament\Schemas\Components\RTNField;
use App\Filament\Schemas\Components\TelefonoHondurasField;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

/**
 * Formulario de la tienda (§10).
 *
 * ── El código NO se edita después de crear (§10.3) ───────────────────────
 * Es el prefijo del correlativo: PRINCIPAL-000001. Cambiarlo con ventas ya
 * emitidas parte la serie en dos y deja un histórico que no se puede
 * justificar ante el SAR. Queda `disabledOn('edit')` con el helperText que
 * explica por qué, no simplemente bloqueado.
 */
class TiendaForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('tienda')
                ->persistTabInQueryString()
                ->columnSpanFull()
                ->tabs([
                    self::tabIdentificacion(),
                    self::tabFacturacion(),
                    self::tabMenu(),
                    self::tabEstado(),
                ]),
        ]);
    }

    private static function tabIdentificacion(): Tab
    {
        return Tab::make('Identificación')
            ->icon('heroicon-o-identification')
            ->schema([
                Section::make('Datos de la sucursal')
                    ->description('El nombre y el código con que se identifica esta caja en todo el sistema.')
                    ->icon('heroicon-o-building-storefront')
                    ->aside()
                    ->schema([
                        TextInput::make('nombre')
                            ->label('Nombre')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('Sucursal Centro')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (?string $state, Set $set) => $set('slug', Str::slug((string) $state))),

                        TextInput::make('codigo')
                            ->label('Código')
                            ->required()
                            ->maxLength(30)
                            ->unique(ignoreRecord: true)
                            ->placeholder('CENTRO')
                            ->disabledOn('edit')
                            ->helperText('Es el prefijo del correlativo: CENTRO-000001. No se puede cambiar después de crear la tienda, porque partiría en dos la numeración ya emitida.'),

                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Va en la URL del menú público. Cambiarlo mata los QR ya impresos.'),
                    ]),

                Section::make('Contacto')
                    ->description('Aparece en el ticket y en el menú digital.')
                    ->icon('heroicon-o-phone')
                    ->aside()
                    ->schema([
                        TelefonoHondurasField::make('telefono', 'Teléfono'),
                        TelefonoHondurasField::make('whatsapp', 'WhatsApp'),

                        Textarea::make('direccion')
                            ->label('Dirección')
                            ->rows(2)
                            ->maxLength(500),
                    ]),
            ]);
    }

    private static function tabFacturacion(): Tab
    {
        return Tab::make('Facturación')
            ->icon('heroicon-o-receipt-percent')
            ->schema([
                Section::make('Datos fiscales')
                    ->description('Lo que la ley obliga a imprimir en el documento.')
                    ->icon('heroicon-o-document-check')
                    ->aside()
                    ->schema([
                        RTNField::make('rtn'),

                        Toggle::make('cai_activo')
                            ->label('CAI activo')
                            ->onColor('success')
                            ->offColor('warning')
                            ->helperText('Apagado, el documento sale como TICKET INTERNO con la leyenda "NO VÁLIDO PARA CRÉDITO FISCAL". Encenderlo sin tener el CAI emitido por el SAR es un problema fiscal, no un detalle de la pantalla (§8.5).'),
                    ]),

                Section::make('Impresión')
                    ->description('El ticket se arma para el ancho del papel: lo que no entra se corta (§8.7 #9).')
                    ->icon('heroicon-o-printer')
                    ->aside()
                    ->schema([
                        Select::make('ancho_ticket')
                            ->label('Ancho del papel')
                            ->options([
                                58 => '58 mm — ~32 caracteres por línea',
                                80 => '80 mm — ~48 caracteres por línea',
                            ])
                            ->default(80)
                            ->required()
                            ->native(false)
                            ->helperText('Medí el rollo, no la impresora. Con el ancho equivocado los nombres largos se parten y el ticket queda ilegible.'),

                        MontoField::make('redondeo_efectivo', 'Redondeo en efectivo')
                            ->default('0.00')
                            ->helperText('Dejalo en 0.00 salvo que la tienda redondee el vuelto a la moneda más chica que maneja.'),
                    ]),
            ]);
    }

    private static function tabMenu(): Tab
    {
        return Tab::make('Menú digital')
            ->icon('heroicon-o-qr-code')
            ->schema([
                Section::make('Vitrina pública')
                    ->description('La única ruta del sistema expuesta a internet abierto (§9.G). Todo lo de acá decide qué ve alguien que escanea el QR de la puerta.')
                    ->icon('heroicon-o-globe-alt')
                    ->aside()
                    ->schema([
                        Toggle::make('catalogo_activo')
                            ->label('Menú público encendido')
                            ->onColor('success')
                            ->helperText('Apagado, el enlace deja de responder. El QR impreso sigue siendo válido: se vuelve a encender cuando la dueña quiera.'),

                        Toggle::make('catalogo_publicar_por_defecto')
                            ->label('Publicar los productos nuevos automáticamente')
                            ->helperText('En una cafetería, todo lo que entra al menú es público. En una perfumería, la dueña publica uno por uno (D7).'),

                        Toggle::make('indexable')
                            ->label('Dejar que Google lo indexe')
                            ->helperText('Apagado, el menú sigue siendo público pero pide a los buscadores no listarlo.'),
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
                        Toggle::make('activa')
                            ->label('Tienda activa')
                            ->default(true)
                            ->onColor('success')
                            ->offColor('danger')
                            ->helperText('Una tienda inactiva no aparece en la pantalla de venta. Su histórico y sus correlativos quedan intactos.'),
                    ]),

                Section::make('Inventario')
                    ->description('Solo aplica a los productos que controlan existencia. En una cafetería no controla ninguno (C1).')
                    ->icon('heroicon-o-archive-box')
                    ->aside()
                    ->schema([
                        Toggle::make('permitir_existencia_negativa')
                            ->label('Permitir vender sin existencia')
                            ->onColor('warning')
                            ->helperText('Encendido, la venta pasa igual y el movimiento queda marcado para conteo. Nunca es un descuido silencioso: es una decisión de la dueña (§8.x #6).'),
                    ]),
            ]);
    }
}
