<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cais\Schemas;

use App\Models\Cai;
use App\Models\Tienda;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Formulario del CAI.
 *
 * Todo lo de acá se COPIA de la resolución del SAR. El formulario valida el
 * formato para que un dedazo no llegue al papel —un CAI mal transcrito
 * invalida cada factura que se imprima con él— pero no completa nada solo:
 * inventarle un rango a un documento fiscal no es una comodidad, es un
 * problema.
 */
class CaiForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Autorización del SAR')
                ->description('Copiá los datos exactamente como figuran en la resolución. Un carácter distinto invalida todas las facturas que se emitan.')
                ->icon('heroicon-o-document-check')
                ->schema([
                    Select::make('tienda_id')
                        ->label('Tienda')
                        ->options(fn (): array => Tienda::query()->orderBy('nombre')->pluck('nombre', 'id')->all())
                        ->required()
                        ->searchable()
                        ->helperText('Cada sucursal tiene su propio CAI y su propio punto de emisión.'),

                    TextInput::make('codigo')
                        ->label('CAI')
                        ->required()
                        ->maxLength(41)
                        ->placeholder('A1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-01')
                        ->rules(['regex:/^[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{2}$/'])
                        ->validationMessages([
                            'regex' => 'Formato inválido. Son 32 caracteres hexadecimales en MAYÚSCULAS: XXXXXX-XXXXXX-XXXXXX-XXXXXX-XXXXXX-XX.',
                        ])
                        ->columnSpanFull(),

                    DatePicker::make('fecha_limite_emision')
                        ->label('Fecha límite de emisión')
                        ->required()
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->helperText('Pasada esta fecha el CAI no autoriza nada, aunque queden números sin usar.'),
                ])
                ->columns(2),

            Section::make('Número de documento')
                ->description('Los tres segmentos arman el número fiscal junto al correlativo: 000-001-01-00000001.')
                ->icon('heroicon-o-hashtag')
                ->schema([
                    /*
                     * El SAR autoriza un CAI por TIPO de documento (4-dic-2026):
                     * las notas de crédito de las devoluciones salen de su propio
                     * rango, no del de las facturas.
                     */
                    Select::make('uso')
                        ->label('Para qué documento')
                        ->options(['factura' => 'Facturas', 'nota_credito' => 'Notas de crédito (devoluciones)'])
                        ->default('factura')
                        ->required()
                        ->native(false)
                        ->helperText('Puede haber uno activo de cada tipo.'),

                    Grid::make(3)->schema([
                        TextInput::make('establecimiento')
                            ->label('Establecimiento')
                            ->required()
                            ->length(3)
                            ->mask('999')
                            ->placeholder('000')
                            ->rules(['regex:/^[0-9]{3}$/']),

                        TextInput::make('punto_emision')
                            ->label('Punto de emisión')
                            ->required()
                            ->length(3)
                            ->mask('999')
                            ->placeholder('001')
                            ->rules(['regex:/^[0-9]{3}$/'])
                            ->helperText('La caja. Dos cajas del mismo local llevan puntos distintos.'),

                        TextInput::make('tipo_documento')
                            ->label('Tipo de documento')
                            ->required()
                            ->length(2)
                            ->mask('99')
                            ->default('01')
                            ->rules(['regex:/^[0-9]{2}$/'])
                            ->helperText('El del documento que autorizó el SAR (01 = factura).'),
                    ]),
                ]),

            Section::make('Rango autorizado')
                ->description('El SAR autoriza una cantidad concreta de documentos. Cuando se acaba, el sistema deja de facturar: emitir fuera del rango es emitir algo que el SAR no reconoce.')
                ->icon('heroicon-o-queue-list')
                ->schema([
                    Grid::make(3)->schema([
                        TextInput::make('rango_desde')
                            ->label('Desde')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->default(1),

                        TextInput::make('rango_hasta')
                            ->label('Hasta')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->gte('rango_desde'),

                        TextInput::make('ultimo_emitido')
                            ->label('Último emitido')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->default(0)
                            ->helperText('0 si el CAI está sin estrenar. Solo se toca al migrar desde otro sistema.'),
                    ]),
                ]),

            Section::make('Estado')
                ->icon('heroicon-o-power')
                ->schema([
                    Toggle::make('activo')
                        ->label('CAI activo')
                        ->default(true)
                        ->onColor('success')
                        ->offColor('danger')
                        // Lo hace cumplir un índice único parcial en la base:
                        // dos CAI activos serían dos series corriendo a la vez
                        // y números repetidos ante el SAR.
                        ->helperText('Uno activo por tipo de documento. Los vencidos se conservan apagados para poder reimprimir.'),
                ]),
        ]);
    }

    /**
     * Resumen legible del estado de un CAI, para el listado y los avisos.
     */
    public static function estado(Cai $cai): string
    {
        if ($cai->estaVencido()) {
            return 'Vencido el '.$cai->fecha_limite_emision->format('d/m/Y');
        }

        if ($cai->estaAgotado()) {
            return 'Agotado — no quedan números';
        }

        return $cai->disponibles().' disponibles · vence en '.$cai->diasParaVencer().' días';
    }
}
