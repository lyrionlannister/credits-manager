import type { ApiThirdPartyInterestRow } from '../types/api-third-party-interest';

const normalizar = (texto: string) =>
    texto
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();

/** Un mes descuadrado cuenta aunque el total del año se compense con otro mes. */
export const tieneDiferencia = (fila: ApiThirdPartyInterestRow): boolean =>
    [...fila.diferencia_facturado.meses, ...fila.diferencia_generado.meses].some((valor) => Number(valor) !== 0);

/** Filtra por nombre o documento, sin distinguir tildes ni mayúsculas, y opcionalmente solo las filas descuadradas. */
export function filterThirdPartyInterest(filas: ApiThirdPartyInterestRow[], busqueda: string, soloDiferencias: boolean): ApiThirdPartyInterestRow[] {
    const texto = normalizar(busqueda.trim());

    return filas.filter(
        (fila) =>
            (!soloDiferencias || tieneDiferencia(fila)) &&
            (texto === '' || normalizar(`${fila.tercero?.nombre ?? 'Sin tercero'} ${fila.tercero?.documento ?? ''}`).includes(texto)),
    );
}
