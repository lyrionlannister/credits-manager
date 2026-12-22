<?php

namespace App\Creditos\Services;

use App\Auditoria\Constants\AuditoriaConstants;
use App\Auditoria\Enums\AccionAuditoria;
use App\Auditoria\Services\EmisorAuditoria;
use App\Core\Dinero\Dinero;
use App\Creditos\Documentos\EstadoCuentaPdf;
use App\Creditos\Enums\EstadoCredito;
use App\Creditos\Exportaciones\FuenteEstadoCuenta;
use App\Creditos\Models\Credito;
use App\Empresas\Services\EmpresaService;
use App\Exportacion\Enums\FormatoExportacion;
use App\Exportacion\Models\Exportacion;
use App\Exportacion\Services\ExportacionService;
use App\Impresion\Data\PdfGenerado;
use App\Impresion\Services\GeneradorPdf;
use App\Pagos\Services\PagoService;
use App\Usuarios\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class EstadoCuentaService
{
    public function __construct(
        protected CreditoService $creditos,
        protected CuotaService $cuotas,
        protected PagoService $pagos,
        protected EmpresaService $empresas,
        protected GeneradorPdf $generador,
        protected EmisorAuditoria $auditoria,
        protected ExportacionService $exportaciones,
    ) {}

    public function solicitarExportacion(Credito $credito, Usuario $usuario, FormatoExportacion $formato): Exportacion
    {
        $this->cuotas->actualizarVencidas();

        return $this->exportaciones->solicitar(new FuenteEstadoCuenta((int) $usuario->empresa_id, $credito->id), $formato, $usuario);
    }

    /**
     * `saldo` (suma de todas las cuotas pendientes, con intereses futuros) se mantiene por compatibilidad; lo que el
     * cliente debe hoy es `saldo_al_dia`.
     *
     * @return array{credito: Credito, fecha_corte: string, saldo: Dinero, saldo_al_dia: array<string, mixed>|null, cuota_fija: Dinero, refinanciacion: array<string, mixed>|null, pagos: Collection, resumen_cuotas: array<string, mixed>}
     */
    public function obtener(Credito $credito): array
    {
        $credito = $this->creditos->mostrarCredito($credito);

        // La fecha real del pago de cada cuota viaja como atributo de la cuota: la pantalla y el PDF la muestran junto al vencimiento.
        $fechasPago = $this->pagos->fechasDePagoPorCuota($credito->id, $credito->cuotas);
        $credito->cuotas->each(fn ($cuota) => $cuota->setAttribute('fecha_pago', $fechasPago[$cuota->id] ?? null));

        // La fecha de corte es el día en que se genera: el estado de cuenta refleja los movimientos hasta ese momento.
        $fechaCorte = now('America/Bogota')->toDateString();

        return [
            'credito' => $credito,
            'fecha_corte' => $fechaCorte,
            'saldo' => $this->cuotas->saldoCredito($credito->id),
            'saldo_al_dia' => $this->saldoAlDia($credito, $fechaCorte),
            'cuota_fija' => $this->cuotaFija($credito),
            'refinanciacion' => $this->creditos->vinculoRefinanciacion($credito),
            'pagos' => $this->pagos->listarPorCredito($credito->id, 'asc', conCuotas: true),
            'resumen_cuotas' => $this->cuotas->resumenAlDia($credito->id, $credito->valor_prestamo),
        ];
    }

    /**
     * Lo que se debe a la fecha de corte, con la misma cotización de pago total (Ley 1555) de `GET /creditos/{id}/liquidacion`.
     * Null si el crédito no está desembolsado (pagado, refinanciado o sin desembolsar): no hay nada que cotizar.
     *
     * @return array{capital_pendiente: Dinero, interes_cuotas_vencidas: Dinero, interes_periodo: Dinero, otros_gastos: Dinero, valor_vencido: Dinero, cuotas_vencidas: int, dias_mora: int, total_pago_hoy: Dinero}|null
     */
    public function saldoAlDia(Credito $credito, string $fechaCorte): ?array
    {
        if ($credito->estado !== EstadoCredito::Desembolsado) {
            return null;
        }

        try {
            $liquidacion = $this->pagos->calcularLiquidacion($credito, $fechaCorte);
        } catch (ValidationException) {
            // Un pago registrado con fecha futura deja el corte antes del último pago: se cotiza a la fecha de ese pago.
            $liquidacion = $this->pagos->calcularLiquidacion($credito, $this->pagos->fechaMinimaLiquidacion($credito));
        }

        $mora = $this->cuotas->resumenMora($credito->id);

        return [
            'capital_pendiente' => $liquidacion['capital_pendiente'],
            'interes_cuotas_vencidas' => $liquidacion['interes_cuotas_vencidas'],
            'interes_periodo' => $liquidacion['interes_periodo'],
            'otros_gastos' => $liquidacion['otros_gastos'],
            'valor_vencido' => $mora['monto_vencido'],
            'cuotas_vencidas' => $mora['cuotas_vencidas'],
            'dias_mora' => $mora['dias'],
            'total_pago_hoy' => $liquidacion['total'],
        ];
    }

    /** La cuota real del plan: `creditos.valor_cuota` no coincide con el plan en los créditos migrados. */
    private function cuotaFija(Credito $credito): Dinero
    {
        return $credito->cuotas->first()?->valor_total_cuota ?? $credito->valor_cuota_total;
    }

    public function generarPdf(Credito $credito): PdfGenerado
    {
        $estado = $this->obtener($credito);

        $documento = new EstadoCuentaPdf(
            $estado['credito'],
            $estado['saldo_al_dia'],
            $estado['cuota_fija'],
            $estado['resumen_cuotas']['saldo_capital_pendiente'],
            $estado['refinanciacion'],
            $estado['pagos'],
            $estado['resumen_cuotas']['saldo_capital_teorico_por_cuota'],
            CarbonImmutable::parse($estado['fecha_corte'], 'America/Bogota'),
        );

        $pdf = new PdfGenerado($this->generador->generar($documento, $this->empresas->obtenerPropia()), $documento->nombreArchivo());

        $this->auditoria->registrar(
            AccionAuditoria::Exportar,
            AuditoriaConstants::MODULO_CREDITOS,
            "Estado de cuenta del crédito #{$credito->id} descargado en PDF",
            'credito',
            $credito->id,
        );

        return $pdf;
    }
}
