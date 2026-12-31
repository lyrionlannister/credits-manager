<?php

namespace App\Contabilidad\Repositories;

use App\Contabilidad\Support\EfectoContable;
use App\Creditos\Enums\EstadoCredito;
use App\Facturacion\Enums\EstadoDocumentoFacturacion;
use App\Facturacion\Enums\TipoConceptoFacturacion;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lecturas del informe de intereses por tercero. La empresa va siempre explícita: el informe también corre en el worker
 * de exportación, sin sesión, donde el scope de empresa no filtra. Los valores salen en centavos.
 */
class InteresTerceroRepository
{
    /** Cuentas de ingresos operacionales del PUC. */
    public const PREFIJO_CUENTA = '41';

    private const MODULO_DEVENGO = 'devengo_interes';

    /**
     * Ingreso neto (crédito − débito) por tercero, cuenta y fecha. El devengo acredita el ingreso en una sola línea sin
     * tercero, así que su reparto sale de las líneas de la cuenta por cobrar del mismo comprobante, que sí lo llevan.
     *
     * @return Collection<int, object{tercero_id: ?int, cuenta_id: int, codigo: string, nombre: string, fecha: string, valor: int}>
     */
    public function ingresoContable(int $empresaId, string $desde, string $hasta, ?int $cuentaId): Collection
    {
        $directo = $this->lineasDeIngreso($empresaId, $desde, $hasta, $cuentaId)
            ->where(fn (Builder $consulta) => $consulta
                ->whereNotNull('ingreso.tercero_id')
                ->orWhereNot(fn (Builder $devengo) => $this->soloDevengo($devengo)))
            ->groupBy('ingreso.tercero_id', 'pc.id', 'pc.codigo', 'pc.nombre', 'c.fecha')
            ->selectRaw('ingreso.tercero_id, pc.id as cuenta_id, pc.codigo, pc.nombre, c.fecha, SUM(ingreso.credito - ingreso.debito) as valor')
            ->get();

        $devengado = $this->lineasDeIngreso($empresaId, $desde, $hasta, $cuentaId)
            ->whereNull('ingreso.tercero_id')
            ->where(fn (Builder $consulta) => $this->soloDevengo($consulta))
            ->join('asientos_contables as cxc', fn ($join) => $join
                ->on('cxc.comprobante_id', '=', 'c.id')
                ->whereNotNull('cxc.tercero_id')
                ->whereNull('cxc.borrado_en'))
            ->groupBy('cxc.tercero_id', 'pc.id', 'pc.codigo', 'pc.nombre', 'c.fecha')
            ->selectRaw('cxc.tercero_id, pc.id as cuenta_id, pc.codigo, pc.nombre, c.fecha, SUM(cxc.debito - cxc.credito) as valor')
            ->get();

        return $directo->concat($devengado);
    }

    private function lineasDeIngreso(int $empresaId, string $desde, string $hasta, ?int $cuentaId): Builder
    {
        return DB::table('asientos_contables as ingreso')
            ->join('comprobantes as c', 'c.id', '=', 'ingreso.comprobante_id')
            ->join('plan_cuentas as pc', 'pc.id', '=', 'ingreso.cuenta_id')
            ->where('c.empresa_id', $empresaId)
            ->where('pc.codigo', 'like', self::PREFIJO_CUENTA.'%')
            ->whereNull('ingreso.borrado_en')
            ->whereNull('c.borrado_en')
            ->where(EfectoContable::condicion('c'))
            ->whereBetween('c.fecha', [$desde, $hasta])
            ->when($cuentaId, fn (Builder $consulta) => $consulta->where('pc.id', $cuentaId));
    }

    /** El comprobante de devengo o el reverso de uno. */
    private function soloDevengo(Builder $consulta): Builder
    {
        return $consulta
            ->whereRaw("COALESCE(c.modulo_origen, '') = ?", [self::MODULO_DEVENGO])
            ->orWhereExists(fn (Builder $original) => $original->selectRaw('1')
                ->from('comprobantes as original')
                ->whereColumn('original.comprobante_reverso_id', 'c.id')
                ->where('original.modulo_origen', self::MODULO_DEVENGO));
    }

    /**
     * Interés facturado (sin impuestos) en documentos emitidos; la nota crédito resta. Fuera quedan capital y otros
     * gastos; una línea sin concepto se conserva para que no se pierda de vista.
     *
     * @return Collection<int, object{tercero_id: ?int, fecha: string, valor: int}>
     */
    public function facturado(int $empresaId, string $desde, string $hasta): Collection
    {
        return DB::table('lineas_documento_facturacion as l')
            ->join('documentos_facturacion as d', 'd.id', '=', 'l.documento_id')
            ->leftJoin('clientes as cl', 'cl.id', '=', 'd.cliente_id')
            ->where('d.empresa_id', $empresaId)
            ->where('d.estado', EstadoDocumentoFacturacion::Emitido->value)
            ->whereNull('d.borrado_en')
            ->whereNull('l.borrado_en')
            ->whereBetween('d.fecha', [$desde, $hasta])
            ->where(fn (Builder $consulta) => $consulta
                ->whereNull('l.tipo_concepto')
                ->orWhereIn('l.tipo_concepto', [TipoConceptoFacturacion::InteresCorriente->value, TipoConceptoFacturacion::InteresMora->value]))
            ->groupBy('cl.tercero_id', 'd.fecha')
            ->selectRaw("cl.tercero_id, d.fecha, SUM(CASE WHEN d.tipo = 'nota_credito' THEN -l.valor ELSE l.valor END) as valor")
            ->get();
    }

    /**
     * Interés del plan por crédito, en la fecha de vencimiento de cada cuota. Un crédito liquidado o refinanciado deja de
     * generar interés ese día: sus cuotas posteriores no cuentan, salvo las que el cliente alcanzó a pagar.
     *
     * @return Collection<int, object{credito_id: int, fecha: string, valor: int}>
     */
    public function generadoPorCredito(int $empresaId, string $desde, string $hasta): Collection
    {
        // Sin pago o refinanciación que marque el cierre (créditos importados ya saldados) cuenta el plan completo.
        $ultimoPago = DB::table('pagos as p')
            ->selectRaw("COALESCE(MAX(p.fecha_pago), '9999-12-31')")
            ->whereColumn('p.credito_id', 'cr.id')
            ->whereNull('p.borrado_en')
            ->whereNotExists(fn (Builder $reversa) => $this->pagoReversado($reversa));

        $refinanciacion = DB::table('creditos as nuevo')
            ->selectRaw("COALESCE(MIN(nuevo.fecha_desembolso), '9999-12-31')")
            ->whereColumn('nuevo.credito_origen_id', 'cr.id')
            ->whereNull('nuevo.borrado_en')
            ->whereIn('nuevo.estado', [EstadoCredito::Desembolsado->value, EstadoCredito::Pagado->value, EstadoCredito::Refinanciado->value]);

        $cerradoAntes = fn (string $estado, Builder $cierre) => fn (Builder $consulta) => $consulta
            ->where('cr.estado', $estado)
            ->where('q.fecha_vencimiento', '>', $cierre);

        return DB::table('cuotas as q')
            ->join('creditos as cr', 'cr.id', '=', 'q.credito_id')
            ->where('cr.empresa_id', $empresaId)
            ->whereIn('cr.estado', self::estadosVigentes())
            ->whereNull('cr.borrado_en')
            ->whereNull('q.borrado_en')
            ->where('q.valor_interes', '>', 0)
            ->whereBetween('q.fecha_vencimiento', [$desde, $hasta])
            ->where(fn (Builder $consulta) => $consulta
                ->whereExists(fn (Builder $pagada) => $pagada->selectRaw('1')
                    ->from('pago_detalle as pd')
                    ->join('pagos as p', 'p.id', '=', 'pd.pago_id')
                    ->whereColumn('pd.cuota_id', 'q.id')
                    ->whereNull('pd.borrado_en')
                    ->whereNull('p.borrado_en')
                    ->whereNotExists(fn (Builder $reversa) => $this->pagoReversado($reversa)))
                ->orWhereNot(fn (Builder $cerrada) => $cerrada
                    ->where($cerradoAntes(EstadoCredito::Pagado->value, $ultimoPago))
                    ->orWhere($cerradoAntes(EstadoCredito::Refinanciado->value, $refinanciacion))))
            ->groupBy('q.credito_id', 'q.fecha_vencimiento')
            ->selectRaw('q.credito_id, q.fecha_vencimiento as fecha, SUM(q.valor_interes) as valor')
            ->get();
    }

    /** @return Collection<int, object{credito_id: int, fecha: string, valor: int}> */
    public function recaudadoPorCredito(int $empresaId, string $desde, string $hasta): Collection
    {
        return DB::table('pagos as p')
            ->join('creditos as cr', 'cr.id', '=', 'p.credito_id')
            ->where('p.empresa_id', $empresaId)
            ->whereNull('p.borrado_en')
            ->whereNull('cr.borrado_en')
            ->whereNotExists(fn (Builder $reversa) => $this->pagoReversado($reversa))
            ->whereBetween('p.fecha_pago', [$desde, $hasta])
            ->groupBy('p.credito_id', 'p.fecha_pago')
            ->selectRaw('p.credito_id, p.fecha_pago as fecha, SUM(COALESCE(p.valor_interes, 0)) as valor')
            ->get();
    }

    private function pagoReversado(Builder $consulta): Builder
    {
        return $consulta->selectRaw('1')->from('reversas_pago as r')->whereColumn('r.pago_id', 'p.id');
    }

    /** Los créditos con interés en el período y los que se desembolsaron en él. */
    public function creditos(int $empresaId, string $desde, string $hasta, array $conInteres): Collection
    {
        return DB::table('creditos as cr')
            ->join('clientes as cl', 'cl.id', '=', 'cr.cliente_id')
            ->where('cr.empresa_id', $empresaId)
            ->whereNull('cr.borrado_en')
            ->where(fn (Builder $consulta) => $consulta
                ->whereIntegerInRaw('cr.id', $conInteres)
                ->orWhere(fn (Builder $nuevos) => $nuevos
                    ->whereIn('cr.estado', self::estadosVigentes())
                    ->whereBetween('cr.fecha_desembolso', [$desde, $hasta])))
            ->orderBy('cr.fecha_desembolso')
            ->orderBy('cr.id')
            ->get(['cr.id', 'cr.codigo', 'cl.tercero_id', 'cr.creado_en', 'cr.fecha_desembolso', 'cr.valor_prestamo', 'cr.tasa_interes', 'cr.estado']);
    }

    /** @return Collection<int, object{id: int, nombre: string, numero_documento: string}> */
    public function terceros(int $empresaId, array $ids): Collection
    {
        return DB::table('terceros')
            ->where('empresa_id', $empresaId)
            ->whereIntegerInRaw('id', $ids)
            ->get(['id', 'nombre', 'numero_documento'])
            ->keyBy('id');
    }

    /** @return Collection<int, object{id: int, codigo: string, nombre: string}> */
    public function cuentas(int $empresaId): Collection
    {
        return DB::table('plan_cuentas')
            ->where('empresa_id', $empresaId)
            ->whereNull('borrado_en')
            ->where('permite_movimiento', true)
            ->where('codigo', 'like', self::PREFIJO_CUENTA.'%')
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'nombre']);
    }

    /** @return list<string> */
    private static function estadosVigentes(): array
    {
        return [EstadoCredito::Desembolsado->value, EstadoCredito::Pagado->value, EstadoCredito::Refinanciado->value];
    }
}
