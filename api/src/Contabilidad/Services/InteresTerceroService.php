<?php

namespace App\Contabilidad\Services;

use App\Contabilidad\Exportaciones\FuenteInteresTercero;
use App\Contabilidad\Repositories\InteresTerceroRepository;
use App\Core\Dinero\Dinero;
use App\Exportacion\Enums\FormatoExportacion;
use App\Exportacion\Models\Exportacion;
use App\Exportacion\Services\ExportacionService;
use App\Usuarios\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Intereses del año por tercero y mes, desde las cuatro fuentes que deben coincidir: el ingreso contable (cuentas 41), lo
 * facturado, lo generado por el plan de cuotas y lo recaudado. Trae además los créditos con su fecha y monto.
 */
class InteresTerceroService
{
    public const FUENTES = ['contabilidad', 'facturado', 'generado', 'recaudado'];

    public function __construct(
        protected InteresTerceroRepository $intereses,
        protected ExportacionService $exportaciones,
    ) {}

    public function solicitarExportacion(Usuario $usuario, int $anio, ?int $cuentaId, FormatoExportacion $formato): Exportacion
    {
        return $this->exportaciones->solicitar(new FuenteInteresTercero((int) $usuario->empresa_id, $anio, $cuentaId), $formato, $usuario);
    }

    /** @return array{anio: int, hasta: string, cuentas: list<object>, terceros: list<array<string, mixed>>, totales: array<string, mixed>} */
    public function informe(int $empresaId, int $anio, ?int $cuentaId = null): array
    {
        $desde = "{$anio}-01-01";
        // El interés de una cuota que aún no vence todavía no se ha generado: el año en curso se corta hoy.
        $hasta = min("{$anio}-12-31", now('America/Bogota')->toDateString());

        $contable = $this->intereses->ingresoContable($empresaId, $desde, "{$anio}-12-31", $cuentaId);
        $facturado = $this->intereses->facturado($empresaId, $desde, "{$anio}-12-31");
        $generado = $this->intereses->generadoPorCredito($empresaId, $desde, $hasta)->groupBy('credito_id');
        $recaudado = $this->intereses->recaudadoPorCredito($empresaId, $desde, "{$anio}-12-31")->groupBy('credito_id');

        $conInteres = $generado->keys()->merge($recaudado->keys())->unique()->values()->all();
        $creditos = $this->intereses->creditos($empresaId, $desde, "{$anio}-12-31", $conInteres)
            ->map(fn (object $credito) => [
                'tercero_id' => (int) $credito->tercero_id,
                'id' => (int) $credito->id,
                'codigo' => $credito->codigo ?: "#{$credito->id}",
                'fecha_creacion' => $credito->creado_en === null ? null : CarbonImmutable::parse($credito->creado_en)->setTimezone('America/Bogota')->toDateString(),
                'fecha_desembolso' => $credito->fecha_desembolso === null ? null : substr($credito->fecha_desembolso, 0, 10),
                'valor_prestamo' => Dinero::desdeCentavos((int) $credito->valor_prestamo),
                'estado' => $credito->estado,
                'generado' => $this->porMes($generado->get($credito->id, collect())),
                'recaudado' => $this->porMes($recaudado->get($credito->id, collect())),
            ])
            ->groupBy('tercero_id');

        // Clave 0: movimientos sin tercero. Se muestran aparte para que el total siga cuadrando con el saldo de la cuenta.
        $contable = $contable->groupBy(fn (object $fila) => (int) $fila->tercero_id);
        $facturado = $facturado->groupBy(fn (object $fila) => (int) $fila->tercero_id);

        $ids = $contable->keys()->merge($facturado->keys())->merge($creditos->keys())->unique();
        $datos = $this->intereses->terceros($empresaId, $ids->filter()->values()->all());

        $terceros = $ids
            ->map(fn (int $id) => $this->filaTercero(
                $datos->get($id),
                $contable->get($id, collect()),
                $facturado->get($id, collect()),
                $creditos->get($id, collect()),
            ))
            ->sortBy(fn (array $fila) => [$fila['tercero'] === null ? 1 : 0, mb_strtolower($fila['tercero']['nombre'] ?? '')])
            ->values();

        return [
            'anio' => $anio,
            'hasta' => $hasta,
            'cuentas' => $this->intereses->cuentas($empresaId)->all(),
            'terceros' => $terceros->all(),
            'totales' => $this->conDiferencias(collect(self::FUENTES)
                ->mapWithKeys(fn (string $fuente) => [$fuente => $this->sumarSeries($terceros->pluck($fuente))])
                ->all()),
        ];
    }

    private function filaTercero(?object $tercero, Collection $contable, Collection $facturado, Collection $creditos): array
    {
        $cuentas = $contable->groupBy('cuenta_id')
            ->map(fn (Collection $filas) => ['codigo' => $filas->first()->codigo, 'nombre' => $filas->first()->nombre, ...$this->porMes($filas)])
            ->sortBy('codigo', SORT_STRING)
            ->values();

        return [
            'tercero' => $tercero === null ? null : ['id' => (int) $tercero->id, 'nombre' => $tercero->nombre, 'documento' => $tercero->numero_documento],
            ...$this->conDiferencias([
                'contabilidad' => $this->porMes($contable),
                'facturado' => $this->porMes($facturado),
                'generado' => $this->sumarSeries($creditos->pluck('generado')),
                'recaudado' => $this->sumarSeries($creditos->pluck('recaudado')),
            ]),
            'cuentas' => $cuentas->all(),
            'creditos' => $creditos->map(fn (array $credito) => collect($credito)->except('tercero_id')->all())->values()->all(),
        ];
    }

    private function conDiferencias(array $series): array
    {
        return [
            ...$series,
            'diferencia_facturado' => $this->restarSeries($series['contabilidad'], $series['facturado']),
            'diferencia_generado' => $this->restarSeries($series['contabilidad'], $series['generado']),
        ];
    }

    /** @return array{meses: list<Dinero>, total: Dinero} enero a diciembre */
    private function porMes(Collection $filas): array
    {
        $centavos = array_fill(0, 12, 0);

        foreach ($filas as $fila) {
            $centavos[(int) substr($fila->fecha, 5, 2) - 1] += (int) $fila->valor;
        }

        return $this->serie($centavos);
    }

    private function sumarSeries(Collection $series): array
    {
        return $this->serie(array_map(
            fn (int $mes) => $series->sum(fn (array $serie) => $serie['meses'][$mes]->centavos()),
            range(0, 11),
        ));
    }

    private function restarSeries(array $una, array $otra): array
    {
        return $this->serie(array_map(fn (Dinero $a, Dinero $b) => $a->centavos() - $b->centavos(), $una['meses'], $otra['meses']));
    }

    private function serie(array $centavos): array
    {
        return [
            'meses' => array_map(fn (int $valor) => Dinero::desdeCentavos($valor), $centavos),
            'total' => Dinero::desdeCentavos(array_sum($centavos)),
        ];
    }
}
