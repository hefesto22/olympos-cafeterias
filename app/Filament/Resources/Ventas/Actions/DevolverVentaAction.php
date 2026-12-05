<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Actions;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Enums\EstadoVenta;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaLinea;
use App\Services\Venta\DevolverVentaService;
use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Devolver productos de una venta cobrada (4-dic-2026).
 *
 * Una fila por línea con lo que todavía se puede devolver. Se escribe cuánto
 * vuelve de cada una y si va al estante o es dañado. El efectivo sale de la
 * caja abierta; con factura, sale nota de crédito. Al terminar se imprime el
 * comprobante solo, como el ticket.
 */
final class DevolverVentaAction
{
    /** @var array<string, string> */
    public const MOTIVOS = [
        'Producto en mal estado'   => 'Producto en mal estado',
        'Producto vencido'         => 'Producto vencido',
        'Se equivocó de producto'  => 'Se equivocó de producto',
        'La clienta se arrepintió' => 'La clienta se arrepintió',
        'Cobro de más'             => 'Cobro de más',
    ];

    public static function make(): Action
    {
        return Action::make('devolver')
            ->label('Devolver productos')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->visible(fn (?Venta $record): bool => $record instanceof Venta
                && $record->estado === EstadoVenta::Cobrada
                && Auth::user()?->can(Permisos::devolverVenta()) === true
                && self::lineasDevolvibles($record) !== [])
            ->modalHeading(fn (?Venta $record): string => 'Devolver de la venta '.($record->numero ?? ''))
            ->modalDescription(fn (?Venta $record): string => 'El efectivo sale de la caja abierta y el arqueo lo descuenta. '
                .($record?->numero_fiscal !== null
                    ? 'La venta fue con factura: sale NOTA DE CRÉDITO.'
                    : 'La venta fue con recibo: sale constancia de devolución.'))
            ->modalSubmitActionLabel('Devolver e imprimir')
            ->modalWidth('3xl')
            ->fillForm(fn (?Venta $record): array => [
                'clave'  => (string) Str::uuid(),
                'lineas' => $record instanceof Venta ? self::lineasDevolvibles($record) : [],
            ])
            ->schema([
                Hidden::make('clave'),
                Repeater::make('lineas')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->columns(['default' => 2, 'md' => 4])
                    ->schema([
                        Hidden::make('venta_linea_id'),
                        TextEntry::make('producto')
                            ->label('Producto')
                            ->state(fn (Get $get): string => (string) $get('descripcion'))
                            ->columnSpan(['default' => 2, 'md' => 2]),
                        TextInput::make('cantidad')
                            ->label(fn (Get $get): string => 'Devolver (hasta '.$get('disponible').')')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(fn (Get $get): float => (float) $get('disponible_numero'))
                            ->default('0'),
                        Toggle::make('al_estante')
                            ->label('Vuelve al estante')
                            ->helperText('Apagado = dañado: no vuelve al inventario.')
                            ->default(true)
                            ->inline(false),
                    ]),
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
            ->action(function (?Venta $record, array $data, Component $livewire): void {
                if (! $record instanceof Venta) {
                    return;
                }

                /** @var User $usuario */
                $usuario = Auth::user();

                $lineas = [];

                foreach ((array) ($data['lineas'] ?? []) as $fila) {
                    $lineas[(int) $fila['venta_linea_id']] = [
                        'cantidad'   => (string) ($fila['cantidad'] ?? '0'),
                        'al_estante' => (bool) ($fila['al_estante'] ?? true),
                    ];
                }

                $detalle = trim((string) ($data['detalle'] ?? ''));
                $motivo = (string) $data['motivo'].($detalle === '' ? '' : ': '.$detalle);

                try {
                    $devolucion = app(DevolverVentaService::class)->devolver($record, $usuario, $lineas, $motivo, (string) $data['clave']);
                } catch (GrupoOlympoException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $record->refresh();

                // 5-dic-2026: lo fiado baja el saldo; solo el resto se entrega.
                $aCredito = Dinero::esCero($devolucion->a_credito)
                    ? null
                    : Dinero::formatear($devolucion->a_credito).' se rebajaron de su cuenta de crédito.';

                Notification::make()
                    ->title(Dinero::esCero($devolucion->enEfectivo())
                        ? 'Devolución '.$devolucion->numero.': no se entrega efectivo'
                        : 'Devolución '.$devolucion->numero.': entregar '.Dinero::formatear($devolucion->enEfectivo()))
                    ->body(implode(' ', array_filter([
                        $aCredito,
                        $devolucion->esNotaDeCredito()
                            ? 'Nota de crédito '.$devolucion->numero_fiscal
                            : ($record->numero_fiscal !== null ? 'No hay CAI de notas de crédito vigente: salió constancia interna.' : null),
                    ])) ?: null)
                    ->success()
                    ->persistent()
                    ->send();

                $livewire->dispatch('imprimir-documento', url: route('venta.devolucion', $devolucion));
            });
    }

    /**
     * Las líneas con algo por devolver, listas para el formulario.
     *
     * @return array<int, array{venta_linea_id: int, descripcion: string, disponible: string, disponible_numero: string, cantidad: string, al_estante: bool}>
     */
    public static function lineasDevolvibles(Venta $venta): array
    {
        $filas = [];

        foreach ($venta->lineas()->with('devoluciones:id,venta_linea_id,cantidad')->get() as $linea) {
            /** @var VentaLinea $linea */
            $devuelto = '0';

            foreach ($linea->devoluciones as $previa) {
                $devuelto = Dinero::sumar($devuelto, $previa->cantidad);
            }

            $disponible = Dinero::redondear(Dinero::restar($linea->cantidad, $devuelto), Cantidad::ESCALA);

            if (Dinero::comparar($disponible, '0', Cantidad::ESCALA) <= 0) {
                continue;
            }

            $filas[] = [
                'venta_linea_id'    => $linea->id,
                'descripcion'       => $linea->descripcion,
                'disponible'        => Cantidad::formatear($disponible),
                'disponible_numero' => $disponible,
                'cantidad'          => '0',
                'al_estante'        => true,
            ];
        }

        return $filas;
    }
}
