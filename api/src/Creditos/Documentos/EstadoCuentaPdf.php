<?php

namespace App\Creditos\Documentos;

use App\Core\Dinero\Dinero;
use App\Creditos\Enums\EstadoCuota;
use App\Creditos\Models\Credito;
use App\Impresion\Contracts\DocumentoPdf;
use App\Impresion\Data\CamposEmpresaDocumento;
use App\Impresion\Data\ColumnaDocumento;
use App\Impresion\Data\DestinatarioDocumento;
use App\Impresion\Data\FechaDocumento;
use App\Impresion\Data\SeccionDocumento;
use App\Impresion\Data\TablaDocumento;
use App\Impresion\Data\TotalDocumento;
use App\Impresion\Enums\OrientacionDocumento;
use App\Impresion\Enums\TipoColumnaDocumento;
use App\Impresion\Services\FormateadorDocumento;
use App\Pagos\Models\Pago;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Estado de cuenta de un crédito: plan de cuotas, pagos y saldo. Arma el documento con los datos que ya calculó `EstadoCuentaService`. */
final class EstadoCuentaPdf implements DocumentoPdf
{
    /**
     * @param  array<string, mixed>|null  $saldoAlDia  de `EstadoCuentaService::saldoAlDia`; null si no hay pago total que cotizar
     * @param  Dinero  $saldoCapitalPendiente  capital pendiente tras los pagos, para cuando no hay `$saldoAlDia`
     * @param  array<string, mixed>|null  $refinanciacion  vínculo de `CreditoService::vinculoRefinanciacion`
     * @param  Collection<int, Pago>  $pagos  con `detalles.cuota` cargado
     * @param  array<int, Dinero>  $saldoCapitalTeoricoPorCuota  por número de cuota
     */
    public function __construct(
        private readonly Credito $credito,
        private readonly ?array $saldoAlDia,
        private readonly Dinero $cuotaFija,
        private readonly Dinero $saldoCapitalPendiente,
        private readonly ?array $refinanciacion,
        private readonly Collection $pagos,
        private readonly array $saldoCapitalTeoricoPorCuota,
        private readonly CarbonInterface $generadoEn,
        private readonly FormateadorDocumento $formateador = new FormateadorDocumento,
    ) {}

    public function titulo(): string
    {
        return 'Estado de cuenta del crédito';
    }

    public function consecutivo(): ?string
    {
        return (string) $this->credito->id;
    }

    public function nombreArchivo(): string
    {
        return "estado-de-cuenta-credito-{$this->credito->id}";
    }

    public function orientacion(): OrientacionDocumento
    {
        return OrientacionDocumento::Vertical;
    }

    public function destinatario(): DestinatarioDocumento
    {
        $tercero = $this->credito->cliente->tercero;

        return DestinatarioDocumento::desdeTercero($tercero);
    }

    public function fechas(): array
    {
        $fechas = [new FechaDocumento('Fecha de corte', $this->generadoEn)];

        if ($this->credito->fecha_desembolso) {
            $fechas[] = new FechaDocumento('Desembolso', $this->credito->fecha_desembolso);
        }

        return $fechas;
    }

    public function tituloTabla(): ?string
    {
        return 'Plan de cuotas';
    }

    public function columnas(): array
    {
        return [
            new ColumnaDocumento('numero', '#', TipoColumnaDocumento::Entero, 4),
            new ColumnaDocumento('vencimiento', 'Vencimiento', TipoColumnaDocumento::Fecha, 11),
            new ColumnaDocumento('fecha_pago', 'Fecha de pago', TipoColumnaDocumento::Fecha, 11),
            new ColumnaDocumento('capital', 'Capital', TipoColumnaDocumento::Monetario, 12),
            new ColumnaDocumento('intereses', 'Intereses', TipoColumnaDocumento::Monetario, 12),
            new ColumnaDocumento('total', 'Total de la cuota', TipoColumnaDocumento::Monetario, 14),
            new ColumnaDocumento('saldo_capital', 'Saldo capital', TipoColumnaDocumento::Monetario, 13),
            new ColumnaDocumento('estado', 'Estado', TipoColumnaDocumento::Texto, 10),
        ];
    }

    public function filas(): iterable
    {
        foreach ($this->credito->cuotas as $cuota) {
            yield [
                'numero' => $cuota->numero_cuota,
                'vencimiento' => $cuota->fecha_vencimiento,
                'fecha_pago' => $cuota->fecha_pago !== null ? CarbonImmutable::parse($cuota->fecha_pago) : null,
                'capital' => $cuota->valor_capital,
                'intereses' => $cuota->valor_interes,
                'total' => $cuota->valor_total_cuota,
                'saldo_capital' => $this->saldoCapitalTeoricoPorCuota[$cuota->numero_cuota] ?? Dinero::cero(),
                'estado' => ucfirst($cuota->estado->value),
            ];
        }
    }

    public function tablasAdicionales(): array
    {
        $tablas = [
            new TablaDocumento(
                'Detalle de pagos',
                [
                    new ColumnaDocumento('fecha', 'Fecha', TipoColumnaDocumento::Fecha, 11),
                    new ColumnaDocumento('cuotas', 'Cuota(s)', TipoColumnaDocumento::Texto, 8),
                    new ColumnaDocumento('concepto', 'Concepto', TipoColumnaDocumento::Texto, 18),
                    new ColumnaDocumento('valor', 'Valor', TipoColumnaDocumento::Monetario, 12),
                    new ColumnaDocumento('capital', 'Capital', TipoColumnaDocumento::Monetario, 12),
                    new ColumnaDocumento('intereses', 'Intereses', TipoColumnaDocumento::Monetario, 12),
                    new ColumnaDocumento('otros_gastos', 'Otros gastos', TipoColumnaDocumento::Monetario, 12),
                    new ColumnaDocumento('forma_pago', 'Forma de pago', TipoColumnaDocumento::Texto, 15),
                ],
                $this->pagosVigentes()->map(fn ($pago) => [
                    'fecha' => $pago->fecha_pago,
                    'cuotas' => $this->cuotasCubiertas($pago),
                    'concepto' => $pago->observacion ?: 'Pago',
                    'valor' => $pago->valor_pago,
                    'capital' => $pago->valor_capital ?? Dinero::cero(),
                    'intereses' => $pago->valor_interes ?? Dinero::cero(),
                    'otros_gastos' => $pago->valor_otros_gastos ?? Dinero::cero(),
                    'forma_pago' => ucfirst($pago->forma_pago->value),
                ])->values()->all(),
                [
                    'concepto' => 'Total pagado',
                    'valor' => $this->totalPagado(),
                    'capital' => $this->totalDesglose('valor_capital'),
                    'intereses' => $this->totalDesglose('valor_interes'),
                    'otros_gastos' => $this->totalDesglose('valor_otros_gastos'),
                ],
                'Aún no se han registrado pagos.',
            ),
        ];

        $reversados = $this->pagos->filter(fn ($pago) => $pago->reversa !== null);

        if ($reversados->isNotEmpty()) {
            $tablas[] = new TablaDocumento(
                'Pagos reversados (no suman al total)',
                [
                    new ColumnaDocumento('fecha', 'Fecha', TipoColumnaDocumento::Fecha, 15),
                    new ColumnaDocumento('valor', 'Valor', TipoColumnaDocumento::Monetario, 15),
                    new ColumnaDocumento('motivo', 'Motivo de la reversa', TipoColumnaDocumento::Texto, 52),
                    new ColumnaDocumento('fecha_reversa', 'Fecha de la reversa', TipoColumnaDocumento::Fecha, 18),
                ],
                $reversados->map(fn ($pago) => [
                    'fecha' => $pago->fecha_pago,
                    'valor' => $pago->valor_pago,
                    'motivo' => $pago->reversa->motivo,
                    'fecha_reversa' => $pago->reversa->fecha,
                ])->values()->all(),
            );
        }

        return $tablas;
    }

    public function totales(): array
    {
        $totales = [
            new TotalDocumento('Monto prestado', $this->credito->valor_prestamo),
            new TotalDocumento('Valor de la cuota', $this->cuotaFija),
            new TotalDocumento('Total pagado', $this->totalPagado()),
        ];

        if ($this->saldoAlDia === null) {
            $totales[] = new TotalDocumento('Saldo de capital a la fecha', $this->saldoCapitalPendiente);

            return $totales;
        }

        // Las líneas desde el capital suman el valor para pago total; el valor vencido ya está dentro de ellas y va en el resumen.
        $saldo = $this->saldoAlDia;
        $totales[] = new TotalDocumento('Saldo de capital a la fecha', $saldo['capital_pendiente']);
        $totales[] = new TotalDocumento('Intereses causados no pagados', $saldo['interes_cuotas_vencidas']->sumar($saldo['interes_periodo']));

        if (! $saldo['otros_gastos']->esCero()) {
            $totales[] = new TotalDocumento('Otros gastos causados no pagados', $saldo['otros_gastos']);
        }

        $totales[] = new TotalDocumento('Valor para pago total hoy', $saldo['total_pago_hoy'], destacado: true);

        return $totales;
    }

    /** Las etiquetas del saldo al día son largas ("Saldo de capital a la fecha"): se les da más ancho que a los valores. */
    public function anchoEtiquetaTotales(): int
    {
        return 60;
    }

    public function secciones(): array
    {
        $pagadas = $this->credito->cuotas->filter(fn ($cuota) => $cuota->estado === EstadoCuota::Pagada)->count();
        $resumen = 'Periodicidad: '.ucfirst($this->credito->tipo_pago->value)."\nCuotas pagadas / pactadas: {$pagadas} / {$this->credito->plazo}";

        if ($this->saldoAlDia !== null && $this->saldoAlDia['cuotas_vencidas'] > 0) {
            $vencidas = $this->saldoAlDia['cuotas_vencidas'];
            $dias = $this->saldoAlDia['dias_mora'];
            $resumen .= "\nValor vencido: ".$this->formateador->dinero($this->saldoAlDia['valor_vencido'])
                .' ('.($vencidas === 1 ? '1 cuota' : "{$vencidas} cuotas").', '.($dias === 1 ? '1 día' : "{$dias} días").'), incluido en el valor para pago total';
        }

        $secciones = [new SeccionDocumento('Resumen del crédito', $resumen)];

        if ($this->refinanciacion) {
            $secciones[] = $this->seccionRefinanciacion($this->refinanciacion);
        }

        return $secciones;
    }

    public function pie(): ?string
    {
        return "Este documento es válido para pago total únicamente al día de generado.\nCualquier inquietud, favor comunicarla por escrito a los canales de atención de la empresa.";
    }

    public function marcaAgua(): ?string
    {
        return null;
    }

    public function camposEmpresa(): CamposEmpresaDocumento
    {
        return new CamposEmpresaDocumento(direccion: false, ubicacion: false);
    }

    /** Los pagos reversados van en su propia tabla, para trazabilidad, y no suman al total recaudado. */
    private function pagosVigentes(): Collection
    {
        return $this->pagos->filter(fn ($pago) => $pago->reversa === null);
    }

    /** Números de cuota que cubrió el pago, con los consecutivos agrupados: "1", "3-4", "1, 3-4". Sin detalle (liquidación), "—". */
    private function cuotasCubiertas(Pago $pago): string
    {
        $numeros = $pago->detalles
            ->map(fn ($detalle) => $detalle->cuota?->numero_cuota)
            ->filter(fn ($numero) => $numero !== null)
            ->map(fn ($numero) => (int) $numero)
            ->unique()->sort()->values();

        if ($numeros->isEmpty()) {
            return '—';
        }

        $rangos = [];
        $inicio = $anterior = $numeros->first();

        foreach ($numeros->slice(1) as $numero) {
            if ($numero !== $anterior + 1) {
                $rangos[] = $inicio === $anterior ? (string) $inicio : "{$inicio}-{$anterior}";
                $inicio = $numero;
            }
            $anterior = $numero;
        }
        $rangos[] = $inicio === $anterior ? (string) $inicio : "{$inicio}-{$anterior}";

        return implode(', ', $rangos);
    }

    private function totalPagado(): Dinero
    {
        return Dinero::sumarVarios(...$this->pagosVigentes()->map(fn ($pago) => $pago->valor_pago)->all());
    }

    private function totalDesglose(string $campo): Dinero
    {
        return Dinero::sumarVarios(...$this->pagosVigentes()->map(fn ($pago) => $pago->{$campo} ?? Dinero::cero())->all());
    }

    /** @param array<string, mixed> $vinculo */
    private function seccionRefinanciacion(array $vinculo): SeccionDocumento
    {
        $refinancia = $vinculo['tipo'] === 'refinancia';
        $originalCongelado = $vinculo['credito_relacionado']['estado']->value === 'refinanciado';

        $descripcion = $refinancia
            ? ($originalCongelado
                ? 'Este crédito refinanció al crédito original, que quedó congelado como historial. Los pagos se aplican a este crédito.'
                : 'Este crédito refinancia al crédito original, que quedará congelado como historial cuando se desembolse este crédito.')
            : 'Este crédito quedó congelado como historial. Los pagos se aplican a la refinanciación que lo reemplazó.';

        if ($refinancia && $vinculo['saldo_tomado'] !== null && $vinculo['valor_adicional'] !== null) {
            $descripcion .= "\nSaldo de capital tomado: ".$this->formateador->dinero($vinculo['saldo_tomado'])
                ."\nNuevo valor prestado: ".$this->formateador->dinero($vinculo['valor_adicional'])
                ."\nValor de este crédito: ".$this->formateador->dinero($this->credito->valor_prestamo);
        }

        return new SeccionDocumento($refinancia ? 'Refinanciación' : 'Crédito refinanciado', $descripcion);
    }
}
