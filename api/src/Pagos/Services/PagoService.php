<?php

namespace App\Pagos\Services;

use App\Auditoria\Constants\AuditoriaConstants;
use App\Auditoria\Enums\AccionAuditoria;
use App\Auditoria\Services\EmisorAuditoria;
use App\Contabilidad\Services\ComprobanteService;
use App\Core\Dinero\Dinero;
use App\Creditos\Enums\EstadoCredito;
use App\Creditos\Enums\EstadoCuota;
use App\Creditos\Enums\TipoPago;
use App\Creditos\Enums\TipoReprogramacion;
use App\Creditos\Models\Credito;
use App\Creditos\Models\Cuota;
use App\Creditos\Models\ReprogramacionCredito;
use App\Creditos\Repositories\CreditoRepository;
use App\Creditos\Repositories\CuotaRepository;
use App\Creditos\Repositories\ReprogramacionCreditoRepository;
use App\Creditos\Services\OtrosGastosCalculator;
use App\Creditos\Services\PlanCuotasService;
use App\Exportacion\Enums\FormatoExportacion;
use App\Exportacion\Models\Exportacion;
use App\Exportacion\Services\ExportacionService;
use App\Facturacion\Services\DocumentoFacturacionService;
use App\Pagos\Enums\FormaPago;
use App\Pagos\Exportaciones\FuentePagos;
use App\Pagos\Models\Pago;
use App\Pagos\Models\ReversaPago;
use App\Pagos\Repositories\PagoDetalleRepository;
use App\Pagos\Repositories\PagoRepository;
use App\Pagos\Repositories\ReversaPagoRepository;
use App\Recibos\Services\ReciboCajaService;
use App\Usuarios\Models\Usuario;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PagoService
{
    public function __construct(
        protected PagoRepository $pagos,
        protected PagoDetalleRepository $pagoDetalles,
        protected ReversaPagoRepository $reversas,
        protected CuotaRepository $cuotas,
        protected CreditoRepository $creditos,
        protected ComprobanteService $comprobantes,
        protected ReciboCajaService $recibos,
        protected EmisorAuditoria $auditoria,
        protected ExportacionService $exportaciones,
        protected DocumentoFacturacionService $documentosFacturacion,
        protected PlanCuotasService $planCuotas,
        protected ReprogramacionCreditoRepository $reprogramaciones,
    ) {}

    public function solicitarExportacion(Usuario $usuario, ?string $busqueda, ?string $mes, FormatoExportacion $formato): Exportacion
    {
        return $this->exportaciones->solicitar(
            new FuentePagos((int) $usuario->empresa_id, $usuario->idAsesorConAlcance(), $busqueda, $mes),
            $formato,
            $usuario,
        );
    }

    /**
     * Fecha real en que se pagó cada cuota pagada: la del último pago vigente que le aplicó dinero o, si la cerró una
     * liquidación (que no deja detalle por cuota), la de esa liquidación.
     *
     * @param  iterable<Cuota>  $cuotas
     * @return array<int, string|null> cuota_id => `Y-m-d`
     */
    public function fechasDePagoPorCuota(int $creditoId, iterable $cuotas): array
    {
        $aplicado = $this->pagoDetalles->ultimoPagoVigentePorCuota($creditoId);
        $liquidacion = $this->pagos->liquidacionVigente($creditoId)?->fecha_pago?->toDateString();
        $fechas = [];

        foreach ($cuotas as $cuota) {
            $porDetalle = $aplicado[$cuota->id] ?? null;
            $cubiertaPorDetalle = $porDetalle !== null && $porDetalle['total'] >= $cuota->valor_pagado->centavos();

            $fechas[$cuota->id] = match (true) {
                $cuota->estado !== EstadoCuota::Pagada => $porDetalle['fecha'] ?? null,
                $cubiertaPorDetalle || $liquidacion === null => $porDetalle['fecha'] ?? null,
                default => $liquidacion,
            };
        }

        return $fechas;
    }

    public function listarPorCredito(int $creditoId, string $direccion = 'desc', bool $conCuotas = false): Collection
    {
        return $this->pagos->porCredito($creditoId, $direccion, $conCuotas);
    }

    /** Fecha más temprana a la que `calcularLiquidacion` acepta cotizar: el último pago vigente o, sin pagos, el desembolso. */
    public function fechaMinimaLiquidacion(Credito $credito): string
    {
        return ($this->pagos->ultimoPago($credito->id)?->fecha_pago ?? $credito->fecha_desembolso)->toDateString();
    }

    public function listar(?string $busqueda, ?string $mes, int $porPagina, int $pagina): LengthAwarePaginator
    {
        return $this->pagos->paginar($busqueda, $mes, max(1, min(100, $porPagina)), max(1, $pagina));
    }

    /**
     * Reversa un pago mediante movimiento compensatorio: el pago y su detalle no se tocan; las cuotas recuperan lo
     * aplicado, el recibo queda anulado (con su número) y el comprobante de recaudo se reversa con un asiento enlazado.
     * Solo admite el último pago aplicado del crédito: restaurar un pago anterior desharía la distribución de los
     * posteriores. Todo ocurre en una transacción con el crédito bloqueado.
     */
    public function reversar(Pago $pago, string $motivo, ?int $usuarioId): ReversaPago
    {
        return DB::transaction(function () use ($pago, $motivo, $usuarioId) {
            $credito = $this->creditos->bloquear($pago->credito_id);
            $this->exigirReversible($credito, $pago);

            $creditoAnteriores = $this->auditoria->instantanea($credito);
            $abono = $this->reprogramaciones->vigenteDePago($pago->id);
            $cuotasAfectadas = match (true) {
                $abono !== null => $this->deshacerAbonoACapital($credito, $abono),
                $pago->detalles()->exists() => $this->restaurarCuotas($credito, $pago),
                default => $this->restaurarCuotasDeLiquidacion($credito, $pago),
            };

            $this->recalcularSaldoCapital($credito);

            if ($credito->estado === EstadoCredito::Pagado) {
                $this->creditos->actualizar($credito, ['estado' => EstadoCredito::Desembolsado]);
            }

            // El ajuste de otros gastos se rehace con el saldo restaurado: reproduce el valor que tenían antes del pago.
            $this->ajustarOtrosGastosRestantes($credito);

            $this->recibos->anularPorReversa($pago, $motivo, $usuarioId);

            $comprobante = $this->comprobantes->buscarContabilizadoPorOrigen('pagos', $pago->id);
            $reverso = $comprobante ? $this->comprobantes->reversarComprobante($comprobante, $motivo) : null;

            $reversa = $this->reversas->crear([
                'pago_id' => $pago->id,
                'comprobante_reverso_id' => $reverso?->id,
                'fecha' => now('America/Bogota')->toDateString(),
                'valor' => $pago->valor_pago,
                'motivo' => $motivo,
                'registrado_por' => $usuarioId,
            ]);

            $this->auditoria->registrar(
                AccionAuditoria::Reversar,
                AuditoriaConstants::MODULO_PAGOS,
                "Pago #{$pago->id} de {$pago->valor_pago->aDecimalString()} reversado en el crédito #{$credito->id}",
                'pago',
                $pago->id,
                nuevos: [
                    'reversa_id' => $reversa->id,
                    'comprobante_reverso_id' => $reverso?->id,
                    'cuotas_afectadas' => $cuotasAfectadas,
                ],
                motivo: $motivo,
            );
            $this->auditoria->registrarModificacion(
                AuditoriaConstants::MODULO_CREDITOS,
                "Crédito #{$credito->id} actualizado por la reversa del pago #{$pago->id}",
                $credito,
                $creditoAnteriores,
                $motivo,
            );

            return $reversa;
        });
    }

    /**
     * Reversa, del más reciente al más antiguo, todos los pagos vigentes del crédito. La usa
     * `CreditoService::eliminar()` para poder borrar (lógicamente) un crédito desembolsado con pagos: nunca deja un
     * pago o un comprobante contabilizado sueltos de un crédito que ya no existe. Si algún pago no se puede reversar
     * (interés ya facturado, reprogramación posterior), esa `ValidationException` sube tal cual y nada se borra.
     */
    public function reversarTodos(Credito $credito, string $motivo, ?int $usuarioId): int
    {
        $reversados = 0;

        while ($pago = $this->pagos->ultimoVigenteDelCredito($credito->id)) {
            $this->reversar($pago, $motivo, $usuarioId);
            $reversados++;
        }

        return $reversados;
    }

    /**
     * Aplica el pago a lo exigible a la fecha del pago (cuotas vencidas y la cuota en curso), de la más antigua a la
     * más reciente. Lo que exceda se abona a capital: las cuotas siguientes se rehacen con el mismo plazo y una cuota
     * menor. Un pago que supera incluso todo el capital pendiente se rechaza; no se descarta nada en silencio.
     */
    public function registrarPago(Credito $credito, Dinero $valorPago, FormaPago $formaPago, ?string $observacion, ?int $usuarioId, ?string $fechaPago = null): array
    {
        $this->exigirDesembolsado($credito);

        return DB::transaction(function () use ($credito, $valorPago, $formaPago, $observacion, $usuarioId, $fechaPago) {
            $credito = $this->creditos->bloquear($credito->id);
            $creditoAnteriores = $this->auditoria->instantanea($credito);
            $planAnterior = $this->planCuotas->fotografiar($credito);

            $pago = $this->pagos->crear([
                'credito_id' => $credito->id,
                'cliente_id' => $credito->cliente_id,
                'valor_pago' => $valorPago,
                'fecha_pago' => $fechaPago !== null ? CarbonImmutable::parse($fechaPago, 'America/Bogota')->startOfDay() : now(),
                'forma_pago' => $formaPago,
                'observacion' => $observacion,
                'registrado_por' => $usuarioId,
            ]);

            $aplicacion = $this->aplicarAlPlan($credito, $pago, $valorPago);
            $abonoCapital = $aplicacion['sobrante']->esPositivo() && $aplicacion['en_curso'] !== null
                ? $this->abonarACapital($credito, $pago, $aplicacion['sobrante'], $aplicacion['en_curso'], $planAnterior, $usuarioId)
                : Dinero::cero();
            $restante = $aplicacion['sobrante']->restar($abonoCapital);

            if ($restante->esPositivo()) {
                throw ValidationException::withMessages(['valor_pago' => __('validation.custom.valor_pago.excede_saldo', [
                    'maximo' => $valorPago->restar($restante)->aDecimalString(),
                ])]);
            }

            $capitalTotal = $aplicacion['capital']->sumar($abonoCapital);
            $interesTotal = $aplicacion['interes'];
            $otrosTotal = $aplicacion['otros'];
            $cuotasAfectadas = $aplicacion['cuotas'];
            $this->pagos->actualizar($pago, ['valor_capital' => $capitalTotal, 'valor_interes' => $interesTotal, 'valor_otros_gastos' => $otrosTotal]);

            $this->recalcularSaldoCapital($credito);

            if ($this->cuotas->contarNoPagadas($credito->id) === 0) {
                $this->creditos->marcarComoPagado($credito);
            } else {
                $this->ajustarOtrosGastosRestantes($credito);
            }

            $comprobante = $this->comprobantes->contabilizarRecaudoPago($pago, $capitalTotal, $interesTotal, $otrosTotal, $credito->cliente->tercero_id);
            $recibo = $this->recibos->emitir($pago, $comprobante);

            $this->auditoria->registrarCreacion(
                AuditoriaConstants::MODULO_PAGOS,
                "Pago #{$pago->id} de {$valorPago->aDecimalString()} registrado en el crédito #{$credito->id}",
                $pago,
                [
                    'capital' => $capitalTotal,
                    'interes' => $interesTotal,
                    'otros_gastos' => $otrosTotal,
                    'abono_capital' => $abonoCapital,
                    'cuotas_afectadas' => $cuotasAfectadas,
                    'comprobante_id' => $comprobante?->id,
                    'recibo' => $recibo->numero,
                ],
            );
            $this->auditoria->registrarModificacion(
                AuditoriaConstants::MODULO_CREDITOS,
                "Crédito #{$credito->id} saldado con el pago #{$pago->id}",
                $credito,
                $creditoAnteriores,
            );

            return ['pago' => $pago, 'sobrante' => $restante, 'abono_capital' => $abonoCapital];
        });
    }

    /**
     * Cotiza el pago total anticipado (Ley 1555 de 2012: prepago sin penalización). Cobra el capital realmente
     * pendiente, el interés de las cuotas ya vencidas tal como quedó pactado en el plan (ese periodo ya se cumplió)
     * y, del periodo en curso, solo el interés causado por días sobre el capital pendiente. Lo que ya se pagó de
     * interés se descuenta de cada parte: así un pago tardío no deja interés vencido sin cobrar y un pago anticipado
     * de la cuota en curso no se cobra dos veces. Si ya vencieron todas las cuotas no hay periodo en curso y no corre
     * interés por días (así liquida DDA los créditos ya vencidos: capital más cuotas vencidas).
     *
     * `$fechaPago` permite registrar una liquidación que el cliente pagó antes de que se capturara: todo se cuenta
     * hasta esa fecha y no hasta hoy.
     */
    public function calcularLiquidacion(Credito $credito, ?string $fechaPago = null): array
    {
        $this->exigirDesembolsado($credito);

        $fechaCorte = $fechaPago !== null ? CarbonImmutable::parse($fechaPago, 'America/Bogota')->startOfDay() : now();
        $corte = $fechaCorte->copy()->startOfDay();
        $desembolso = $credito->fecha_desembolso->copy()->startOfDay();
        $limiteInferior = $this->pagos->ultimoPago($credito->id)?->fecha_pago ?? $credito->fecha_desembolso;

        if ($fechaCorte->lt($limiteInferior->copy()->startOfDay())) {
            throw ValidationException::withMessages(['fecha_pago' => __('validation.custom.fecha_pago.anterior_a_la_referencia')]);
        }

        $cuotas = $this->cuotas->todasPorCredito($credito->id);
        $capitalPendiente = $this->capitalPendienteReal($credito, $cuotas);
        [$vencidas, $noVencidas] = $cuotas->partition(fn (Cuota $cuota) => $cuota->fecha_vencimiento->lt($corte));

        $interesVencido = Dinero::cero();
        foreach ($vencidas as $cuota) {
            $interesVencido = $interesVencido->sumar($this->interesPendienteDeCuota($cuota));
        }

        $tasaDiaria = $credito->tasaMensual() / 100 / TipoPago::Mensual->diasPorPeriodo();
        $ultimoVencimiento = $vencidas->max(fn (Cuota $cuota) => $cuota->fecha_vencimiento->copy()->startOfDay());
        $fechaReferencia = $noVencidas->isEmpty()
            ? $corte
            : ($ultimoVencimiento !== null && $ultimoVencimiento->gt($desembolso) ? $ultimoVencimiento : $desembolso);
        $diasTranscurridos = (int) $fechaReferencia->diffInDays($corte);

        $interesPagadoEnCurso = Dinero::cero();
        foreach ($noVencidas as $cuota) {
            $interesPagadoEnCurso = $interesPagadoEnCurso->sumar($this->interesPagadoDeCuota($cuota));
        }
        $interesPeriodo = $capitalPendiente->multiplicarPorTasa($tasaDiaria * $diasTranscurridos)->restar($interesPagadoEnCurso)->noNegativo();

        $interes = $interesVencido->sumar($interesPeriodo);
        $otrosGastos = $this->otrosGastosLiquidacion($credito, $fechaCorte);
        $total = $capitalPendiente->sumar($interes)->sumar($otrosGastos);

        return [
            'capital_pendiente' => $capitalPendiente,
            'dias_transcurridos' => $diasTranscurridos,
            'tasa_diaria' => $tasaDiaria,
            'interes_cuotas_vencidas' => $interesVencido,
            'cuotas_vencidas' => $vencidas->filter(fn (Cuota $cuota) => $cuota->estado !== EstadoCuota::Pagada)->count(),
            'interes_periodo' => $interesPeriodo,
            'interes' => $interes,
            'otros_gastos' => $otrosGastos,
            'total' => $total,
            'fecha_referencia' => $fechaReferencia->toDateString(),
            'fecha_pago' => $fechaCorte->toDateString(),
        ];
    }

    private function interesPagadoDeCuota(Cuota $cuota): Dinero
    {
        return AplicadorPagoPlan::desglosePagado($cuota->valor_pagado, $cuota->valor_interes, $cuota->valor_otros_gastos)['interes'];
    }

    private function interesPendienteDeCuota(Cuota $cuota): Dinero
    {
        return $cuota->valor_interes->restar($this->interesPagadoDeCuota($cuota))->noNegativo();
    }

    /**
     * `$valorAcordado` menor al total cotizado es un descuento: sale solo de los intereses (nunca del capital ni de los
     * otros gastos), exige motivo y el comprobante se contabiliza con el interés ya descontado, así que cuadra.
     */
    public function liquidarCredito(
        Credito $credito,
        FormaPago $formaPago,
        ?string $observacion,
        ?int $usuarioId,
        ?string $fechaPago = null,
        ?Dinero $valorAcordado = null,
        ?string $motivoDescuento = null,
    ): array {
        return DB::transaction(function () use ($credito, $formaPago, $observacion, $usuarioId, $fechaPago, $valorAcordado, $motivoDescuento) {
            $creditoAnteriores = $this->auditoria->instantanea($credito);
            $cotizacion = $this->calcularLiquidacion($credito, $fechaPago);
            $descuento = $this->descuentoDeLiquidacion($cotizacion, $valorAcordado, $motivoDescuento);
            $interesCobrado = $cotizacion['interes']->restar($descuento);
            $valorPago = $cotizacion['total']->restar($descuento);

            $pago = $this->pagos->crear([
                'credito_id' => $credito->id,
                'cliente_id' => $credito->cliente_id,
                'valor_pago' => $valorPago,
                'valor_capital' => $cotizacion['capital_pendiente'],
                'valor_interes' => $interesCobrado,
                'valor_otros_gastos' => $cotizacion['otros_gastos'],
                'fecha_pago' => $fechaPago !== null ? CarbonImmutable::parse($fechaPago, 'America/Bogota')->startOfDay() : now(),
                'forma_pago' => $formaPago,
                'observacion' => $observacion ?? ($descuento->esPositivo()
                    ? "Liquidación anticipada con descuento de intereses de {$descuento->aDecimalString()}: {$motivoDescuento}"
                    : 'Liquidación anticipada del crédito'),
                'registrado_por' => $usuarioId,
            ]);

            $this->cuotas->cerrarPendientesComoOrigen($credito->id);
            $this->recalcularSaldoCapital($credito);
            $this->creditos->marcarComoPagado($credito);
            $comprobante = $this->comprobantes->contabilizarRecaudoPago($pago, $cotizacion['capital_pendiente'], $interesCobrado, $cotizacion['otros_gastos'], $credito->cliente->tercero_id);
            $recibo = $this->recibos->emitir($pago, $comprobante);

            $this->auditoria->registrarCreacion(
                AuditoriaConstants::MODULO_PAGOS,
                "Liquidación anticipada del crédito #{$credito->id}: pago #{$pago->id} de {$valorPago->aDecimalString()}",
                $pago,
                [
                    'capital' => $cotizacion['capital_pendiente'],
                    'interes' => $interesCobrado,
                    'interes_calculado' => $cotizacion['interes'],
                    'descuento_interes' => $descuento,
                    'motivo_descuento' => $descuento->esPositivo() ? $motivoDescuento : null,
                    'comprobante_id' => $comprobante?->id,
                    'recibo' => $recibo->numero,
                ],
            );
            $this->auditoria->registrarModificacion(
                AuditoriaConstants::MODULO_CREDITOS,
                "Crédito #{$credito->id} saldado por liquidación anticipada",
                $credito,
                $creditoAnteriores,
            );

            return ['pago' => $pago, ...$cotizacion, 'descuento' => $descuento];
        });
    }

    private function descuentoDeLiquidacion(array $cotizacion, ?Dinero $valorAcordado, ?string $motivo): Dinero
    {
        if ($valorAcordado === null || $valorAcordado->igualA($cotizacion['total'])) {
            return Dinero::cero();
        }

        if ($valorAcordado->mayorOIgualQue($cotizacion['total'])) {
            throw ValidationException::withMessages(['valor_pago' => __('validation.custom.liquidacion.mayor_al_total', ['total' => $cotizacion['total']->aDecimalString()])]);
        }

        $descuento = $cotizacion['total']->restar($valorAcordado);
        if ($descuento->mayorOIgualQue($cotizacion['interes']->sumar(Dinero::desdeCentavos(1)))) {
            $minimo = $cotizacion['capital_pendiente']->sumar($cotizacion['otros_gastos']);
            throw ValidationException::withMessages(['valor_pago' => __('validation.custom.liquidacion.descuento_sobre_capital', ['minimo' => $minimo->aDecimalString()])]);
        }

        if (trim((string) $motivo) === '') {
            throw ValidationException::withMessages(['motivo_descuento' => __('validation.custom.liquidacion.motivo_requerido')]);
        }

        return $descuento;
    }

    /**
     * Pago de la importación histórica: fecha del archivo, sin recibo de caja. Solo contabiliza si la carga lo pidió.
     * Un valor que excede el saldo pendiente no se descarta: revierte la transacción con el mensaje correspondiente.
     *
     * @param  array<string, mixed>  $datosOrigen  texto del archivo que no es columna del pago (cuenta, registrado por)
     */
    public function registrarPagoHistorico(
        Credito $credito,
        Dinero $valor,
        string $fechaPago,
        array $datosOrigen,
        ?int $registradoPor,
        bool $contabilizar,
        ?int $terceroId = null,
    ): Pago {
        $this->exigirDesembolsado($credito);

        return DB::transaction(function () use ($credito, $valor, $fechaPago, $datosOrigen, $registradoPor, $contabilizar, $terceroId) {
            $creditoAnteriores = $this->auditoria->instantanea($credito);

            $pago = $this->pagos->crear([
                'credito_id' => $credito->id,
                'cliente_id' => $credito->cliente_id,
                'valor_pago' => $valor,
                'fecha_pago' => CarbonImmutable::parse($fechaPago, 'America/Bogota')->startOfDay(),
                'forma_pago' => FormaPago::Otro,
                'observacion' => $datosOrigen['observaciones'] ?? null,
                'registrado_por' => $registradoPor,
            ]);

            $aplicacion = $this->aplicarAlPlan($credito, $pago, $valor);
            $this->pagos->actualizar($pago, ['valor_capital' => $aplicacion['capital'], 'valor_interes' => $aplicacion['interes'], 'valor_otros_gastos' => $aplicacion['otros']]);

            if (! $aplicacion['sobrante']->esCero()) {
                throw ValidationException::withMessages(['valor' => 'El valor supera el saldo pendiente del crédito.']);
            }

            $this->recalcularSaldoCapital($credito);

            if ($this->cuotas->contarNoPagadas($credito->id) === 0) {
                $this->creditos->marcarComoPagado($credito);
            }

            $comprobante = $contabilizar
                ? $this->comprobantes->contabilizarRecaudoPago($pago, $aplicacion['capital'], $aplicacion['interes'], $aplicacion['otros'], $terceroId)
                : null;

            $this->auditoria->registrarCreacion(
                AuditoriaConstants::MODULO_PAGOS,
                "Pago #{$pago->id} de {$valor->aDecimalString()} importado en el crédito #{$credito->id}",
                $pago,
                [
                    'capital' => $aplicacion['capital'],
                    'interes' => $aplicacion['interes'],
                    'cuotas_afectadas' => $aplicacion['cuotas'],
                    'comprobante_id' => $comprobante?->id,
                    'importado' => true,
                    'origen_archivo' => $datosOrigen,
                ],
            );
            $this->auditoria->registrarModificacion(
                AuditoriaConstants::MODULO_CREDITOS,
                "Crédito #{$credito->id} actualizado por pago importado #{$pago->id}",
                $credito,
                $creditoAnteriores,
            );

            return $pago;
        });
    }

    /**
     * @return array{sobrante: Dinero, capital: Dinero, interes: Dinero, otros: Dinero, cuotas: list<int>}
     */
    /** Solo lo exigible a la fecha del pago: las vencidas y la primera que aún no vence (la cuota en curso). */
    private function aplicarAlPlan(Credito $credito, Pago $pago, Dinero $valor): array
    {
        $fechaPago = CarbonImmutable::parse($pago->fecha_pago)->startOfDay();
        $pendientes = $this->cuotas->pendientesOrdenadasParaActualizar($credito->id)->values();
        $posicionEnCurso = $pendientes->search(fn ($cuota) => $cuota->fecha_vencimiento->gte($fechaPago));
        $cuotas = $posicionEnCurso === false ? $pendientes : $pendientes->take($posicionEnCurso + 1);
        $enCurso = $posicionEnCurso === false ? null : $pendientes[$posicionEnCurso];

        $aplicacion = AplicadorPagoPlan::aplicar(
            $cuotas->map(fn ($cuota) => [
                'valor' => $cuota->valor->sumar($cuota->valor_otros_gastos),
                'valor_pagado' => $cuota->valor_pagado,
                'valor_interes' => $cuota->valor_interes,
                'valor_otros_gastos' => $cuota->valor_otros_gastos,
            ])->all(),
            $valor,
        );

        $cuotasAfectadas = [];

        foreach ($aplicacion['asignaciones'] as $asignacion) {
            $cuota = $cuotas[$asignacion['posicion']];

            $this->pagoDetalles->crear([
                'pago_id' => $pago->id,
                'cuota_id' => $cuota->id,
                'valor_aplicado' => $asignacion['aplicado'],
            ]);

            $cuotasAfectadas[] = $cuota->id;

            $this->cuotas->actualizar($cuota, [
                'valor_pagado' => $asignacion['nuevo_pagado'],
                'estado' => $asignacion['nuevo_pagado']->mayorOIgualQue($cuota->valor->sumar($cuota->valor_otros_gastos)) ? EstadoCuota::Pagada : EstadoCuota::Pendiente,
            ]);
        }

        return [
            'sobrante' => $aplicacion['sobrante'],
            'capital' => $aplicacion['capital'],
            'interes' => $aplicacion['interes'],
            'otros' => $aplicacion['otros'],
            'cuotas' => $cuotasAfectadas,
            'en_curso' => $enCurso,
        ];
    }

    /**
     * El excedente se suma al capital de la cuota en curso (ya cubierta) y las cuotas siguientes se rehacen sobre el
     * capital que queda, con las mismas fechas y la misma tasa. La foto del plan anterior queda guardada para que la
     * reversa de este pago lo devuelva tal cual. Si alguna cuota siguiente ya tiene pagos o interés devengado no se
     * rehace nada: el excedente vuelve como sobrante y el pago se rechaza.
     */
    private function abonarACapital(Credito $credito, Pago $pago, Dinero $excedente, Cuota $enCurso, array $planAnterior, ?int $usuarioId): Dinero
    {
        $siguientes = $this->cuotas->pendientesOrdenadasParaActualizar($credito->id)
            ->filter(fn (Cuota $cuota) => $cuota->numero_cuota > $enCurso->numero_cuota)
            ->values();

        $intocable = $siguientes->contains(fn (Cuota $cuota) => ! $cuota->valor_pagado->esCero() || $cuota->interes_devengado_en !== null);
        if ($siguientes->isEmpty() || $intocable) {
            return Dinero::cero();
        }

        $capitalSiguiente = Dinero::sumarVarios(...$siguientes->pluck('valor_capital')->all());
        $abono = $excedente->menorEntre($capitalSiguiente);

        $this->pagoDetalles->crear(['pago_id' => $pago->id, 'cuota_id' => $enCurso->id, 'valor_aplicado' => $abono]);
        $this->cuotas->actualizar($enCurso, [
            'valor' => $enCurso->valor->sumar($abono),
            'valor_capital' => $enCurso->valor_capital->sumar($abono),
            'valor_pagado' => $enCurso->valor_pagado->sumar($abono),
        ]);

        $this->planCuotas->rehacerCuotas(
            $credito,
            $siguientes,
            $capitalSiguiente->restar($abono),
            $credito->tasaMensual(),
            $siguientes->map(fn (Cuota $cuota) => $cuota->fecha_vencimiento->toDateString())->all(),
            $siguientes->max('numero_cuota') + 1,
        );
        $this->planCuotas->actualizarTotalesDelCredito($credito, $siguientes->first()->valor);

        $this->reprogramaciones->crear([
            'credito_id' => $credito->id,
            'pago_id' => $pago->id,
            'tipo' => TipoReprogramacion::AbonoCapital,
            'valor_abono' => $abono,
            'plan_anterior' => $planAnterior,
            'creado_por' => $usuarioId,
        ]);

        return $abono;
    }

    /** @return list<int> ids de las cuotas devueltas al plan anterior al abono */
    private function deshacerAbonoACapital(Credito $credito, ReprogramacionCredito $abono): array
    {
        $ids = $this->planCuotas->restaurar($credito, $abono->plan_anterior);
        $this->reprogramaciones->eliminar($abono);

        return $ids;
    }

    /**
     * Otros gastos que cobra una cancelación anticipada (regla 12): las cuotas vencidas no pagadas cobran su saldo
     * completo de otros gastos; la cuota del periodo en curso cobra lo devengado por días desde el inicio de su periodo.
     * Las cuotas posteriores no generan otros gastos. Se cuenta a la fecha de corte de la liquidación, no a hoy: una
     * liquidación registrada con fecha pasada no cobra lo que se devengó después.
     */
    private function otrosGastosLiquidacion(Credito $credito, CarbonInterface $fechaCorte): Dinero
    {
        $hoy = $fechaCorte->copy()->startOfDay();
        $inicioPeriodo = $credito->fecha_desembolso;
        $total = Dinero::cero();

        foreach ($this->cuotas->todasPorCredito($credito->id) as $cuota) {
            $inicio = $inicioPeriodo;
            $inicioPeriodo = $cuota->fecha_vencimiento;

            if ($cuota->estado === EstadoCuota::Pagada) {
                continue;
            }

            $pendiente = $cuota->valor_otros_gastos->restar(AplicadorPagoPlan::desglosePagado($cuota->valor_pagado, $cuota->valor_interes, $cuota->valor_otros_gastos)['otros'])->noNegativo();

            if ($cuota->fecha_vencimiento->lt($hoy)) {
                $total = $total->sumar($pendiente);
            } elseif ($inicio->lte($hoy)) {
                $devengado = OtrosGastosCalculator::proporcionalPorDias($cuota->valor_otros_gastos, (int) $inicio->diffInDays($fechaCorte), $credito->tipo_pago);
                $total = $total->sumar($pendiente->menorEntre($devengado));
            }
        }

        return $total;
    }

    /**
     * Abono parcial que no liquida el crédito (regla 13): los otros gastos de las cuotas restantes pasan a
     * capital pendiente × porcentaje, es decir, capital inicial × porcentaje × (saldo / capital inicial).
     * Solo cambian las cuotas sin ningún pago; una cuota con pago parcial conserva su valor.
     */
    private function ajustarOtrosGastosRestantes(Credito $credito): void
    {
        $saldo = $this->capitalPendienteReal($credito);
        $otrosAjustados = OtrosGastosCalculator::valorPorCuota($saldo, (float) $credito->gastos_administracion_pct, $credito->tipo_pago);

        foreach ($this->cuotas->pendientesOrdenadasParaActualizar($credito->id) as $cuota) {
            // Una cuota con pago parcial en curso conserva su valor: cambiarlo a mitad de pago alteraría lo ya abonado.
            if (! $cuota->valor_pagado->esCero()) {
                continue;
            }

            $this->cuotas->actualizar($cuota, ['valor_otros_gastos' => $otrosAjustados]);
        }
    }

    private function exigirReversible(Credito $credito, Pago $pago): void
    {
        if (! in_array($credito->estado, [EstadoCredito::Desembolsado, EstadoCredito::Pagado], true)) {
            throw ValidationException::withMessages(['pago' => __('validation.custom.reversa.estado_credito')]);
        }

        if ($this->reversas->existePara($pago->id)) {
            throw ValidationException::withMessages(['pago' => __('validation.custom.reversa.ya_reversado')]);
        }

        if ($this->pagos->ultimoVigenteDelCredito($credito->id)?->id !== $pago->id) {
            throw ValidationException::withMessages(['pago' => __('validation.custom.reversa.no_es_ultimo')]);
        }

        if ($this->reprogramaciones->existeReprogramacionDespuesDe($credito->id, $pago->creado_en)) {
            throw ValidationException::withMessages(['pago' => __('validation.custom.reversa.reprogramado_despues')]);
        }

        // Si el interés de alguna cuota de este pago ya se facturó ("Facturar intereses pagados"), reversar el
        // pago sin deshacer esa factura dejaría una cuota "sin pagar" con una factura de su interés ya emitida.
        if ($this->documentosFacturacion->existeInteresFacturadoParaPagoDetalle($pago->detalles()->pluck('id')->all())) {
            throw ValidationException::withMessages(['pago' => __('validation.custom.reversa.interes_ya_facturado')]);
        }
    }

    /**
     * Devuelve a cada cuota lo que este pago le aplicó. El estado vuelve a Pendiente o Vencida según la fecha, no a
     * «la del pago»: la mora es una consecuencia del vencimiento, no del último movimiento.
     *
     * @return list<int> ids de las cuotas afectadas
     */
    private function restaurarCuotas(Credito $credito, Pago $pago): array
    {
        $cuotas = $this->cuotas->todasOrdenadasParaActualizar($credito->id)->keyBy('id');
        $hoy = now('America/Bogota')->startOfDay();
        $afectadas = [];

        foreach ($pago->detalles()->get() as $detalle) {
            $cuota = $cuotas[$detalle->cuota_id];
            $pagado = $cuota->valor_pagado->restar($detalle->valor_aplicado)->noNegativo();

            $this->cuotas->actualizar($cuota, ['valor_pagado' => $pagado, 'estado' => $this->estadoSegunPagado($cuota, $pagado, $hoy)]);
            $afectadas[] = $cuota->id;
        }

        return $afectadas;
    }

    /**
     * Una liquidación cierra las cuotas sin dejar detalle por cuota, así que no hay qué restarle a cada una: lo que
     * cada cuota tenía antes se reconstruye con lo que le aplicaron los demás pagos vigentes del crédito.
     *
     * @return list<int> ids de las cuotas afectadas
     */
    private function restaurarCuotasDeLiquidacion(Credito $credito, Pago $pago): array
    {
        $aplicadoPorCuota = $this->pagoDetalles->sumaVigentePorCuota($credito->id, $pago->id);
        $hoy = now('America/Bogota')->startOfDay();
        $afectadas = [];

        foreach ($this->cuotas->todasOrdenadasParaActualizar($credito->id) as $cuota) {
            $pagado = Dinero::desdeCentavos($aplicadoPorCuota[$cuota->id] ?? 0);

            if ($pagado->igualA($cuota->valor_pagado)) {
                continue;
            }

            $this->cuotas->actualizar($cuota, ['valor_pagado' => $pagado, 'estado' => $this->estadoSegunPagado($cuota, $pagado, $hoy)]);
            $afectadas[] = $cuota->id;
        }

        return $afectadas;
    }

    /** El estado vuelve a Pendiente o Vencida según la fecha, no a «la del pago»: la mora es consecuencia del vencimiento. */
    private function estadoSegunPagado(Cuota $cuota, Dinero $pagado, CarbonInterface $hoy): EstadoCuota
    {
        return match (true) {
            $pagado->mayorOIgualQue($cuota->valor->sumar($cuota->valor_otros_gastos)) => EstadoCuota::Pagada,
            $cuota->fecha_vencimiento->lt($hoy) => EstadoCuota::Vencida,
            default => EstadoCuota::Pendiente,
        };
    }

    private function exigirDesembolsado(Credito $credito): void
    {
        if ($credito->estado === EstadoCredito::Refinanciado) {
            throw ValidationException::withMessages(['estado' => __('validation.custom.estado.refinanciado')]);
        }

        if ($credito->estado !== EstadoCredito::Desembolsado) {
            throw ValidationException::withMessages(['estado' => __('validation.custom.estado.no_desembolsado')]);
        }
    }

    /**
     * Capital realmente pendiente de todo el crédito (no de una cuota puntual), a partir
     * de lo efectivamente pagado (`valor_pagado - valor_interes`), no del cronograma
     * teórico que genera `AmortizacionCalculator`.
     */
    private function capitalPendienteReal(Credito $credito, ?Collection $cuotas = null): Dinero
    {
        $capitalRestante = $credito->valor_prestamo;

        foreach ($cuotas ?? $this->cuotas->todasPorCredito($credito->id) as $cuota) {
            $capitalRestante = $capitalRestante->restar(AplicadorPagoPlan::desglosePagado($cuota->valor_pagado, $cuota->valor_interes, $cuota->valor_otros_gastos)['capital']);
        }

        return $capitalRestante->noNegativo();
    }

    /**
     * Recalcula `saldo_capital` de todas las cuotas del crédito con la misma derivación
     * que `capitalPendienteReal`, pero persistiendo el resultado cuota por cuota. Necesario
     * porque un abono parcial no amortiza capital al ritmo del cronograma, y el saldo
     * mostrado quedaría "a favor" del deudor si se dejara el valor fijo del desembolso.
     */
    private function recalcularSaldoCapital(Credito $credito): void
    {
        $capitalRestante = $credito->valor_prestamo;

        foreach ($this->cuotas->todasOrdenadasParaActualizar($credito->id) as $cuota) {
            $capitalPagado = AplicadorPagoPlan::desglosePagado($cuota->valor_pagado, $cuota->valor_interes, $cuota->valor_otros_gastos)['capital'];
            $capitalRestante = $capitalRestante->restar($capitalPagado);
            $this->cuotas->actualizar($cuota, ['saldo_capital' => $capitalRestante->noNegativo()]);
        }
    }
}
