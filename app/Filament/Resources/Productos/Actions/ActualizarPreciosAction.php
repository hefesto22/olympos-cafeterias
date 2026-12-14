<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Actions;

use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * «Actualizar» precios desde la tabla (14-dic-2026, "que tenga este mismo
 * estilo por si solo quiere modificar precios de manera rápida"). Una fila
 * por presentación que se vende: costo, ganancia %, precio con ISV y lo que
 * gana. Con ganancia, el precio sale solo y las entradas lo siguen
 * ajustando; con la ganancia vacía, el precio queda fijo.
 *
 * También en Existencias (14-dic-2026, "en existencias es que debería de
 * manejarse eso de precios también"): ahí la fila es la existencia de un
 * sabor, y se ven solo sus presentaciones.
 */
class ActualizarPreciosAction
{
    public static function make(): Action
    {
        return self::accion(static fn (mixed $record): ?array => $record instanceof Producto ? [$record, null] : null, 'Precio cambiado desde la tabla de productos');
    }

    /** En la fila de Existencias: el producto y la unidad de ese sabor. */
    public static function deExistencia(): Action
    {
        return self::accion(
            static fn (mixed $record): ?array => $record instanceof Existencia && $record->variante->producto instanceof Producto ? [$record->variante->producto, $record->variante] : null,
            'Precio cambiado desde Existencias',
        );
    }

    /**
     * @param callable(mixed): ?array{0: Producto, 1: ?Variante} $de de qué producto es la fila, y de qué unidad si es una existencia
     */
    private static function accion(callable $de, string $motivo): Action
    {
        $producto = static fn (mixed $record): ?Producto => $de($record)[0] ?? null;
        $base = static fn (mixed $record): ?Variante => $de($record)[1] ?? null;

        return Action::make('actualizarPrecios')
            ->label('Actualizar')
            ->icon('heroicon-o-currency-dollar')
            ->color('warning')
            ->button()
            ->outlined()
            ->tooltip('Actualizar precio')
            ->modalHeading(fn (mixed $record): string => $producto($record)->nombre ?? 'Precios')
            ->modalDescription('Con ganancia %, el precio de venta sale del costo y cada entrada lo ajusta. Ganancia vacía: el precio de venta queda fijo. Queda en el historial.')
            ->modalSubmitActionLabel('Guardar precios')
            ->modalWidth('4xl')
            ->visible(fn (mixed $record): bool => ($p = $producto($record)) instanceof Producto && Auth::user()?->can('update', $p) === true)
            ->fillForm(fn (mixed $record): array => ($p = $producto($record)) instanceof Producto ? self::estado($p, $base($record)) : [])
            ->schema(fn (mixed $record): array => ($p = $producto($record)) instanceof Producto ? self::filas($p, $base($record)) : [])
            ->action(function (array $data, mixed $record) use ($producto, $base, $motivo): void {
                $p = $producto($record);

                if ($p instanceof Producto) {
                    self::guardar($p, $base($record), $data, $motivo);
                }
            });
    }

    /**
     * @return list<Variante>
     */
    private static function vendibles(Producto $producto, ?Variante $base = null): array
    {
        return array_values($producto->variantes()
            ->where('activo', true)
            ->where('se_vende', true)
            ->when($base !== null, static fn (Builder $q): Builder => $q->where(static fn (Builder $w): Builder => $w->whereKey($base?->id)->orWhere('variante_base_id', $base?->id)))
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
    private static function estado(Producto $producto, ?Variante $base = null): array
    {
        $estado = ['ganancia' => [], 'precio' => []];

        foreach (self::vendibles($producto, $base) as $variante) {
            $estado['ganancia'][$variante->id] = $variante->ganancia !== null ? self::sinCeros((string) $variante->ganancia) : (is_numeric($producto->ganancia) ? self::sinCeros((string) $producto->ganancia) : null);
            $estado['precio'][$variante->id] = Dinero::redondear((string) $variante->precio_venta);
        }

        return $estado;
    }

    /**
     * Una tabla como la de Alianza (14-dic-2026, "que aparezca bien detallado
     * el costo de cada cosa, el precio de venta"): cada presentación con lo
     * que trae y su ISV; el costo con y sin ISV; la ganancia; el precio de
     * venta con su desglose; y lo que gana.
     *
     * @return list<Grid>
     */
    private static function filas(Producto $producto, ?Variante $base = null): array
    {
        $veCosto = ExistenciaResource::canViewAny();
        $encabezado = static fn (string $texto, bool $derecha = false): Text => Text::make(new HtmlString(
            '<span class="block '.($derecha ? 'text-end' : '').' text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">'.e($texto).'</span>'
        ));

        $filas = [
            Grid::make(['default' => 12])
                ->schema([
                    $encabezado('Presentación')->columnSpan(3),
                    $encabezado($veCosto ? 'Costo' : '', derecha: true)->columnSpan(2),
                    $encabezado('Ganancia %')->columnSpan(2),
                    $encabezado('Precio de venta')->columnSpan(3),
                    $encabezado($veCosto ? 'Gana' : '', derecha: true)->columnSpan(2),
                ])
                ->extraAttributes(['class' => 'border-b border-gray-200 pb-2 dark:border-white/10']),
        ];

        foreach (self::vendibles($producto, $base) as $variante) {
            $id = $variante->id;
            $costo = self::costoDe($variante);
            $tasa = (string) $variante->tasa_isv;
            $exento = Dinero::comparar($tasa, '0') <= 0;
            $contenido = $variante->variante_base_id !== null ? $variante->contenidoEnTexto() : 'La que lleva la existencia';
            $isv = $exento ? 'Exento' : 'ISV '.rtrim(rtrim(Dinero::redondear(Dinero::multiplicar($tasa, '100')), '0'), '.').' %';

            $filas[] = Grid::make(['default' => 12])
                ->schema([
                    Text::make(new HtmlString(
                        '<span class="flex flex-col"><b class="text-sm text-gray-950 dark:text-white">'.e(mb_strtoupper($variante->nombre_variante ?? 'Única')).'</b>'
                        .'<span class="text-xs text-gray-500 dark:text-gray-400">'.e((string) $contenido).'</span>'
                        .'<span class="mt-1 w-fit rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">'.e($isv).'</span></span>'
                    ))->columnSpan(3),
                    Text::make(new HtmlString($veCosto ? self::costoEnDetalle($costo, $tasa, $exento) : ''))
                        ->columnSpan(2),
                    TextInput::make("ganancia.{$id}")
                        ->label('Ganancia de '.($variante->nombre_variante ?? 'la presentación'))
                        ->hiddenLabel()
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
                        ->columnSpan(2),
                    Group::make([
                        TextInput::make("precio.{$id}")
                            ->label('Precio de venta de '.($variante->nombre_variante ?? 'la presentación'))
                            ->hiddenLabel()
                            ->prefix('L')
                            ->required()
                            ->inputMode('decimal')
                            ->rules(['numeric', 'min:0.01'])
                            ->extraInputAttributes(['class' => 'text-right font-semibold tabular-nums'])
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($id, $costo, $tasa): void {
                                // Un precio a mano que no es el de la ganancia queda fijo.
                                $ganancia = $get("ganancia.{$id}");

                                if ($costo !== null && is_numeric($ganancia) && is_numeric($state)
                                    && Dinero::comparar(PrecioSugeridoService::precioPara($costo, (string) $ganancia, $tasa), (string) $state) !== 0) {
                                    $set("ganancia.{$id}", null);
                                }
                            }),
                        Text::make(fn (Get $get): HtmlString => self::desglose($get("precio.{$id}"), $tasa, $exento)),
                    ])->columnSpan(3),
                    Text::make(fn (Get $get): HtmlString => self::gana($get("precio.{$id}"), $costo, $tasa, $veCosto))
                        ->columnSpan(2),
                ])
                ->extraAttributes(['class' => 'border-b border-gray-100 pb-3 dark:border-white/5']);
        }

        return $filas;
    }

    private static function costoEnDetalle(?string $costo, string $tasa, bool $exento): string
    {
        if ($costo === null) {
            return '<span class="block text-end text-sm text-gray-400">sin costo todavía</span>';
        }

        if ($exento) {
            return '<span class="block text-end"><b class="text-sm tabular-nums text-gray-950 dark:text-white">'.e(Dinero::formatear($costo)).'</b>'
                .'<span class="block text-xs text-gray-500 dark:text-gray-400">exento</span></span>';
        }

        return '<span class="block text-end"><span class="text-xs text-gray-500 dark:text-gray-400">con ISV </span><b class="text-sm tabular-nums text-gray-950 dark:text-white">'.e(Dinero::formatear(CostoConIsv::paraMostrar($costo, $tasa))).'</b>'
            .'<span class="block text-xs tabular-nums text-gray-500 dark:text-gray-400">sin ISV '.e(Dinero::formatear($costo)).'</span></span>';
    }

    /** «sin ISV L 28.70 · ISV L 4.30» debajo del precio de venta. */
    private static function desglose(mixed $precio, string $tasa, bool $exento): HtmlString
    {
        if (! is_numeric($precio)) {
            return new HtmlString('');
        }

        if ($exento) {
            return new HtmlString('<span class="block text-end text-xs text-gray-500 dark:text-gray-400">exento: sin ISV</span>');
        }

        $base = Dinero::redondear(Dinero::dividir((string) $precio, Dinero::sumar('1', $tasa)));
        $isv = Dinero::restar(Dinero::redondear((string) $precio), $base);

        return new HtmlString('<span class="block text-end text-xs tabular-nums text-gray-500 dark:text-gray-400">sin ISV '.e(Dinero::formatear($base)).' · ISV '.e(Dinero::formatear($isv)).'</span>');
    }

    private static function gana(mixed $precio, ?string $costo, string $tasa, bool $veCosto): HtmlString
    {
        if (! $veCosto || $costo === null || ! is_numeric($precio)) {
            return new HtmlString('');
        }

        $ganancia = Dinero::restar(Dinero::dividir((string) $precio, Dinero::sumar('1', $tasa)), $costo);
        $color = Dinero::esNegativo($ganancia) ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400';
        $porcentaje = Dinero::comparar($costo, '0') > 0
            ? Dinero::redondear(Dinero::multiplicar(Dinero::dividir($ganancia, $costo), '100'), 1)
            : null;

        return new HtmlString('<span class="block text-end"><b class="text-sm '.$color.'">'
            .(Dinero::esNegativo($ganancia) ? 'Pierde ' : 'Gana ').e(Dinero::formatear(ltrim(Dinero::redondear($ganancia), '-'))).'</b>'
            .($porcentaje !== null ? '<span class="block text-xs text-gray-500 dark:text-gray-400">'.e(ltrim($porcentaje, '-')).' % sobre el costo</span>' : '').'</span>');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function guardar(Producto $producto, ?Variante $base, array $data, string $motivo): void
    {
        $usuario = Auth::user();
        $cambiados = 0;

        DB::transaction(function () use ($producto, $base, $data, $usuario, $motivo, &$cambiados): void {
            foreach (self::vendibles($producto, $base) as $variante) {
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
                        ->withProperties(['motivo' => $motivo])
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
