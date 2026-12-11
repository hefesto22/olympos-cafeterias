<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Actions;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Productos\ProductoResource;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Producto;
use App\Models\Variante;
use App\Services\Catalogo\CodigosDeBarraService;
use App\Services\Catalogo\DuplicarProductoService;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Catalogo\SurtidoService;
use App\Support\Cantidad;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use App\Support\Mayusculas;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * «Duplicar» = OTRO TAMAÑO (6-dic-2026, diseño aprobado).
 *
 * La MALTEADA SULA PAJILLA, la de MEDIO LITRO y la de LITRO son productos
 * aparte, cada uno con su existencia, pero con los mismos sabores y las mismas
 * presentaciones. Se carga la pajilla completa y de ahí sale la de medio litro
 * en un paso: el nombre, lo que trae su caja (12 en vez de 24), los precios y
 * los códigos nuevos, sabor por sabor. Lo demás se copia.
 *
 * La misma acción en el listado, en la edición y al guardar con «Guardar y
 * hacer otro tamaño» (?action=duplicar). En la edición va directa en la
 * cabecera, no en un grupo (§9.A1).
 */
final class DuplicarProductoAction
{
    public static function make(string $nombre = 'duplicar'): Action
    {
        return Action::make($nombre)
            ->label('Duplicar')
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->visible(fn (): bool => Auth::user()?->can('create', Producto::class) === true)
            ->modalHeading(fn (?Producto $record): string => 'Otro tamaño de «'.($record->nombre ?? '').'»')
            ->modalDescription(fn (?Producto $record): string => $record instanceof Producto ? self::descripcion($record) : '')
            ->modalSubmitActionLabel('Crear el nuevo')
            ->modalWidth('3xl')
            ->schema(fn (?Producto $record): array => $record instanceof Producto ? self::campos($record) : [])
            ->action(function (?Producto $record, array $data, Action $action): void {
                if (! $record instanceof Producto) {
                    return;
                }

                /** @var array<int|string, mixed> $codigos */
                $codigos = is_array($data['codigos'] ?? null) ? $data['codigos'] : [];
                /** @var array<int|string, mixed> $presentaciones */
                $presentaciones = is_array($data['pres'] ?? null) ? $data['pres'] : [];
                $total = is_numeric($data['surtida_total'] ?? null) ? (string) $data['surtida_total'] : null;

                try {
                    $nuevo = app(DuplicarProductoService::class)->duplicar(
                        $record,
                        (string) ($data['nombre'] ?? ''),
                        $codigos,
                        self::cambiosDe(self::plano($record), $presentaciones),
                        $total,
                    );
                } catch (GrupoOlympoException $e) {
                    Notification::make()->title('No se creó')->body($e->getMessage())->danger()->persistent()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Listo: «'.$nuevo->nombre.'»')
                    ->body('Tiene los sabores y las presentaciones de «'.$record->nombre.'». Revisá las fotos y la descripción.')
                    ->success()
                    ->send();

                $action->redirect(ProductoResource::getUrl('edit', ['record' => $nuevo]));
            });
    }

    private static function descripcion(Producto $original): string
    {
        $sabores = self::plano($original)['sabores'];
        $copia = $sabores !== []
            ? 'Se copian los sabores ('.implode(', ', $sabores).'), la categoría, la marca y las presentaciones.'
            : 'Se copian la categoría, la marca y las presentaciones.';

        return $copia.' Cambiá lo que es distinto y escaneá los códigos nuevos. «'.$original->nombre.'» no cambia.';
    }

    /**
     * El producto original visto como el formulario: las presentaciones (la
     * unidad, la caja), los sabores y qué variante es cada casilla.
     *
     * @return array{
     *     presentaciones: list<array{nombre: string, principal: bool, combo: bool, base: ?int, factor: string, costo: string, precio: string, ganancia: ?string, tasa: string, variantes: list<int>}>,
     *     sabores: array<int, string>,
     *     celdas: array<int, array<int, int>>,
     *     surtida: ?Variante,
     *     surtidaTotal: ?string
     * }
     */
    private static function plano(Producto $original): array
    {
        $variantes = app(DuplicarProductoService::class)->variantesDe($original);
        $surtida = $variantes->first(static fn (Variante $v): bool => $v->clave_atributos === Variante::CLAVE_SURTIDA);
        $deMatriz = $variantes->reject(static fn (Variante $v): bool => $v->clave_atributos === Variante::CLAVE_SURTIDA)->values();
        $costos = app(SurtidoService::class)->costosVigentes(
            $deMatriz->map(static fn (Variante $v): int => $v->varianteDeExistencia()->id)->unique()->values()->all()
        );

        $presentaciones = [];
        $variantesDe = [];
        $indice = [];
        $deVariante = [];
        $sabores = [];
        $celdas = [];

        foreach ($deMatriz as $variante) {
            $sabor = $variante->valores->first(static fn (AtributoValor $v): bool => $v->atributo instanceof Atributo && $v->atributo->valores_libres);
            $ids = array_map(intval(...), $variante->valores->pluck('id')->all());
            $clave = Variante::construirClaveAtributos(array_values(array_diff($ids, $sabor instanceof AtributoValor ? [(int) $sabor->id] : [])));

            if (! isset($indice[$clave])) {
                $nombre = trim((string) $variante->nombre_variante);

                if ($sabor instanceof AtributoValor) {
                    $nombre = str_contains($nombre, ' · ') ? Str::after($nombre, ' · ') : '';
                }

                $base = $variante->variante_base_id !== null ? ($deVariante[$variante->variante_base_id] ?? null) : null;
                $indice[$clave] = count($presentaciones);
                $presentaciones[] = [
                    'nombre'    => $nombre !== '' ? $nombre : 'Única',
                    'principal' => $variante->variante_base_id === null,
                    'combo'     => $variante->componentes->isNotEmpty(),
                    'base'      => $base,
                    'factor'    => Cantidad::formatear($variante->factor_base),
                    'costo'     => (string) ($costos[$variante->varianteDeExistencia()->id] ?? $variante->costo),
                    'precio'    => $variante->precio_venta,
                    'ganancia'  => $variante->ganancia ?? $original->ganancia,
                    'tasa'      => $variante->tasa_isv,
                ];
            }

            $posicion = $indice[$clave];
            $deVariante[$variante->id] = $posicion;
            $variantesDe[$posicion][] = $variante->id;

            if ($sabor instanceof AtributoValor) {
                $sabores[(int) $sabor->id] = (string) $sabor->valor;
                $celdas[(int) $sabor->id][$posicion] = $variante->id;
            } else {
                $celdas[0][$posicion] = $variante->id;
            }
        }

        $total = null;

        if ($surtida instanceof Variante) {
            $total = Cantidad::formatear(Dinero::sumar('0', ...$surtida->componentes->pluck('cantidad')->all()));
        }

        return [
            'presentaciones' => array_map(
                static fn (array $presentacion, int $posicion): array => [...$presentacion, 'variantes' => $variantesDe[$posicion] ?? []],
                $presentaciones,
                array_keys($presentaciones),
            ),
            'sabores'      => $sabores,
            'celdas'       => $celdas,
            'surtida'      => $surtida,
            'surtidaTotal' => $total,
        ];
    }

    /**
     * @return list<Component>
     */
    private static function campos(Producto $original): array
    {
        $plano = self::plano($original);

        return [
            TextInput::make('nombre')
                ->label('Nombre del nuevo')
                ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
                ->required()
                ->maxLength(255)
                ->default($original->nombre)
                ->helperText('Cambiá lo que lo distingue: PAJILLA → MEDIO LITRO.')
                ->autofocus(),

            Section::make('Presentaciones y precios')
                ->description('Vienen con los de «'.$original->nombre.'»: cambiá lo que es distinto. Con ganancia %, el precio sigue al costo.')
                ->compact()
                ->schema([
                    Group::make([
                        Grid::make(['default' => 4])
                            ->schema(self::filasDePrecio($plano))
                            ->extraAttributes(['style' => 'min-width: 30rem']),
                    ])->extraAttributes(['style' => 'overflow-x: auto']),
                ]),

            Section::make('Códigos nuevos')
                ->description('Escaneá uno tras otro: el cursor salta solo a la casilla siguiente. Vacía = sin código propio: al escanear el de su unidad, la caja pregunta cuál.')
                ->compact()
                // El salto del lector recorre las casillas de este recuadro.
                ->extraAttributes(['data-codigos' => 'si'])
                ->schema([
                    Group::make([
                        Grid::make(['default' => count($plano['presentaciones']) + 1])
                            ->schema(self::filasDeCodigos($plano))
                            ->extraAttributes(['style' => 'min-width: '.(8 + 11 * count($plano['presentaciones'])).'rem']),
                    ])->extraAttributes(['style' => 'overflow-x: auto']),
                    ...self::camposDeSurtida($plano),
                ]),
        ];
    }

    /**
     * @param array{presentaciones: list<array{nombre: string, principal: bool, combo: bool, base: ?int, factor: string, costo: string, precio: string, ganancia: ?string, tasa: string, variantes: list<int>}>, sabores: array<int, string>, celdas: array<int, array<int, int>>, surtida: ?Variante, surtidaTotal: ?string} $plano
     *
     * @return list<Component>
     */
    private static function filasDePrecio(array $plano): array
    {
        $recalcular = static function (Get $get, Set $set) use ($plano): void {
            self::recalcular($get, $set, $plano);
        };

        $celdas = [
            self::encabezado('Presentación'),
            self::encabezado('Trae', derecha: true),
            self::encabezado(CostoConIsv::etiqueta(), derecha: true),
            self::encabezado('Precio de venta', derecha: true),
        ];

        foreach ($plano['presentaciones'] as $i => $presentacion) {
            $celdas[] = Text::make(self::celda('<span class="font-semibold text-gray-950 dark:text-white">'.e($presentacion['nombre']).'</span>'));

            $celdas[] = $presentacion['principal']
                ? Text::make(self::celda('1', derecha: true))
                : TextInput::make("pres.{$i}.factor")
                    ->label('Cuántas trae')
                    ->hiddenLabel()
                    ->numeric()
                    ->minValue(0.001)
                    ->required()
                    ->default($presentacion['factor'])
                    ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                    ->live(onBlur: true)
                    ->afterStateUpdated($recalcular);

            $celdas[] = $presentacion['principal'] && ! $presentacion['combo']
                // Como en la factura: con ISV si así se escriben (10-dic-2026).
                ? TextInput::make("pres.{$i}.costo")
                    ->label(CostoConIsv::etiqueta())
                    ->hiddenLabel()
                    ->numeric()
                    ->minValue(0)
                    ->step('0.0001')
                    ->default(self::costoLegible(CostoConIsv::paraMostrar($presentacion['costo'], $presentacion['tasa'])))
                    ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                    ->live(onBlur: true)
                    ->afterStateUpdated($recalcular)
                : Text::make(fn (Get $get): HtmlString => self::celda(
                    '<span class="font-semibold text-gray-950 dark:text-white">'.e(Dinero::formatearCosto(CostoConIsv::paraMostrar(self::costoDe($get, $plano, $i), $presentacion['tasa']))).'</span>',
                    derecha: true,
                ));

            $celdas[] = TextInput::make("pres.{$i}.precio")
                ->label('Precio')
                ->hiddenLabel()
                ->prefix('L')
                ->required()
                ->inputMode('decimal')
                ->rules(['numeric', 'min:0'])
                ->default($presentacion['precio'])
                ->extraInputAttributes(['class' => 'text-right tabular-nums font-semibold']);
        }

        return $celdas;
    }

    /**
     * La casilla de cada sabor en cada presentación. Sin sabores, una fila.
     *
     * @param array{presentaciones: list<array{nombre: string, principal: bool, combo: bool, base: ?int, factor: string, costo: string, precio: string, ganancia: ?string, tasa: string, variantes: list<int>}>, sabores: array<int, string>, celdas: array<int, array<int, int>>, surtida: ?Variante, surtidaTotal: ?string} $plano
     *
     * @return list<Component>
     */
    private static function filasDeCodigos(array $plano): array
    {
        $celdas = [self::encabezado($plano['sabores'] !== [] ? 'Sabor' : '')];

        foreach ($plano['presentaciones'] as $i => $presentacion) {
            $celdas[] = Text::make(fn (Get $get): HtmlString => new HtmlString(
                '<span class="block text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">'
                .e($presentacion['nombre'].($presentacion['principal'] ? '' : ' de '.(is_numeric($get("pres.{$i}.factor")) ? Cantidad::formatear((string) $get("pres.{$i}.factor")) : '¿?'))).'</span>'
            ));
        }

        $filas = $plano['sabores'] !== [] ? $plano['sabores'] : [0 => 'Código'];

        foreach ($filas as $sabor => $nombre) {
            $celdas[] = Text::make(self::celda('<span class="font-semibold text-gray-950 dark:text-white">'.e($nombre).'</span>'));

            foreach ($plano['presentaciones'] as $i => $presentacion) {
                $variante = $plano['celdas'][$sabor][$i] ?? null;

                $celdas[] = $variante === null
                    ? Text::make(self::celda('—'))
                    : TextInput::make('codigos.'.$variante)
                        ->label('Código')
                        ->hiddenLabel()
                        ->maxLength(64)
                        ->placeholder($presentacion['principal'] ? 'Escaneá el código' : 'Sin código propio')
                        ->extraInputAttributes(self::atributosDeEscaneo())
                        // Envuelta: Filament evalúa la primera closure inyectando; la regla es la que devuelve.
                        ->rule(fn (): Closure => self::reglaDeCodigo());
            }
        }

        return $celdas;
    }

    /**
     * @param array{presentaciones: list<array{nombre: string, principal: bool, combo: bool, base: ?int, factor: string, costo: string, precio: string, ganancia: ?string, tasa: string, variantes: list<int>}>, sabores: array<int, string>, celdas: array<int, array<int, int>>, surtida: ?Variante, surtidaTotal: ?string} $plano
     *
     * @return list<Component>
     */
    private static function camposDeSurtida(array $plano): array
    {
        if (! $plano['surtida'] instanceof Variante) {
            return [];
        }

        return [
            Grid::make(['default' => 1, 'sm' => 3])
                ->schema([
                    TextInput::make('codigos.'.$plano['surtida']->id)
                        ->label('Código de la caja surtida')
                        ->maxLength(64)
                        ->placeholder('Escaneá el código')
                        ->extraInputAttributes(self::atributosDeEscaneo())
                        ->rule(fn (): Closure => self::reglaDeCodigo())
                        ->columnSpan(['sm' => 2]),
                    TextInput::make('surtida_total')
                        ->label('La caja surtida trae')
                        ->numeric()
                        ->minValue(1)
                        ->suffix('en total')
                        ->default($plano['surtidaTotal'])
                        ->helperText('Se reparte parejo entre los sabores.'),
                ]),
        ];
    }

    /**
     * El costo de una presentación, como se guarda (sin ISV si los costos se
     * escriben con ISV): la unidad, lo escrito; la caja, la unidad × lo que
     * trae.
     *
     * @param array{presentaciones: list<array{nombre: string, principal: bool, combo: bool, base: ?int, factor: string, costo: string, precio: string, ganancia: ?string, tasa: string, variantes: list<int>}>, sabores: array<int, string>, celdas: array<int, array<int, int>>, surtida: ?Variante, surtidaTotal: ?string} $plano
     */
    private static function costoDe(Get $get, array $plano, int $i): string
    {
        $presentacion = $plano['presentaciones'][$i];

        if ($presentacion['principal']) {
            return is_numeric($get("pres.{$i}.costo")) ? CostoConIsv::paraGuardar($get("pres.{$i}.costo"), $presentacion['tasa']) : $presentacion['costo'];
        }

        $base = $presentacion['base'];
        $costoBase = $base !== null && is_numeric($get("pres.{$base}.costo"))
            ? CostoConIsv::paraGuardar($get("pres.{$base}.costo"), $plano['presentaciones'][$base]['tasa'] ?? $presentacion['tasa'])
            : $presentacion['costo'];
        $factor = is_numeric($get("pres.{$i}.factor")) ? (string) $get("pres.{$i}.factor") : $presentacion['factor'];

        return Dinero::redondear(Dinero::multiplicar($costoBase, $factor), 4);
    }

    /**
     * Cambió un costo o lo que trae una caja: lo que va por ganancia % sigue
     * a su costo, como en el formulario.
     *
     * @param array{presentaciones: list<array{nombre: string, principal: bool, combo: bool, base: ?int, factor: string, costo: string, precio: string, ganancia: ?string, tasa: string, variantes: list<int>}>, sabores: array<int, string>, celdas: array<int, array<int, int>>, surtida: ?Variante, surtidaTotal: ?string} $plano
     */
    private static function recalcular(Get $get, Set $set, array $plano): void
    {
        foreach ($plano['presentaciones'] as $i => $presentacion) {
            $costo = self::costoDe($get, $plano, $i);

            if (is_numeric($presentacion['ganancia']) && Dinero::comparar($costo, '0') > 0) {
                $set("pres.{$i}.precio", PrecioSugeridoService::precioPara($costo, $presentacion['ganancia'], $presentacion['tasa']));
            }
        }
    }

    /**
     * Lo que se cambió en cada presentación, para cada variante original de
     * esa presentación (todos los sabores).
     *
     * @param array{presentaciones: list<array{nombre: string, principal: bool, combo: bool, base: ?int, factor: string, costo: string, precio: string, ganancia: ?string, tasa: string, variantes: list<int>}>, sabores: array<int, string>, celdas: array<int, array<int, int>>, surtida: ?Variante, surtidaTotal: ?string} $plano
     * @param array<int|string, mixed> $presentaciones lo que llegó del modal
     *
     * @return array<int, array<string, mixed>>
     */
    private static function cambiosDe(array $plano, array $presentaciones): array
    {
        $cambios = [];

        foreach ($plano['presentaciones'] as $i => $presentacion) {
            $datos = is_array($presentaciones[$i] ?? null) ? $presentaciones[$i] : [];
            $cambio = [];

            if (! $presentacion['principal'] && is_numeric($datos['factor'] ?? null)) {
                $cambio['factor_base'] = (string) $datos['factor'];
            }

            if ($presentacion['principal'] && ! $presentacion['combo'] && is_numeric($datos['costo'] ?? null)) {
                $cambio['costo'] = CostoConIsv::paraGuardar($datos['costo'], $presentacion['tasa']);
            }

            if (is_numeric($datos['precio'] ?? null)) {
                $cambio['precio_venta'] = (string) $datos['precio'];
            }

            foreach ($presentacion['variantes'] as $variante) {
                $cambios[$variante] = $cambio;
            }
        }

        return $cambios;
    }

    private static function encabezado(string $texto, bool $derecha = false): Text
    {
        return Text::make(new HtmlString(
            '<span class="block '.($derecha ? 'text-end' : '').' text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">'.e($texto).'</span>'
        ));
    }

    private static function celda(string $html, bool $derecha = false): HtmlString
    {
        return new HtmlString('<span class="flex min-h-9 items-center '.($derecha ? 'justify-end' : '').' text-sm tabular-nums text-gray-700 dark:text-gray-300">'.$html.'</span>');
    }

    /**
     * "15.00" o "14.6875": cuatro decimales cuando los tiene, dos cuando no.
     */
    private static function costoLegible(string $costo): string
    {
        $cuatro = Dinero::redondear($costo, 4);

        return preg_replace('/(\.\d\d)0{1,2}$/', '$1', $cuatro) ?? $cuatro;
    }

    /**
     * Al leer un código el lector manda Enter: pasa a la casilla siguiente
     * en vez de enviar el formulario (§9.F5).
     *
     * @return array<string, string>
     */
    private static function atributosDeEscaneo(): array
    {
        return [
            'data-codigo'                => 'si',
            'class'                      => 'font-mono',
            'x-on:keydown.enter.prevent' => '(c => { if (! c) return; const t = [...c.querySelectorAll(\'input[data-codigo]\')]; const s = t[t.indexOf($el) + 1]; if (s) { s.focus(); s.select(); } })($el.closest(\'[data-codigos]\'))',
        ];
    }

    /**
     * §9.F2: un código que ya tiene otro producto se rechaza diciendo cuál,
     * antes de crear nada.
     */
    private static function reglaDeCodigo(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            $mensaje = app(CodigosDeBarraService::class)->conflicto($value, null);

            if ($mensaje !== null) {
                $fail($mensaje);
            }
        };
    }
}
