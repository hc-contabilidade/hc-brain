/* =========================================================
   AUDITORIA
   Quem fez o quê, quando, por qual rota e função, de qual IP e de
   qual navegador. A trilha só cresce, então vem paginada e já
   filtrada pelo servidor.
   ========================================================= */

import { enviar, obter, remover } from "../comum/api.ts";

export type AcaoDeAuditoria =
    | "criou"
    | "alterou"
    | "excluiu"
    | "abriu"
    | "entrou"
    | "saiu"
    | "falhou"
    | "acessou"
    | "negado"
    | "exportou";

export type OrigemDeAuditoria = "Tela" | "Sofia";

export interface AlteracaoDeAuditoria {
    campo: string;
    antes: unknown;
    depois: unknown;
}

export interface RegistroDeAuditoria {
    id: number;
    /** Já em dd/mm/aaaa hh:mm:ss, horário de Brasília. */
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
    metodo: string | null;
    rota: string | null;
    /** Controlador e método do Laravel, ou a ferramenta da Sofia. */
    funcao: string | null;
    ip: string | null;
    /** Já traduzido, como "Chrome 131 · Windows". */
    navegador: string | null;
    userAgent: string | null;
    /** Identificador aleatório do navegador, guardado num cookie. */
    dispositivo: string | null;
    alerta: string | null;
    alertaConferidoEm: string | null;
    alertaConferidoPor: string | null;
}

export interface FiltrosDeAuditoria {
    busca: string;
    acao: string;
    entidade: string;
    origem: string;
    ip: string;
    alertas: "" | "abertos" | "todos";
    de: string;
    ate: string;
}

export interface PaginaDeAuditoria {
    data: RegistroDeAuditoria[];
    meta: { current_page: number; last_page: number; total: number };
    entidades: string[];
}

export interface ResumoDeAuditoria {
    eventosHoje: number;
    entradasHoje: number;
    pessoasHoje: number;
    ipsHoje: number;
    falhasDeLogin24h: number;
    negados24h: number;
    alertasAbertos: number;
}

export interface RedeConfiavel {
    id: number;
    nome: string;
    faixa: string;
    criadaPor: string | null;
    criadaEm: string | null;
}

export interface RedesConfiaveis {
    meuIp: string | null;
    meuIpConfiavel: boolean;
    podeGerenciar: boolean;
    redes: RedeConfiavel[];
}

function parametros(filtros: FiltrosDeAuditoria, pagina?: number): URLSearchParams {
    const busca = new URLSearchParams();
    if (pagina !== undefined) busca.set("page", String(pagina));
    for (const [chave, valor] of Object.entries(filtros)) {
        if (valor) busca.set(chave, valor);
    }
    return busca;
}

export function carregarAuditoria(
    filtros: FiltrosDeAuditoria,
    pagina: number,
): Promise<PaginaDeAuditoria> {
    // O `obter` já prefixa /api.
    return obter<PaginaDeAuditoria>(
        `/auditoria?${parametros(filtros, pagina).toString()}`,
    );
}

export function carregarResumoDeAuditoria(): Promise<ResumoDeAuditoria> {
    return obter<ResumoDeAuditoria>("/auditoria/resumo");
}

/** Endereço do CSV com os filtros atuais: o navegador baixa com a sessão. */
export function enderecoDaExportacao(filtros: FiltrosDeAuditoria): string {
    return `/api/auditoria/exportar?${parametros(filtros).toString()}`;
}

export function conferirAlerta(id: number): Promise<{ data: RegistroDeAuditoria }> {
    return enviar<{ data: RegistroDeAuditoria }>(`/auditoria/${id}/conferir`, {});
}

export function carregarRedesConfiaveis(): Promise<RedesConfiaveis> {
    return obter<RedesConfiaveis>("/auditoria/redes");
}

export function salvarRedeConfiavel(dados: {
    nome: string;
    faixa: string;
}): Promise<{ id: number }> {
    return enviar<{ id: number }>("/auditoria/redes", dados);
}

export function removerRedeConfiavel(id: number): Promise<void> {
    return remover(`/auditoria/redes/${id}`);
}
