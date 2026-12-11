<?php

namespace Tests\Feature\Pagos;

use App\Creditos\Enums\EstadoCredito;
use App\Creditos\Enums\EstadoCuota;
use App\Creditos\Enums\TipoPago;
use App\Pagos\Enums\FormaPago;
use App\Pagos\Models\Pago;
use App\Pagos\Services\PagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\CreatesContabilidadFixtures;
use Tests\Concerns\CreatesCreditFixtures;
use Tests\TestCase;

class LiquidacionCreditoTest extends TestCase
{
    use ActsAsAdmin;
    use CreatesContabilidadFixtures;
    use CreatesCreditFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    /**
     * Reproduce el ejemplo exacto que dio el cliente: capital pendiente 1.000.000,
     * tasa mensual 2%, 15 días transcurridos desde el último pago → interés 10.000.
     */
    public function test_calcula_liquidacion_con_el_ejemplo_del_cliente(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, [
            'valor_prestamo' => 1_000_000,
            'tasa_interes' => 2,
            'tipo_pago' => TipoPago::Mensual,
            'fecha_desembolso' => now()->subDays(45)->toDateString(),
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 1,
            'fecha_vencimiento' => now()->subDays(15)->toDateString(),
            'valor' => 20000, 'valor_interes' => 20000, 'valor_capital' => 0, 'valor_pagado' => 20000,
            'estado' => EstadoCuota::Pagada,
        ]);
        $this->crearCuota($credito, ['numero_cuota' => 2, 'fecha_vencimiento' => now()->addDays(15)->toDateString(), 'valor' => 1_020_000, 'valor_interes' => 20000, 'valor_capital' => 1_000_000]);

        Pago::create([
            'credito_id' => $credito->id,
            'cliente_id' => $cliente->id,
            'valor_pago' => 20000,
            'fecha_pago' => now()->subDays(15),
            'forma_pago' => FormaPago::Efectivo,
        ]);

        $cotizacion = app(PagoService::class)->calcularLiquidacion($credito->fresh());

        $this->assertSame('1000000.00', $cotizacion['capital_pendiente']->aDecimalString());
        $this->assertEquals(15, $cotizacion['dias_transcurridos']);
        $this->assertSame('10000.00', $cotizacion['interes']->aDecimalString());
        $this->assertSame('1010000.00', $cotizacion['total']->aDecimalString());
    }

    public function test_sin_pagos_previos_cuenta_los_dias_desde_el_desembolso(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, [
            'valor_prestamo' => 900,
            'tasa_interes' => 3,
            'fecha_desembolso' => now()->subDays(10)->toDateString(),
        ]);
        $this->crearCuota($credito, ['numero_cuota' => 1, 'fecha_vencimiento' => now()->addDays(20)->toDateString()]);

        $cotizacion = app(PagoService::class)->calcularLiquidacion($credito->fresh());

        $this->assertEquals(10, $cotizacion['dias_transcurridos']);
        $this->assertEquals(now()->subDays(10)->toDateString(), $cotizacion['fecha_referencia']);
    }

    public function test_con_fecha_de_pago_cuenta_los_dias_hasta_esa_fecha_y_no_hasta_hoy(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, [
            'valor_prestamo' => 1_000_000,
            'tasa_interes' => 2,
            'tipo_pago' => TipoPago::Mensual,
            'fecha_desembolso' => now('America/Bogota')->subDays(45)->toDateString(),
        ]);
        $this->crearCuota($credito, ['numero_cuota' => 1, 'fecha_vencimiento' => now()->addDays(15)->toDateString(), 'valor' => 1_020_000, 'valor_interes' => 20000, 'valor_capital' => 1_000_000]);
        $fechaPago = now('America/Bogota')->subDays(15)->toDateString();

        $cotizacion = app(PagoService::class)->calcularLiquidacion($credito->fresh(), $fechaPago);

        $this->assertEquals(30, $cotizacion['dias_transcurridos']);
        $this->assertSame('20000.00', $cotizacion['interes']->aDecimalString());
        $this->assertSame($fechaPago, $cotizacion['fecha_pago']);
    }

    public function test_liquidar_con_fecha_de_pago_guarda_el_pago_con_esa_fecha(): void
    {
        $this->crearReglasDeCreditoYPago();
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, ['valor_prestamo' => 900, 'tasa_interes' => 0, 'fecha_desembolso' => now()->subMonths(2)->toDateString()]);
        $this->crearCuota($credito, ['numero_cuota' => 1, 'fecha_vencimiento' => now()->addMonth()->toDateString()]);
        $fechaPago = now('America/Bogota')->subDays(10)->toDateString();

        $resultado = app(PagoService::class)->liquidarCredito($credito->fresh(), FormaPago::Transferencia, null, null, $fechaPago);

        $this->assertEquals($fechaPago, $resultado['pago']->fresh()->fecha_pago->toDateString());
        $this->assertSame(EstadoCredito::Pagado, $credito->fresh()->estado);
    }

    public function test_rechaza_una_fecha_de_pago_anterior_al_ultimo_pago_vigente(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, ['fecha_desembolso' => now()->subDays(60)->toDateString()]);
        $this->crearCuota($credito, ['numero_cuota' => 1]);
        Pago::create([
            'credito_id' => $credito->id,
            'cliente_id' => $cliente->id,
            'valor_pago' => 100,
            'fecha_pago' => now()->subDays(10),
            'forma_pago' => FormaPago::Efectivo,
        ]);

        try {
            app(PagoService::class)->calcularLiquidacion($credito->fresh(), now()->subDays(20)->toDateString());
            $this->fail('Debió rechazar la fecha anterior al último pago.');
        } catch (ValidationException $excepcion) {
            $this->assertArrayHasKey('fecha_pago', $excepcion->errors());
        }
    }

    public function test_liquidar_credito_cierra_todas_las_cuotas_y_marca_el_credito_como_pagado(): void
    {
        $this->crearReglasDeCreditoYPago();
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, ['valor_prestamo' => 900, 'tasa_interes' => 0]);
        $this->crearCuota($credito, ['numero_cuota' => 1, 'fecha_vencimiento' => '2026-01-01']);
        $this->crearCuota($credito, ['numero_cuota' => 2, 'fecha_vencimiento' => '2026-02-01']);
        $this->crearCuota($credito, ['numero_cuota' => 3, 'fecha_vencimiento' => '2026-03-01']);

        $resultado = app(PagoService::class)->liquidarCredito($credito->fresh(), FormaPago::Transferencia, null, null);

        $cuotas = $credito->cuotas()->orderBy('numero_cuota')->get();
        foreach ($cuotas as $cuota) {
            $this->assertSame(EstadoCuota::Pagada, $cuota->estado);
        }

        // `saldo_capital` es el saldo corrido tras cada cuota: la última queda en cero.
        $this->assertSame(['600.00', '300.00', '0.00'], $cuotas->map(fn ($cuota) => $cuota->saldo_capital->aDecimalString())->all());

        $this->assertSame(EstadoCredito::Pagado, $credito->fresh()->estado);
        $this->assertDatabaseCount('pagos', 1);
        $this->assertSame($resultado['total']->aDecimalString(), $resultado['pago']->valor_pago->aDecimalString());
        $this->assertEquals('Liquidación anticipada del crédito', $resultado['pago']->observacion);
    }

    /**
     * Pagó tarde la cuota 1 y no pagó la 2: la cuota 2 ya venció, así que su interés se cobra completo, y del
     * periodo en curso solo los días desde su vencimiento — no desde el último pago, que ya no cubría ese interés.
     */
    public function test_cobra_completo_el_interes_de_las_cuotas_vencidas_y_por_dias_el_periodo_en_curso(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, [
            'valor_prestamo' => 1_000_000,
            'tasa_interes' => 2,
            'fecha_desembolso' => now()->subDays(70)->toDateString(),
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 1, 'fecha_vencimiento' => now()->subDays(40)->toDateString(),
            'valor' => 120_000, 'valor_interes' => 20_000, 'valor_capital' => 100_000, 'valor_pagado' => 120_000, 'estado' => EstadoCuota::Pagada,
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 2, 'fecha_vencimiento' => now()->subDays(10)->toDateString(),
            'valor' => 118_000, 'valor_interes' => 18_000, 'valor_capital' => 100_000, 'estado' => EstadoCuota::Vencida,
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 3, 'fecha_vencimiento' => now()->addDays(20)->toDateString(),
            'valor' => 816_000, 'valor_interes' => 16_000, 'valor_capital' => 800_000,
        ]);
        Pago::create([
            'credito_id' => $credito->id,
            'cliente_id' => $cliente->id,
            'valor_pago' => 120_000,
            'fecha_pago' => now()->subDays(35),
            'forma_pago' => FormaPago::Efectivo,
        ]);

        $cotizacion = app(PagoService::class)->calcularLiquidacion($credito->fresh());

        $this->assertSame('900000.00', $cotizacion['capital_pendiente']->aDecimalString());
        $this->assertSame('18000.00', $cotizacion['interes_cuotas_vencidas']->aDecimalString());
        $this->assertEquals(10, $cotizacion['dias_transcurridos']);
        $this->assertSame(now()->subDays(10)->toDateString(), $cotizacion['fecha_referencia']);
        // 900.000 × 2 % / 30 × 10 días = 6.000.
        $this->assertSame('6000.00', $cotizacion['interes_periodo']->aDecimalString());
        $this->assertSame('24000.00', $cotizacion['interes']->aDecimalString());
        $this->assertSame('924000.00', $cotizacion['total']->aDecimalString());
    }

    public function test_el_interes_ya_pagado_de_la_cuota_en_curso_no_se_cobra_otra_vez(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, [
            'valor_prestamo' => 1_000_000,
            'tasa_interes' => 2,
            'fecha_desembolso' => now()->subDays(20)->toDateString(),
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 1, 'fecha_vencimiento' => now()->addDays(10)->toDateString(),
            'valor' => 120_000, 'valor_interes' => 20_000, 'valor_capital' => 100_000, 'valor_pagado' => 120_000, 'estado' => EstadoCuota::Pagada,
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 2, 'fecha_vencimiento' => now()->addDays(40)->toDateString(),
            'valor' => 918_000, 'valor_interes' => 18_000, 'valor_capital' => 900_000,
        ]);
        Pago::create([
            'credito_id' => $credito->id,
            'cliente_id' => $cliente->id,
            'valor_pago' => 120_000,
            'fecha_pago' => now()->subDays(5),
            'forma_pago' => FormaPago::Efectivo,
        ]);

        $cotizacion = app(PagoService::class)->calcularLiquidacion($credito->fresh());

        // 20 días de 900.000 al 2 % = 12.000, ya cubiertos por los 20.000 de interés de la cuota 1 que pagó por adelantado.
        $this->assertEquals(20, $cotizacion['dias_transcurridos']);
        $this->assertSame('0.00', $cotizacion['interes']->aDecimalString());
        $this->assertSame('900000.00', $cotizacion['total']->aDecimalString());
    }

    /** Así liquida DDA un crédito con el plazo cumplido: capital más las cuotas vencidas, sin interés por días. */
    public function test_con_todas_las_cuotas_vencidas_cobra_las_cuotas_completas_sin_interes_por_dias(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, [
            'valor_prestamo' => 1_000_000,
            'tasa_interes' => 2,
            'fecha_desembolso' => now()->subDays(400)->toDateString(),
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 1, 'fecha_vencimiento' => now()->subDays(370)->toDateString(),
            'valor' => 520_000, 'valor_interes' => 20_000, 'valor_capital' => 500_000, 'valor_pagado' => 520_000, 'estado' => EstadoCuota::Pagada,
        ]);
        $this->crearCuota($credito, [
            'numero_cuota' => 2, 'fecha_vencimiento' => now()->subDays(340)->toDateString(),
            'valor' => 510_000, 'valor_interes' => 10_000, 'valor_capital' => 500_000, 'estado' => EstadoCuota::Vencida,
        ]);

        $cotizacion = app(PagoService::class)->calcularLiquidacion($credito->fresh());

        $this->assertEquals(0, $cotizacion['dias_transcurridos']);
        $this->assertSame(1, $cotizacion['cuotas_vencidas']);
        $this->assertSame('10000.00', $cotizacion['interes']->aDecimalString());
        $this->assertSame('510000.00', $cotizacion['total']->aDecimalString());
    }

    public function test_rechaza_liquidar_un_credito_que_no_esta_desembolsado(): void
    {
        $cliente = $this->crearCliente();
        $credito = $this->crearCredito($cliente, ['estado' => EstadoCredito::Aprobado]);
        $this->crearCuota($credito, ['numero_cuota' => 1]);

        $this->expectException(ValidationException::class);

        app(PagoService::class)->calcularLiquidacion($credito->fresh());
    }
}
