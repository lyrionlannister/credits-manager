import type { ApiInstallment } from '../types/api-installment';
import type { ApiSaldoAlDia } from '../types/api-saldo-al-dia';

export type AccountStatementInstallmentsTableProps = {
    cuotas: ApiInstallment[];
    saldoCapitalTeoricoPorCuota: Record<number, string>;
    saldoAlDia: ApiSaldoAlDia | null;
    /** Capital pendiente tras los pagos, para cuando no hay `saldoAlDia` (crédito pagado, refinanciado o sin desembolsar). */
    saldoCapitalPendiente: string;
};
