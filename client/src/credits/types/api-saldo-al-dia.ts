/** Raw shape of `saldo_al_dia`, devuelto por `GET /creditos/{id}/estado-cuenta`: la cotización de pago total a la fecha de corte. Montos como decimal string (`App\Core\Dinero\Dinero`). */
export type ApiSaldoAlDia = {
    capital_pendiente: string;
    interes_cuotas_vencidas: string;
    /** Interés causado por días del periodo en curso. */
    interes_periodo: string;
    otros_gastos: string;
    /** Lo que falta de las cuotas vencidas sin pagar. */
    valor_vencido: string;
    cuotas_vencidas: number;
    dias_mora: number;
    total_pago_hoy: string;
};
