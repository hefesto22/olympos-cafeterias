<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Exports\DeclaracionIsvExport;
use App\Services\Fiscal\DeclaracionIsvService;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Declaración de ISV del mes (§8.5).
 *
 * ── Las dos preguntas que contesta ───────────────────────────────────────
 * "¿Cuánto tengo que pagar de impuesto este mes?" y "¿qué le mando al
 * contador?". La primera se ve en pantalla; la segunda sale en un Excel con
 * el resumen y el libro de ventas.
 *
 * ── Lo que deliberadamente NO hace ───────────────────────────────────────
 * No presenta nada ante el SAR ni cierra el período. Los números se
 * recalculan cada vez que se abre: si mañana se anula una venta de este mes,
 * el reporte cambia. Cerrar un período es una decisión fiscal con
 * consecuencias —y su propia máquina de estados—, no un botón que se agrega
 * de paso.
 */
class DeclaracionIsvPage extends Page
{
    /*
     * Cierra la página con su permiso de Shield: sin él, ni aparece en la
     * barra lateral ni responde por URL. Sin este trait, Filament deja entrar
     * a cualquiera que esté autenticado.
     */
    use HasPageShield;

    protected string $view = 'filament.pages.declaracion-isv';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    public int $anio = 0;

    public int $mes = 0;

    public function getTitle(): string
    {
        return 'Declaración de ISV';
    }

    public static function getNavigationLabel(): string
    {
        return 'ISV del mes';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationSort(): ?int
    {
        return 4;
    }

    public function mount(): void
    {
        /*
         * Arranca en el mes EN CURSO y no en el anterior. Es el número que la
         * dueña quiere ver todos los días —cuánto lleva acumulado— y no una
         * vez al mes. El aviso de que el mes todavía no terminó va en pantalla.
         */
        $hoy = Carbon::today();

        $this->anio = (int) $hoy->format('Y');
        $this->mes = (int) $hoy->format('n');
    }

    public function mesAnterior(): void
    {
        $fecha = Carbon::create($this->anio, $this->mes, 1)->subMonth();

        $this->anio = (int) $fecha->format('Y');
        $this->mes = (int) $fecha->format('n');
    }

    public function mesSiguiente(): void
    {
        $fecha = Carbon::create($this->anio, $this->mes, 1)->addMonth();

        // No se navega al futuro: un mes que no empezó no tiene nada que declarar.
        if ($fecha->greaterThan(Carbon::today()->startOfMonth())) {
            return;
        }

        $this->anio = (int) $fecha->format('Y');
        $this->mes = (int) $fecha->format('n');
    }

    /**
     * @return array<string, mixed>
     */
    public function declaracion(): array
    {
        return app(DeclaracionIsvService::class)->paraMes($this->anio, $this->mes);
    }

    /**
     * @return array<int, string>
     */
    public function aniosDisponibles(): array
    {
        $actual = (int) Carbon::today()->format('Y');
        $salida = [];

        for ($anio = $actual; $anio >= $actual - 5; $anio--) {
            $salida[$anio] = (string) $anio;
        }

        return $salida;
    }

    /**
     * @return array<int, string>
     */
    public function mesesDisponibles(): array
    {
        return app(DeclaracionIsvService::class)->meses();
    }

    /**
     * El mes en curso todavía se está llenando: lo que se ve es un avance.
     */
    public function esMesEnCurso(): bool
    {
        $hoy = Carbon::today();

        return $this->anio === (int) $hoy->format('Y') && $this->mes === (int) $hoy->format('n');
    }

    public function exportar(): BinaryFileResponse
    {
        $exportacion = new DeclaracionIsvExport(
            $this->anio,
            $this->mes,
            app(DeclaracionIsvService::class),
        );

        return $exportacion->download($exportacion->nombreDeArchivo());
    }
}
