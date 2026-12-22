import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { buildCreditTableColumns } from './build-credit-table-columns';
import { formatMoney } from '../../shared/utils/format-money';
import type { ApiCredit } from '../types/api-credit';

/** Crédito #131 de producción: reprogramado, con la cabecera (104.246,27) distinta de la cuota que se cobra hoy. */
function credito131(): ApiCredit {
    return {
        id: 131,
        cliente_id: 1,
        tipo_credito: 'nuevo',
        credito_origen_id: null,
        valor_prestamo: '900000.00',
        saldo_refinanciado: null,
        tasa_interes: '2.000000',
        tasa_efectiva_anual: null,
        gastos_administracion_pct: '0.000',
        plazo: 12,
        tipo_pago: 'mensual',
        valor_cuota: '104246.27',
        valor_cuota_total: '104246.27',
        cuota_vigente: '76541.74',
        valor_total_con_otros: '1841959.13',
        valor_total: '1841959.13',
        fecha_desembolso: '2026-01-10',
        desembolsado_en: null,
        estado: 'desembolsado',
        creado_en: null,
    };
}

describe('buildCreditTableColumns', () => {
    it('la columna Cuota muestra la cuota vigente del plan y no la de la cabecera', () => {
        const columnas = buildCreditTableColumns({ canCancel: false, onView: vi.fn(), onCancel: vi.fn() });
        const cuota = columnas.find((columna) => columna.label === 'Cuota');

        render(<>{cuota?.render?.(credito131())}</>);

        expect(screen.getByText(formatMoney('76541.74'))).toBeTruthy();
        expect(screen.queryByText(formatMoney('104246.27'))).toBeNull();
    });
});
