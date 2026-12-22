<?php

namespace Tests\Feature\Creditos;

use App\Creditos\Enums\EstadoCredito;
use App\Creditos\Enums\EstadoCuota;
use App\Creditos\Models\Credito;
use App\Exportacion\Constants\ExportacionConstants;
use App\Exportacion\Jobs\ProcesarExportacionJob;
use App\Exportacion\Models\Exportacion;
use App\Exportacion\Services\ExportacionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\CreatesCreditFixtures;
use Tests\Concerns\LeeFlujosPdf;
use Tests\TestCase;

/**
 * Cuota vigente = valor completo (con otros gastos) de la primera cuota pendiente o vencida del plan; si no queda
 * ninguna, la última; sin plan, la cabecera. Los casos reproducen créditos de producción donde la cabecera
 * (`creditos.valor_cuota`) no coincide con el plan.
 */
class CuotaVigenteTest extends TestCase
{
    use ActsAsAdmin;
    use CreatesCreditFixtures;
    use LeeFlujosPdf;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-22 10:00:00', 'America/Bogota'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Crea las cuotas del plan con vencimientos mensuales desde enero de 2026; las pagadas quedan saldadas y las
     * demás con el estado dado.
     *
     * @param  list<array{0: string, 1: EstadoCuota, 2?: string}>  $plan  [valor, estado, valor_pagado]
     */
    private function conPlan(Credito $credito, array $plan): Credito
    {
        foreach ($plan as $indice => $cuota) {
            [$valor, $estado] = $cuota;
            $this->crearCuota($credito, [
                'numero_cuota' => $indice + 1,
                'fecha_vencimiento' => Carbon::parse('2026-01-10')->addMonthsNoOverflow($indice)->toDateString(),
                'valor' => $valor,
                'valor_capital' => $valor,
                'valor_pagado' => $cuota[2] ?? ($estado === EstadoCuota::Pagada ? $valor : '0'),
                'estado' => $estado,
            ]);
        }

        return $credito;
    }

    /** @return list<array{0: string, 1: EstadoCuota}> */
    private function repetir(int $veces, string $valor, EstadoCuota $estado): array
    {
        return array_fill(0, $veces, [$valor, $estado]);
    }

    /** #67: migrado con la cuota calculada (560.652,80) mientras el plan, redondeado a pesos, cobra 560.495,00. */
    private function credito67(): Credito
    {
        $credito = $this->crearCredito($this->crearCliente(['nombre' => 'Caso 67']), ['plazo' => 36, 'valor_cuota' => '560652.80']);

        return $this->conPlan($credito, [
            ...$this->repetir(4, '560495.00', EstadoCuota::Pagada),
            ...$this->repetir(32, '560495.00', EstadoCuota::Pendiente),
        ]);
    }

    /** #131: reprogramado; la cuota 1 (1.000.000) ya se pagó y lo que se cobra hoy es 76.541,74. */
    private function credito131(): Credito
    {
        $credito = $this->crearCredito($this->crearCliente(['nombre' => 'Caso 131']), ['plazo' => 12, 'valor_cuota' => '104246.27']);

        return $this->conPlan($credito, [
            ['1000000.00', EstadoCuota::Pagada],
            ...$this->repetir(10, '76541.74', EstadoCuota::Pendiente),
            ['76541.73', EstadoCuota::Pendiente],
        ]);
    }

    /** #40: solo intereses, con la cuota final grande vencida y abonada en parte. */
    private function credito40(): Credito
    {
        $credito = $this->crearCredito($this->crearCliente(['nombre' => 'Caso 40']), ['plazo' => 4, 'valor_cuota' => '1018909.51']);

        return $this->conPlan($credito, [
            ...$this->repetir(3, '202273.00', EstadoCuota::Pagada),
            ['3758273.00', EstadoCuota::Vencida, '3353727.00'],
        ]);
    }

    private function creditoPagado(): Credito
    {
        $credito = $this->crearCredito($this->crearCliente(['nombre' => 'Caso pagado']), ['estado' => EstadoCredito::Pagado, 'valor_cuota' => '999.00']);

        return $this->conPlan($credito, [
            ['100000.00', EstadoCuota::Pagada],
            ['100000.00', EstadoCuota::Pagada],
            ['150000.00', EstadoCuota::Pagada],
        ]);
    }

    private function creditoSinPlan(): Credito
    {
        return $this->crearCredito($this->crearCliente(['nombre' => 'Caso sin plan']), ['estado' => EstadoCredito::Solicitado, 'valor_cuota' => '200000.00']);
    }

    private function creditoConAbonoParcial(): Credito
    {
        $credito = $this->crearCredito($this->crearCliente(['nombre' => 'Caso abono parcial']), ['plazo' => 4, 'valor_cuota' => '1.00']);

        return $this->conPlan($credito, [
            ['300000.00', EstadoCuota::Pagada],
            ['300000.00', EstadoCuota::Pagada],
            ['300000.00', EstadoCuota::Vencida, '100000.00'],
            ['300000.00', EstadoCuota::Pendiente],
        ]);
    }

    /** @return array<string, array{0: Credito, 1: string}> */
    private function casos(): array
    {
        return [
            '#67 migrado con redondeo' => [$this->credito67(), '560495.00'],
            '#131 reprogramado' => [$this->credito131(), '76541.74'],
            '#40 solo intereses' => [$this->credito40(), '3758273.00'],
            'pagado' => [$this->creditoPagado(), '150000.00'],
            'sin plan' => [$this->creditoSinPlan(), '200000.00'],
            'vencida con abono parcial' => [$this->creditoConAbonoParcial(), '300000.00'],
        ];
    }

    public function test_el_listado_de_creditos_trae_la_cuota_vigente_del_plan(): void
    {
        $this->actingAsAdmin();
        $casos = $this->casos();

        $filas = collect($this->getJson('/api/v1/creditos?per_page=50')->assertOk()->json('data'))->keyBy('id');

        foreach ($casos as $nombre => [$credito, $esperada]) {
            $this->assertSame($esperada, $filas[$credito->id]['cuota_vigente'], $nombre);
        }
    }

    public function test_el_detalle_del_credito_trae_la_cuota_vigente_del_plan(): void
    {
        $this->actingAsAdmin();

        foreach ($this->casos() as $nombre => [$credito, $esperada]) {
            $this->assertSame($esperada, $this->getJson("/api/v1/creditos/{$credito->id}")->assertOk()->json('credito.cuota_vigente'), $nombre);
        }
    }

    public function test_la_cabecera_no_cambia_solo_deja_de_mostrarse(): void
    {
        $this->actingAsAdmin();
        $credito = $this->credito67();

        $this->getJson("/api/v1/creditos/{$credito->id}")->assertOk()
            ->assertJsonPath('credito.valor_cuota_total', '560652.80')
            ->assertJsonPath('credito.cuota_vigente', '560495.00');
        $this->assertDatabaseHas('creditos', ['id' => $credito->id, 'valor_cuota' => 56065280]);
    }

    public function test_una_cuota_borrada_no_cuenta_como_vigente(): void
    {
        $this->actingAsAdmin();
        $credito = $this->credito131();
        $credito->cuotas()->where('numero_cuota', 2)->first()->delete();
        $credito->cuotas()->where('numero_cuota', 3)->first()->update(['valor' => '50000.00']);

        $this->getJson("/api/v1/creditos/{$credito->id}")->assertOk()->assertJsonPath('credito.cuota_vigente', '50000.00');
        $fila = collect($this->getJson('/api/v1/creditos')->assertOk()->json('data'))->firstWhere('id', $credito->id);
        $this->assertSame('50000.00', $fila['cuota_vigente']);
    }

    public function test_la_cuota_vigente_incluye_los_otros_gastos_de_la_cuota(): void
    {
        $this->actingAsAdmin();
        $credito = $this->crearCredito($this->crearCliente());
        $this->crearCuota($credito, ['numero_cuota' => 1, 'valor' => '300.00', 'valor_otros_gastos' => '25.00']);

        $this->getJson("/api/v1/creditos/{$credito->id}")->assertOk()->assertJsonPath('credito.cuota_vigente', '325.00');
        $this->assertSame('325.00', $this->getJson('/api/v1/creditos')->json('data.0.cuota_vigente'));
    }

    public function test_el_listado_no_hace_una_consulta_por_credito(): void
    {
        $this->actingAsAdmin();
        $this->credito67();
        $this->credito131();

        // La primera llamada marca la mora de las cuotas nuevas (consultas que no dependen del listado); se mide la segunda.
        $contar = function (): int {
            $this->getJson('/api/v1/creditos?per_page=50')->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/creditos?per_page=50')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $conDos = $contar();
        $this->credito40();
        $this->creditoPagado();
        $this->creditoConAbonoParcial();
        $this->creditoSinPlan();

        $this->assertSame($conDos, $contar(), 'El número de consultas del listado crece con el número de créditos.');
    }

    public function test_el_listado_por_cliente_trae_la_cuota_vigente(): void
    {
        $this->actingAsAdmin();
        $credito = $this->credito131();
        $this->credito67();

        $this->getJson("/api/v1/creditos?cliente_id={$credito->cliente_id}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cuota_vigente', '76541.74');
    }

    public function test_el_estado_de_cuenta_de_un_plan_reprogramado_muestra_la_cuota_vigente_y_no_la_primera(): void
    {
        $this->actingAsAdmin();
        $credito = $this->credito131();

        $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk()
            ->assertJsonPath('cuota_fija', '76541.74')
            ->assertJsonPath('credito.cuota_vigente', '76541.74');

        $texto = $this->textoPdf($credito);
        $this->assertStringContainsString('Valor de la cuota', $texto);
        $this->assertStringNotContainsString('Cuota fija', $texto);
        $this->assertMatchesRegularExpression('/Valor de la\s+cuota\s+\$?\s*76,541\.74/', $texto);
    }

    public function test_el_estado_de_cuenta_del_credito_67_sigue_mostrando_la_cuota_del_plan(): void
    {
        $this->actingAsAdmin();
        $credito = $this->credito67();

        $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk()->assertJsonPath('cuota_fija', '560495.00');
        $this->assertMatchesRegularExpression('/Valor de la\s+cuota\s+\$?\s*560,495\.00/', $this->textoPdf($credito));
    }

    public function test_la_exportacion_de_creditos_usa_la_cuota_vigente(): void
    {
        Storage::fake(ExportacionConstants::DISCO);
        Queue::fake();
        $this->actingAsAdmin();
        $credito67 = $this->credito67();
        $credito131 = $this->credito131();
        $sinPlan = $this->creditoSinPlan();

        $id = $this->postJson('/api/v1/creditos/exportar', ['formato' => 'xlsx'])->assertStatus(202)->json('exportacion.id');
        Queue::pushed(ProcesarExportacionJob::class)->each(fn (ProcesarExportacionJob $job) => $job->handle(app(ExportacionService::class)));

        $filas = $this->leerDatos(Exportacion::query()->findOrFail($id));
        $this->assertSame('Valor de la cuota', $filas[0][8]);
        $cuotaPorCredito = collect(array_slice($filas, 1))->mapWithKeys(fn (array $fila) => [(int) $fila[0] => $fila[8]]);

        $this->assertEquals(560495, $cuotaPorCredito[$credito67->id]);
        $this->assertEquals(76541.74, $cuotaPorCredito[$credito131->id]);
        $this->assertEquals(200000, $cuotaPorCredito[$sinPlan->id]);
    }

    private function textoPdf(Credito $credito): string
    {
        $pdf = $this->get("/api/v1/creditos/{$credito->id}/estado-cuenta/pdf")->assertOk()->getContent();
        preg_match_all('/\[\((.*?)\)\] TJ/', $this->flujosDescomprimidos($pdf), $fragmentos);

        return str_replace(['\\(', '\\)'], ['(', ')'], implode(' ', $fragmentos[1]));
    }

    /** @return list<list<mixed>> */
    private function leerDatos(Exportacion $exportacion): array
    {
        $lector = new Reader;
        $lector->open(Storage::disk(ExportacionConstants::DISCO)->path($exportacion->fresh()->ruta_archivo));
        $filas = [];

        foreach ($lector->getSheetIterator() as $hoja) {
            if ($hoja->getName() !== 'Datos') {
                continue;
            }

            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
        }

        $lector->close();

        return $filas;
    }
}
