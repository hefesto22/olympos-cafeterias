<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Actions;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoCajaSesion;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\Cliente;
use App\Models\PagoVenta;
use App\Models\User;
use App\Models\Venta;
use App\Services\Venta\CorregirPagoService;
use App\Support\Dinero;
use App\Support\Mayusculas;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * «Cambiar pago» (15-dic-2026): "puso efectivo pero era a crédito". En el
 * listado de Ventas del día y en el detalle de la venta, mientras el turno
 * de esa venta esté abierto. La regla vive en CorregirPagoService.
 */
final class CorregirPagoAction
{
    /** Las mismas formas que la pantalla de cobro, más «Mixto». */
    private const FORMAS = [
        'efectivo'      => 'Efectivo',
        'tarjeta'       => 'Tarjeta',
        'sin_contacto'  => 'Sin contacto',
        'transferencia' => 'Transferencia',
        'credito'       => 'Crédito',
        'mixto'         => 'Mixto',
    ];

    private const ICONOS = [
        'efectivo'      => 'heroicon-o-banknotes',
        'tarjeta'       => 'heroicon-o-credit-card',
        'sin_contacto'  => 'heroicon-o-wifi',
        'transferencia' => 'heroicon-o-arrows-right-left',
        'credito'       => 'heroicon-o-book-open',
        'mixto'         => 'heroicon-o-squares-plus',
    ];

    /** Las que llevan número de comprobante. */
    private const CON_REFERENCIA = ['tarjeta', 'sin_contacto', 'transferencia'];

    public static function make(): Action
    {
        return Action::make('corregirPago')
            ->label('Cambiar pago')
            ->icon('heroicon-o-arrows-right-left')
            ->color('warning')
            ->visible(fn (?Venta $record): bool => self::visible($record))
            ->modalHeading(fn (?Venta $record): string => 'Cambiar cómo se cobró la venta '.($record->numero ?? ''))
            ->modalDescription(fn (?Venta $record): HtmlString => new HtmlString(
                'Total <b>'.e(Dinero::formatear($record->total ?? '0')).'</b> · se cobró: <b>'.e(self::comoSeCobro($record)).'</b>.<br>'
                .'Solo cambia la forma de pago: los productos y el número quedan igual. Queda guardado con tu usuario y el motivo.'
            ))
            ->modalWidth('xl')
            ->modalIcon('heroicon-o-arrows-right-left')
            ->modalSubmitActionLabel('Guardar el cambio')
            ->fillForm(fn (?Venta $record): array => self::estado($record))
            ->schema(fn (?Venta $record): array => [
                ToggleButtons::make('forma')
                    ->label('¿Cómo pagó de verdad?')
                    ->options(self::FORMAS)
                    ->icons(self::ICONOS)
                    ->inline()
                    ->required()
                    ->live(),
                Grid::make(['default' => 2])
                    ->schema(array_map(
                        static fn (string $forma): TextInput => TextInput::make("montos.{$forma}")
                            ->label(self::FORMAS[$forma])
                            ->prefix('L')
                            ->inputMode('decimal')
                            ->rules(['nullable', 'numeric', 'min:0'])
                            ->placeholder('0.00')
                            ->live(onBlur: true),
                        ['efectivo', 'tarjeta', 'sin_contacto', 'transferencia', 'credito'],
                    ))
                    ->visible(fn (Get $get): bool => $get('forma') === 'mixto'),
                Text::make(fn (Get $get): HtmlString => self::sumaDeMixto($record, $get))
                    ->visible(fn (Get $get): bool => $get('forma') === 'mixto'),
                Select::make('cliente_id')
                    ->label('Cliente al que se le fía')
                    ->helperText('Buscalo por nombre o identidad. Si no está, crealo con el +: basta el nombre, la identidad es opcional.')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => self::buscarClientes($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value) ? self::etiquetaDe(Cliente::query()->find((int) $value)) : null)
                    ->createOptionForm([
                        // 16-dic-2026: "que pueda ser solo el nombre, la identidad opcional".
                        TextInput::make('nombre')
                            ->label('Nombre completo')
                            ->required()
                            ->maxLength(150)
                            ->placeholder('Ejemplo: MARÍA LÓPEZ'),
                        TextInput::make('dni')
                            ->label('Identidad (opcional)')
                            ->nullable()
                            ->regex('/^\d{4}-?\d{4}-?\d{5}$/')
                            ->validationMessages(['regex' => 'La identidad lleva 13 dígitos. Ejemplo: 0801-1990-12345'])
                            ->placeholder('0801-1990-12345'),
                    ])
                    ->createOptionUsing(fn (array $data): int => self::clienteParaFiar(is_string($data['dni'] ?? null) ? $data['dni'] : null, (string) $data['nombre'])->id)
                    ->visible(fn (Get $get): bool => self::fia($get))
                    ->required(fn (Get $get): bool => self::fia($get)),
                TextInput::make('referencia')
                    ->label('Referencia')
                    ->placeholder('Número de la transferencia o del voucher')
                    ->maxLength(64)
                    ->visible(fn (Get $get): bool => in_array($get('forma'), self::CON_REFERENCIA, true)),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500)
                    ->rows(2)
                    ->placeholder('Ejemplo: la marqué en efectivo y era fiado'),
            ])
            ->action(function (?Venta $record, array $data): void {
                if (! $record instanceof Venta) {
                    return;
                }

                /** @var User $usuario */
                $usuario = Auth::user();
                $cliente = is_numeric($data['cliente_id'] ?? null) ? Cliente::query()->find((int) $data['cliente_id']) : null;

                try {
                    $venta = app(CorregirPagoService::class)->corregir(
                        $record,
                        self::pagos($record, $data),
                        $cliente instanceof Cliente ? $cliente : null,
                        $usuario,
                        (string) ($data['motivo'] ?? ''),
                    );
                } catch (GrupoOlympoException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $record->refresh();

                Notification::make()
                    ->title("Venta {$venta->numero}: ahora dice ".self::comoSeCobro($venta))
                    ->success()
                    ->send();
            });
    }

    private static function visible(?Venta $record): bool
    {
        $usuario = Auth::user();

        if (! $record instanceof Venta || ! $usuario instanceof User || $record->estado !== EstadoVenta::Cobrada) {
            return false;
        }

        $sesion = $record->cajaSesion;

        return $sesion instanceof CajaSesion
            && $sesion->estado === EstadoCajaSesion::Abierta
            && CorregirPagoService::puede($usuario, $sesion)
            && ! $record->devoluciones()->exists();
    }

    /** «Efectivo L 286.00» o «Efectivo L 100.00 + Crédito L 186.00». */
    private static function comoSeCobro(?Venta $venta): string
    {
        if (! $venta instanceof Venta) {
            return '';
        }

        return $venta->pagos()->orderBy('id')->get()
            ->map(static fn (PagoVenta $p): string => $p->forma_pago->etiqueta().' '.Dinero::formatear($p->monto))
            ->implode(' + ');
    }

    /**
     * @return array<string, mixed>
     */
    private static function estado(?Venta $venta): array
    {
        if (! $venta instanceof Venta) {
            return [];
        }

        $pagos = $venta->pagos()->orderBy('id')->get();
        $montos = [];

        foreach ($pagos as $pago) {
            $forma = $pago->forma_pago->value;
            $montos[$forma] = Dinero::redondear(Dinero::sumar($montos[$forma] ?? '0', $pago->monto));
        }

        $cliente = $venta->cliente;

        return [
            'forma'      => count($montos) === 1 ? array_key_first($montos) : 'mixto',
            'montos'     => $montos,
            'cliente_id' => $cliente instanceof Cliente && $cliente->puedeComprarAlCredito() ? $cliente->id : null,
            'referencia' => $pagos->first()?->referencia,
        ];
    }

    private static function fia(Get $get): bool
    {
        if ($get('forma') === 'credito') {
            return true;
        }

        $credito = $get('montos.credito');

        return $get('forma') === 'mixto' && is_numeric($credito) && Dinero::comparar((string) $credito, '0') > 0;
    }

    private static function sumaDeMixto(?Venta $venta, Get $get): HtmlString
    {
        $montos = $get('montos');
        $suma = '0';

        foreach (is_array($montos) ? $montos : [] as $monto) {
            if (is_numeric($monto)) {
                $suma = Dinero::sumar($suma, (string) $monto);
            }
        }

        $total = (string) ($venta->total ?? '0');
        $falta = Dinero::restar($total, $suma);
        [$texto, $color] = match (Dinero::comparar($falta, '0')) {
            0       => ['Cuadra con el total.', 'text-success-600 dark:text-success-400'],
            1       => ['Faltan '.Dinero::formatear($falta).'.', 'text-danger-600 dark:text-danger-400'],
            default => ['Sobran '.Dinero::formatear(ltrim($falta, '-')).'.', 'text-danger-600 dark:text-danger-400'],
        };

        return new HtmlString('<span class="text-sm text-gray-600 dark:text-gray-300">Suman <b class="tabular-nums">'.e(Dinero::formatear($suma)).'</b> de '
            .e(Dinero::formatear($total)).'. </span><span class="text-sm font-semibold '.$color.'">'.e($texto).'</span>');
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<PagoDeVenta>
     */
    private static function pagos(Venta $venta, array $data): array
    {
        $forma = (string) ($data['forma'] ?? '');
        $referencia = in_array($forma, self::CON_REFERENCIA, true) ? (string) ($data['referencia'] ?? '') : null;

        if ($forma !== 'mixto') {
            $pago = FormaPago::tryFrom($forma);

            return $pago instanceof FormaPago ? [new PagoDeVenta($pago, Dinero::redondear($venta->total), $referencia)] : [];
        }

        $pagos = [];

        foreach (is_array($data['montos'] ?? null) ? $data['montos'] : [] as $valor => $monto) {
            $pago = FormaPago::tryFrom((string) $valor);

            if ($pago instanceof FormaPago && is_numeric($monto) && Dinero::comparar((string) $monto, '0') > 0) {
                $pagos[] = new PagoDeVenta($pago, Dinero::redondear((string) $monto));
            }
        }

        return $pagos;
    }

    /**
     * Los clientes activos que coinciden por nombre, identidad o RTN. A todos
     * se les puede fiar: basta el nombre (16-dic-2026).
     *
     * @return array<int, string>
     */
    private static function buscarClientes(string $texto): array
    {
        $texto = trim($texto);
        $digitos = preg_replace('/\D/', '', $texto) ?? '';

        return Cliente::query()
            ->where('activo', true)
            ->where(static function (Builder $q) use ($texto, $digitos): void {
                $q->where('nombre', 'ilike', '%'.$texto.'%');

                if (strlen($digitos) >= 4) {
                    $q->orWhere('dni', 'like', $digitos.'%')->orWhere('rtn', 'like', $digitos.'%');
                }
            })
            ->orderBy('nombre')
            ->limit(20)
            ->get()
            ->mapWithKeys(static fn (Cliente $c): array => [$c->id => (string) self::etiquetaDe($c)])
            ->all();
    }

    private static function etiquetaDe(?Cliente $cliente): ?string
    {
        if (! $cliente instanceof Cliente) {
            return null;
        }

        $identidad = $cliente->dni !== null ? Cliente::formatearDni($cliente->dni) : ($cliente->rtn !== null ? 'RTN '.$cliente->rtn : null);

        return $identidad === null ? $cliente->nombre : $cliente->nombre.' · '.$identidad;
    }

    /**
     * Como al cobrar: el de esa identidad o, sin identidad, el de ese nombre;
     * si no está, uno nuevo.
     */
    private static function clienteParaFiar(?string $dni, string $nombre): Cliente
    {
        $dni = Cliente::dniEsValido($dni) ? Cliente::normalizarDni($dni) : null;
        $nombre = trim((string) Mayusculas::aplicar(trim($nombre)));

        $existente = $dni !== null
            ? Cliente::query()->where('dni', $dni)->first()
            : Cliente::query()->activos()->conNombre($nombre)->first();

        return $existente ?? Cliente::create(['dni' => $dni, 'nombre' => $nombre, 'activo' => true]);
    }
}
