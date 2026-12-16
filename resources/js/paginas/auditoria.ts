/* =========================================================
   TELA AUDITORIA
   A trilha vem do servidor já filtrada e paginada. Clicar numa linha
   abre, logo abaixo, o antes e o depois de cada campo.
   ========================================================= */

import {
    carregarAuditoria,
    type AlteracaoDeAuditoria,
    type FiltrosDeAuditoria,
    type OrigemDeAuditoria,
    type RegistroDeAuditoria,
} from "../dados/auditoria.ts";
import type { CorTag } from "../dados/empresas.ts";
import { campo, dado, porId, selecao, todos } from "../comum/dom.ts";
import { escapar, plural } from "../comum/formato.ts";
import { iniciarPagina } from "../comum/shell.ts";

iniciarPagina("auditoria");

const corpo = porId("auditoriaLista");
const busca = campo("auditoriaBusca");
const acao = selecao("auditoriaAcao");
const entidade = selecao("auditoriaEntidade");
const origem = selecao("auditoriaOrigem");
const de = campo("auditoriaDe");
const ate = campo("auditoriaAte");

const corDaOrigem: Record<OrigemDeAuditoria, CorTag> = {
    Tela: "gray",
    Sofia: "purple",
};

/** Nomes de coluna em inglês que vêm do Laravel; o resto já é português. */
const ROTULOS: Record<string, string> = {
    name: "Nome",
    email: "E-mail",
    password: "Senha",
    area: "Área",
    descricao: "Descrição",
    responsavel: "Responsável",
    proximos_passos: "Próximos passos",
    decisoes: "Decisões",
    horario: "Horário",
    empresa_id: "Empresa",
    pasta_id: "Pasta",
};

let pagina = 1;
let registros: RegistroDeAuditoria[] = [];
let aberto: number | null = null;
let espera: number | undefined;

function filtros(): FiltrosDeAuditoria {
    return {
        busca: busca.value.trim(),
        acao: acao.value,
        entidade: entidade.value,
        origem: origem.value,
        de: de.value,
        ate: ate.value,
    };
}

function rotulo(campoAlterado: string): string {
    const texto = ROTULOS[campoAlterado] ?? campoAlterado.replace(/_/g, " ");
    return texto.charAt(0).toUpperCase() + texto.slice(1);
}

function valor(bruto: unknown): string {
    if (bruto === null || bruto === undefined || bruto === "") return "vazio";
    if (typeof bruto === "boolean") return bruto ? "sim" : "não";
    return String(bruto);
}

function detalhe(alteracoes: AlteracaoDeAuditoria[], acaoFeita: string): string {
    if (!alteracoes.length) {
        return `<p class="muted">Sem campos registrados para esta ação.</p>`;
    }

    const linhas = alteracoes.map((alteracao) => {
        const antes =
            acaoFeita === "alterou"
                ? `<span class="auditoria-antes">${escapar(valor(alteracao.antes))}</span> → `
                : "";
        const depois = acaoFeita === "excluiu" ? alteracao.antes : alteracao.depois;
        return `<dt>${escapar(rotulo(alteracao.campo))}</dt><dd>${antes}${escapar(valor(depois))}</dd>`;
    });

    return `<dl>${linhas.join("")}</dl>`;
}

function preencherEntidades(entidades: string[]): void {
    if (entidade.options.length > 1) return;
    entidade.insertAdjacentHTML(
        "beforeend",
        entidades
            .map((nome) => `<option value="${escapar(nome)}">${escapar(nome)}</option>`)
            .join(""),
    );
}

function renderLista(): void {
    corpo.innerHTML = registros.length
        ? registros
              .map((registro) => {
                  const linha = `
            <tr class="auditoria-linha" data-registro-id="${registro.id}" tabindex="0" aria-expanded="${aberto === registro.id}">
              <td>${escapar(registro.quando)}</td>
              <td>
                ${escapar(registro.autor)}
                <span class="auditoria-detalhe">${escapar(registro.autorArea ?? "Sem área")}</span>
              </td>
              <td>
                <span class="auditoria-frase">${escapar(registro.frase)}</span>
                <span class="auditoria-detalhe">${escapar(registro.entidade)}</span>
              </td>
              <td><span class="tag ${corDaOrigem[registro.origem] ?? "gray"}">${escapar(registro.origem)}</span></td>
            </tr>`;
                  const extra =
                      aberto === registro.id
                          ? `<tr class="auditoria-alteracoes"><td colspan="4">${detalhe(registro.alteracoes, registro.acao)}</td></tr>`
                          : "";
                  return linha + extra;
              })
              .join("")
        : `<tr><td colspan="4"><div class="empty-state">Nenhum registro encontrado com os filtros atuais.</div></td></tr>`;

    todos("[data-registro-id]", corpo).forEach((linha) => {
        const alternar = (): void => {
            const id = Number(dado(linha, "registroId"));
            aberto = aberto === id ? null : id;
            renderLista();
        };
        linha.addEventListener("click", alternar);
        linha.addEventListener("keydown", (evento) => {
            if (evento.key === "Enter") alternar();
        });
    });
}

async function carregar(): Promise<void> {
    let resposta: Awaited<ReturnType<typeof carregarAuditoria>>;
    try {
        resposta = await carregarAuditoria(filtros(), pagina);
    } catch (erro) {
        // Sem isso a tabela ficaria parada em "Carregando…" para sempre.
        const mensagem =
            erro instanceof Error ? erro.message : "Não foi possível carregar a trilha.";
        corpo.innerHTML = `<tr><td colspan="4"><div class="empty-state">${escapar(mensagem)}</div></td></tr>`;
        return;
    }
    registros = resposta.data;
    aberto = null;

    preencherEntidades(resposta.entidades);
    porId("auditoriaTotal").textContent = plural(
        resposta.meta.total,
        "registro",
        "registros",
    );

    const { current_page: atual, last_page: ultima } = resposta.meta;
    porId("auditoriaPaginacao").hidden = ultima <= 1;
    porId("auditoriaPagina").textContent = `Página ${atual} de ${ultima}`;
    porId<HTMLButtonElement>("auditoriaAnterior").disabled = atual <= 1;
    porId<HTMLButtonElement>("auditoriaProxima").disabled = atual >= ultima;

    renderLista();
}

function recomecar(): void {
    pagina = 1;
    void carregar();
}

// A busca vai ao servidor: espera a pessoa parar de digitar.
busca.addEventListener("input", () => {
    window.clearTimeout(espera);
    espera = window.setTimeout(recomecar, 300);
});

for (const controle of [acao, entidade, origem, de, ate]) {
    controle.addEventListener("change", recomecar);
}

porId("auditoriaFiltros").addEventListener("submit", (evento) => {
    evento.preventDefault();
    recomecar();
});

porId("auditoriaLimpar").addEventListener("click", () => {
    busca.value = "";
    acao.value = "";
    entidade.value = "";
    origem.value = "";
    de.value = "";
    ate.value = "";
    recomecar();
});

porId("auditoriaAnterior").addEventListener("click", () => {
    pagina = Math.max(1, pagina - 1);
    void carregar();
});

porId("auditoriaProxima").addEventListener("click", () => {
    pagina += 1;
    void carregar();
});

await carregar();
