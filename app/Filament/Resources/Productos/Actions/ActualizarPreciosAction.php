<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Actions;

use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Models\Producto;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use App\Support\Negocio;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * «Actualizar» precios desde la tabla (14-dic-2026, "que tenga este mismo
 * estilo por si solo quiere modificar precios de manera rápida"). Una fila
 * por presentación que se vende: costo, ganancia %, precio con ISV y lo que
 * gana. Con ganancia, el precio sale solo y las entradas lo siguen
 * ajustando; con la ganancia vacía, el precio queda fijo.
 */
class ActualizarPreciosAction
{
    public static function make(): Action
    {
        return Action::make('actualizarPrecios')
            ->label('Actualizar')
            ->icon('heroicon-o-currency-dollar')
            ->color('warning')
            ->button()
            ->outlined()
            ->tooltip('Actualizar precio')
            ->modalHeading(fn (?Producto $record): string => $record->nombre ?? 'Precios')
            ->modalDescription('Con ganancia %, el precio sale del costo y cada entrada lo ajusta. Ganancia vacía: el precio queda fijo. Queda en el historial.')
            ->modalSubmitActionLabel('Guardar precios')
            ->modalWidth('4xl')
            ->visible(fn (?Producto $record): bool => $record instanceof Producto && Auth::user()?->can('update', $record) === true)
            ->fillForm(fn (?Producto $record): array => $record instanceof Producto ? self::estado($record) : [])
            ->schema(fn (?Producto $record): array => $record instanceof Producto ? self::filas($record) : [])
            ->action(function (array $data, ?Producto $record): void {
                if ($record instanceof Producto) {
                    self::guardar($record, $data);
                }
            });
    }

    /**
     * @return list<Variante>
     */
    private static function vendibles(Producto $producto): array
    {
        return array_values($producto->variantes()
            ->where('activo', true)
            ->where('se_vende', true)
            ->with('existencias:id,variante_id,costo_promedio')
            ->orderByRaw('variante_base_id is not null')
            ->orderBy('factor_base')
            ->get()
            ->all());
    }

    /**
     * El costo sin ISV de la presentación: el de su unidad por lo que trae.
     * Con las hermanas ya cargadas (el listado), sin ir a la base.
     *
     * @param iterable<Variante> $hermanas
     */
    public static function costoDe(Variante $variante, iterable $hermanas = []): ?string
    {
        $unidad = $variante;

        if ($variante->variante_base_id !== null) {
            $unidad = null;

            foreach ($hermanas as $hermana) {
                if ($hermana->id === $variante->variante_base_id) {
                    $unidad = $hermana;
                }
            }

            $unidad ??= Variante::query()->with('existencias:id,variante_id,costo_promedio')->find($variante->variante_base_id);
        }

        if (! $unidad instanceof Variante) {
            return null;
        }

        $promedio = $unidad->existencias->first()?->costo_promedio;
        $costo = is_numeric($promedio) && Dinero::comparar((string) $promedio, '0') > 0 ? (string) $promedio : (string) $unidad->costo;

        if (Dinero::comparar($costo, '0') <= 0) {
            return null;
        }

        return $variante->variante_base_id !== null ? Dinero::multiplicar($costo, $variante->factor_base) : $costo;
    }

    /**
     * @return array<string, mixed>
     */
    private static function estado(Producto $producto): array
    {
        $estado = ['ganancia' => [], 'precio' => []];

        foreach (self::vendibles($producto) as $variante) {
            $estado['ganancia'][$variante->id] = $variante->ganancia !== null ? self::sinCeros((string) $variante->ganancia) : (is_numeric($producto->ganancia) ? self::sinCeros((string) $producto->ganancia) : null);
            $estado['precio'][$variante->id] = Dinero::redondear((string) $variante->precio_venta);
        }

        return $estado;
    }

    /**
     * @return list<Grid>
     */
    private static function filas(Producto $producto): array
    {
        $veCosto = ExistenciaResource::canViewAny();
        $filas = [];

        foreach (self::vendibles($producto) as $variante) {
            $id = $variante->id;
            $costo = self::costoDe($variante);
            $tasa = (string) $variante->tasa_isv;
            $nombre = $variante->nombre_variante ?? 'Única';
            $costoTexto = $costo === null
                ? '<span class="text-gray-400">sin costo todavía</span>'
                : '<span class="text-xs text-gray-500">'.(Negocio::actual()->costoConIsv() ? 'con ISV ' : '').'</span><b>'.e(Dinero::formatear(CostoConIsv::paraMostrar($costo, $tasa))).'</b>';

            $filas[] = Grid::make(['default' => 2, 'md' => 12])
                ->schema([
                    Text::make(new HtmlString('<span class="flex min-h-9 flex-col justify-center"><b class="text-sm text-gray-950 dark:text-white">'.e($nombre).'</b>'
                        .($veCosto ? '<span class="text-sm tabular-nums text-gray-700 dark:text-gray-300">'.$costoTexto.'</span>' : '').'</span>'))
                        ->columnSpan(['default' => 2, 'md' => 4]),
                    TextInput::make("ganancia.{$id}")
                        ->label('Ganancia %')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(1000)
                        ->suffix('%')
                        ->placeholder('Fijo')
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, mixed $state) use ($id, $costo, $tasa): void {
                            if ($costo !== null && is_numeric($state)) {
                                $set("precio.{$id}", PrecioSugeridoService::precioPara($costo, (string) $state, $tasa));
                            }
                        })
                        ->columnSpan(['default' => 1, 'md' => 2]),
                    TextInput::make("precio.{$id}")
                        ->label('Precio con ISV')
                        ->prefix('L')
                        ->required()
                        ->inputMode('decimal')
                        ->rules(['numeric', 'min:0.01'])
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($id, $costo, $tasa): void {
                            // Un precio a mano que no es el de la ganancia queda fijo.
                            $ganancia = $get("ganancia.{$id}");

                            if ($costo !== null && is_numeric($ganancia) && is_numeric($state)
                                && Dinero::comparar(PrecioSugeridoService::precioPara($costo, (string) $ganancia, $tasa), (string) $state) !== 0) {
                                $set("ganancia.{$id}", null);
                            }
                        })
                        ->columnSpan(['default' => 1, 'md' => 3]),
                    Text::make(fn (Get $get): HtmlString => self::gana($get("precio.{$id}"), $costo, $tasa, $veCosto))
                        ->columnSpan(['default' => 2, 'md' => 3]),
                ]);
        }

        return $filas;
    }

    private static function gana(mixed $precio, ?string $costo, string $tasa, bool $veCosto): HtmlString
    {
        if (! $veCosto || $costo === null || ! is_numeric($precio)) {
            return new HtmlString('');
        }

        $ganancia = Dinero::restar(Dinero::dividir((string) $precio, Dinero::sumar('1', $tasa)), $costo);
        $color = Dinero::esNegativo($ganancia) ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400';

        return new HtmlString('<span class="flex min-h-9 items-end pb-2 text-sm font-semibold '.$color.'">'
            .(Dinero::esNegativo($ganancia) ? 'Pierde ' : 'Gana ').e(Dinero::formatear(ltrim(Dinero::redondear($ganancia), '-'))).'</span>');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function guardar(Producto $producto, array $data): void
    {
        $usuario = Auth::user();
        $cambiados = 0;

        DB::transaction(function () use ($producto, $data, $usuario, &$cambiados): void {
            foreach (self::vendibles($producto) as $variante) {
                $precio = $data['precio'][$variante->id] ?? null;
                $ganancia = $data['ganancia'][$variante->id] ?? null;

                if (! is_numeric($precio)) {
                    continue;
                }

                $antes = (string) $variante->precio_venta;
                $variante->update([
                    'precio_venta' => Dinero::redondear((string) $precio),
                    'ganancia'     => is_numeric($ganancia) ? (string) $ganancia : null,
                ]);

                if (Dinero::comparar($antes, (string) $precio) !== 0) {
                    activity('precios')
                        ->performedOn($variante)
                        ->causedBy($usuario)
                        ->event('updated')
                        ->withChanges(['attributes' => ['precio_venta' => Dinero::redondear((string) $precio)], 'old' => ['precio_venta' => $antes]])
                        ->withProperties(['motivo' => 'Precio cambiado desde la tabla de productos'])
                        ->log('Precio actualizado');

                    $cambiados++;
                }
            }
        });

        Notification::make()
            ->title($cambiados === 0 ? 'Precios guardados' : ($cambiados === 1 ? '1 precio cambiado' : "{$cambiados} precios cambiados"))
            ->body($cambiados > 0 ? 'Acordate de cambiar la etiqueta del estante.' : null)
            ->success()
            ->send();
    }

    private static function sinCeros(string $valor): string
    {
        $redondo = Dinero::redondear($valor);

        return str_contains($redondo, '.') ? rtrim(rtrim($redondo, '0'), '.') : $redondo;
    }
}
