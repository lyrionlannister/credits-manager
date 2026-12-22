import type { FC } from 'react';

import { centsFromMoneyText } from '../../shared/utils/cents-from-money-text';
import { formatDateEs } from '../../shared/utils/format-date-es';
import { formatMoney } from '../../shared/utils/format-money';
import { moneyTextFromCents } from '../../shared/utils/money-text-from-cents';
import { AccountStatementTotalRow } from './account-statement-total-row';
import type { AccountStatementInstallmentsTableProps } from '../props/account-statement-installments-table-props';

export const AccountStatementInstallmentsTable: FC<AccountStatementInstallmentsTableProps> = ({
    cuotas,
    saldoCapitalTeoricoPorCuota,
    saldoAlDia,
    saldoCapitalPendiente,
}) => (
    <>
        <h3 className="mb-2 text-sm font-semibold text-gray-800 dark:text-white/90">Plan de cuotas</h3>
        <div className="custom-scrollbar overflow-x-auto">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b border-gray-200 text-left text-xs text-gray-500 dark:border-gray-800 dark:text-gray-400">
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">#</th>
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">Vencimiento</th>
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">Fecha de pago</th>
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">Capital</th>
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">Intereses</th>
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">Total de la cuota</th>
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">Saldo capital</th>
                        <th className="py-2 pr-4 font-medium whitespace-nowrap">Estado</th>
                    </tr>
                </thead>
                <tbody>
                    {cuotas.map((cuota) => (
                        <tr key={cuota.id} className="border-b border-gray-100 text-gray-700 dark:border-gray-800 dark:text-gray-300">
                            <td className="py-2 pr-4 whitespace-nowrap">{cuota.numero_cuota}</td>
                            <td className="py-2 pr-4 whitespace-nowrap">{formatDateEs(cuota.fecha_vencimiento)}</td>
                            <td className="py-2 pr-4 whitespace-nowrap">{cuota.fecha_pago ? formatDateEs(cuota.fecha_pago) : '—'}</td>
                            <td className="py-2 pr-4 whitespace-nowrap">{formatMoney(cuota.valor_capital)}</td>
                            <td className="py-2 pr-4 whitespace-nowrap">{formatMoney(cuota.valor_interes)}</td>
                            <td className="py-2 pr-4 whitespace-nowrap">{formatMoney(cuota.valor_total_cuota)}</td>
                            <td className="py-2 pr-4 whitespace-nowrap">{formatMoney(saldoCapitalTeoricoPorCuota[cuota.numero_cuota] ?? 0)}</td>
                            <td className="py-2 pr-4 whitespace-nowrap capitalize">{cuota.estado}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>

        <dl className="mt-4 ml-auto w-full divide-y divide-gray-100 rounded-lg border border-gray-200 text-sm sm:max-w-md dark:divide-gray-800 dark:border-gray-800">
            {saldoAlDia === null ? (
                <AccountStatementTotalRow label="Saldo de capital a la fecha" value={saldoCapitalPendiente} />
            ) : (
                <>
                    <AccountStatementTotalRow label="Saldo de capital a la fecha" value={saldoAlDia.capital_pendiente} />
                    <AccountStatementTotalRow
                        label="Intereses causados no pagados"
                        value={moneyTextFromCents(centsFromMoneyText(saldoAlDia.interes_cuotas_vencidas) + centsFromMoneyText(saldoAlDia.interes_periodo))}
                    />
                    {centsFromMoneyText(saldoAlDia.otros_gastos) !== 0n && (
                        <AccountStatementTotalRow label="Otros gastos causados no pagados" value={saldoAlDia.otros_gastos} />
                    )}
                    <AccountStatementTotalRow label="Valor para pago total hoy" value={saldoAlDia.total_pago_hoy} highlighted />
                </>
            )}
        </dl>

        {/* El valor vencido ya está dentro del capital y los intereses: va aparte para que las líneas de arriba sumen el total. */}
        {saldoAlDia !== null && saldoAlDia.cuotas_vencidas > 0 && (
            <p className="mt-2 ml-auto w-full text-xs text-gray-500 sm:max-w-md dark:text-gray-400">
                Valor vencido: <span className="font-medium text-gray-700 dark:text-gray-300">{formatMoney(saldoAlDia.valor_vencido)}</span> (
                {pluralize(saldoAlDia.cuotas_vencidas, 'cuota', 'cuotas')}, {pluralize(saldoAlDia.dias_mora, 'día', 'días')}), incluido en el valor para pago total.
            </p>
        )}
    </>
);

const pluralize = (cantidad: number, singular: string, plural: string): string => `${cantidad} ${cantidad === 1 ? singular : plural}`;
