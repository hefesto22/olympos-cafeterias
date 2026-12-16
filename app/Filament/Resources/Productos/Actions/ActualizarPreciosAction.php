<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Actions;

use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Inventario\CambiarCostoService;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use App\Support\Negocio;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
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
 *
 * En Existencias también se cambia el COSTO (15-dic-2026, "en existencias que
 * pueda cambiar el costo"): se escribe con ISV, como en las entradas, en
 * cualquier presentación; las demás siguen por lo que traen y, las que tienen
 * ganancia, recalculan su precio. Al guardar, el inventario se revaloriza por
 * el kardex (CambiarCostoService). En Productos el costo se ve pero no se
 * cambia: ahí no hay una existencia de una tienda que revalorizar.
 *
 * @phpstan-type Fila array{tasa: string, factor: string, base: int}
 */
class ActualizarPreciosAction
{
    public static function make(): Action
    {
        return self::accion(static fn (mixed $record): ?array => $record instanceof Producto ? [$record, null, null] : null, 'Precio cambiado desde la tabla de productos');
    }

    /** En la fila de Existencias: el producto, la unidad de ese sabor y su existencia. */
    public static function deExistencia(): Action
    {
        return self::accion(
            static fn (mixed $record): ?array => $record instanceof Existencia && $record->variante->producto instanceof Producto ? [$record->variante->producto, $record->variante, $record] : null,
            'Precio cambiado desde Existencias',
        );
    }

    /**
     * @param callable(mixed): ?array{0: Producto, 1: ?Variante, 2: ?Existencia} $de de qué producto es la fila, y de qué unidad y existencia si es una existencia
     */
    private static function accion(callable $de, string $motivo): Action
    {
        $producto = static fn (mixed $record): ?Producto => $de($record)[0] ?? null;
        $base = static fn (mixed $record): ?Variante => $de($record)[1] ?? null;
        $existencia = static fn (mixed $record): ?Existencia => $de($record)[2] ?? null;

        return Action::make('actualizarPrecios')
            ->label('Actualizar')
            ->icon('heroicon-o-currency-dollar')
            ->color('warning')
            ->button()
            ->outlined()
            ->tooltip('Actualizar precio')
            ->modalHeading(fn (mixed $record): string => $producto($record)->nombre ?? 'Precios')
            ->modalDescription(fn (mixed $record): string => self::editaCosto($existencia($record))
                ? 'Con ganancia %, el precio de venta sale del costo y cada entrada lo ajusta. Ganancia vacía: el precio de venta queda fijo. Si cambiás el costo, los precios con ganancia se recalculan solos. Queda en el historial y en el kardex.'
                : 'Con ganancia %, el precio de venta sale del costo y cada entrada lo ajusta. Ganancia vacía: el precio de venta queda fijo. Queda en el historial.')
            ->modalSubmitActionLabel('Guardar precios')
            ->modalWidth('4xl')
            ->visible(fn (mixed $record): bool => ($p = $producto($record)) instanceof Producto && Auth::user()?->can('update', $p) === true)
            ->fillForm(fn (mixed $record): array => ($p = $producto($record)) instanceof Producto ? self::estado($p, $base($record), self::editaCosto($existencia($record))) : [])
            ->schema(fn (mixed $record): array => ($p = $producto($record)) instanceof Producto ? self::filas($p, $base($record), self::editaCosto($existencia($record))) : [])
            ->action(function (array $data, mixed $record) use ($producto, $base, $existencia, $motivo): void {
                $p = $producto($record);

                if ($p instanceof Producto) {
                    self::guardar($p, $base($record), self::editaCosto($existencia($record)) ? $existencia($record) : null, $data, $motivo);
                }
            });
    }

    /**
     * El costo se cambia solo desde una existencia, y solo lo cambia quien lo
     * puede ver (§9.E7).
     */
    private static function editaCosto(?Existencia $existencia): bool
    {
        return $existencia instanceof Existencia && ExistenciaResource::canViewAny();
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
    private static function estado(Producto $producto, ?Variante $base = null, bool $editaCosto = false): array
    {
        $estado = ['ganancia' => [], 'precio' => []];
        $vendibles = self::vendibles($producto, $base);

        foreach ($vendibles as $variante) {
            $estado['ganancia'][$variante->id] = $variante->ganancia !== null ? self::sinCeros((string) $variante->ganancia) : (is_numeric($producto->ganancia) ? self::sinCeros((string) $producto->ganancia) : null);
            $estado['precio'][$variante->id] = Dinero::redondear((string) $variante->precio_venta);

            if ($editaCosto) {
                $estado['costo'][$variante->id] = self::costoParaEscribir(self::costoDe($variante, $vendibles), (string) $variante->tasa_isv);
            }
        }

        return $estado;
    }

    /** El costo guardado como se escribe: con ISV si es gravado, a 2 decimales. */
    private static function costoParaEscribir(?string $costo, string $tasa): ?string
    {
        return $costo === null ? null : Dinero::redondear(CostoConIsv::paraMostrar($costo, $tasa));
    }

    /**
     * Lo que trae cada fila y de qué unidad sale su costo.
     *
     * @param list<Variante> $vendibles
     *
     * @return array<int, Fila>
     */
    private static function info(array $vendibles): array
    {
        $info = [];

        foreach ($vendibles as $variante) {
            $info[$variante->id] = [
                'tasa'   => (string) $variante->tasa_isv,
                'factor' => $variante->variante_base_id !== null ? (string) $variante->factor_base : '1',
                'base'   => $variante->variante_base_id ?? $variante->id,
            ];
        }

        return $info;
    }

    /**
     * El costo SIN ISV de UNA unidad, sacado de lo escrito en una fila: la
     * caja de 12 a L 134.95 con ISV son L 9.7790 la unidad.
     *
     * @param Fila $fila
     */
    private static function costoDeLaUnidad(mixed $escrito, array $fila): ?string
    {
        if (! is_numeric($escrito) || Dinero::comparar((string) $escrito, '0') <= 0) {
            return null;
        }

        return Dinero::redondear(Dinero::dividir(CostoConIsv::paraGuardar((string) $escrito, $fila['tasa']), $fila['factor']), 4);
    }

    /**
     * El costo sin ISV con que se calcula la fila mientras se escribe: el
     * guardado, o el que sale de la fila que se cambió.
     *
     * @param array<int, Fila> $info
     * @param array<int, string|null> $guardados
     */
    private static function costoVivo(Get $get, int $id, array $info, array $guardados): ?string
    {
        $fila = $info[$id];
        $cambiada = $get('costo_de.'.$fila['base']);

        if (! is_numeric($cambiada) || ! isset($info[(int) $cambiada])) {
            return $guardados[$id] ?? null;
        }

        $unidad = self::costoDeLaUnidad($get('costo.'.(int) $cambiada), $info[(int) $cambiada]);

        return $unidad === null ? ($guardados[$id] ?? null) : Dinero::redondear(Dinero::multiplicar($unidad, $fila['factor']), 4);
    }

    /**
     * Una tabla como la de Alianza (14-dic-2026, "que aparezca bien detallado
     * el costo de cada cosa, el precio de venta"): cada presentación con lo
     * que trae y su ISV; el costo con y sin ISV; la ganancia; el precio de
     * venta con su desglose; y lo que gana.
     *
     * @return list<Grid|Hidden>
     */
    private static function filas(Producto $producto, ?Variante $base = null, bool $editaCosto = false): array
    {
        $veCosto = ExistenciaResource::canViewAny();
        $vendibles = self::vendibles($producto, $base);
        $info = self::info($vendibles);
        $guardados = [];

        foreach ($vendibles as $variante) {
            $guardados[$variante->id] = self::costoDe($variante, $vendibles);
        }

        $encabezado = static fn (string $texto, bool $derecha = false): Text => Text::make(new HtmlString(
            '<span class="block '.($derecha ? 'text-end' : '').' text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">'.e($texto).'</span>'
        ));

        $filas = [
            Grid::make(['default' => 12])
                ->schema([
                    $encabezado('Presentación')->columnSpan(3),
                    $encabezado($veCosto ? ($editaCosto ? CostoConIsv::etiqueta() : 'Costo') : '', derecha: true)->columnSpan(2),
                    $encabezado('Ganancia %')->columnSpan(2),
                    $encabezado('Precio de venta')->columnSpan(3),
                    $encabezado($veCosto ? 'Gana' : '', derecha: true)->columnSpan(2),
                ])
                ->extraAttributes(['class' => 'border-b border-gray-200 pb-2 dark:border-white/10']),
        ];

        foreach (array_unique(array_column($info, 'base')) as $unidad) {
            $filas[] = Hidden::make("costo_de.{$unidad}");
        }

        foreach ($vendibles as $variante) {
            $id = $variante->id;
            $costo = $guardados[$id];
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
                    $editaCosto
                        ? Group::make([
                            TextInput::make("costo.{$id}")
                                ->label(CostoConIsv::etiqueta().' de '.($variante->nombre_variante ?? 'la presentación'))
                                ->hiddenLabel()
                                ->prefix('L')
                                ->placeholder('Sin costo')
                                ->inputMode('decimal')
                                ->rules(['nullable', 'numeric', 'gt:0'])
                                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($id, $info): void {
                                    self::alCambiarCosto($get, $set, $state, $id, $info);
                                }),
                            Text::make(fn (Get $get): HtmlString => self::costoSinIsv(self::costoVivo($get, $id, $info, $guardados), $exento)),
                        ])->columnSpan(2)
                        : Text::make(new HtmlString($veCosto ? self::costoEnDetalle($costo, $tasa, $exento) : ''))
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
                        ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($id, $info, $guardados, $tasa): void {
                            $costo = self::costoVivo($get, $id, $info, $guardados);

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
                            ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($id, $info, $guardados, $tasa): void {
                                // Un precio a mano que no es el de la ganancia queda fijo.
                                $ganancia = $get("ganancia.{$id}");
                                $costo = self::costoVivo($get, $id, $info, $guardados);

                                if ($costo !== null && is_numeric($ganancia) && is_numeric($state)
                                    && Dinero::comparar(PrecioSugeridoService::precioPara($costo, (string) $ganancia, $tasa), (string) $state) !== 0) {
                                    $set("ganancia.{$id}", null);
                                }
                            }),
                        Text::make(fn (Get $get): HtmlString => self::desglose($get("precio.{$id}"), $tasa, $exento)),
                    ])->columnSpan(3),
                    Text::make(fn (Get $get): HtmlString => self::gana($get("precio.{$id}"), self::costoVivo($get, $id, $info, $guardados), $tasa, $veCosto))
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

    /**
     * Se cambió el costo de una fila: las demás del mismo sabor siguen por lo
     * que traen, y las que tienen ganancia recalculan su precio.
     *
     * @param array<int, Fila> $info
     */
    private static function alCambiarCosto(Get $get, Set $set, mixed $state, int $id, array $info): void
    {
        $fila = $info[$id];
        $set('costo_de.'.$fila['base'], $id);
        $unidad = self::costoDeLaUnidad($state, $fila);

        if ($unidad === null) {
            return;
        }

        foreach ($info as $otra => $suya) {
            if ($suya['base'] !== $fila['base']) {
                continue;
            }

            $costo = Dinero::redondear(Dinero::multiplicar($unidad, $suya['factor']), 4);

            if ($otra !== $id) {
                $set("costo.{$otra}", self::costoParaEscribir($costo, $suya['tasa']));
            }

            $ganancia = $get("ganancia.{$otra}");

            if (is_numeric($ganancia)) {
                $set("precio.{$otra}", PrecioSugeridoService::precioPara($costo, (string) $ganancia, $suya['tasa']));
            }
        }
    }

    /** «sin ISV L 9.78» debajo de la casilla del costo. */
    private static function costoSinIsv(?string $costo, bool $exento): HtmlString
    {
        if ($costo === null) {
            return new HtmlString('');
        }

        $texto = match (true) {
            $exento                          => 'exento',
            Negocio::actual()->costoConIsv() => 'sin ISV '.Dinero::formatear($costo),
            default                          => '',
        };

        return new HtmlString('<span class="block text-end text-xs tabular-nums text-gray-500 dark:text-gray-400">'.e($texto).'</span>');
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
    private static function guardar(Producto $producto, ?Variante $base, ?Existencia $existencia, array $data, string $motivo): void
    {
        $usuario = Auth::user();
        $cambiados = 0;
        $costos = 0;

        DB::transaction(function () use ($producto, $base, $existencia, $data, $usuario, $motivo, &$cambiados, &$costos): void {
            if ($existencia instanceof Existencia && $usuario instanceof User) {
                $costos = self::guardarCosto($existencia, self::vendibles($producto, $base), $data, $usuario);
            }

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

        $titulo = match (true) {
            $cambiados === 0 => 'Precios guardados',
            $cambiados === 1 => '1 precio cambiado',
            default          => "{$cambiados} precios cambiados",
        };

        Notification::make()
            ->title($costos > 0 ? 'Costo cambiado · '.mb_strtolower($titulo) : $titulo)
            ->body($cambiados > 0 ? 'Acordate de cambiar la etiqueta del estante.' : null)
            ->success()
            ->send();
    }

    /**
     * El costo de la fila que se cambió, llevado a la unidad y pasado por el
     * kardex. Si quedó igual a como se mostró, no se toca: el redondeo a
     * centavos no puede mover el costo guardado a 4 decimales.
     *
     * @param list<Variante> $vendibles
     * @param array<string, mixed> $data
     */
    private static function guardarCosto(Existencia $existencia, array $vendibles, array $data, User $usuario): int
    {
        $info = self::info($vendibles);
        $cambiada = $data['costo_de'][$existencia->variante_id] ?? null;

        if (! is_numeric($cambiada) || ! isset($info[(int) $cambiada])) {
            return 0;
        }

        $cambiada = (int) $cambiada;
        $escrito = $data['costo'][$cambiada] ?? null;
        $variante = collect($vendibles)->firstWhere('id', $cambiada);
        $antes = $variante instanceof Variante ? self::costoParaEscribir(self::costoDe($variante, $vendibles), $info[$cambiada]['tasa']) : null;

        if (! is_numeric($escrito) || ($antes !== null && Dinero::comparar((string) $escrito, $antes) === 0)) {
            return 0;
        }

        $unidad = self::costoDeLaUnidad($escrito, $info[$cambiada]);

        if ($unidad === null) {
            return 0;
        }

        $movimiento = app(CambiarCostoService::class)->cambiar(
            $existencia->tienda,
            $existencia->variante,
            $unidad,
            $usuario,
            'Costo cambiado desde Existencias',
        );

        return $movimiento === null ? 0 : 1;
    }

    private static function sinCeros(string $valor): string
    {
        $redondo = Dinero::redondear($valor);

        return str_contains($redondo, '.') ? rtrim(rtrim($redondo, '0'), '.') : $redondo;
    }
}
