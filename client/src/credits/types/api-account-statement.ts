import type { ApiPayment } from '../../payments/types/api-payment';
import type { ApiCredit } from './api-credit';
import type { ApiRefinancingLink } from './api-refinancing-link';
import type { ApiResumenCuotas } from './api-resumen-cuotas';
import type { ApiSaldoAlDia } from './api-saldo-al-dia';

/** Raw shape returned by `GET /creditos/{id}/estado-cuenta`. */
export type ApiAccountStatement = {
    credito: ApiCredit;
    /** Fecha (YYYY-MM-DD, hora de Bogotá) hasta la que el estado refleja los movimientos. */
    fecha_corte: string;
    /** Suma de todas las cuotas pendientes, con intereses futuros. Solo por compatibilidad: lo que se debe hoy es `saldo_al_dia`. */
    saldo: string;
    /** Null si el crédito no está desembolsado (pagado, refinanciado o sin desembolsar). */
    saldo_al_dia: ApiSaldoAlDia | null;
    /** Valor total de la cuota #1 del plan. Decimal string. */
    cuota_fija: string;
    refinanciacion: ApiRefinancingLink | null;
    pagos: ApiPayment[];
    resumen_cuotas: ApiResumenCuotas;
};
