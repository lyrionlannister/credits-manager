import type { FC } from 'react';
import { Fragment, useState } from 'react';
import { ChevronDown, Search } from 'lucide-react';

import { useResource } from '../../shared/hooks/use-resource';
import { formatDateEs } from '../../shared/utils/format-date-es';
import { formatMoney } from '../../shared/utils/format-money';
import { ReportExportButton } from '../components/report-export-button';
import { ThirdPartyInterestDetail } from '../components/third-party-interest-detail';
import type { ApiInterestSources, ApiThirdPartyInterest } from '../types/api-third-party-interest';
import { filterThirdPartyInterest } from '../utils/filter-third-party-interest';
import { Alert } from '@ui/alert/components/alert';
import { PageBreadcrumb } from '@ui/breadcrumb/components/page-breadcrumb';
import { Checkbox } from '@ui/forms/components/checkbox';
import { Input } from '@ui/forms/components/input';
import { Label } from '@ui/forms/components/label';
import { Select } from '@ui/forms/components/select';
import { SkeletonStatus } from '@ui/skeleton/components/skeleton-status';
import { TableSkeleton } from '@ui/skeleton/components/table-skeleton';

const COLUMNAS: { clave: keyof ApiInterestSources; label: string; esDiferencia?: boolean }[] = [
    { clave: 'contabilidad', label: 'Contabilidad (41)' },
    { clave: 'facturado', label: 'Facturado' },
    { clave: 'generado', label: 'Generado (créditos)' },
    { clave: 'recaudado', label: 'Recaudado' },
    { clave: 'diferencia_facturado', label: 'Dif. con facturado', esDiferencia: true },
    { clave: 'diferencia_generado', label: 'Dif. con generado', esDiferencia: true },
];

const ANIO_ACTUAL = new Date().getFullYear();
const ANIOS = Array.from({ length: ANIO_ACTUAL - 2022 }, (_, indice) => String(ANIO_ACTUAL - indice));

/** Intereses del año por tercero: la cuenta 41 frente a lo facturado y a lo que dice el sistema de créditos. */
export const ThirdPartyInterestPage: FC = () => {
    const [anio, setAnio] = useState(String(ANIO_ACTUAL));
    const [cuentaId, setCuentaId] = useState('');
    const [busqueda, setBusqueda] = useState('');
    const [soloDiferencias, setSoloDiferencias] = useState(false);
    const [abierto, setAbierto] = useState<number | null>(null);

    const filtros: Record<string, string> = { anio, ...(cuentaId ? { cuenta_id: cuentaId } : {}) };
    const { data, isLoading, error } = useResource<ApiThirdPartyInterest>(`/contabilidad/intereses-terceros?${new URLSearchParams(filtros).toString()}`);
    const filas = filterThirdPartyInterest(data?.terceros ?? [], busqueda, soloDiferencias);

    const celdas = (fila: ApiInterestSources) =>
        COLUMNAS.map(({ clave, esDiferencia }) => (
            <td
                key={clave}
                className={`px-3 py-3 text-right whitespace-nowrap tabular-nums ${esDiferencia && Number(fila[clave].total) !== 0 ? 'text-error-600 dark:text-error-400' : ''}`}
            >
                {formatMoney(fila[clave].total)}
            </td>
        ));

    return (
        <div className="flex min-h-full flex-col gap-6 pb-6">
            <PageBreadcrumb pageTitle="Intereses por tercero" />

            <div className="rounded-2xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-white/3">
                <div className="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-4">
                    <div>
                        <Label htmlFor="anio">Año</Label>
                        <Select id="anio" options={ANIOS.map((valor) => ({ value: valor, label: valor }))} defaultValue={anio} onChange={setAnio} />
                    </div>
                    <div>
                        <Label htmlFor="cuenta">Cuenta de ingreso</Label>
                        <Select
                            id="cuenta"
                            options={(data?.cuentas ?? []).map((cuenta) => ({ value: String(cuenta.id), label: `${cuenta.codigo} - ${cuenta.nombre}` }))}
                            placeholder="Todas las cuentas 41"
                            placeholderSelectable
                            defaultValue={cuentaId}
                            onChange={setCuentaId}
                        />
                    </div>
                    <div>
                        <Label htmlFor="buscar-tercero">Tercero</Label>
                        <Input
                            id="buscar-tercero"
                            placeholder="Nombre o documento…"
                            startIcon={<Search className="size-4" />}
                            value={busqueda}
                            onChange={(event) => setBusqueda(event.target.value)}
                        />
                    </div>
                    <div className="flex items-end">
                        <ReportExportButton
                            endpoint="/contabilidad/intereses-terceros/exportar"
                            exportPermissions={['informes_contables.exportar_intereses_terceros']}
                            filters={filtros}
                        />
                    </div>
                </div>
                <div className="mt-4">
                    <Checkbox label="Ver solo terceros con diferencias" checked={soloDiferencias} onChange={setSoloDiferencias} />
                </div>
            </div>

            {error && <Alert variant="danger" title="No se pudo consultar" message={error} />}
            {isLoading && (
                <SkeletonStatus className="rounded-2xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-white/3">
                    <TableSkeleton columns={7} rows={8} />
                </SkeletonStatus>
            )}

            {data && !isLoading && !error && (
                <div className="rounded-2xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-white/3">
                    <p className="mb-4 text-sm text-gray-500 dark:text-gray-400">
                        Generado: interés de las cuotas vencidas hasta el {formatDateEs(data.hasta)}. Abre un tercero para ver cada mes y sus créditos.
                    </p>

                    {filas.length === 0 ? (
                        <p className="text-sm text-gray-500 dark:text-gray-400">No hay terceros para estos filtros.</p>
                    ) : (
                        <div className="custom-scrollbar overflow-x-auto">
                            <table className="w-full text-left text-sm text-gray-700 dark:text-gray-300">
                                <thead>
                                    <tr className="border-b border-gray-100 dark:border-gray-800">
                                        <th className="px-3 py-3 text-xs font-medium text-gray-500 dark:text-gray-400">Tercero</th>
                                        {COLUMNAS.map(({ clave, label }) => (
                                            <th key={clave} className="px-3 py-3 text-right text-xs font-medium whitespace-nowrap text-gray-500 dark:text-gray-400">
                                                {label}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {filas.map((fila) => {
                                        const id = fila.tercero?.id ?? 0;
                                        const estaAbierto = abierto === id;

                                        return (
                                            <Fragment key={id}>
                                                <tr className="border-b border-gray-100 dark:border-gray-800">
                                                    <td className="px-3 py-3">
                                                        <button
                                                            type="button"
                                                            aria-expanded={estaAbierto}
                                                            onClick={() => setAbierto(estaAbierto ? null : id)}
                                                            className="flex items-center gap-2 text-left font-medium text-gray-800 dark:text-white/90"
                                                        >
                                                            <ChevronDown className={`size-4 shrink-0 transition-transform ${estaAbierto ? '' : '-rotate-90'}`} />
                                                            <span>
                                                                {fila.tercero?.nombre ?? 'Sin tercero'}
                                                                {fila.tercero && (
                                                                    <span className="block text-xs font-normal text-gray-500 dark:text-gray-400">{fila.tercero.documento}</span>
                                                                )}
                                                            </span>
                                                        </button>
                                                    </td>
                                                    {celdas(fila)}
                                                </tr>
                                                {estaAbierto && (
                                                    <tr>
                                                        <td colSpan={COLUMNAS.length + 1} className="max-w-0 px-3 py-3">
                                                            <ThirdPartyInterestDetail fila={fila} />
                                                        </td>
                                                    </tr>
                                                )}
                                            </Fragment>
                                        );
                                    })}
                                </tbody>
                                <tfoot>
                                    <tr className="font-semibold text-gray-800 dark:text-white/90">
                                        <td className="px-3 py-3">Total de todos los terceros</td>
                                        {celdas(data.totales)}
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
};
