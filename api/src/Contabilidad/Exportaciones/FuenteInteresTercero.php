<?php

namespace App\Contabilidad\Exportaciones;

use App\Contabilidad\Services\InteresTerceroService;
use App\Exportacion\Contracts\FuenteExportable;
use App\Exportacion\Data\ColumnaExportable;
use App\Exportacion\Enums\TipoColumna;
use App\Exportacion\Services\AccesoExportaciones;
use App\Usuarios\Models\Usuario;

/**
 * Intereses por tercero a Excel/CSV: una fila por tercero y fuente, con enero a diciembre en columnas. Las filas de
 * crédito llevan su fecha y su monto. Se filtra por la columna «Fuente» para no sumar dos veces el mismo interés.
 */
final class FuenteInteresTercero implements FuenteExportable
{
    private const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

    private ?array $filasCalculadas = null;

    public function __construct(
        private readonly int $empresaId,
        private readonly int $anio,
        private readonly ?int $cuentaId,
    ) {}

    /** Solo viajan los filtros a la cola, nunca las filas calculadas. */
    public function __serialize(): array
    {
        return ['empresaId' => $this->empresaId, 'anio' => $this->anio, 'cuentaId' => $this->cuentaId];
    }

    public function __unserialize(array $datos): void
    {
        $this->empresaId = $datos['empresaId'];
        $this->anio = $datos['anio'];
        $this->cuentaId = $datos['cuentaId'];
        $this->filasCalculadas = null;
    }

    public function reporte(): string
    {
        return 'contabilidad.intereses_terceros';
    }

    public function modulo(): string
    {
        return 'contabilidad';
    }

    public function titulo(): string
    {
        return "Intereses por tercero {$this->anio}";
    }

    public function nombreArchivo(): string
    {
        return "intereses-por-tercero-{$this->anio}";
    }

    public function columnas(): array
    {
        return [
            new ColumnaExportable('tercero', 'Tercero'),
            new ColumnaExportable('documento', 'Documento'),
            new ColumnaExportable('fuente', 'Fuente'),
            new ColumnaExportable('detalle', 'Cuenta o crédito'),
            new ColumnaExportable('fecha_creacion', 'Creación del crédito', TipoColumna::Fecha),
            new ColumnaExportable('fecha_desembolso', 'Desembolso', TipoColumna::Fecha),
            new ColumnaExportable('valor_prestamo', 'Monto del crédito', TipoColumna::Monetario),
            ...array_map(fn (int $mes, string $nombre) => new ColumnaExportable("mes_{$mes}", $nombre, TipoColumna::Monetario), array_keys(self::MESES), self::MESES),
            new ColumnaExportable('total', 'Total del año', TipoColumna::Monetario),
        ];
    }

    public function filas(): iterable
    {
        return $this->filasCalculadas ??= iterator_to_array($this->generarFilas(), false);
    }

    private function generarFilas(): \Generator
    {
        foreach (app(InteresTerceroService::class)->informe($this->empresaId, $this->anio, $this->cuentaId)['terceros'] as $fila) {
            $tercero = ['tercero' => $fila['tercero']['nombre'] ?? 'Sin tercero', 'documento' => $fila['tercero']['documento'] ?? null];

            foreach ($fila['cuentas'] as $cuenta) {
                yield [...$tercero, 'fuente' => 'Contabilidad', 'detalle' => "{$cuenta['codigo']} {$cuenta['nombre']}", ...$this->serie($cuenta)];
            }

            yield [...$tercero, 'fuente' => 'Facturado', ...$this->serie($fila['facturado'])];

            foreach (['generado' => 'Generado (plan de cuotas)', 'recaudado' => 'Recaudado (pagos)'] as $clave => $fuente) {
                foreach ($fila['creditos'] as $credito) {
                    yield [
                        ...$tercero,
                        'fuente' => $fuente,
                        'detalle' => "Crédito {$credito['codigo']}",
                        'fecha_creacion' => $credito['fecha_creacion'],
                        'fecha_desembolso' => $credito['fecha_desembolso'],
                        'valor_prestamo' => $credito['valor_prestamo'],
                        ...$this->serie($credito[$clave]),
                    ];
                }
            }

            yield [...$tercero, 'fuente' => 'Diferencia: contabilidad − facturado', ...$this->serie($fila['diferencia_facturado'])];
            yield [...$tercero, 'fuente' => 'Diferencia: contabilidad − generado', ...$this->serie($fila['diferencia_generado'])];
        }
    }

    private function serie(array $serie): array
    {
        $columnas = ['total' => $serie['total']];

        foreach ($serie['meses'] as $mes => $valor) {
            $columnas["mes_{$mes}"] = $valor;
        }

        return $columnas;
    }

    public function totalFilas(): int
    {
        return count($this->filas());
    }

    public function filtrosAplicados(): array
    {
        return ['anio' => $this->anio, 'cuenta_id' => $this->cuentaId];
    }

    public function autorizadoPara(Usuario $usuario): bool
    {
        return $usuario->empresa_id !== null && app(AccesoExportaciones::class)->puede($usuario, $this->reporte())
            && $usuario->tienePermiso('informes_contables', 'listar_intereses_terceros');
    }
}
