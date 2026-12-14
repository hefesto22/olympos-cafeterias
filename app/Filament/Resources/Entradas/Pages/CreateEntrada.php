<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Pages;

use App\Domain\Catalogo\ProductoNuevo;
use App\Domain\Exceptions\GrupoOlympoException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\Inventario\RepartoDeCombo;
use App\Domain\ValueObjects\CodigoBarras;
use App\Filament\Resources\Entradas\EntradaResource;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Models\Categoria;
use App\Models\Entrada;
use App\Models\EntradaLinea;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Models\VarianteComponente;
use App\Services\Catalogo\AltaDeProductoService;
use App\Services\Catalogo\CodigosDeBarraService;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Catalogo\SurtidoService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\AvisosDePrecio;
use App\Support\Cantidad;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use App\Support\Negocio;
use App\Support\NumeroEscrito;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;

class CreateEntrada extends CreateRecord
{
    protected static string $resource = EntradaResource::class;

    protected static ?string $title = 'Registrar entrada';

    /**
     * La entrada NO se crea con Eloquent desde el formulario: la escribe
     * RegistrarEntradaService, que es la única puerta (§11). Ahí van el
     * correlativo, el kardex y el costo promedio, todo en una transacción.
     *
     * @param array<string, mixed> $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $usuario */
        $usuario = Auth::user();

        /** @var array<int, array<string, mixed>> $lineas */
        $lineas = $data['lineas'] ?? [];

        try {
            $entrada = app(RegistrarEntradaService::class)->registrar(
                tienda: Tienda::query()->activas()->firstOrFail(),
                usuario: $usuario,
                fecha: Carbon::parse((string) $data['fecha_operacion']),
                lineas: array_map(static fn (array $l): LineaDeEntrada => new LineaDeEntrada(
                    (int) $l['variante_id'],
                    (string) $l['cantidad'],
                    (string) $l['costo_unitario'],
                    filled($l['vence'] ?? null) ? (string) $l['vence'] : null,
                    filled($l['lote'] ?? null) ? (string) $l['lote'] : null,
                    is_numeric($l['descuento'] ?? null) ? (string) $l['descuento'] : '0',
                ), array_values($lineas)),
                proveedorId: filled($data['proveedor_id'] ?? null) ? (int) $data['proveedor_id'] : null,
                documentoProveedor: isset($data['documento_proveedor']) ? (string) $data['documento_proveedor'] : null,
                notas: isset($data['notas']) ? (string) $data['notas'] : null,
                flete: is_numeric($data['flete'] ?? null) ? (string) $data['flete'] : null,
                totalFactura: is_numeric($data['total_factura'] ?? null) ? (string) $data['total_factura'] : null,
            );
        } catch (GrupoOlympoException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            $this->halt();
        }

        // 5-dic-2026: lo que tiene ganancia % queda en su precio nuevo, sin
        // preguntar; lo que no tiene se cambia a mano en Productos.
        $this->ponerPreciosSugeridos($entrada, $usuario);

        return $entrada;
    }

    /**
     * Aplica el precio sugerido a lo que entró —la base y sus presentaciones,
     * cada una con su ganancia—, con el costo promedio que ya dejó la entrada.
     * Mismo servicio y misma bitácora que el botón de Existencias.
     */
    private function ponerPreciosSugeridos(Entrada $entrada, User $usuario): void
    {
        $bases = $entrada->lineas()->with('variante:id,variante_base_id')->get()
            ->map(fn (EntradaLinea $linea): int => $linea->variante->variante_base_id ?? $linea->variante_id)
            ->unique()
            ->all();

        $filas = Existencia::query()
            ->with(['variante.producto', 'variante.presentaciones'])
            ->where('tienda_id', $entrada->tienda_id)
            ->whereIn('variante_id', $bases)
            ->get();

        $cambiados = app(PrecioSugeridoService::class)->aplicar($filas, $usuario);

        if ($cambiados > 0) {
            Notification::make()
                ->title($cambiados === 1 ? '1 precio actualizado por su ganancia' : "{$cambiados} precios actualizados por su ganancia")
                ->success()
                ->send();
        }

        // 14-dic-2026: lo que tiene precio a mano no se movió. Si el costo
        // nuevo lo pasó, se dice ahora y no el día que alguien saque cuentas.
        $conPerdida = Existencia::query()
            ->conPerdida()
            ->where('tienda_id', $entrada->tienda_id)
            ->whereIn('variante_id', $bases)
            ->with('variante.producto:id,nombre')
            ->get();

        if ($conPerdida->isNotEmpty()) {
            $nombres = $conPerdida->map(fn (Existencia $e): string => $e->variante->producto->nombre ?? '')->filter()->unique()->values();

            Notification::make()
                ->title($nombres->count() === 1 ? 'Un producto quedó vendiéndose con pérdida' : "{$nombres->count()} productos quedaron vendiéndose con pérdida")
                ->body('El costo nuevo pasó al precio: '.$nombres->take(5)->implode(', ').($nombres->count() > 5 ? ' y '.($nombres->count() - 5).' más' : '').'. Cambiales el precio en Productos, o poneles ganancia % para que se ajuste solo.')
                ->warning()
                ->persistent()
                ->send();
        }
    }

    /**
     * Lo que llega del buscador de arriba de la tabla: el lector o un nombre
     * (14-oct-2026). Devuelve a Alpine qué pasó, para que lo diga debajo del
     * buscador sin una notificación por cada escaneo.
     *
     * @return array{estado: string, mensaje?: string, opciones?: list<array{id: int, etiqueta: string}>, caja?: array<string, mixed>, combo?: array<string, mixed>, nuevo?: array<string, mixed>, empaque?: array<string, mixed>}
     */
    public function agregarPorTexto(string $texto): array
    {
        [$cantidad, $buscado] = EntradaForm::separarCantidad($texto);

        if ($buscado === '') {
            return ['estado' => 'error', 'mensaje' => 'Después del * va el producto: 10*7421000112233 o 10*frijol.'];
        }

        $porCodigo = EntradaForm::porCodigo($buscado);

        if ($porCodigo !== null) {
            $opciones = $this->presentacionesDelCodigo($porCodigo);

            // La unidad que no se compra con un solo fardo: entra el fardo.
            return match (count($opciones)) {
                0       => $this->agregarLinea($porCodigo, $cantidad),
                1       => $this->agregarLinea($opciones[0]['id'], $cantidad),
                default => ['estado' => 'varios', 'opciones' => $opciones],
            };
        }

        if (CodigoBarras::pareceCodigo($buscado)) {
            // El fardo de algo que ya está: su código de 14 dígitos lleva
            // adentro el de la unidad (14-dic-2026).
            return $this->empaqueReconocido(CodigoBarras::normalizar($buscado), $cantidad)
                ?? $this->ofrecerProductoNuevo(CodigoBarras::normalizar($buscado), $cantidad);
        }

        if (mb_strlen($buscado) < 2) {
            return ['estado' => 'error', 'mensaje' => 'Escribí al menos dos letras del nombre.'];
        }

        $opciones = EntradaForm::buscar($buscado, 8);

        if ($opciones === []) {
            return ['estado' => 'error', 'mensaje' => "Nada coincide con «{$buscado}»."];
        }

        if (count($opciones) === 1) {
            return $this->agregarLinea((int) array_key_first($opciones), $cantidad);
        }

        $lista = [];

        foreach ($opciones as $id => $etiqueta) {
            $lista[] = ['id' => $id, 'etiqueta' => $etiqueta];
        }

        return ['estado' => 'varios', 'opciones' => $lista];
    }

    /**
     * EL CÓDIGO QUE NO EXISTE (11-dic-2026). Mauricio: "¿no crees que es
     * demasiado trabajo registrar todo uno por uno?". En vez del error, se
     * abre «Producto nuevo» debajo del escáner: con lo básico se crea y la
     * línea entra, sin salir de la entrada.
     *
     * Sin permiso para crear productos, o en un negocio sin `alta_rapida`,
     * queda el aviso de antes.
     *
     * @return array{estado: string, mensaje?: string, nuevo?: array<string, mixed>}
     */
    private function ofrecerProductoNuevo(string $codigo, string $cantidad): array
    {
        $formas = app(AltaDeProductoService::class)->formas();
        $usuario = Auth::user();

        if ($formas === []) {
            return ['estado' => 'error', 'mensaje' => "El código {$codigo} no está registrado. Cargalo en Catálogo → Productos y volvé a escanear."];
        }

        if (! $usuario instanceof User || ! $usuario->can('create', Producto::class)) {
            return ['estado' => 'error', 'mensaje' => "El código {$codigo} no está registrado. Pedile a quien maneja el catálogo que lo cargue."];
        }

        $ganancia = Producto::query()->whereNotNull('ganancia')->latest('id')->value('ganancia');

        return [
            'estado' => 'nuevo',
            'nuevo'  => [
                'codigo'     => $codigo,
                'cantidad'   => Cantidad::formatear($cantidad),
                'categorias' => self::categoriasParaElegir(),
                'formas'     => array_map(
                    static fn (string $nombre, array $forma): array => [
                        'nombre'    => $nombre,
                        'empaques'  => array_map(strval(...), array_keys($forma['empaques'])),
                        'decimales' => $forma['decimales'],
                    ],
                    array_keys($formas),
                    $formas,
                ),
                'tasas'          => self::tasasDeIsv(),
                'tasa'           => self::tasaGeneral(),
                'ganancia'       => is_numeric($ganancia) ? rtrim(rtrim(Dinero::redondear((string) $ganancia), '0'), '.') : '',
                'costo_etiqueta' => CostoConIsv::etiqueta(),
                // El DUN-14 es el código de la caja, no de la unidad.
                'de_empaque'    => strlen($codigo) === 14,
                'puede_asignar' => $usuario->can('Update:Producto'),
            ],
        ];
    }

    /**
     * Lo que va debajo de los precios mientras se escribe: el costo de la
     * unidad y lo que dan la ganancia y el ISV, ya cerrado al lempira. Lo
     * calcula el servidor con bcmath: 34.50 en JavaScript puede ser
     * 34.4999… y cerrar para abajo.
     *
     * El empaque puede llevar su propia ganancia (14-dic-2026: "la unidad al
     * 15, el paquete de 3 al 12"); vacía, la del producto. Y los avisos de
     * `AvisosDePrecio` con los precios como van a quedar —los calculados o
     * los escritos a mano—: con pérdida, o el empaque más caro que sueltas.
     *
     * @return array{unidad: ?string, precio: ?string, empaque: ?string, precio_exacto: ?string, empaque_exacto: ?string, avisos: list<string>}
     */
    #[Renderless]
    public function preciosDelNuevo(mixed $costo, mixed $ganancia, mixed $tasa, mixed $trae, bool $deEmpaque, mixed $gananciaEmpaque = null, mixed $precio = null, mixed $precioEmpaque = null, mixed $empaque = null): array
    {
        $vacio = ['unidad' => null, 'precio' => null, 'empaque' => null, 'precio_exacto' => null, 'empaque_exacto' => null, 'avisos' => []];
        $costo = self::numeroEscrito($costo);
        $tasa = self::tasaElegida($tasa);
        $trae = $deEmpaque ? Cantidad::leer(is_scalar($trae) ? (string) $trae : '') : null;

        if ($costo === null || $tasa === null || ($deEmpaque && $trae === null)) {
            return $vacio;
        }

        $porUnidad = $trae !== null ? Dinero::dividir($costo, $trae) : $costo;
        $salida = [...$vacio, 'unidad' => $trae !== null ? Dinero::formatearCosto(Dinero::redondear($porUnidad, 4)) : null];
        $ganancia = self::numeroEscrito($ganancia);
        $delEmpaque = $trae !== null ? (self::numeroEscrito($gananciaEmpaque) ?? $ganancia) : null;
        $sinIsv = CostoConIsv::paraGuardar($porUnidad, $tasa);
        $exacto = static fn (string $costoBase, string $conGanancia): string => Dinero::redondear(Dinero::multiplicar(
            Dinero::multiplicar($costoBase, Dinero::sumar('1', Dinero::dividir($conGanancia, '100'))),
            Dinero::sumar('1', $tasa),
        ));

        if (Dinero::comparar($costo, '0') > 0 && $ganancia !== null) {
            $salida['precio'] = PrecioSugeridoService::precioPara($sinIsv, $ganancia, $tasa);
            $salida['precio_exacto'] = $exacto($sinIsv, $ganancia);
        }

        if (Dinero::comparar($costo, '0') > 0 && $trae !== null && $delEmpaque !== null) {
            $salida['empaque'] = PrecioSugeridoService::precioPara(Dinero::multiplicar($sinIsv, $trae), $delEmpaque, $tasa);
            $salida['empaque_exacto'] = $exacto(Dinero::multiplicar($sinIsv, $trae), $delEmpaque);
        }

        $precioFinal = $salida['precio'] ?? self::numeroEscrito($precio);
        $empaqueFinal = $trae !== null ? ($salida['empaque'] ?? self::numeroEscrito($precioEmpaque)) : null;
        $nombre = is_string($empaque) && trim($empaque) !== '' ? trim($empaque) : 'El empaque';
        $perdidaDelEmpaque = $trae !== null ? AvisosDePrecio::conPerdida($empaqueFinal, Dinero::multiplicar($sinIsv, $trae), $tasa) : null;

        $salida['avisos'] = array_values(array_filter([
            AvisosDePrecio::conPerdida($precioFinal, $sinIsv, $tasa),
            $perdidaDelEmpaque !== null ? "{$nombre}: {$perdidaDelEmpaque}" : null,
            $trae !== null ? AvisosDePrecio::masCaraQueSueltas($empaqueFinal, $trae, $precioFinal, $nombre) : null,
        ], static fn (?string $aviso): bool => $aviso !== null));

        return $salida;
    }

    /**
     * «Crear y agregar»: el producto se crea con lo del recuadro y la línea
     * entra con lo que llegó y su costo como viene en la factura. Si algo no
     * se puede, el recuadro queda abierto con el porqué.
     *
     * Con ganancia, el precio lo calcula el servidor, no el navegador: es el
     * mismo que dejaría la entrada al registrarse.
     *
     * @param array<string, mixed> $datos
     *
     * @return array{estado: string, mensaje?: string, caja?: array<string, mixed>, combo?: array<string, mixed>}
     */
    public function crearNuevo(array $datos): array
    {
        $usuario = Auth::user();

        if (! $usuario instanceof User || ! $usuario->can('create', Producto::class)) {
            return ['estado' => 'error', 'mensaje' => 'No tenés permiso para crear productos.'];
        }

        $alta = app(AltaDeProductoService::class);
        $vendePor = is_string($datos['forma'] ?? null) ? $datos['forma'] : '';
        $forma = $alta->formas()[$vendePor] ?? null;

        if ($forma === null) {
            return ['estado' => 'error', 'mensaje' => 'Se vende por '.$alta->listaDeFormas().'.'];
        }

        $codigo = CodigoBarras::normalizar(is_scalar($datos['codigo'] ?? null) ? (string) $datos['codigo'] : '');
        $deEmpaque = ($datos['de_empaque'] ?? false) === true;
        $empaque = $deEmpaque && is_string($datos['empaque'] ?? null) ? $datos['empaque'] : null;
        $trae = $deEmpaque ? Cantidad::leer(is_scalar($datos['trae'] ?? null) ? (string) $datos['trae'] : '') : null;
        $llegaron = Cantidad::leer(is_scalar($datos['llegaron'] ?? null) ? (string) $datos['llegaron'] : '');
        $tasa = self::tasaElegida($datos['tasa'] ?? null);
        $costo = self::numeroEscrito($datos['costo'] ?? null);
        $ganancia = self::numeroEscrito($datos['ganancia'] ?? null);
        $gananciaEmpaque = $deEmpaque ? self::numeroEscrito($datos['ganancia_empaque'] ?? null) : null;
        $categoria = is_numeric($datos['categoria'] ?? null) ? (int) $datos['categoria'] : 0;

        $problema = match (true) {
            $codigo === ''                                                               => 'Falta el código.',
            $categoria === 0                                                             => 'Elegí la categoría.',
            $tasa === null                                                               => 'Elegí el ISV.',
            $deEmpaque && $empaque === null                                              => 'Elegí qué empaque es.',
            $deEmpaque && $trae === null                                                 => 'Decí cuántas trae el empaque.',
            $llegaron === null                                                           => 'Decí cuántas llegaron.',
            ($deEmpaque || ! $forma['decimales']) && Cantidad::tieneDecimales($llegaron) => 'Lo que llegó va en enteros.',
            $costo === null || Dinero::comparar($costo, '0') <= 0                        => 'Escribí el costo como viene en la factura.',
            default                                                                      => null,
        };

        if ($problema !== null || $costo === null || $tasa === null || $llegaron === null) {
            return ['estado' => 'error', 'mensaje' => $problema ?? 'Revisá el recuadro.'];
        }

        $costoBase = CostoConIsv::paraGuardar($trae !== null ? Dinero::dividir($costo, $trae) : $costo, $tasa);

        // Cada precio sale de su ganancia, o queda como se escribió.
        $precio = $ganancia !== null
            ? $alta->sugeridos($costoBase, $ganancia, $tasa)['precio']
            : (self::numeroEscrito($datos['precio'] ?? null) ?? '0');
        $delEmpaque = $gananciaEmpaque ?? $ganancia;
        $precioEmpaque = match (true) {
            ! $deEmpaque         => null,
            $delEmpaque !== null => $alta->sugeridos($costoBase, $delEmpaque, $tasa, $trae)['empaque'],
            default              => self::numeroEscrito($datos['precio_empaque'] ?? null),
        };

        $codigoUnidad = CodigoBarras::normalizar(is_scalar($datos['codigo_unidad'] ?? null) ? (string) $datos['codigo_unidad'] : '');

        try {
            $producto = $alta->crear(new ProductoNuevo(
                nombre: is_string($datos['nombre'] ?? null) ? $datos['nombre'] : '',
                categoriaId: $categoria,
                seVendePor: $vendePor,
                tasaIsv: $tasa,
                ganancia: $ganancia,
                precio: $precio,
                costo: $costoBase,
                codigo: $deEmpaque ? ($codigoUnidad !== '' ? $codigoUnidad : null) : $codigo,
                empaque: $empaque,
                trae: $trae,
                codigoEmpaque: $deEmpaque ? $codigo : null,
                precioEmpaque: $precioEmpaque,
                gananciaEmpaque: $gananciaEmpaque,
            ));
        } catch (GrupoOlympoException $e) {
            return ['estado' => 'error', 'mensaje' => $e->getMessage()];
        }

        [$base, $delEmpaque] = $alta->presentacionesDe($producto);
        $variante = $deEmpaque && $delEmpaque instanceof Variante ? $delEmpaque : $base;
        $resultado = $this->agregarLinea($variante->id, Cantidad::formatear($llegaron), self::legible($costo));

        if ($resultado['estado'] === 'agregado') {
            $resultado['mensaje'] = '✓ Producto nuevo: '.(EntradaForm::etiquetaDe($variante->id) ?? $producto->nombre).' · '.Cantidad::formatear($llegaron).' en la entrada.';
        }

        return $resultado;
    }

    /**
     * «Ya lo tengo con otro código» (11-dic-2026): el Welches que llegó con
     * otra etiqueta. El código escaneado se le suma a la presentación que se
     * eligió y la línea entra. Ya no vuelve a preguntar.
     *
     * @return array{estado: string, mensaje?: string, caja?: array<string, mixed>, combo?: array<string, mixed>}
     */
    public function asignarCodigo(int $varianteId, string $codigo, string $cantidad = '1'): array
    {
        $variante = Variante::query()->with('producto:id,nombre')->find($varianteId);
        $usuario = Auth::user();

        if (! $variante instanceof Variante || ! $variante->activo) {
            return ['estado' => 'error', 'mensaje' => 'Ese producto ya no está activo.'];
        }

        if (! $usuario instanceof User || ! $usuario->can('update', $variante->producto)) {
            return ['estado' => 'error', 'mensaje' => 'No tenés permiso para cambiarle los códigos a un producto.'];
        }

        try {
            app(CodigosDeBarraService::class)->agregarOtro($variante, $codigo);
        } catch (GrupoOlympoException $e) {
            return ['estado' => 'error', 'mensaje' => $e->getMessage()];
        }

        $resultado = $this->agregarLinea($varianteId, Cantidad::leer($cantidad) !== null ? Cantidad::formatear($cantidad) : '1');

        if ($resultado['estado'] === 'agregado') {
            $resultado['mensaje'] = '✓ El código '.CodigoBarras::normalizar($codigo).' ahora también es de '.(EntradaForm::etiquetaDe($varianteId) ?? $variante->producto->nombre).'. '.($resultado['mensaje'] ?? '');
        }

        return $resultado;
    }

    /**
     * EL FARDO QUE SE RECONOCE (14-dic-2026). El código de 14 dígitos del
     * fardo lleva adentro el de la botella (`CodigoBarras::unidadDelEmpaque`).
     * Si la botella ya está en el catálogo, en vez de «Producto nuevo» se
     * pregunta: ¿es el fardo que ya tiene sin código, o un empaque nuevo de
     * ese producto? Null si no se reconoce: sigue «Producto nuevo».
     *
     * @return array{estado: string, mensaje?: string, empaque?: array<string, mixed>}|null
     */
    private function empaqueReconocido(string $codigo, string $cantidad): ?array
    {
        $deLaUnidad = CodigoBarras::unidadDelEmpaque($codigo);
        $id = $deLaUnidad !== null ? EntradaForm::porCodigo($deLaUnidad) : null;
        $encontrada = $id !== null ? Variante::query()->with('producto')->find($id) : null;

        if (! $encontrada instanceof Variante || ! $encontrada->producto instanceof Producto) {
            return null;
        }

        $base = $encontrada->variante_base_id !== null
            ? Variante::query()->with('producto')->find($encontrada->variante_base_id)
            : $encontrada;

        if (! $base instanceof Variante || ! $base->producto instanceof Producto) {
            return null;
        }

        $usuario = Auth::user();

        if (! $usuario instanceof User || ! $usuario->can('update', $base->producto)) {
            return ['estado' => 'error', 'mensaje' => "El código {$codigo} parece un empaque de «{$base->producto->nombre}», pero no está registrado. Pedile a quien maneja el catálogo que se lo ponga."];
        }

        $alta = app(AltaDeProductoService::class);
        $forma = null;

        foreach ($alta->formas() as $nombre => $candidata) {
            if ($candidata['tipo'] === (int) $base->producto->tipo_producto_id && $candidata['unidad'] === (int) $base->producto->unidad_id) {
                $forma = ['nombre' => $nombre, ...$candidata];
            }
        }

        // Los empaques que ya tiene sin código: el más probable es uno de esos.
        $sinCodigo = Variante::query()
            ->with('producto:id,nombre,unidad_id')
            ->where('variante_base_id', $base->id)
            ->where('activo', true)
            ->whereDoesntHave('codigosBarra')
            ->orderBy('factor_base')
            ->get()
            ->map(static fn (Variante $v): array => ['id' => $v->id, 'etiqueta' => EntradaForm::etiquetaPara($v)])
            ->all();

        $costo = app(SurtidoService::class)->costosVigentes([$base->id])[$base->id] ?? '0';
        $ganancia = $base->ganancia ?? $base->producto->ganancia;

        return [
            'estado'  => 'empaque',
            'empaque' => [
                'codigo'     => $codigo,
                'cantidad'   => Cantidad::formatear($cantidad),
                'base_id'    => $base->id,
                'producto'   => $base->producto->nombre,
                'unidad'     => EntradaForm::etiquetaPara($base),
                'forma'      => $forma['nombre'] ?? '',
                'sin_codigo' => $sinCodigo,
                // Lo que se puede crear: los empaques de esa forma de vender.
                'empaques'     => $forma !== null ? array_keys($forma['empaques']) : [],
                'decimales'    => $forma['decimales'] ?? false,
                'ganancia'     => is_numeric($ganancia) ? rtrim(rtrim(Dinero::redondear((string) $ganancia), '0'), '.') : '',
                'costo_unidad' => Dinero::comparar($costo, '0') > 0 ? Dinero::formatearCosto(EntradaForm::comoEnFactura($base, $costo)) : null,
            ],
        ];
    }

    /**
     * «No, es otro producto»: el código no era del fardo de ese, se abre
     * «Producto nuevo» como siempre.
     *
     * @return array{estado: string, mensaje?: string, nuevo?: array<string, mixed>}
     */
    public function productoNuevoCon(string $codigo, string $cantidad = '1'): array
    {
        return $this->ofrecerProductoNuevo(CodigoBarras::normalizar($codigo), Cantidad::leer($cantidad) ?? '1');
    }

    /**
     * «Crear el empaque y agregar»: el fardo nace en el producto que ya
     * existe, con el código escaneado, y entra a la entrada. El precio: el
     * escrito, o el que da la ganancia sobre el costo de la unidad.
     *
     * @param array<string, mixed> $datos
     *
     * @return array{estado: string, mensaje?: string}
     */
    public function crearEmpaque(array $datos): array
    {
        $base = Variante::query()->with('producto')->find(is_numeric($datos['base_id'] ?? null) ? (int) $datos['base_id'] : 0);
        $usuario = Auth::user();

        if (! $base instanceof Variante || ! $base->producto instanceof Producto || ! $base->activo) {
            return ['estado' => 'error', 'mensaje' => 'Ese producto ya no está activo.'];
        }

        if (! $usuario instanceof User || ! $usuario->can('update', $base->producto)) {
            return ['estado' => 'error', 'mensaje' => 'No tenés permiso para cambiar los productos.'];
        }

        $empaque = is_string($datos['empaque'] ?? null) ? $datos['empaque'] : '';
        $trae = is_scalar($datos['trae'] ?? null) ? (string) $datos['trae'] : '';
        $codigo = is_scalar($datos['codigo'] ?? null) ? CodigoBarras::normalizar((string) $datos['codigo']) : '';
        $llegaron = Cantidad::leer(is_scalar($datos['cantidad'] ?? null) ? (string) $datos['cantidad'] : '') ?? '1';
        $ganancia = self::numeroEscrito($datos['ganancia'] ?? null);
        $precio = self::numeroEscrito($datos['precio'] ?? null);
        $costo = app(SurtidoService::class)->costosVigentes([$base->id])[$base->id] ?? '0';
        $cuantas = Cantidad::leer($trae);
        $conGanancia = $ganancia ?? (is_numeric($base->ganancia ?? $base->producto->ganancia) ? (string) ($base->ganancia ?? $base->producto->ganancia) : null);

        if ($precio === null && $cuantas !== null && $conGanancia !== null && Dinero::comparar($costo, '0') > 0) {
            $precio = PrecioSugeridoService::precioPara(Dinero::multiplicar($costo, $cuantas), $conGanancia, $base->tasa_isv);
        }

        try {
            $nuevo = app(AltaDeProductoService::class)->agregarEmpaque($base, $empaque, $trae, $codigo, $precio ?? '0', $ganancia);
        } catch (GrupoOlympoException $e) {
            return ['estado' => 'error', 'mensaje' => $e->getMessage()];
        }

        $sugerido = $cuantas !== null && Dinero::comparar($costo, '0') > 0
            ? self::legible(Dinero::redondear(EntradaForm::comoEnFactura($base, Dinero::multiplicar($costo, $cuantas)), 2))
            : null;
        $resultado = $this->agregarLinea($nuevo->id, Cantidad::formatear($llegaron), $sugerido);

        if ($resultado['estado'] === 'agregado') {
            $resultado['mensaje'] = '✓ '.(EntradaForm::etiquetaDe($nuevo->id) ?? $empaque).' quedó con el código '.$codigo.' a '.Dinero::formatear($nuevo->precio_venta).'. '.($resultado['mensaje'] ?? '');
        }

        return $resultado;
    }

    /**
     * «LÁCTEOS › LECHE», en orden alfabético: es lo que se busca escribiendo.
     *
     * @return list<array{id: int, nombre: string}>
     */
    private static function categoriasParaElegir(): array
    {
        return Categoria::query()
            ->with('parent:id,nombre')
            ->where('activa', true)
            ->get(['id', 'nombre', 'parent_id'])
            ->map(static fn (Categoria $c): array => [
                'id'     => (int) $c->id,
                'nombre' => $c->parent instanceof Categoria ? $c->parent->nombre.' › '.$c->nombre : $c->nombre,
            ])
            ->sortBy(static fn (array $c): string => Str::lower(Str::ascii($c['nombre'])))
            ->values()
            ->all();
    }

    /**
     * Las tasas del producto: la general, la de licores y tabaco, y exento.
     *
     * @return list<array{valor: string, etiqueta: string}>
     */
    private static function tasasDeIsv(): array
    {
        $tasa = static fn (string $clave): string => Dinero::redondear(is_numeric(config("honduras.impuestos.isv.{$clave}")) ? (string) config("honduras.impuestos.isv.{$clave}") : '0', 4);
        $etiqueta = static fn (string $valor): string => rtrim(rtrim(Dinero::redondear(Dinero::multiplicar($valor, '100')), '0'), '.').' %';

        return [
            ['valor' => $tasa('tasa_general'), 'etiqueta' => $etiqueta($tasa('tasa_general'))],
            ['valor' => $tasa('tasa_alcohol_tabaco'), 'etiqueta' => $etiqueta($tasa('tasa_alcohol_tabaco'))],
            ['valor' => '0.0000', 'etiqueta' => 'Exento'],
        ];
    }

    private static function tasaGeneral(): string
    {
        return self::tasasDeIsv()[0]['valor'];
    }

    /**
     * La tasa que llegó del recuadro, si es una de las del producto.
     *
     * @return numeric-string|null
     */
    private static function tasaElegida(mixed $tasa): ?string
    {
        if (! is_numeric($tasa)) {
            return null;
        }

        foreach (self::tasasDeIsv() as $opcion) {
            if (Dinero::comparar((string) $tasa, $opcion['valor'], 4) === 0) {
                /** @var numeric-string $valor */
                $valor = $opcion['valor'];

                return $valor;
            }
        }

        return null;
    }

    /**
     * Un número escrito en el recuadro: «L 1,250.00», «12,5». Null si está
     * vacío o no es un número no negativo.
     *
     * @return numeric-string|null
     */
    private static function numeroEscrito(mixed $valor): ?string
    {
        return NumeroEscrito::leer(is_scalar($valor) ? (string) $valor : '');
    }

    /**
     * Un solo código para la libra, la arroba y el quintal (5-dic-2026): al
     * escanearlo se elige cuál entró. Vacío si el código es de una sola
     * presentación.
     *
     * @return list<array{id: int, etiqueta: string}>
     */
    private function presentacionesDelCodigo(int $varianteId): array
    {
        $principal = Variante::query()->find($varianteId);

        if (! $principal instanceof Variante) {
            return [];
        }

        // Lo que solo se vende no llega así (14-dic-2026).
        $empaques = $principal->empaquesSinCodigoPropio()->filter(static fn (Variante $v): bool => $v->se_compra)->values();

        if ($empaques->isEmpty()) {
            return [];
        }

        $lista = [];

        foreach (array_filter([$principal, ...$empaques->all()], static fn (Variante $v): bool => $v->se_compra) as $variante) {
            $lista[] = ['id' => (int) $variante->id, 'etiqueta' => EntradaForm::etiquetaDe((int) $variante->id) ?? (string) $variante->nombre_variante];
        }

        return $lista;
    }

    /**
     * Mientras se escribe el nombre: la lista para elegir, sin agregar nada.
     * Los dígitos solos no buscan —son el lector a medio disparar—, y el
     * "10*" del principio no cuenta para buscar.
     *
     * @return list<array{id: int, etiqueta: string}>
     */
    #[Renderless]
    public function sugerencias(string $texto): array
    {
        [, $buscado] = EntradaForm::separarCantidad($texto);

        if (mb_strlen($buscado) < 2 || preg_match('/^\d+$/', $buscado) === 1) {
            return [];
        }

        $lista = [];

        foreach (EntradaForm::buscar($buscado, 8) as $id => $etiqueta) {
            $lista[] = ['id' => $id, 'etiqueta' => $etiqueta];
        }

        return $lista;
    }

    /**
     * La elegida de la lista cuando el nombre coincidió con varias. El texto
     * original viaja para no perder el "10*" que se escribió antes.
     *
     * @return array{estado: string, mensaje?: string, caja?: array<string, mixed>, combo?: array<string, mixed>}
     */
    public function agregarVariante(int $varianteId, string $texto = ''): array
    {
        [$cantidad] = EntradaForm::separarCantidad($texto);

        return $this->agregarLinea($varianteId, $cantidad);
    }

    /**
     * Si el producto ya está en la tabla, suma; si hay una línea vacía (de
     * "Agregar a mano"), la usa; si no, agrega una al final. Dos líneas del
     * mismo producto en una entrada son un error de captura, no dos compras.
     *
     * @return array{estado: string, mensaje?: string, caja?: array<string, mixed>, combo?: array<string, mixed>}
     */
    private function agregarLinea(int $varianteId, string $cantidad, ?string $costoSugerido = null, ?string $costoDelCombo = null): array
    {
        $variante = Variante::query()
            ->with(['producto:id,nombre,unidad_id', 'producto.unidad:id,nombre,abreviatura,permite_fraccion', 'base:id,controla_existencia'])
            ->find($varianteId);

        if (! $variante instanceof Variante || ! $variante->activo) {
            return ['estado' => 'error', 'mensaje' => 'Ese producto ya no está activo.'];
        }

        // La caja de un producto con sabores pregunta qué traía (6-dic-2026).
        $sabores = $this->saboresDeLaCaja($variante);

        if ($sabores !== []) {
            return $this->preguntarQueTraia($variante, $sabores, $cantidad);
        }

        // El combo de productos distintos pregunta cuánto costó, y se abre
        // en lo que trae con ese costo repartido (6 y 11-dic-2026).
        if ($variante->esSurtida()) {
            return $this->preguntarCostoDelCombo($variante, $cantidad);
        }

        if (! $variante->varianteDeExistencia()->controla_existencia) {
            return ['estado' => 'error', 'mensaje' => "«{$variante->producto->nombre}» no lleva inventario: encendele «Inventario» en Productos para poder cargarlo."];
        }

        $unidad = $variante->producto->unidad;

        if (Cantidad::tieneDecimales($cantidad) && ! ($unidad instanceof Unidad && $unidad->permite_fraccion)) {
            return ['estado' => 'error', 'mensaje' => "«{$variante->producto->nombre}» se carga por unidad entera: no acepta {$cantidad}."];
        }

        $etiqueta = EntradaForm::etiquetaPara($variante);
        $data = is_array($this->data) ? $this->data : [];
        /** @var array<string, array<string, mixed>> $lineas */
        $lineas = is_array($data['lineas'] ?? null) ? $data['lineas'] : [];

        foreach ($lineas as $clave => $linea) {
            if (is_numeric($linea['variante_id'] ?? null) && (int) $linea['variante_id'] === $varianteId) {
                $nueva = Cantidad::formatear(Dinero::sumar($linea['cantidad'] ?? 0, $cantidad));

                // Lo del combo trae su costo: la línea queda con el promedio
                // de las dos, para que el importe siga siendo lo pagado.
                if ($costoDelCombo !== null && is_numeric($linea['costo_unitario'] ?? null) && Dinero::comparar($nueva, '0') > 0) {
                    $valor = Dinero::sumar(Dinero::multiplicar($linea['cantidad'] ?? 0, $linea['costo_unitario']), Dinero::multiplicar($cantidad, $costoDelCombo));
                    $lineas[$clave]['costo_unitario'] = self::legible(Dinero::redondear(Dinero::dividir($valor, $nueva), 4));
                } elseif ($costoDelCombo !== null) {
                    $lineas[$clave]['costo_unitario'] = self::legible($costoDelCombo);
                }

                $lineas[$clave]['cantidad'] = $nueva;
                $this->guardarLineas($data, $lineas);

                return ['estado' => 'agregado', 'mensaje' => "✓ {$etiqueta} · ahora son {$nueva}"];
            }
        }

        // La caja surtida trae el costo de cada sabor si nunca se compró
        // suelto; lo del combo, su parte de lo que costó el combo.
        $costo = $costoDelCombo !== null ? self::legible($costoDelCombo) : (EntradaForm::ultimoCosto($varianteId) ?? $costoSugerido);
        $fila = ['variante_id' => $varianteId, 'cantidad' => $cantidad, 'costo_unitario' => $costo];
        $vacia = null;

        foreach ($lineas as $clave => $linea) {
            if (blank($linea['variante_id'] ?? null)) {
                $vacia = $clave;
                break;
            }
        }

        $lineas[$vacia ?? (string) Str::uuid()] = $fila;
        $this->guardarLineas($data, $lineas);

        return ['estado' => 'agregado', 'mensaje' => "✓ {$etiqueta}".($costo === null ? ' · primera compra: escribí el costo' : '')];
    }

    /**
     * LA CAJA DE UN PRODUCTO CON SABORES (6-dic-2026). Mauricio: "llegó una
     * caja de 24 de malteada Sula y esa caja traía 3 presentaciones: que
     * pregunte cuáles… al comprar se marca si la caja venía surtida y de qué,
     * si solo de vainilla y fresa o solo chocolate".
     *
     * Las unidades de cada sabor del producto, si `$caja` es una de sus cajas
     * (la de un sabor o la surtida). Vacío si es otra cosa: la libra, el
     * fardo de un producto sin sabores, una unidad.
     *
     * @return list<array{id: int, nombre: string}>
     */
    private function saboresDeLaCaja(Variante $caja): array
    {
        if ($caja->variante_base_id === null && $caja->clave_atributos !== Variante::CLAVE_SURTIDA) {
            return [];
        }

        $unidades = Variante::query()
            ->where('producto_id', $caja->producto_id)
            ->whereNull('variante_base_id')
            ->where('activo', true)
            ->where('controla_existencia', true)
            ->whereHas('valores.atributo', fn ($q) => $q->where('valores_libres', true))
            ->orderBy('id')
            ->get(['id', 'nombre_variante']);

        // Con un solo sabor no hay nada que preguntar.
        if ($unidades->count() < 2) {
            return [];
        }

        if ($caja->variante_base_id !== null && ! $unidades->contains('id', $caja->variante_base_id)) {
            return [];
        }

        return $unidades
            ->map(static fn (Variante $u): array => ['id' => (int) $u->id, 'nombre' => Str::before((string) $u->nombre_variante, ' · ')])
            ->values()
            ->all();
    }

    /**
     * Abre el recuadro «¿Qué traía la caja?» con lo más probable ya puesto:
     * la caja de vainilla, todo vainilla; la surtida, su reparto. Enter
     * confirma; si vino distinto, se cambia ahí.
     *
     * @param list<array{id: int, nombre: string}> $sabores
     *
     * @return array{estado: string, mensaje?: string, caja?: array<string, mixed>}
     */
    private function preguntarQueTraia(Variante $caja, array $sabores, string $cajas): array
    {
        $nombre = $caja->producto->nombre;

        if (Cantidad::tieneDecimales($cajas)) {
            return ['estado' => 'error', 'mensaje' => "La caja de «{$nombre}» se recibe entera: no acepta {$cajas}."];
        }

        $porCaja = [];

        if ($caja->clave_atributos === Variante::CLAVE_SURTIDA) {
            foreach ($caja->componentes()->get(['componente_id', 'cantidad']) as $componente) {
                $porCaja[$componente->componente_id] = (int) $componente->cantidad;
            }
        } elseif ($caja->variante_base_id !== null) {
            $porCaja[$caja->variante_base_id] = (int) $caja->factor_base;
        }

        $trae = array_sum($porCaja);

        if ($trae <= 0) {
            return ['estado' => 'error', 'mensaje' => "La caja de «{$nombre}» no dice cuántas trae. Revisala en Catálogo → Productos."];
        }

        $presentacion = $caja->clave_atributos === Variante::CLAVE_SURTIDA
            ? 'Caja surtida'
            : Str::after((string) $caja->nombre_variante, ' · ');

        // Lo que cuesta hoy una caja, como en la factura: el punto de partida
        // para escribir el de esta compra (11-dic-2026).
        $costos = app(SurtidoService::class)->costosVigentes(array_keys($porCaja));
        $hoy = '0';

        foreach ($porCaja as $id => $cuantas) {
            $hoy = Dinero::sumar($hoy, Dinero::multiplicar((string) $cuantas, EntradaForm::comoEnFactura($id, $costos[$id] ?? '0')));
        }

        $isv = self::comoSeEscribe([(string) $caja->tasa_isv]);

        return [
            'estado' => 'caja',
            'caja'   => [
                'id'      => $caja->id,
                'titulo'  => "{$nombre} · {$presentacion} de {$trae}",
                'trae'    => $trae,
                'costo'   => Dinero::comparar($hoy, '0') > 0 ? Dinero::redondear($hoy) : '',
                'isv'     => $isv,
                'cajas'   => max(1, (int) $cajas),
                'sabores' => array_map(static fn (array $sabor): array => [
                    ...$sabor,
                    'cantidad' => ($porCaja[$sabor['id']] ?? 0) * max(1, (int) $cajas),
                ], $sabores),
            ],
        ];
    }

    /**
     * Lo que se marcó en «¿Qué traía la caja?»: una línea por sabor, en
     * unidades. Tiene que sumar lo que traen las cajas: 2 cajas de 24 son
     * 48, ni una más ni una menos.
     *
     * El costo de cada caja, como en la factura (con ISV si es gravado), se
     * reparte parejo por unidad (`RepartoDeCombo::parejo`). Vacío, cada sabor
     * entra con su costo de siempre, como antes del 11-dic-2026.
     *
     * @param array<int|string, mixed> $porSabor [unidad del sabor => cuántas]
     *
     * @return array{estado: string, mensaje?: string}
     */
    public function recibirCaja(int $cajaId, mixed $cajas, array $porSabor, mixed $costo = null): array
    {
        $caja = Variante::query()->with('producto:id,nombre')->find($cajaId);

        if (! $caja instanceof Variante || ! $caja->activo) {
            return ['estado' => 'error', 'mensaje' => 'Esa caja ya no está activa.'];
        }

        $sabores = $this->saboresDeLaCaja($caja);
        $abierta = $this->preguntarQueTraia($caja, $sabores, is_numeric($cajas) ? (string) (int) $cajas : '1');

        if ($sabores === [] || $abierta['estado'] !== 'caja' || ! is_numeric($cajas) || (int) $cajas < 1) {
            return ['estado' => 'error', 'mensaje' => 'Decí cuántas cajas llegaron.'];
        }

        $nombres = array_column($sabores, 'nombre', 'id');
        $total = (int) $cajas * (int) ($abierta['caja']['trae'] ?? 0);
        $cantidades = [];

        foreach ($porSabor as $id => $cantidad) {
            if (! isset($nombres[(int) $id]) || ! is_numeric($cantidad) || (int) $cantidad < 0 || Cantidad::tieneDecimales((string) $cantidad)) {
                return ['estado' => 'error', 'mensaje' => 'Cada sabor va en unidades enteras.'];
            }

            if ((int) $cantidad > 0) {
                $cantidades[(int) $id] = (int) $cantidad;
            }
        }

        $suma = array_sum($cantidades);

        if ($suma !== $total) {
            return ['estado' => 'error', 'mensaje' => "Las cajas traen {$total} y marcaste {$suma}: revisá los sabores."];
        }

        $escrito = is_scalar($costo) ? trim((string) $costo) : '';
        $porCaja = $escrito === '' ? null : NumeroEscrito::leer($escrito);

        if ($escrito !== '' && $porCaja === null) {
            return ['estado' => 'error', 'mensaje' => 'El costo de la caja va en lempiras, sin signo menos. Ejemplo: 258.00'];
        }

        $repartido = $porCaja !== null ? RepartoDeCombo::parejo(Dinero::multiplicar($porCaja, (string) (int) $cajas), $cantidades) : [];
        $costos = app(SurtidoService::class)->costosVigentes(array_keys($cantidades));
        $detalle = [];

        foreach ($cantidades as $id => $cantidad) {
            $vigente = $costos[$id] ?? null;
            $resultado = $this->agregarLinea(
                $id,
                (string) $cantidad,
                $vigente !== null && Dinero::comparar($vigente, '0') > 0 ? Dinero::redondear(EntradaForm::comoEnFactura($id, $vigente), 2) : null,
                $repartido[$id] ?? null,
            );

            if ($resultado['estado'] !== 'agregado') {
                return $resultado;
            }

            $detalle[] = "{$cantidad} {$nombres[$id]}";
        }

        $cuantas = (int) $cajas === 1 ? '1 caja' : "{$cajas} cajas";
        $trae = (int) ($abierta['caja']['trae'] ?? 0);
        $aCuanto = $porCaja !== null && $trae > 0
            ? ' A '.Dinero::formatear($porCaja).' la caja: '.Dinero::formatear(Dinero::dividir($porCaja, (string) $trae)).' c/u.'
            : '';

        return ['estado' => 'agregado', 'mensaje' => "✓ {$cuantas} de {$caja->producto->nombre}: ".implode(' · ', $detalle).'.'.$aCuanto];
    }

    /**
     * EL COMBO (11-dic-2026). Mauricio: "compramos una promoción de un champú
     * y un acondicionador, el costo total fue de 1,000; un cliente se quiere
     * llevar solo el champú… debe calcular el costo de cada uno".
     *
     * Escanear el combo abre «¿Cuánto costó cada combo?» con lo que trae y a
     * cuánto se vende cada uno suelto: el costo se reparte en esa proporción
     * (`RepartoDeCombo`). La existencia entra a cada producto, no al combo.
     *
     * @return array{estado: string, mensaje?: string, combo?: array<string, mixed>}
     */
    private function preguntarCostoDelCombo(Variante $combo, string $combos): array
    {
        $nombre = $this->nombreDelCombo($combo);

        if (Cantidad::tieneDecimales($combos)) {
            return ['estado' => 'error', 'mensaje' => "«{$nombre}» se recibe entero: no acepta {$combos}."];
        }

        $partes = $this->partesDelCombo($combo);

        if (is_string($partes)) {
            return ['estado' => 'error', 'mensaje' => $partes];
        }

        $costos = app(SurtidoService::class)->costosVigentes(array_column($partes, 'variante_id'));
        $hoy = '0';

        foreach ($partes as $parte) {
            $hoy = Dinero::sumar($hoy, Dinero::multiplicar($parte['cantidad'], EntradaForm::comoEnFactura($parte['variante_id'], $costos[$parte['variante_id']] ?? '0')));
        }

        /** @var array<int, string> $tasas */
        $tasas = Variante::query()
            ->whereIn('id', array_column($partes, 'variante_id'))
            ->pluck('tasa_isv', 'id')
            ->map(static fn (mixed $tasa): string => is_scalar($tasa) ? (string) $tasa : '0')
            ->all();

        return [
            'estado' => 'combo',
            'combo'  => [
                'id'     => $combo->id,
                'titulo' => $nombre,
                'combos' => max(1, (int) $combos),
                // Lo que cuestan hoy sus productos: el punto de partida.
                'costo'      => Dinero::comparar($hoy, '0') > 0 ? Dinero::redondear($hoy) : '',
                'isv'        => self::comoSeEscribe(array_values($tasas)),
                'por_igual'  => in_array(null, array_column($partes, 'peso'), true),
                'por_tamano' => ! in_array(null, array_column($partes, 'tamano'), true),
                // 14-dic-2026: lo que le toca a cada uno se ve mientras se
                // escribe, y se puede cambiar a mano (el id y el peso son
                // para la cuenta en la pantalla).
                'partes' => array_map(static fn (array $parte): array => [
                    'id'       => $parte['variante_id'],
                    'nombre'   => $parte['nombre'],
                    'cantidad' => Cantidad::formatear($parte['cantidad']),
                    'n'        => Dinero::n($parte['cantidad']),
                    'peso'     => $parte['peso'],
                    'precio'   => $parte['peso'] !== null && $parte['tamano'] === null ? Dinero::formatear($parte['peso']) : null,
                    'tamano'   => $parte['tamano'],
                    'isv'      => self::comoSeEscribe([$tasas[$parte['variante_id']] ?? '0'], 'exento'),
                    'costo'    => '',
                    'manual'   => false,
                ], $partes),
            ],
        ];
    }

    /**
     * Lo que se contestó en «¿Cuánto costó cada combo?»: una línea por cada
     * producto que trae, con su parte del costo. Sin costo, cada uno entra
     * con su último costo, como antes.
     *
     * @return array{estado: string, mensaje?: string}
     */
    public function recibirCombo(int $comboId, mixed $combos, mixed $costo, mixed $aMano = null): array
    {
        $combo = Variante::query()->with('producto:id,nombre')->find($comboId);

        if (! $combo instanceof Variante || ! $combo->activo || ! $combo->esSurtida()) {
            return ['estado' => 'error', 'mensaje' => 'Ese combo ya no está activo.'];
        }

        if (! is_numeric($combos) || (int) $combos < 1 || Cantidad::tieneDecimales((string) $combos)) {
            return ['estado' => 'error', 'mensaje' => 'Decí cuántos combos llegaron, en enteros.'];
        }

        $costo = trim(str_replace(',', '.', is_scalar($costo) ? (string) $costo : ''));

        if ($costo !== '' && (! is_numeric($costo) || Dinero::esNegativo($costo))) {
            return ['estado' => 'error', 'mensaje' => 'El costo del combo va en lempiras, sin signo menos.'];
        }

        $partes = $this->partesDelCombo($combo);

        if (is_string($partes)) {
            return ['estado' => 'error', 'mensaje' => $partes];
        }

        $reparto = $costo !== '' ? RepartoDeCombo::repartir($costo, $partes) : null;

        // 14-dic-2026: "que coloque cuánto sale cada uno". Lo escrito a mano
        // manda, siempre que sume lo que costó el combo.
        if (is_array($aMano) && $aMano !== [] && $reparto !== null) {
            $suma = '0';
            $costos = [];

            foreach ($partes as $parte) {
                $suyo = $aMano[$parte['variante_id']] ?? $aMano[(string) $parte['variante_id']] ?? null;
                $suyo = is_scalar($suyo) ? trim(str_replace(',', '.', (string) $suyo)) : '';

                if (! is_numeric($suyo) || Dinero::esNegativo($suyo)) {
                    return ['estado' => 'error', 'mensaje' => "Poné cuánto sale {$parte['nombre']}, en lempiras."];
                }

                $costos[$parte['variante_id']] = Dinero::redondear($suyo, 4);
                $suma = Dinero::sumar($suma, Dinero::multiplicar($suyo, $parte['cantidad']));
            }

            if (Dinero::comparar(Dinero::redondear($suma), Dinero::redondear($costo)) !== 0) {
                return ['estado' => 'error', 'mensaje' => 'Lo de cada uno suma '.Dinero::formatear($suma).' y el combo costó '.Dinero::formatear($costo).'. Tiene que dar lo mismo.'];
            }

            $reparto = ['costos' => $costos, 'partes' => [], 'por_igual' => false, 'a_mano' => true];
        }

        $detalle = [];

        foreach ($partes as $parte) {
            $id = $parte['variante_id'];
            $cantidad = Cantidad::formatear(Dinero::multiplicar($parte['cantidad'], (string) (int) $combos));
            $suyo = $reparto['costos'][$id] ?? null;
            $vigente = $suyo === null ? (app(SurtidoService::class)->costosVigentes([$id])[$id] ?? null) : null;

            $resultado = $this->agregarLinea(
                $id,
                $cantidad,
                $vigente !== null && Dinero::comparar($vigente, '0') > 0 ? Dinero::redondear(EntradaForm::comoEnFactura($id, $vigente), 2) : null,
                $suyo,
            );

            if ($resultado['estado'] !== 'agregado') {
                return $resultado;
            }

            $detalle[] = $cantidad.' '.$parte['nombre'].($suyo !== null ? ' a '.Dinero::formatearCosto($suyo) : '');
        }

        $cuantos = (int) $combos === 1 ? '1 combo' : "{$combos} combos";
        $como = match (true) {
            $reparto === null                                       => ' Cada uno con su último costo.',
            isset($reparto['a_mano'])                               => ' Con lo que pusiste de cada uno.',
            $reparto['por_igual']                                   => ' Repartido por igual: alguno no tiene precio ni costo para medirlo.',
            ! in_array(null, array_column($partes, 'tamano'), true) => ' Repartido según el tamaño de cada uno.',
            default                                                 => ' Repartido según el precio de cada uno.',
        };

        return ['estado' => 'agregado', 'mensaje' => "✓ {$cuantos} de {$this->nombreDelCombo($combo)}: ".implode(' · ', $detalle).'.'.$como];
    }

    /**
     * Cómo se escribe el costo, al lado de donde se escribe (11-dic-2026).
     * Mauricio: "costo con ISV si es gravado, solo costo si es exento". Vacío
     * si la tienda escribe los costos sin ISV: ahí no hay nada que aclarar.
     *
     * @param list<string> $tasas La del producto, o las de lo que trae el combo
     * @param string $exento Lo que dice si ninguno lleva ISV
     */
    private static function comoSeEscribe(array $tasas, string $exento = 'exento: solo el costo'): string
    {
        if ($tasas === [] || ! Negocio::actual()->costoConIsv()) {
            return '';
        }

        $gravadas = count(array_filter($tasas, static fn (string $tasa): bool => Dinero::comparar($tasa, '0') > 0));

        return match ($gravadas) {
            count($tasas) => 'con ISV',
            0             => $exento,
            default       => 'con ISV lo gravado',
        };
    }

    /**
     * «MALTEADA SULA · Caja surtida» si es la caja de un producto con
     * sabores; el nombre del combo si es un producto aparte.
     */
    private function nombreDelCombo(Variante $combo): string
    {
        return trim($combo->producto->nombre.($combo->clave_atributos === Variante::CLAVE_SURTIDA ? ' · '.$combo->nombre_variante : ''));
    }

    /**
     * Lo que trae UN combo, con lo que vale cada producto suelto para
     * repartir el costo: su precio de venta; sin precio, el que daría su
     * ganancia sobre su costo; sin nada de eso, null. O el porqué no se puede
     * abrir.
     *
     * @return list<array{variante_id: int, cantidad: string, nombre: string, peso: ?string, tamano: ?string}>|string
     */
    private function partesDelCombo(Variante $combo): array|string
    {
        $partes = app(SurtidoService::class)->abrir($combo, '1');
        $ids = array_map(static fn (array $parte): int => $parte['variante_id'], $partes);
        $variantes = Variante::query()->with('producto')->whereIn('id', $ids)->where('activo', true)->get()->keyBy('id');

        if ($partes === [] || $variantes->count() !== count(array_unique($ids))) {
            return "«{$this->nombreDelCombo($combo)}» tiene un producto adentro que ya no está activo. Revisá qué trae en Catálogo → Productos.";
        }

        $servicio = app(SurtidoService::class);
        $etiquetas = $servicio->etiquetas($ids);
        $costos = $servicio->costosVigentes($ids);
        $precios = app(PrecioSugeridoService::class);
        // 14-dic-2026: con el tamaño de todos (ml o g), se reparte por tamaño.
        $medidas = VarianteComponente::query()->where('variante_id', $combo->id)->pluck('medida', 'componente_id');
        $porTamano = $medidas->count() === count(array_unique($ids))
            && $medidas->every(static fn (mixed $m): bool => is_numeric($m) && Dinero::comparar((string) $m, '0') > 0);
        // Del mismo producto basta el sabor: «VAINILLA · Unidad».
        $salida = [];

        foreach ($partes as $parte) {
            /** @var Variante $variante */
            $variante = $variantes[$parte['variante_id']];
            $peso = match (true) {
                $porTamano                                         => Dinero::n((string) $medidas[$variante->id]),
                Dinero::comparar($variante->precio_venta, '0') > 0 => Dinero::redondear($variante->precio_venta),
                default                                            => $precios->sugerido($variante, $costos[$variante->id] ?? '0'),
            };

            $salida[] = [
                'variante_id' => $variante->id,
                'cantidad'    => $parte['cantidad'],
                'nombre'      => $variante->producto_id === $combo->producto_id
                    ? (string) $variante->nombre_variante
                    : ($etiquetas[$variante->id] ?? $variante->producto->nombre),
                'peso'   => $peso,
                'tamano' => $porTamano ? Cantidad::formatear((string) $medidas[$variante->id]) : null,
            ];
        }

        return $salida;
    }

    /**
     * Un costo de 4 decimales como se escribe: 625.0000 → 625.00, pero
     * 384.6150 → 384.615. Los ceros de más no caben en la casilla.
     */
    private static function legible(string $costo): string
    {
        $costo = Dinero::redondear($costo, 4);

        return str_contains($costo, '.') ? (string) preg_replace('/(\.\d\d\d*?)0+$/', '$1', $costo) : $costo;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $lineas
     */
    private function guardarLineas(array $data, array $lineas): void
    {
        $data['lineas'] = $lineas;
        $this->data = $data;
    }

    public function getBreadcrumb(): string
    {
        return 'Registrar';
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label('Registrar entrada')
            ->icon('heroicon-o-arrow-down-tray');
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->label('Registrar y cargar otra');
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Entrada registrada: la existencia ya subió';
    }
}
