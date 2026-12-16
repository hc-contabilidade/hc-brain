/* =========================================================
   AUDITORIA
   Quem criou, alterou, excluiu ou abriu o quê. A trilha só cresce,
   então vem paginada e já filtrada pelo servidor.
   ========================================================= */

import { obter } from "../comum/api.ts";

export type AcaoDeAuditoria =
    "criou" | "alterou" | "excluiu" | "abriu" | "entrou" | "saiu";

export type OrigemDeAuditoria = "Tela" | "Sofia";

export interface AlteracaoDeAuditoria {
    campo: string;
    antes: unknown;
    depois: unknown;
}

export interface RegistroDeAuditoria {
    id: number;
    /** Já em dd/mm/aaaa hh:mm, horário de Brasília. */
    quando: string;
    autor: string;
    autorArea: string | null;
    origem: OrigemDeAuditoria;
    acao: AcaoDeAuditoria;
    entidade: string;
    registro: string;
    /** Frase pronta, como "Beatriz criou o usuário Joana pela Sofia". */
    frase: string;
    alteracoes: AlteracaoDeAuditoria[];
}

export interface FiltrosDeAuditoria {
    busca: string;
    acao: string;
    entidade: string;
    origem: string;
    de: string;
    ate: string;
}

export interface PaginaDeAuditoria {
    data: RegistroDeAuditoria[];
    meta: { current_page: number; last_page: number; total: number };
    entidades: string[];
}

export function carregarAuditoria(
    filtros: FiltrosDeAuditoria,
    pagina: number,
): Promise<PaginaDeAuditoria> {
    const parametros = new URLSearchParams({ page: String(pagina) });
    for (const [chave, valor] of Object.entries(filtros)) {
        if (valor) parametros.set(chave, valor);
    }
    // O `obter` já prefixa /api.
    return obter<PaginaDeAuditoria>(`/auditoria?${parametros.toString()}`);
}
