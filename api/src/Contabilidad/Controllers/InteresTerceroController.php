<?php

namespace App\Contabilidad\Controllers;

use App\Contabilidad\Requests\ConsultarInteresTerceroRequest;
use App\Contabilidad\Requests\ExportarInteresTerceroRequest;
use App\Contabilidad\Services\InteresTerceroService;
use App\Exportacion\Enums\FormatoExportacion;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class InteresTerceroController extends Controller
{
    public function __construct(protected InteresTerceroService $intereses) {}

    public function index(ConsultarInteresTerceroRequest $peticion): JsonResponse
    {
        return response()->json($this->intereses->informe((int) $peticion->user()->empresa_id, $peticion->anio(), $peticion->cuentaId()));
    }

    public function exportar(ExportarInteresTerceroRequest $peticion): JsonResponse
    {
        $exportacion = $this->intereses->solicitarExportacion(
            $peticion->user(),
            $peticion->anio(),
            $peticion->cuentaId(),
            FormatoExportacion::from($peticion->validated('formato')),
        );

        return response()->json(['exportacion' => $exportacion], 202);
    }
}
