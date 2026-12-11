<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\ValueObjects\CodigoBarras;
use App\Filament\Resources\Entradas\EntradaResource;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Models\Entrada;
use App\Models\EntradaLinea;
use App\Models\Existencia;
use App\Models\Tienda;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Catalogo\SurtidoService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\Cantidad;
use App\Support\Dinero;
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
    }

    /**
     * Lo que llega del buscador de arriba de la tabla: el lector o un nombre
     * (14-oct-2026). Devuelve a Alpine qué pasó, para que lo diga debajo del
     * buscador sin una notificación por cada escaneo.
     *
     * @return array{estado: string, mensaje?: string, opciones?: list<array{id: int, etiqueta: string}>, caja?: array<string, mixed>}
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

            return $opciones === []
                ? $this->agregarLinea($porCodigo, $cantidad)
                : ['estado' => 'varios', 'opciones' => $opciones];
        }

        if (CodigoBarras::pareceCodigo($buscado)) {
            return ['estado' => 'error', 'mensaje' => "El código {$buscado} no está registrado. Cargalo en Catálogo → Productos y volvé a escanear."];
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

        $empaques = $principal->empaquesSinCodigoPropio();

        if ($empaques->isEmpty()) {
            return [];
        }

        $lista = [];

        foreach ([$principal, ...$empaques->all()] as $variante) {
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
     * @return array{estado: string, mensaje?: string, caja?: array<string, mixed>}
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
     * @return array{estado: string, mensaje?: string, caja?: array<string, mixed>}
     */
    private function agregarLinea(int $varianteId, string $cantidad, ?string $costoSugerido = null): array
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

        // El combo de productos distintos se abre en lo que trae (6-dic-2026).
        if ($variante->esSurtida()) {
            return $this->abrirSurtida($variante, $cantidad);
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
                $lineas[$clave]['cantidad'] = $nueva;
                $this->guardarLineas($data, $lineas);

                return ['estado' => 'agregado', 'mensaje' => "✓ {$etiqueta} · ahora son {$nueva}"];
            }
        }

        // La caja surtida trae el costo de cada sabor si nunca se compró suelto.
        $costo = EntradaForm::ultimoCosto($varianteId) ?? $costoSugerido;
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

        return [
            'estado' => 'caja',
            'caja'   => [
                'id'      => $caja->id,
                'titulo'  => "{$nombre} · {$presentacion} de {$trae}",
                'trae'    => $trae,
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
     * unidades, con su costo de siempre. Tiene que sumar lo que traen las
     * cajas: 2 cajas de 24 son 48, ni una más ni una menos.
     *
     * @param array<int|string, mixed> $porSabor [unidad del sabor => cuántas]
     *
     * @return array{estado: string, mensaje?: string}
     */
    public function recibirCaja(int $cajaId, mixed $cajas, array $porSabor): array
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

        $costos = app(SurtidoService::class)->costosVigentes(array_keys($cantidades));
        $detalle = [];

        foreach ($cantidades as $id => $cantidad) {
            $costo = $costos[$id] ?? null;
            $resultado = $this->agregarLinea($id, (string) $cantidad, $costo !== null && Dinero::comparar($costo, '0') > 0 ? Dinero::redondear(EntradaForm::comoEnFactura($id, $costo), 2) : null);

            if ($resultado['estado'] !== 'agregado') {
                return $resultado;
            }

            $detalle[] = "{$cantidad} {$nombres[$id]}";
        }

        $cuantas = (int) $cajas === 1 ? '1 caja' : "{$cajas} cajas";

        return ['estado' => 'agregado', 'mensaje' => "✓ {$cuantas} de {$caja->producto->nombre}: ".implode(' · ', $detalle).'.'];
    }

    /**
     * CAJA SURTIDA (6-dic-2026): "se corrige al recibir". Escanear la caja
     * agrega una línea por cada sabor con el reparto propuesto (8 · 8 · 8 por
     * caja); si el camión trajo 10 de vainilla y 6 de fresa, se corrige ahí
     * mismo en la tabla. La existencia entra a cada sabor, no a la caja.
     *
     * @return array{estado: string, mensaje?: string}
     */
    private function abrirSurtida(Variante $surtida, string $cajas): array
    {
        // «MALTEADA SULA · Caja surtida» si es la caja de un producto con
        // sabores; el nombre del combo si es un producto aparte.
        $nombre = trim($surtida->producto->nombre.($surtida->clave_atributos === Variante::CLAVE_SURTIDA ? ' · '.$surtida->nombre_variante : ''));

        if (Cantidad::tieneDecimales($cajas)) {
            return ['estado' => 'error', 'mensaje' => "«{$nombre}» se recibe por caja entera: no acepta {$cajas}."];
        }

        $servicio = app(SurtidoService::class);
        $partes = $servicio->abrir($surtida, $cajas);
        $ids = array_map(static fn (array $parte): int => $parte['variante_id'], $partes);

        $inactivas = Variante::query()->whereIn('id', $ids)->where('activo', false)->count()
            + count($ids) - Variante::query()->whereIn('id', $ids)->count();

        if ($partes === [] || $inactivas > 0) {
            return ['estado' => 'error', 'mensaje' => "«{$nombre}» tiene un producto adentro que ya no está activo. Revisá qué trae en Catálogo → Productos."];
        }

        $etiquetas = $servicio->etiquetas($ids);
        $costos = $servicio->costosVigentes($ids);
        // Del mismo producto basta el sabor: «16 VAINILLA · Unidad».
        $delMismo = Variante::query()->whereIn('id', $ids)->where('producto_id', $surtida->producto_id)->pluck('nombre_variante', 'id');
        $detalle = [];

        foreach ($partes as $parte) {
            $costo = $costos[$parte['variante_id']] ?? null;
            $resultado = $this->agregarLinea(
                $parte['variante_id'],
                Cantidad::formatear($parte['cantidad']),
                $costo !== null && Dinero::comparar($costo, '0') > 0 ? Dinero::redondear(EntradaForm::comoEnFactura($parte['variante_id'], $costo), 2) : null,
            );

            if ($resultado['estado'] !== 'agregado') {
                return $resultado;
            }

            $detalle[] = Cantidad::formatear($parte['cantidad']).' '.($delMismo[$parte['variante_id']] ?? $etiquetas[$parte['variante_id']] ?? '');
        }

        $cuantas = Cantidad::formatear($cajas);

        return [
            'estado'  => 'agregado',
            'mensaje' => "✓ {$nombre} ×{$cuantas} abierta: ".implode(' · ', $detalle).'. Si vino distinto, corregí las cantidades.',
        ];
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
