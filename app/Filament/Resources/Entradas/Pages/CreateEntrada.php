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
                ), array_values($lineas)),
                proveedorId: filled($data['proveedor_id'] ?? null) ? (int) $data['proveedor_id'] : null,
                documentoProveedor: isset($data['documento_proveedor']) ? (string) $data['documento_proveedor'] : null,
                notas: isset($data['notas']) ? (string) $data['notas'] : null,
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
     * @return array{estado: string, mensaje?: string, opciones?: list<array{id: int, etiqueta: string}>}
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
     * @return array{estado: string, mensaje?: string}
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
     * @return array{estado: string, mensaje?: string}
     */
    private function agregarLinea(int $varianteId, string $cantidad): array
    {
        $variante = Variante::query()
            ->with(['producto:id,nombre,unidad_id', 'producto.unidad:id,nombre,abreviatura,permite_fraccion', 'base:id,controla_existencia'])
            ->find($varianteId);

        if (! $variante instanceof Variante || ! $variante->activo) {
            return ['estado' => 'error', 'mensaje' => 'Ese producto ya no está activo.'];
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

        $costo = EntradaForm::ultimoCosto($varianteId);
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
