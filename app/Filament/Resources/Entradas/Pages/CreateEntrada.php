<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\Inventario\RepartoDeCombo;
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
     * @return array{estado: string, mensaje?: string, opciones?: list<array{id: int, etiqueta: string}>, caja?: array<string, mixed>, combo?: array<string, mixed>}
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

        return [
            'estado' => 'combo',
            'combo'  => [
                'id'     => $combo->id,
                'titulo' => $nombre,
                'combos' => max(1, (int) $combos),
                // Lo que cuestan hoy sus productos: el punto de partida.
                'costo'     => Dinero::comparar($hoy, '0') > 0 ? Dinero::redondear($hoy) : '',
                'por_igual' => in_array(null, array_column($partes, 'peso'), true),
                'partes'    => array_map(static fn (array $parte): array => [
                    'nombre'   => $parte['nombre'],
                    'cantidad' => Cantidad::formatear($parte['cantidad']),
                    'precio'   => $parte['peso'] !== null ? Dinero::formatear($parte['peso']) : null,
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
    public function recibirCombo(int $comboId, mixed $combos, mixed $costo): array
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
            $reparto === null     => ' Cada uno con su último costo.',
            $reparto['por_igual'] => ' Repartido por igual: alguno no tiene precio ni costo para medirlo.',
            default               => ' Repartido según el precio de cada uno.',
        };

        return ['estado' => 'agregado', 'mensaje' => "✓ {$cuantos} de {$this->nombreDelCombo($combo)}: ".implode(' · ', $detalle).'.'.$como];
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
     * @return list<array{variante_id: int, cantidad: string, nombre: string, peso: ?string}>|string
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
        // Del mismo producto basta el sabor: «VAINILLA · Unidad».
        $salida = [];

        foreach ($partes as $parte) {
            /** @var Variante $variante */
            $variante = $variantes[$parte['variante_id']];
            $peso = Dinero::comparar($variante->precio_venta, '0') > 0
                ? Dinero::redondear($variante->precio_venta)
                : $precios->sugerido($variante, $costos[$variante->id] ?? '0');

            $salida[] = [
                'variante_id' => $variante->id,
                'cantidad'    => $parte['cantidad'],
                'nombre'      => $variante->producto_id === $combo->producto_id
                    ? (string) $variante->nombre_variante
                    : ($etiquetas[$variante->id] ?? $variante->producto->nombre),
                'peso' => $peso,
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
