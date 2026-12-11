<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Productos\ProductoResource;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\User;
use App\Services\Catalogo\AltaDeProductoService;
use App\Services\Catalogo\ImportarProductosService;
use App\Support\CostoConIsv;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Productos → Importar desde Excel (11-dic-2026). La lógica vive en
 * ImportarProductosService; acá solo se sube el archivo, se muestra la
 * revisión y se confirma.
 *
 * La revisión de un archivo de mil filas no viaja en cada petición de
 * Livewire: se guarda en el cache con una clave, y la página guarda la clave.
 */
class ImportarProductos extends Page
{
    use WithFileUploads;

    protected static string $resource = ProductoResource::class;

    protected string $view = 'filament.resources.productos.importar';

    protected static ?string $title = 'Importar productos desde Excel';

    /** Lo que se muestra con «Todas»: el resto se revisó igual. */
    public const FILAS_A_LA_VISTA = 300;

    /** @var TemporaryUploadedFile|null */
    public $archivo = null;

    public ?string $clave = null;

    public bool $soloErrores = false;

    public static function canAccess(array $parameters = []): bool
    {
        $usuario = Auth::user();

        return $usuario instanceof User
            && $usuario->can('create', Producto::class)
            && app(AltaDeProductoService::class)->formas() !== [];
    }

    public function getBreadcrumb(): string
    {
        return 'Importar desde Excel';
    }

    public function getSubheading(): string
    {
        return 'Para la primera carga del catálogo. Antes de guardar ves fila por fila qué entra y qué está mal. Si hay un solo error no se importa nada: se corrige el Excel y se vuelve a subir.';
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('plantilla')
                ->label('Bajar plantilla')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (): StreamedResponse => self::descargar(app(ImportarProductosService::class)->plantilla(), 'plantilla-productos.xlsx')),
        ];
    }

    /**
     * Al subir, se revisa. Un archivo nuevo empieza de cero.
     */
    public function updatedArchivo(): void
    {
        $this->validate([
            'archivo' => ['required', 'file', 'max:10240', 'mimes:xlsx,xls,csv,txt'],
        ], [
            'archivo.mimes' => 'Subí el Excel de la plantilla (.xlsx).',
            'archivo.max'   => 'El archivo pesa más de 10 MB.',
        ]);

        $this->soloErrores = false;
        $this->olvidar();

        if (! $this->archivo instanceof TemporaryUploadedFile) {
            return;
        }

        $revision = app(ImportarProductosService::class)->revisar($this->archivo->getRealPath());
        unset($revision['productos']);

        $this->clave = 'importar-productos:'.Str::uuid()->toString();
        Cache::put($this->clave, $revision, now()->addHours(2));
        unset($this->revision);

        if ($revision['error'] === null && $revision['con_error'] > 0) {
            $this->soloErrores = true;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function revision(): ?array
    {
        $revision = $this->clave !== null ? Cache::get($this->clave) : null;

        return is_array($revision) ? $revision : null;
    }

    /**
     * Las filas de la tabla según el filtro, y cuántas quedan fuera.
     *
     * @return array{filas: list<array<string, mixed>>, ocultas: int}
     */
    public function filasALaVista(): array
    {
        /** @var list<array<string, mixed>> $filas */
        $filas = $this->revision()['filas'] ?? [];

        if ($this->soloErrores) {
            $filas = array_values(array_filter($filas, static fn (array $f): bool => ($f['errores'] ?? []) !== []));
        }

        return [
            'filas'   => array_slice($filas, 0, self::FILAS_A_LA_VISTA),
            'ocultas' => max(0, count($filas) - self::FILAS_A_LA_VISTA),
        ];
    }

    public function bajarErrores(): ?StreamedResponse
    {
        $revision = $this->revision();

        if ($revision === null || ! $this->archivo instanceof TemporaryUploadedFile) {
            return null;
        }

        /** @var list<array{fila: int, mal: list<string>, errores: list<string>}> $filas */
        $filas = $revision['filas'];
        $nombre = Str::beforeLast($this->archivo->getClientOriginalName(), '.').'-con-errores.xlsx';

        return self::descargar(app(ImportarProductosService::class)->conErrores($this->archivo->getRealPath(), $filas), $nombre);
    }

    public function importar(): void
    {
        $usuario = Auth::user();

        if (! $usuario instanceof User || ! $usuario->can('create', Producto::class) || ! $this->archivo instanceof TemporaryUploadedFile) {
            return;
        }

        try {
            $resultado = app(ImportarProductosService::class)->importar(
                $this->archivo->getRealPath(),
                Tienda::query()->activas()->firstOrFail(),
                $usuario,
                $this->archivo->getClientOriginalName(),
            );
        } catch (GrupoOlympoException $e) {
            Notification::make()->title('No se importó nada')->body($e->getMessage())->danger()->persistent()->send();
            // Algo cambió desde la vista previa: se vuelve a revisar.
            $this->updatedArchivo();

            return;
        }

        $this->olvidar();

        $cuerpo = $resultado['entrada'] !== null
            ? "La existencia entró en la entrada {$resultado['entrada']->numero} «CARGA INICIAL»: si algo salió mal, se anula entera."
            : 'Ninguno traía existencia: entra con la primera compra.';

        Notification::make()
            ->title($resultado['productos'] === 1 ? '1 producto importado' : "{$resultado['productos']} productos importados")
            ->body($cuerpo)
            ->success()
            ->persistent()
            ->send();

        $this->redirect(ProductoResource::getUrl('index'));
    }

    public function etiquetaDeCosto(): string
    {
        return CostoConIsv::etiqueta();
    }

    private function olvidar(): void
    {
        if ($this->clave !== null) {
            Cache::forget($this->clave);
        }

        $this->clave = null;
        unset($this->revision);
    }

    private static function descargar(Spreadsheet $libro, string $nombre): StreamedResponse
    {
        return response()->streamDownload(function () use ($libro): void {
            IOFactory::createWriter($libro, 'Xlsx')->save('php://output');
        }, $nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
