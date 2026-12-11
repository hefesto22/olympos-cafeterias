<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tiendas\Schemas;

use App\Enums\ModoVenta;
use App\Filament\Schemas\Components\MontoField;
use App\Filament\Schemas\Components\RTNField;
use App\Filament\Schemas\Components\TelefonoHondurasField;
use App\Support\Negocio;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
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
                    self::tabCaja(),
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
                            ->helperText('Va en la URL del '.Negocio::actual()->texto('catalogo').' público. Cambiarlo mata los QR ya impresos.'),
                    ]),

                Section::make('Contacto')
                    ->description('Aparece en el ticket y en el '.Negocio::actual()->texto('catalogo').' digital.')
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
                            ->live()
                            ->helperText('Apagado, el documento sale como TICKET INTERNO con la leyenda "NO VÁLIDO PARA CRÉDITO FISCAL". Encenderlo sin tener el CAI emitido por el SAR es un problema fiscal, no un detalle de la pantalla (§8.5).'),

                        Toggle::make('factura_a_pedido')
                            ->label('La cajera elige factura o recibo en cada venta')
                            ->default(fn (): bool => (bool) Negocio::actual()->presetDe('factura_a_pedido', false))
                            ->visible(fn (Get $get): bool => (bool) $get('cai_activo'))
                            ->helperText('Apagado, toda venta sale como factura con CAI. Encendido, la cajera marca en el cobro si la clienta pidió factura; si no, sale recibo interno. Emitir recibo teniendo CAI depende del régimen fiscal del negocio: confirmalo con el contador antes de encenderlo.'),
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

                        Toggle::make('imprimir_al_cobrar')
                            ->label('Imprimir el ticket al cobrar')
                            ->default(true)
                            ->helperText('Al confirmar el cobro se abre la impresión sola. En la PC de la caja sale directo a la impresora térmica, sin preguntar.'),

                        Toggle::make('mayusculas')
                            ->label('Escribir todo en mayúsculas')
                            ->default(fn (): bool => (bool) Negocio::actual()->presetDe('mayusculas', false))
                            ->helperText('Productos, sabores, categorías, marcas, proveedores y clientes se guardan en mayúsculas. Los códigos de barras quedan como vienen.'),

                        MontoField::make('redondeo_efectivo', 'Redondeo en efectivo')
                            ->default('0.00')
                            ->helperText('Dejalo en 0.00 salvo que la tienda redondee el vuelto a la moneda más chica que maneja.'),
                    ]),
            ]);
    }

    /**
     * Cómo trabaja el mostrador. El default sale del tipo de negocio de la
     * instalación (config/pos.php): la cafetería toca tarjetas, la abarrotería
     * escanea.
     */
    private static function tabCaja(): Tab
    {
        return Tab::make('Caja')
            ->icon('heroicon-o-calculator')
            ->schema([
                Section::make('Pantalla de venta')
                    ->description('Cómo arma el carrito la cajera.')
                    ->icon('heroicon-o-shopping-cart')
                    ->aside()
                    ->schema([
                        Radio::make('modo_venta')
                            ->label('Modo de venta')
                            ->options(ModoVenta::opciones())
                            ->descriptions(array_combine(
                                ModoVenta::valores(),
                                array_map(static fn (ModoVenta $m): string => $m->descripcion(), ModoVenta::cases()),
                            ))
                            ->default(fn (): string => Negocio::actual()->modoVentaPorDefecto()->value)
                            ->required(),
                    ]),
            ]);
    }

    private static function tabMenu(): Tab
    {
        return Tab::make(Negocio::actual()->texto('catalogo_digital'))
            ->icon('heroicon-o-qr-code')
            ->schema([
                Section::make('Vitrina pública')
                    ->description('La única ruta del sistema expuesta a internet abierto (§9.G). Todo lo de acá decide qué ve alguien que escanea el QR de la puerta.')
                    ->icon('heroicon-o-globe-alt')
                    ->aside()
                    ->schema([
                        Toggle::make('catalogo_activo')
                            ->label(Negocio::actual()->textoTitulo('catalogo').' público encendido')
                            ->default(fn (): bool => (bool) Negocio::actual()->presetDe('catalogo_activo', false))
                            ->onColor('success')
                            ->helperText('Apagado, el enlace deja de responder. El QR impreso sigue siendo válido: se vuelve a encender cuando la dueña quiera.'),

                        Toggle::make('catalogo_publicar_por_defecto')
                            ->label('Publicar los productos nuevos automáticamente')
                            ->default(fn (): bool => (bool) Negocio::actual()->presetDe('catalogo_publicar_por_defecto', false))
                            ->helperText('En una cafetería, todo lo que entra al menú es público. En una perfumería, la dueña publica uno por uno (D7).'),

                        Toggle::make('indexable')
                            ->label('Dejar que Google lo indexe')
                            ->helperText('Apagado, el '.Negocio::actual()->texto('catalogo').' sigue siendo público pero pide a los buscadores no listarlo.'),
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
                    ->description('Solo aplica a los productos que llevan inventario. En una cafetería no lo lleva ninguno (C1).')
                    ->icon('heroicon-o-archive-box')
                    ->aside()
                    ->schema([
                        Toggle::make('permitir_existencia_negativa')
                            ->label('Permitir vender sin existencia')
                            ->default(fn (): bool => (bool) Negocio::actual()->presetDe('permitir_existencia_negativa', false))
                            ->onColor('warning')
                            ->helperText('Encendido, la venta pasa igual y el movimiento queda marcado para conteo. Nunca es un descuido silencioso: es una decisión de la dueña (§8.3 #6).'),
                    ]),
            ]);
    }
}
