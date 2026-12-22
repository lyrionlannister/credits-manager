<?php

namespace App\Creditos\Services;

use App\Core\Dinero\Dinero;
use App\Creditos\Enums\EstadoCuota;
use App\Creditos\Models\Cuota;
use Illuminate\Support\Collection;

/**
 * Cuota vigente: el valor completo (con otros gastos) de la primera cuota sin pagar del plan, o de la última si ya no
 * queda ninguna. Sale de `cuotas` y no de `creditos.valor_cuota`, que no sigue al plan en créditos migrados ni en
 * planes no uniformes (reprogramados, solo intereses). Misma regla que `CreditoRepository::conCuotaVigente()` en SQL.
 */
final class CuotaVigenteCalculator
{
    /** @param  Collection<int, Cuota>  $cuotas */
    public static function desdeCuotas(Collection $cuotas): ?Dinero
    {
        $ordenadas = $cuotas->sortBy('numero_cuota');

        $vigente = $ordenadas->first(fn (Cuota $cuota) => in_array($cuota->estado, [EstadoCuota::Pendiente, EstadoCuota::Vencida], true))
            ?? $ordenadas->last();

        return $vigente?->valor_total_cuota;
    }
}
