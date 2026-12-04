<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\Ventas\VentaResource;
use App\Services\Gastos\GastoService;
use App\Services\Reportes\ReporteDeMenuService;
use App\Support\Dinero;
use App\Support\Negocio;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * Reportes del menú (§8.4).
 *
 * ── La pregunta que contesta ─────────────────────────────────────────────
 * "¿Qué se vende y qué no?". No es curiosidad: es lo que decide si el
 * croissant se queda en el menú, si conviene abrir media hora antes y si el
 * latte de almendra está dejando algo o solo moviendo plata.
 *
 * ── Página, no Resource ──────────────────────────────────────────────────
 * Acá no se crea ni se edita nada: es una lectura sobre datos que ya
 * existen. Un Resource traería listado, formulario y acciones que no aplican.
 *
 * ── Todo se recalcula en cada render ─────────────────────────────────────
 * Sin cache. Un reporte cacheado que muestra las ventas de hace diez minutos
 * es peor que no tenerlo: la dueña toma la decisión con el número viejo y no
 * se entera. Son cuatro queries agregadas contra índices; el día que pesen,
 * la respuesta es una tabla de resumen, no un cache.
 */
class ReportesPage extends Page
{
    /*
     * Cierra la página con su permiso de Shield: sin él, ni aparece en la
     * barra lateral ni responde por URL. Sin este trait, Filament deja entrar
     * a cualquiera que esté autenticado.
     */
    use HasPageShield;

    protected string $view = 'filament.pages.reportes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    public string $desde = '';

    public string $hasta = '';

    /** 'unidades' | 'margen': cómo se ordena "Lo más vendido". */
    public string $orden = 'unidades';

    public function getTitle(): string
    {
        return 'Qué se vende';
    }

    public static function getNavigationLabel(): string
    {
        return Negocio::actual()->texto('reportes');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationSort(): ?int
    {
        return 3;
    }

    public function mount(): void
    {
        /*
         * Los últimos siete días y no "hoy": un solo día no dice si el
         * croissant se vende o si ese martes pasó algo raro. La semana es la
         * unidad mínima en la que un patrón se distingue del ruido.
         */
        $this->hasta = Carbon::today()->toDateString();
        $this->desde = Carbon::today()->subDays(6)->toDateString();
    }

    public function verHoy(): void
    {
        $this->desde = Carbon::today()->toDateString();
        $this->hasta = Carbon::today()->toDateString();
    }

    public function verSemana(): void
    {
        $this->hasta = Carbon::today()->toDateString();
        $this->desde = Carbon::today()->subDays(6)->toDateString();
    }

    public function verMes(): void
    {
        $this->hasta = Carbon::today()->toDateString();
        $this->desde = Carbon::today()->startOfMonth()->toDateString();
    }

    /**
     * @return array{ventas: int, total: string, ticket: string, base: string, costo: string, margen: string}
     */
    public function resumen(): array
    {
        return $this->reportes()->resumen($this->desde, $this->hasta);
    }

    /**
     * @return array<int, array{descripcion: string, unidades: string, total: string, margen: string}>
     */
    public function masVendidos(): array
    {
        return $this->reportes()->masVendidos($this->desde, $this->hasta, orden: $this->orden);
    }

    public function ordenarPor(string $orden): void
    {
        $this->orden = $orden === 'margen' ? 'margen' : 'unidades';
    }

    /**
     * @return array{descuentos: string, conDescuento: int, anuladas: int, anulado: string, devoluciones: int, devuelto: string}
     */
    public function controles(): array
    {
        return $this->reportes()->controles($this->desde, $this->hasta);
    }

    /**
     * @return array<int, array{cajero: string, ventas: int, total: string, descuentos: string, anuladas: int, anulado: string}>
     */
    public function porCajero(): array
    {
        return $this->reportes()->porCajero($this->desde, $this->hasta);
    }

    /**
     * Las anuladas, con el enlace a cada venta para ver el detalle.
     *
     * @return array<int, array{id: int, numero: string, total: string, motivo: string, cajero: string, anulo: string, cuando: string, url: string}>
     */
    public function anuladas(): array
    {
        return array_map(
            fn (array $fila): array => [...$fila, 'url' => VentaResource::getUrl('view', ['record' => $fila['id']])],
            $this->reportes()->anuladas($this->desde, $this->hasta),
        );
    }

    /**
     * @return array<int, array{categoria: string, unidades: string, total: string}>
     */
    public function porCategoria(): array
    {
        return $this->reportes()->porCategoria($this->desde, $this->hasta);
    }

    /**
     * Las horas con su barra ya calculada, para que la vista no haga cuentas.
     *
     * @return array<int, array{hora: int, ventas: int, total: string, etiqueta: string, porcentaje: int}>
     */
    public function porHora(): array
    {
        $filas = $this->reportes()->porHora($this->desde, $this->hasta);

        if ($filas === []) {
            return [];
        }

        // La barra es relativa a la mejor hora, no a un máximo fijo: lo que
        // importa es cuál es el pico, no cuánto vende comparado con nada.
        $mayor = '0';

        foreach ($filas as $fila) {
            if (Dinero::comparar($fila['total'], $mayor) > 0) {
                $mayor = $fila['total'];
            }
        }

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = [
                ...$fila,
                'etiqueta'   => str_pad((string) $fila['hora'], 2, '0', STR_PAD_LEFT).':00',
                'porcentaje' => Dinero::esCero($mayor)
                    ? 0
                    : (int) round((float) Dinero::dividir($fila['total'], $mayor) * 100),
            ];
        }

        return $salida;
    }

    /**
     * ¿Esta instalación registra gastos? (config/pos.php)
     */
    public function usaGastos(): bool
    {
        return Negocio::actual()->usa('gastos');
    }

    /**
     * Los gastos del rango (13-oct-2026): lo que se fue en luz, alquiler y
     * fletes, sin contar la mercadería —esa ya está en el costo de lo vendido.
     *
     * @return array{total: string, categorias: array<int, array{categoria: string, total: string}>}
     */
    public function gastos(): array
    {
        return app(GastoService::class)->resumen($this->desde, $this->hasta);
    }

    /**
     * Lo que quedó de verdad: margen bruto menos gastos.
     */
    public function utilidad(): string
    {
        return Dinero::redondear(Dinero::restar($this->resumen()['margen'], $this->gastos()['total']));
    }

    /**
     * El margen como porcentaje de la base. Es el número que se compara entre
     * productos: L 500 de margen no dicen nada sin saber sobre cuánto.
     */
    public function margenPorcentual(): int
    {
        $resumen = $this->resumen();

        if (Dinero::esCero($resumen['base'])) {
            return 0;
        }

        return (int) round((float) Dinero::dividir($resumen['margen'], $resumen['base']) * 100);
    }

    public function rangoLegible(): string
    {
        $desde = Carbon::parse($this->desde);
        $hasta = Carbon::parse($this->hasta);

        return $desde->isSameDay($hasta)
            ? $desde->format('d/m/Y')
            : $desde->format('d/m/Y').' — '.$hasta->format('d/m/Y');
    }

    private function reportes(): ReporteDeMenuService
    {
        return app(ReporteDeMenuService::class);
    }
}
