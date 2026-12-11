/* =========================================================
   NOVOS CLIENTES E DISTRATOS
   Entradas e saídas da carteira por mês, e o registro de cada
   distrato com motivo e aprendizado.
   ========================================================= */

import { atualizar, enviar, obter, remover } from "../comum/api.ts";
import type { CorTag } from "./empresas.ts";
import type { Indicador, PeriodoGestao } from "./gestao.ts";

export interface EmpresaMovimentada {
    empresaId: string;
    nome: string;
    codigo: string | null;
    status: string;
    statusTag: CorTag;
}

export interface NovoCliente extends EmpresaMovimentada {
    /** Início do contrato, em AAAA-MM-DD. */
    desde: string;
}

export interface EmpresaParaDistrato extends EmpresaMovimentada {
    temDistrato: boolean;
}

export interface Distrato {
    id: number;
    empresaId: string;
    empresa: string | null;
    codigo: string | null;
    /** Em AAAA-MM-DD, que é o que o campo de data entende. */
    dataDistrato: string;
    motivo: string;
    detalhe: string | null;
    aprendizado: string | null;
    registradoPor: string | null;
}

export interface Movimentacao {
    periodo: string;
    rotulo: string;
    periodos: PeriodoGestao[];
    motivos: string[];
    indicadores: {
        novos: Indicador;
        distratos: Indicador;
        ativos: number;
        emAbertura: number;
        emDesligamento: number;
    };
    novos: NovoCliente[];
    emAbertura: EmpresaMovimentada[];
    /** Em desligamento e ainda sem distrato registrado. */
    semRegistro: EmpresaMovimentada[];
    distratosDoMes: Distrato[];
    /** Os 12 meses que terminam no mês escolhido, do mais recente ao mais antigo. */
    distratosDoAno: Distrato[];
    porMotivo: { motivo: string; total: number }[];
}

export interface DadosDeDistrato {
    empresaId: string;
    dataDistrato: string;
    motivo: string;
    detalhe: string;
    aprendizado: string;
}

export function carregarMovimentacao(periodo: string): Promise<Movimentacao> {
    return obter<Movimentacao>(`/movimentacao/${encodeURIComponent(periodo || "atual")}`);
}

export function carregarEmpresasParaDistrato(): Promise<EmpresaParaDistrato[]> {
    return obter<EmpresaParaDistrato[]>("/movimentacao/empresas");
}

export async function cadastrarDistrato(dados: DadosDeDistrato): Promise<Distrato> {
    const resposta = await enviar<{ data: Distrato }>("/distratos", dados);
    return resposta.data;
}

export async function salvarDistrato(id: number, dados: DadosDeDistrato): Promise<Distrato> {
    const resposta = await atualizar<{ data: Distrato }>(`/distratos/${id}`, dados);
    return resposta.data;
}

export function excluirDistrato(id: number): Promise<void> {
    return remover(`/distratos/${id}`);
}
