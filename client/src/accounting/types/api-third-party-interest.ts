/** Enero a diciembre (12 valores) y el total del año. */
export type ApiMonthlySeries = {
    meses: string[];
    total: string;
};

/** Las cuatro fuentes del interés y lo que se aparta la contabilidad de lo facturado y de lo generado. */
export type ApiInterestSources = {
    contabilidad: ApiMonthlySeries;
    facturado: ApiMonthlySeries;
    generado: ApiMonthlySeries;
    recaudado: ApiMonthlySeries;
    diferencia_facturado: ApiMonthlySeries;
    diferencia_generado: ApiMonthlySeries;
};

export type ApiInterestCredit = {
    id: number;
    codigo: string;
    fecha_creacion: string | null;
    fecha_desembolso: string | null;
    valor_prestamo: string;
    estado: string;
    generado: ApiMonthlySeries;
    recaudado: ApiMonthlySeries;
};

export type ApiThirdPartyInterestRow = ApiInterestSources & {
    /** `null` agrupa los movimientos contables sin tercero. */
    tercero: { id: number; nombre: string; documento: string } | null;
    cuentas: (ApiMonthlySeries & { codigo: string; nombre: string })[];
    creditos: ApiInterestCredit[];
};

/** Respuesta de `GET /contabilidad/intereses-terceros`. */
export type ApiThirdPartyInterest = {
    anio: number;
    /** Último día hasta el que se cuenta el interés generado (hoy, en el año en curso). */
    hasta: string;
    cuentas: { id: number; codigo: string; nombre: string }[];
    terceros: ApiThirdPartyInterestRow[];
    totales: ApiInterestSources;
};
