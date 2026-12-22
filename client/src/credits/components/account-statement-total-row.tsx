import type { FC } from 'react';

import { formatMoney } from '../../shared/utils/format-money';
import type { AccountStatementTotalRowProps } from '../props/account-statement-total-row-props';

export const AccountStatementTotalRow: FC<AccountStatementTotalRowProps> = ({ label, value, highlighted = false }) => (
    <div
        className={`flex items-center justify-between gap-4 px-4 py-2.5 ${
            highlighted ? 'bg-gray-50 font-semibold text-gray-800 dark:bg-white/3 dark:text-white/90' : 'text-gray-700 dark:text-gray-300'
        }`}
    >
        <dt className={highlighted ? '' : 'text-gray-500 dark:text-gray-400'}>{label}</dt>
        <dd className="text-right whitespace-nowrap">{formatMoney(value)}</dd>
    </div>
);
