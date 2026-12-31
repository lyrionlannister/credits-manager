<?php

namespace Tests\Feature\Contabilidad;

use App\Clientes\Models\Cliente;
use App\Contabilidad\Enums\EventoContable;
use App\Contabilidad\Exportaciones\FuenteInteresTercero;
use App\Contabilidad\Models\Comprobante;
use App\Contabilidad\Models\PlanCuenta;
use App\Contabilidad\Services\ComprobanteService;
use App\Creditos\Enums\EstadoCredito;
use App\Creditos\Enums\EstadoCuota;
use App\Creditos\Models\Credito;
use App\Exportacion\Constants\ExportacionConstants;
use App\Exportacion\Jobs\ProcesarExportacionJob;
use App\Facturacion\Enums\EstadoDocumentoFacturacion;
use App\Facturacion\Enums\TipoConceptoFacturacion;
use App\Facturacion\Enums\TipoDocumentoFacturacion;
use App\Pagos\Enums\FormaPago;
use App\Pagos\Models\Pago;
use App\Pagos\Services\PagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\CreatesContabilidadFixtures;
use Tests\Concerns\CreatesCreditFixtures;
use Tests\TestCase;

/** Informe de intereses por tercero: cuenta 41, facturado, generado por el plan y recaudado, mes a mes. */
class InteresTerceroTest extends TestCase
{
    use ActsAsAdmin;
    use CreatesContabilidadFixtures;
    use CreatesCreditFixtures;
    use RefreshDatabase;

    private const BASE = '/api/v1/contabilidad/intereses-terceros';

    private PlanCuenta $cxc;

    private PlanCuenta $ingreso;

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->actingAsAdmin();
        $this->cxc = $this->crearCuenta(['codigo' => '138005', 'nombre' => 'Intereses por cobrar']);
        $this->ingreso = $this->crearCuenta(['codigo' => '411005', 'nombre' => 'Intereses corrientes', 'naturaleza' => 'credito', 'tipo' => 'ingreso']);
        $this->cliente = $this->crearCliente(['nombre' => 'Ana Deudora']);
    }

    private function asiento(string $fecha, int $valor, ?int $terceroId, ?PlanCuenta $ingreso = null): Comprobante
    {
        return app(ComprobanteService::class)->crearComprobante($this->crearTipoComprobante()->id, $fecha, [
            ['cuenta_id' => $this->cxc->id, 'debito' => $valor, 'credito' => 0],
            ['cuenta_id' => ($ingreso ?? $this->ingreso)->id, 'debito' => 0, 'credito' => $valor],
        ], 'Interés', 'facturacion', null, null, $terceroId);
    }

    private function documento(TipoDocumentoFacturacion $tipo, string $fecha, array $lineas, EstadoDocumentoFacturacion $estado = EstadoDocumentoFacturacion::Emitido): void
    {
        static $numero = 0;
        $numero++;
        $empresaId = $this->cliente->empresa_id;
        $emitido = $estado === EstadoDocumentoFacturacion::Emitido;

        DB::statement('PRAGMA ignore_check_constraints = ON');
        $id = DB::table('documentos_facturacion')->insertGetId([
            'empresa_id' => $empresaId, 'tipo' => $tipo->value, 'estado' => $estado->value, 'fecha' => $fecha, 'cliente_id' => $this->cliente->id, 'credito_id' => $this->crearCredito($this->cliente)->id,
            'consecutivo' => $emitido ? $numero : null, 'numero' => $emitido ? "D-{$numero}" : null,
        ]);

        foreach ($lineas as $orden => [$concepto, $pesos]) {
            DB::table('lineas_documento_facturacion')->insert([
                'empresa_id' => $empresaId, 'documento_id' => $id, 'orden' => $orden + 1, 'concepto' => 'Línea', 'descripcion' => 'Línea',
                'tipo_concepto' => $concepto?->value, 'valor' => $pesos * 100,
            ]);
        }
        DB::statement('PRAGMA ignore_check_constraints = OFF');
    }

    /** @return array<string, mixed> */
    private function filaDe(string $nombre, string $consulta = '?anio=2026'): array
    {
        $fila = collect($this->getJson(self::BASE.$consulta)->assertOk()->json('terceros'))->firstWhere('tercero.nombre', $nombre);
        $this->assertNotNull($fila, "{$nombre} no aparece en el informe.");

        return $fila;
    }

    private function creditoConPlan(array $overrides = []): Credito
    {
        $credito = $this->crearCredito($this->cliente, ['fecha_desembolso' => '2026-01-10', ...$overrides]);

        foreach (['2026-02-10', '2026-03-10', '2026-07-10'] as $indice => $vence) {
            $this->crearCuota($credito, ['numero_cuota' => $indice + 1, 'fecha_vencimiento' => $vence, 'valor_interes' => 50, 'valor_capital' => 250]);
        }

        return $credito;
    }

    public function test_exige_permiso_y_anio(): void
    {
        $this->getJson(self::BASE)->assertStatus(422)->assertJsonValidationErrors('anio');
        $this->actingAsAsesor($this->crearEmpresaDePrueba());
        $this->getJson(self::BASE.'?anio=2026')->assertStatus(403);
    }

    public function test_reparte_el_ingreso_por_tercero_mes_y_cuenta_solo_del_anio(): void
    {
        $mora = $this->crearCuenta(['codigo' => '411010', 'nombre' => 'Mora', 'naturaleza' => 'credito', 'tipo' => 'ingreso']);
        $otra = $this->crearCuenta(['codigo' => '421005', 'nombre' => 'Otros', 'naturaleza' => 'credito', 'tipo' => 'ingreso']);
        $tercero = $this->cliente->tercero_id;
        $this->asiento('2025-12-31', 999, $tercero);
        $this->asiento('2026-01-31', 100, $tercero);
        $this->asiento('2026-03-01', 40, $tercero, $mora);
        $this->asiento('2026-03-02', 77, $tercero, $otra);

        $fila = $this->filaDe('Ana Deudora');
        $this->assertSame('100.00', $fila['contabilidad']['meses'][0]);
        $this->assertSame('40.00', $fila['contabilidad']['meses'][2]);
        $this->assertSame('140.00', $fila['contabilidad']['total']);
        $this->assertSame(['411005', '411010'], array_column($fila['cuentas'], 'codigo'));

        $this->assertSame('40.00', $this->filaDe('Ana Deudora', "?anio=2026&cuenta_id={$mora->id}")['contabilidad']['total']);
        $this->getJson(self::BASE."?anio=2026&cuenta_id={$otra->id}")->assertStatus(422);
    }

    public function test_un_comprobante_reversado_queda_en_cero_y_lo_que_no_tiene_tercero_se_muestra_aparte(): void
    {
        $comprobante = $this->asiento('2026-06-01', 100, $this->cliente->tercero_id);
        app(ComprobanteService::class)->reversarComprobante($comprobante->fresh(), 'Error');
        $this->asiento('2026-02-01', 30, null);

        $respuesta = $this->getJson(self::BASE.'?anio=2026')->assertOk();
        $this->assertSame('0.00', $this->filaDe('Ana Deudora')['contabilidad']['total']);
        $this->assertNull($respuesta->json('terceros.1.tercero'));
        $this->assertSame('30.00', $respuesta->json('terceros.1.contabilidad.total'));
        $this->assertSame('30.00', $respuesta->json('totales.contabilidad.total'));
    }

    public function test_el_devengo_se_reparte_por_tercero_aunque_acredite_en_una_sola_linea_y_su_reverso_lo_deja_en_cero(): void
    {
        $this->crearRegla(EventoContable::DevengoInteres, $this->cxc, $this->ingreso);
        $otro = $this->crearCliente(['nombre' => 'Beto Deudor']);
        $this->crearCuota($this->crearCredito($this->cliente), ['fecha_vencimiento' => '2026-06-05', 'valor_interes' => 50]);
        $this->crearCuota($this->crearCredito($otro), ['fecha_vencimiento' => '2026-06-06', 'valor_interes' => 20]);
        $this->artisan('contabilidad:devengar-intereses')->assertSuccessful();

        $this->assertSame('50.00', $this->filaDe('Ana Deudora')['contabilidad']['meses'][5]);
        $this->assertSame('20.00', $this->filaDe('Beto Deudor')['contabilidad']['total']);
        $this->assertSame('0.00', $this->filaDe('Ana Deudora')['diferencia_generado']['total']);
        $respuesta = $this->getJson(self::BASE.'?anio=2026');
        $this->assertCount(2, $respuesta->json('terceros'));
        $this->assertSame('70.00', $respuesta->json('totales.contabilidad.total'));

        app(ComprobanteService::class)->reversarComprobante(Comprobante::where('modulo_origen', 'devengo_interes')->firstOrFail(), 'Error');
        $this->assertSame('0.00', $this->filaDe('Ana Deudora')['contabilidad']['total']);
    }

    public function test_facturado_suma_intereses_resta_notas_credito_e_ignora_capital_y_borradores(): void
    {
        $this->documento(TipoDocumentoFacturacion::Factura, '2026-04-05', [[TipoConceptoFacturacion::InteresCorriente, 80], [TipoConceptoFacturacion::InteresMora, 5], [TipoConceptoFacturacion::Capital, 500], [TipoConceptoFacturacion::OtrosGastos, 9]]);
        $this->documento(TipoDocumentoFacturacion::NotaCredito, '2026-05-05', [[TipoConceptoFacturacion::InteresCorriente, 30]]);
        $this->documento(TipoDocumentoFacturacion::Factura, '2026-04-06', [[TipoConceptoFacturacion::InteresCorriente, 70]], EstadoDocumentoFacturacion::Borrador);

        $fila = $this->filaDe('Ana Deudora');
        $this->assertSame('85.00', $fila['facturado']['meses'][3]);
        $this->assertSame('-30.00', $fila['facturado']['meses'][4]);
        $this->assertSame('55.00', $fila['facturado']['total']);
        $this->assertSame('-55.00', $fila['diferencia_facturado']['total']);
    }

    public function test_trae_el_credito_con_sus_fechas_su_monto_y_el_interes_ya_vencido(): void
    {
        $credito = $this->creditoConPlan();

        $fila = $this->filaDe('Ana Deudora');
        $this->assertSame('100.00', $fila['generado']['total']);
        $this->assertCount(1, $fila['creditos']);
        $this->assertSame($credito->id, $fila['creditos'][0]['id']);
        $this->assertSame('2026-06-15', $fila['creditos'][0]['fecha_creacion']);
        $this->assertSame('2026-01-10', $fila['creditos'][0]['fecha_desembolso']);
        $this->assertSame('900.00', $fila['creditos'][0]['valor_prestamo']);
        $this->assertSame('50.00', $fila['creditos'][0]['generado']['meses'][1]);
    }

    public function test_un_credito_cancelado_o_solo_aprobado_no_genera_interes(): void
    {
        $this->creditoConPlan(['estado' => EstadoCredito::Cancelado]);
        $this->creditoConPlan(['estado' => EstadoCredito::Aprobado]);

        $this->getJson(self::BASE.'?anio=2026')->assertOk()->assertJsonPath('terceros', []);
    }

    public function test_un_credito_liquidado_o_refinanciado_no_genera_interes_despues_de_cerrarse(): void
    {
        $liquidado = $this->creditoConPlan(['estado' => EstadoCredito::Pagado]);
        $liquidado->cuotas()->update(['estado' => EstadoCuota::Pagada]);
        Pago::create(['credito_id' => $liquidado->id, 'cliente_id' => $this->cliente->id, 'valor_pago' => 860, 'valor_capital' => 800, 'valor_interes' => 60, 'fecha_pago' => '2026-02-20', 'forma_pago' => FormaPago::cases()[0]]);
        $refinanciado = $this->creditoConPlan(['estado' => EstadoCredito::Refinanciado]);
        $this->crearCredito($this->cliente, ['credito_origen_id' => $refinanciado->id, 'fecha_desembolso' => '2026-03-01']);
        // Saldado en la importación, sin pagos que marquen el cierre: cuenta su plan vencido.
        $importado = $this->creditoConPlan(['estado' => EstadoCredito::Pagado]);

        $creditos = collect($this->filaDe('Ana Deudora')['creditos'])->keyBy('id');
        $this->assertSame('50.00', $creditos[$liquidado->id]['generado']['total']);
        $this->assertSame('60.00', $creditos[$liquidado->id]['recaudado']['meses'][1]);
        $this->assertSame('50.00', $creditos[$refinanciado->id]['generado']['total']);
        $this->assertSame('100.00', $creditos[$importado->id]['generado']['total']);
    }

    public function test_un_pago_reversado_no_cuenta_como_recaudado(): void
    {
        $this->crearReglasDeCreditoYPago();
        $credito = $this->creditoConPlan();
        $servicio = app(PagoService::class);
        $pago = $servicio->registrarPago($credito, $credito->cuotas->first()->valor, FormaPago::cases()[0], null, auth()->id(), '2026-02-10')['pago'];
        $this->assertSame('50.00', $this->filaDe('Ana Deudora')['recaudado']['meses'][1]);

        $servicio->reversar($pago, 'Error', auth()->id());
        $this->assertSame('0.00', $this->filaDe('Ana Deudora')['recaudado']['total']);
    }

    public function test_no_mezcla_empresas(): void
    {
        $this->asiento('2026-01-31', 100, $this->cliente->tercero_id);
        $this->creditoConPlan();
        $this->actingAsAdmin($this->crearEmpresaDePrueba());

        $this->getJson(self::BASE.'?anio=2026')->assertOk()->assertJsonPath('terceros', [])->assertJsonPath('cuentas', []);
    }

    public function test_exporta_una_fila_por_fuente_y_sobrevive_a_la_cola(): void
    {
        Storage::fake(ExportacionConstants::DISCO);
        $this->asiento('2026-02-28', 100, $this->cliente->tercero_id);
        $this->creditoConPlan();
        $empresaId = $this->cliente->empresa_id;
        $fuente = unserialize(serialize(new FuenteInteresTercero($empresaId, 2026, null)));

        $this->salirDeSesion();
        $filas = collect($fuente->filas());
        $this->assertSame($fuente->totalFilas(), $filas->count());
        $this->assertSame(
            ['Contabilidad', 'Facturado', 'Generado (plan de cuotas)', 'Recaudado (pagos)', 'Diferencia: contabilidad − facturado', 'Diferencia: contabilidad − generado'],
            $filas->pluck('fuente')->all(),
        );
        $this->assertSame('2026-01-10', $filas[2]['fecha_desembolso']);
        $this->assertSame('900.00', $filas[2]['valor_prestamo']->aDecimalString());
        $this->assertEmpty($filas->flatMap(fn (array $fila) => array_keys($fila))->diff(collect($fuente->columnas())->pluck('clave')));
    }

    public function test_solicita_la_exportacion_en_segundo_plano(): void
    {
        Storage::fake(ExportacionConstants::DISCO);
        Queue::fake();

        $this->postJson(self::BASE.'/exportar', ['anio' => 2026, 'formato' => 'xlsx'])->assertStatus(202);
        Queue::assertPushed(ProcesarExportacionJob::class);
    }
}
