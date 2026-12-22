<?php

namespace Tests\Feature\Creditos;

use App\Core\Dinero\Dinero;
use App\Creditos\Enums\EstadoCredito;
use App\Creditos\Enums\EstadoCuota;
use App\Creditos\Models\Credito;
use App\Pagos\Enums\FormaPago;
use App\Pagos\Models\Pago;
use App\Pagos\Models\PagoDetalle;
use App\Pagos\Models\ReversaPago;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\CreatesCreditFixtures;
use Tests\Concerns\LeeFlujosPdf;
use Tests\TestCase;

/** Reproduce el crédito #67 (CR-263) de producción: el estado de cuenta debe mostrar lo que se debe hoy, no la suma de cuotas. */
class EstadoCuentaSaldoAlDiaTest extends TestCase
{
    use ActsAsAdmin;
    use CreatesCreditFixtures;
    use LeeFlujosPdf;
    use RefreshDatabase;

    /** Capital e interés de las cuotas 1 a 5 tal como están en el plan de producción; el resto se genera. */
    private const PLAN_REAL = [
        1 => ['38061.80', '522433.20'],
        2 => ['41014.37', '519480.63'],
        3 => ['44195.99', '516299.01'],
        4 => ['47624.40', '512870.60'],
        5 => ['51318.78', '509176.22'],
    ];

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
     * Préstamo de 6.734.723,00 al 7,76% mensual en 36 cuotas de 560.495,00, desembolsado el 16/07/2026, con las cuotas
     * 1 a 4 pagadas completas (un pago por cuota) y la 5 vencida el 16/12/2026. `creditos.valor_cuota` quedó migrado
     * con 560.652,80, distinto del plan.
     */
    private function credito67(): Credito
    {
        $this->actingAsAdmin();
        $cliente = $this->crearCliente(['nombre' => 'Norberto Valencia Mejia']);
        $credito = $this->crearCredito($cliente, [
            'valor_prestamo' => '6734723.00',
            'tasa_interes' => 7.76,
            'plazo' => 36,
            'valor_cuota' => '560652.80',
            'valor_total' => '20177820.00',
            'fecha_desembolso' => '2026-07-16',
        ]);

        $cuota = Dinero::desdePesos('560495.00');
        $saldo = $credito->valor_prestamo;

        for ($numero = 1; $numero <= 36; $numero++) {
            if (isset(self::PLAN_REAL[$numero])) {
                [$capital, $interes] = array_map(Dinero::desdePesos(...), self::PLAN_REAL[$numero]);
            } else {
                $interes = $saldo->multiplicarPorTasa(0.0776);
                $capital = $cuota->restar($interes)->menorEntre($saldo);
            }
            $saldo = $saldo->restar($capital)->noNegativo();
            $pagada = $numero <= 4;

            $fila = $this->crearCuota($credito, [
                'numero_cuota' => $numero,
                'fecha_vencimiento' => Carbon::parse('2026-07-16')->addMonthsNoOverflow($numero)->toDateString(),
                'valor' => $cuota,
                'valor_capital' => $capital,
                'valor_interes' => $cuota->restar($capital),
                'saldo_capital' => $saldo,
                'valor_pagado' => $pagada ? $cuota : Dinero::cero(),
                'estado' => $pagada ? EstadoCuota::Pagada : EstadoCuota::Pendiente,
            ]);

            if ($pagada) {
                $pago = Pago::create([
                    'credito_id' => $credito->id, 'cliente_id' => $cliente->id, 'valor_pago' => $cuota,
                    'valor_capital' => $capital, 'valor_interes' => $cuota->restar($capital), 'valor_otros_gastos' => 0,
                    'fecha_pago' => $fila->fecha_vencimiento->toDateString(), 'forma_pago' => FormaPago::Transferencia,
                ]);
                PagoDetalle::create(['pago_id' => $pago->id, 'cuota_id' => $fila->id, 'valor_aplicado' => $cuota]);
            }
        }

        return $credito;
    }

    /**
     * Texto dibujado en el PDF del estado de cuenta, un fragmento tras otro separados por espacio: las etiquetas largas
     * de los totales se parten en dos líneas. Los paréntesis llegan escapados en el flujo.
     */
    private function textoPdf(Credito $credito): string
    {
        $pdf = $this->get("/api/v1/creditos/{$credito->id}/estado-cuenta/pdf")->assertOk()->getContent();
        preg_match_all('/\[\((.*?)\)\] TJ/', $this->flujosDescomprimidos($pdf), $fragmentos);

        return str_replace(['\\(', '\\)'], ['(', ')'], implode(' ', $fragmentos[1]));
    }

    public function test_el_estado_de_cuenta_trae_el_saldo_al_dia_del_credito_67(): void
    {
        $credito = $this->credito67();

        $respuesta = $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk();

        $respuesta->assertJsonPath('fecha_corte', '2026-12-22');
        $respuesta->assertJsonPath('saldo_al_dia.capital_pendiente', '6563826.44');
        $respuesta->assertJsonPath('saldo_al_dia.valor_vencido', '560495.00');
        $respuesta->assertJsonPath('saldo_al_dia.cuotas_vencidas', 1);
        $respuesta->assertJsonPath('saldo_al_dia.dias_mora', 6);
        $respuesta->assertJsonPath('saldo_al_dia.interes_cuotas_vencidas', '509176.22');
        $respuesta->assertJsonPath('saldo_al_dia.interes_periodo', '101870.59');
        $respuesta->assertJsonPath('saldo_al_dia.otros_gastos', '0.00');
        $respuesta->assertJsonPath('saldo_al_dia.total_pago_hoy', '7174873.25');
    }

    public function test_conserva_el_saldo_de_todas_las_cuotas_por_compatibilidad_y_trae_la_cuota_real_del_plan(): void
    {
        $credito = $this->credito67();

        $respuesta = $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk();

        $respuesta->assertJsonPath('saldo', '17935840.00');
        $respuesta->assertJsonPath('cuota_fija', '560495.00');
        $respuesta->assertJsonPath('credito.valor_cuota', '560652.80');
    }

    public function test_el_saldo_al_dia_coincide_con_la_cotizacion_de_pago_total(): void
    {
        $credito = $this->credito67();

        $liquidacion = $this->getJson("/api/v1/creditos/{$credito->id}/liquidacion")->assertOk();
        $estado = $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk();

        $this->assertSame($liquidacion->json('total'), $estado->json('saldo_al_dia.total_pago_hoy'));
        $this->assertSame($liquidacion->json('capital_pendiente'), $estado->json('saldo_al_dia.capital_pendiente'));
    }

    public function test_capital_mas_intereses_mas_otros_gastos_da_el_valor_para_pago_total(): void
    {
        $credito = $this->credito67();

        $saldo = $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk()->json('saldo_al_dia');

        $suma = Dinero::sumarVarios(...array_map(Dinero::desdePesos(...), [
            $saldo['capital_pendiente'], $saldo['interes_cuotas_vencidas'], $saldo['interes_periodo'], $saldo['otros_gastos'],
        ]));
        $this->assertSame($saldo['total_pago_hoy'], $suma->aDecimalString());
    }

    public function test_el_valor_vencido_no_esta_entre_las_lineas_que_suman_el_pago_total(): void
    {
        $credito = $this->credito67();

        $texto = $this->textoPdf($credito);
        $inicio = strpos($texto, 'Saldo de capital a la fecha');
        $bloque = substr($texto, $inicio, strpos($texto, 'Valor para pago total hoy') - $inicio);

        $this->assertStringNotContainsString('Valor vencido', $bloque);
        // 6.563.826,44 + 611.046,81 = 7.174.873,25: las líneas del bloque suman el total.
        $this->assertStringContainsString('6,563,826.44', $bloque);
        $this->assertStringContainsString('611,046.81', $bloque);
    }

    public function test_los_otros_gastos_causados_suman_al_pago_total_y_se_muestran(): void
    {
        $this->actingAsAdmin();
        $credito = $this->crearCredito($this->crearCliente(), ['fecha_desembolso' => '2026-10-01']);
        $this->crearCuota($credito, ['numero_cuota' => 1, 'fecha_vencimiento' => '2026-11-01', 'valor' => 300, 'valor_otros_gastos' => 50]);
        $this->crearCuota($credito, ['numero_cuota' => 2, 'fecha_vencimiento' => '2027-01-01', 'valor' => 300]);
        $this->crearCuota($credito, ['numero_cuota' => 3, 'fecha_vencimiento' => '2027-02-01', 'valor' => 300]);

        $saldo = $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk()->json('saldo_al_dia');

        $this->assertSame('900.00', $saldo['capital_pendiente']);
        $this->assertSame('50.00', $saldo['otros_gastos']);
        $this->assertSame('950.00', $saldo['total_pago_hoy']);

        $texto = $this->textoPdf($credito);
        $this->assertStringContainsString('Otros gastos causados no pagados', $texto);
        $this->assertStringContainsString('950.00', $texto);
    }

    public function test_el_pdf_muestra_lo_que_se_debe_hoy_y_no_la_suma_de_cuotas(): void
    {
        $credito = $this->credito67();

        $texto = $this->textoPdf($credito);

        foreach ([
            'Saldo de capital a la fecha', '6,563,826.44',
            "Valor vencido: 560,495.00 (1 cuota, 6 d\xEDas), incluido en el valor para pago total",
            'Intereses causados no pagados', '611,046.81',
            'Valor para pago total hoy', '7,174,873.25',
            'Valor de la cuota', '560,495.00',
            '22/12/2026',
        ] as $esperado) {
            $this->assertStringContainsString($esperado, $texto, "No aparece «{$esperado}» en el PDF.");
        }

        foreach (['Saldo pendiente', '17,935,840', '17.935.840', '560,652.80', 'Cuota fija'] as $ausente) {
            $this->assertStringNotContainsString($ausente, $texto, "No debería aparecer «{$ausente}» en el PDF.");
        }
    }

    public function test_el_pdf_dice_que_cuota_cubrio_cada_pago(): void
    {
        $credito = $this->credito67();
        $pago = Pago::create([
            'credito_id' => $credito->id, 'cliente_id' => $credito->cliente_id, 'valor_pago' => '1120990.00',
            'fecha_pago' => '2026-12-20', 'forma_pago' => FormaPago::Efectivo, 'observacion' => 'Abono doble',
        ]);
        foreach ([5, 6] as $numero) {
            PagoDetalle::create(['pago_id' => $pago->id, 'cuota_id' => $credito->cuotas()->where('numero_cuota', $numero)->value('id'), 'valor_aplicado' => '560495.00']);
        }

        $texto = $this->textoPdf($credito);

        $this->assertStringContainsString('Cuota(s)', $texto);
        $this->assertStringContainsString('5-6', $texto);
    }

    public function test_un_pago_reversado_va_en_su_propia_tabla_y_no_suma_al_total_pagado(): void
    {
        $credito = $this->credito67();
        $pago = Pago::create([
            'credito_id' => $credito->id, 'cliente_id' => $credito->cliente_id, 'valor_pago' => '7327068.48',
            'fecha_pago' => '2026-12-18', 'forma_pago' => FormaPago::Transferencia, 'observacion' => 'Pago de prueba',
        ]);
        ReversaPago::create(['pago_id' => $pago->id, 'fecha' => '2026-12-19', 'valor' => '7327068.48', 'motivo' => 'Consignacion duplicada']);

        $texto = $this->textoPdf($credito);

        $this->assertStringContainsString('Pagos reversados (no suman al total)', $texto);
        $this->assertStringContainsString('Consignacion duplicada', $texto);
        $this->assertStringContainsString('19/12/2026', $texto);
        $this->assertStringNotContainsString('Pago de prueba', $texto, 'El pago reversado no va en el detalle de pagos.');
        // Total pagado: solo las 4 cuotas vigentes (4 x 560.495,00).
        $this->assertStringContainsString('2,241,980.00', $texto);
        $this->assertStringNotContainsString('9,569,048.48', $texto);
    }

    public function test_sin_pagos_reversados_no_muestra_esa_tabla(): void
    {
        $credito = $this->credito67();

        $texto = $this->textoPdf($credito);

        $this->assertStringNotContainsString('Pagos reversados', $texto);
    }

    public function test_un_credito_pagado_o_refinanciado_genera_el_pdf_sin_bloque_de_pago_total(): void
    {
        foreach ([EstadoCredito::Pagado, EstadoCredito::Refinanciado] as $estado) {
            $credito = $this->credito67();
            $credito->update(['estado' => $estado]);

            $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk()->assertJsonPath('saldo_al_dia', null);

            $texto = $this->textoPdf($credito);

            $this->assertStringContainsString('Saldo de capital a la fecha', $texto, $estado->value);
            $this->assertStringContainsString('6,563,826.44', $texto, $estado->value);
            $this->assertStringNotContainsString('Valor para pago total hoy', $texto, $estado->value);
            $this->assertStringNotContainsString('Saldo pendiente', $texto, $estado->value);
        }
    }

    public function test_un_pago_con_fecha_futura_no_rompe_el_estado_de_cuenta(): void
    {
        $credito = $this->credito67();
        Pago::create([
            'credito_id' => $credito->id, 'cliente_id' => $credito->cliente_id, 'valor_pago' => '1000.00',
            'fecha_pago' => '2026-12-28', 'forma_pago' => FormaPago::Efectivo,
        ]);

        $respuesta = $this->getJson("/api/v1/creditos/{$credito->id}/estado-cuenta")->assertOk();

        $this->assertNotNull($respuesta->json('saldo_al_dia.total_pago_hoy'));
        $this->get("/api/v1/creditos/{$credito->id}/estado-cuenta/pdf")->assertOk();
    }

    public function test_un_credito_de_otra_empresa_no_expone_su_saldo_al_dia(): void
    {
        $ajeno = $this->credito67();

        $this->actingAsAdmin();

        $this->getJson("/api/v1/creditos/{$ajeno->id}/estado-cuenta")->assertStatus(404);
    }
}
