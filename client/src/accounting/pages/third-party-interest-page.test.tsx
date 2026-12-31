import { fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { ThirdPartyInterestPage } from './third-party-interest-page';
import type { ApiMonthlySeries, ApiThirdPartyInterest, ApiThirdPartyInterestRow } from '../types/api-third-party-interest';

const mocks = vi.hoisted(() => ({ respuesta: null as unknown, endpoints: [] as (string | null)[] }));

vi.mock('../../shared/hooks/use-resource', () => ({
    useResource: (endpoint: string | null) => {
        mocks.endpoints.push(endpoint);

        return { data: mocks.respuesta, isLoading: false, error: null };
    },
}));
vi.mock('@ui/breadcrumb/components/page-breadcrumb', () => ({ PageBreadcrumb: () => null }));
vi.mock('../components/report-export-button', () => ({ ReportExportButton: () => null }));

const serie = (enero: number, febrero = 0): ApiMonthlySeries => ({
    meses: [enero, febrero, ...Array<number>(10).fill(0)].map((valor) => valor.toFixed(2)),
    total: (enero + febrero).toFixed(2),
});

const fila = (id: number, nombre: string, diferencia: ApiMonthlySeries): ApiThirdPartyInterestRow => ({
    tercero: { id, nombre, documento: `90${id}` },
    contabilidad: serie(100),
    facturado: serie(100),
    generado: serie(100),
    recaudado: serie(0),
    diferencia_facturado: diferencia,
    diferencia_generado: serie(0),
    cuentas: [{ codigo: '411005', nombre: 'Intereses', ...serie(100) }],
    creditos: [
        {
            id: 7,
            codigo: 'CR-7',
            fecha_creacion: '2026-01-02',
            fecha_desembolso: '2026-01-05',
            valor_prestamo: '5000000.00',
            estado: 'desembolsado',
            generado: serie(100),
            recaudado: serie(0),
        },
    ],
});

describe('ThirdPartyInterestPage', () => {
    beforeEach(() => {
        const terceros = [fila(1, 'José Pérez', serie(0)), fila(2, 'Marta Ruiz', serie(20, -20))];
        mocks.endpoints = [];
        mocks.respuesta = { anio: 2026, hasta: '2026-12-30', cuentas: [{ id: 9, codigo: '411005', nombre: 'Intereses' }], terceros, totales: terceros[0] } satisfies ApiThirdPartyInterest;
        render(
            <MemoryRouter>
                <ThirdPartyInterestPage />
            </MemoryRouter>,
        );
    });

    it('abre un tercero y muestra sus cuentas y créditos con el monto', () => {
        expect(screen.queryByText('CR-7')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: /José Pérez/ }));
        expect(screen.getByText('CR-7')).toBeTruthy();
        expect(screen.getByText('411005 Intereses')).toBeTruthy();
        expect(screen.getByText('$5.000.000,00')).toBeTruthy();
    });

    it('busca sin tildes y por documento', () => {
        const buscar = screen.getByLabelText('Tercero');
        fireEvent.change(buscar, { target: { value: 'jose perez' } });
        expect(screen.queryByText('Marta Ruiz')).toBeNull();
        fireEvent.change(buscar, { target: { value: '902' } });
        expect(screen.getByText('Marta Ruiz')).toBeTruthy();
    });

    it('el filtro de diferencias detecta meses descuadrados aunque el año se compense', () => {
        fireEvent.click(screen.getByLabelText('Ver solo terceros con diferencias'));
        expect(screen.queryByText('José Pérez')).toBeNull();
        expect(screen.getByText('Marta Ruiz')).toBeTruthy();
    });

    it('la cuenta elegida viaja en la consulta', () => {
        fireEvent.change(screen.getByLabelText('Cuenta de ingreso'), { target: { value: '9' } });
        expect(mocks.endpoints.at(-1)).toMatch(/cuenta_id=9$/);
    });
});
