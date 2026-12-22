import type { Company } from '../../company/types/company';
import type { ApiCredit } from '../types/api-credit';

export type AccountStatementHeaderProps = {
    company: Company | null;
    credito: ApiCredit;
    /** Valor de la cuota #1 del plan (`cuota_fija` del estado de cuenta), no `credito.valor_cuota_total`. Decimal string. */
    cuotaFija: string;
    cuotasPagadas: number;
    fechaCorte: string;
};
