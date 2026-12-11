/** Raw shape returned by `GET/POST /creditos/{id}/liquidacion`. */
export type ApiSettlementQuote = {
    /** Decimal string (ej. "12345.66"), no number — viene de `App\Core\Dinero\Dinero`. */
    capital_pendiente: string;
    dias_transcurridos: number;
    tasa_diaria: number;
    /** Interés pactado de las cuotas ya vencidas que aún no se ha pagado. Decimal string. */
    interes_cuotas_vencidas: string;
    /** Cuotas vencidas con saldo pendiente. */
    cuotas_vencidas: number;
    /** Interés causado por días en el periodo en curso, menos lo ya pagado de él. Decimal string. */
    interes_periodo: string;
    /** Interés total a cobrar: cuotas vencidas + periodo en curso. Decimal string. */
    interes: string;
    /** Otros gastos de administración devengados o vencidos a la fecha. Decimal string. */
    otros_gastos: string;
    /** Decimal string (ej. "12345.66"), no number — viene de `App\Core\Dinero\Dinero`. */
    total: string;
    /** Inicio del periodo en curso (`Y-m-d`): el último vencimiento ya cumplido, o el desembolso. */
    fecha_referencia: string;
    /** Fecha hasta la que se cuentan los días (`Y-m-d`): la `fecha_pago` enviada, o hoy si no se envió. */
    fecha_pago: string;
};
