import type { FC } from 'react';

import { formatDateEs } from '../../shared/utils/format-date-es';
import { formatMoney } from '../../shared/utils/format-money';
import type { ThirdPartyInterestDetailProps } from '../props/third-party-interest-detail-props';
import type { ApiMonthlySeries } from '../types/api-third-party-interest';

const MESES = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
const CELDA = 'px-3 py-2 whitespace-nowrap';
const CABECERA = `${CELDA} text-xs font-medium text-gray-500 dark:text-gray-400`;

/** Mes a mes de un tercero (cuentas 41, facturado, generado y recaudado) y sus créditos con fecha y monto. */
export const ThirdPartyInterestDetail: FC<ThirdPartyInterestDetailProps> = ({ fila }) => {
    const series: { nombre: string; serie: ApiMonthlySeries; esDiferencia?: boolean }[] = [
        ...fila.cuentas.map((cuenta) => ({ nombre: `${cuenta.codigo} ${cuenta.nombre}`, serie: cuenta })),
        { nombre: 'Facturado', serie: fila.facturado },
        { nombre: 'Generado (plan de cuotas)', serie: fila.generado },
        { nombre: 'Recaudado (pagos)', serie: fila.recaudado },
        { nombre: 'Contabilidad − facturado', serie: fila.diferencia_facturado, esDiferencia: true },
        { nombre: 'Contabilidad − generado', serie: fila.diferencia_generado, esDiferencia: true },
    ];

    return (
        <div className="flex flex-col gap-6 rounded-xl bg-gray-50 p-4 dark:bg-white/3">
            <div className="custom-scrollbar overflow-x-auto">
                <table className="w-full text-left text-sm text-gray-700 dark:text-gray-300">
                    <thead>
                        <tr className="border-b border-gray-200 dark:border-gray-800">
                            <th className={CABECERA}>Intereses por mes</th>
                            {MESES.map((mes) => (
                                <th key={mes} className={`${CABECERA} text-right`}>
                                    {mes}
                                </th>
                            ))}
                            <th className={`${CABECERA} text-right`}>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        {series.map(({ nombre, serie, esDiferencia }) => (
                            <tr key={nombre} className={`border-b border-gray-200 dark:border-gray-800 ${esDiferencia ? 'font-medium' : ''}`}>
                                <td className={CELDA}>{nombre}</td>
                                {[...serie.meses, serie.total].map((valor, indice) => (
                                    <td
                                        key={MESES[indice] ?? 'total'}
                                        className={`${CELDA} text-right tabular-nums ${esDiferencia && Number(valor) !== 0 ? 'text-error-600 dark:text-error-400' : ''}`}
                                    >
                                        {Number(valor) === 0 ? '—' : formatMoney(valor)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {fila.creditos.length > 0 && (
                <div className="custom-scrollbar overflow-x-auto">
                    <table className="w-full text-left text-sm text-gray-700 dark:text-gray-300">
                        <thead>
                            <tr className="border-b border-gray-200 dark:border-gray-800">
                                {['Crédito', 'Creación', 'Desembolso', 'Estado', 'Monto', 'Interés generado', 'Interés recaudado'].map((cabecera, indice) => (
                                    <th key={cabecera} className={`${CABECERA} ${indice > 3 ? 'text-right' : ''}`}>
                                        {cabecera}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {fila.creditos.map((credito) => (
                                <tr key={credito.id} className="border-b border-gray-200 dark:border-gray-800">
                                    <td className={CELDA}>{credito.codigo}</td>
                                    <td className={CELDA}>{credito.fecha_creacion ? formatDateEs(credito.fecha_creacion) : '—'}</td>
                                    <td className={CELDA}>{credito.fecha_desembolso ? formatDateEs(credito.fecha_desembolso) : '—'}</td>
                                    <td className={`${CELDA} capitalize`}>{credito.estado}</td>
                                    <td className={`${CELDA} text-right tabular-nums`}>{formatMoney(credito.valor_prestamo)}</td>
                                    <td className={`${CELDA} text-right tabular-nums`}>{formatMoney(credito.generado.total)}</td>
                                    <td className={`${CELDA} text-right tabular-nums`}>{formatMoney(credito.recaudado.total)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
};
