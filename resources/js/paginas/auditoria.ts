/* =========================================================
   TELA AUDITORIA
   Três partes: a trilha (tudo o que aconteceu), os alertas (acessos
   fora do esperado, para conferir) e as redes confiáveis (de onde o
   acesso é esperado). Clicar numa linha abre, logo abaixo, os
   detalhes técnicos e o antes e o depois de cada campo.
   ========================================================= */

import {
    carregarAuditoria,
    carregarRedesConfiaveis,
    carregarResumoDeAuditoria,
    conferirAlerta,
    enderecoDaExportacao,
    removerRedeConfiavel,
    salvarRedeConfiavel,
    type AcaoDeAuditoria,
    type AlteracaoDeAuditoria,
    type FiltrosDeAuditoria,
    type OrigemDeAuditoria,
    type RedesConfiaveis,
    type RegistroDeAuditoria,
    type ResumoDeAuditoria,
} from "../dados/auditoria.ts";
import type { CorTag } from "../dados/empresas.ts";
import { ErroDeApi } from "../comum/api.ts";
import { alvoMaisProximo, campo, dado, porId, selecao, todos } from "../comum/dom.ts";
import { abrirFormulario, confirmarAcao } from "../comum/formulario.ts";
import { escapar, plural } from "../comum/formato.ts";
import { desenharIcones, icone } from "../comum/icones.ts";
import { showModal } from "../comum/modal.ts";
import { iniciarPagina } from "../comum/shell.ts";

iniciarPagina("auditoria");

type Aba = "trilha" | "alertas" | "redes";

const corpo = porId("auditoriaLista");
const busca = campo("auditoriaBusca");
const acao = selecao("auditoriaAcao");
const entidade = selecao("auditoriaEntidade");
const origem = selecao("auditoriaOrigem");
const ip = campo("auditoriaIp");
const de = campo("auditoriaDe");
const ate = campo("auditoriaAte");
const exportar = porId<HTMLAnchorElement>("auditoriaExportar");
const painelTrilha = porId("auditoriaPainelTrilha");
const painelRedes = porId("auditoriaPainelRedes");
const resumo = porId("auditoriaResumo");
const contadorAlertas = porId("auditoriaContadorAlertas");

const COLUNAS = 7;

const corDaOrigem: Record<OrigemDeAuditoria, CorTag> = {
    Tela: "gray",
    Sofia: "purple",
};

/** Rótulo curto e cor de cada ação na coluna "Evento". */
const ACOES: Record<AcaoDeAuditoria, { rotulo: string; cor: CorTag }> = {
    criou: { rotulo: "Criação", cor: "green" },
    alterou: { rotulo: "Alteração", cor: "blue" },
    excluiu: { rotulo: "Exclusão", cor: "red" },
    abriu: { rotulo: "Documento aberto", cor: "gray" },
    acessou: { rotulo: "Tela aberta", cor: "gray" },
    negado: { rotulo: "Acesso negado", cor: "red" },
    entrou: { rotulo: "Entrada", cor: "green" },
    saiu: { rotulo: "Saída", cor: "gray" },
    falhou: { rotulo: "Senha errada", cor: "yellow" },
    exportou: { rotulo: "Exportação", cor: "purple" },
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

let aba: Aba = "trilha";
let pagina = 1;
let registros: RegistroDeAuditoria[] = [];
let aberto: number | null = null;
let espera: number | undefined;
let redes: RedesConfiaveis | null = null;

function filtros(): FiltrosDeAuditoria {
    return {
        busca: busca.value.trim(),
        acao: acao.value,
        entidade: entidade.value,
        origem: origem.value,
        ip: ip.value.trim(),
        alertas: aba === "alertas" ? "todos" : "",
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

/** O identificador inteiro é longo demais para a tabela; o começo basta para comparar. */
function dispositivoCurto(dispositivo: string | null): string {
    return dispositivo ? dispositivo.slice(0, 8) : "—";
}

function alteracoesHtml(alteracoes: AlteracaoDeAuditoria[], acaoFeita: string): string {
    if (!alteracoes.length) return "";

    const linhas = alteracoes.map((alteracao) => {
        const antes =
            acaoFeita === "alterou"
                ? `<span class="auditoria-antes">${escapar(valor(alteracao.antes))}</span> → `
                : "";
        const depois = acaoFeita === "excluiu" ? alteracao.antes : alteracao.depois;
        return `<dt>${escapar(rotulo(alteracao.campo))}</dt><dd>${antes}${escapar(valor(depois))}</dd>`;
    });

    return `<h3>Campos</h3><dl>${linhas.join("")}</dl>`;
}

function detalheTecnico(registro: RegistroDeAuditoria): string {
    const itens: [string, string | null][] = [
        ["Data e hora", `${registro.quando} (Brasília)`],
        [
            "Pessoa",
            registro.autorArea
                ? `${registro.autor} · ${registro.autorArea}`
                : registro.autor,
        ],
        [
            "Método e rota",
            registro.rota ? `${registro.metodo ?? ""} ${registro.rota}`.trim() : null,
        ],
        ["Função", registro.funcao],
        ["IP", registro.ip],
        ["Navegador", registro.navegador],
        ["Navegador (completo)", registro.userAgent],
        ["Dispositivo", registro.dispositivo],
    ];

    const linhas = itens
        .map(
            ([nome, conteudo]) =>
                `<dt>${escapar(nome)}</dt><dd>${conteudo ? escapar(conteudo) : `<span class="muted">não registrado</span>`}</dd>`,
        )
        .join("");

    return `<h3>Detalhes técnicos</h3><dl>${linhas}</dl>`;
}

function alertaHtml(registro: RegistroDeAuditoria): string {
    if (!registro.alerta) return "";

    const situacao = registro.alertaConferidoEm
        ? `<span class="auditoria-conferido">${icone("check")} Conferido por ${escapar(registro.alertaConferidoPor ?? "—")} em ${escapar(registro.alertaConferidoEm)}</span>`
        : `<button type="button" class="secondary" data-conferir="${registro.id}">${icone("check")} Marcar como conferido</button>`;

    return `
      <div class="auditoria-alerta-caixa">
        ${icone("circle-alert")}
        <div>
          <strong>${escapar(registro.alerta)}</strong>
          <p>Se foi a própria pessoa (em casa, no celular, viajando), marque como conferido.</p>
        </div>
        ${situacao}
      </div>
    `;
}

function linhaHtml(registro: RegistroDeAuditoria): string {
    const evento = ACOES[registro.acao] ?? {
        rotulo: registro.acao,
        cor: "gray" as CorTag,
    };
    const alertaAberto = registro.alerta !== null && registro.alertaConferidoEm === null;
    const classe = alertaAberto ? " auditoria-linha-alerta" : "";
    const sinal = registro.alerta
        ? `<span class="auditoria-sinal${alertaAberto ? "" : " conferido"}" title="${escapar(registro.alerta)}">${icone("circle-alert")}</span>`
        : "";

    return `
      <tr class="auditoria-linha${classe}" data-registro-id="${registro.id}" tabindex="0" aria-expanded="${aberto === registro.id}">
        <td class="auditoria-quando">${escapar(registro.quando)}</td>
        <td>
          ${escapar(registro.autor)}
          <span class="auditoria-detalhe">${escapar(registro.autorArea ?? "Sem área")}</span>
        </td>
        <td>
          <span class="auditoria-evento">${sinal}<span class="tag ${evento.cor}">${escapar(evento.rotulo)}</span></span>
          <span class="auditoria-frase">${escapar(registro.frase)}</span>
        </td>
        <td class="auditoria-tecnico">
          ${registro.rota ? `<code>${escapar(`${registro.metodo ?? ""} ${registro.rota}`.trim())}</code>` : `<span class="muted">—</span>`}
          ${registro.funcao ? `<span class="auditoria-detalhe">${escapar(registro.funcao)}</span>` : ""}
        </td>
        <td class="auditoria-tecnico"><code>${escapar(registro.ip ?? "—")}</code></td>
        <td>
          ${escapar(registro.navegador ?? "—")}
          <span class="auditoria-detalhe" title="Identificador do dispositivo">${escapar(dispositivoCurto(registro.dispositivo))}</span>
        </td>
        <td><span class="tag ${corDaOrigem[registro.origem] ?? "gray"}">${escapar(registro.origem)}</span></td>
      </tr>`;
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
    const vazio =
        aba === "alertas"
            ? "Nenhum alerta com os filtros atuais."
            : "Nenhum registro encontrado com os filtros atuais.";

    corpo.innerHTML = registros.length
        ? registros
              .map((registro) => {
                  const extra =
                      aberto === registro.id
                          ? `<tr class="auditoria-alteracoes"><td colspan="${COLUNAS}">
                               ${alertaHtml(registro)}
                               <div class="auditoria-detalhes">
                                 <div>${detalheTecnico(registro)}</div>
                                 <div>${alteracoesHtml(registro.alteracoes, registro.acao) || `<h3>Campos</h3><p class="muted">Sem campos registrados para esta ação.</p>`}</div>
                               </div>
                             </td></tr>`
                          : "";
                  return linhaHtml(registro) + extra;
              })
              .join("")
        : `<tr><td colspan="${COLUNAS}"><div class="empty-state">${vazio}</div></td></tr>`;

    desenharIcones(corpo);
}

function alternarLinha(linha: HTMLElement): void {
    const id = Number(dado(linha, "registroId"));
    aberto = aberto === id ? null : id;
    renderLista();
}

corpo.addEventListener("click", (evento) => {
    const conferir = alvoMaisProximo<HTMLButtonElement>(evento, "[data-conferir]");
    if (conferir) {
        void marcarConferido(conferir);
        return;
    }
    const linha = alvoMaisProximo(evento, "[data-registro-id]");
    if (linha) alternarLinha(linha);
});

corpo.addEventListener("keydown", (evento) => {
    if (evento.key !== "Enter") return;
    const linha = alvoMaisProximo(evento, "[data-registro-id]");
    if (linha) alternarLinha(linha);
});

async function marcarConferido(botao: HTMLButtonElement): Promise<void> {
    botao.disabled = true;
    try {
        const { data } = await conferirAlerta(Number(dado(botao, "conferir")));
        registros = registros.map((registro) =>
            registro.id === data.id ? data : registro,
        );
        renderLista();
        void carregarResumo();
    } catch (erro) {
        botao.disabled = false;
        showModal(
            "Não foi possível conferir o alerta",
            erro instanceof ErroDeApi ? erro.message : "Tente novamente em instantes.",
        );
    }
}

function cartao(titulo: string, numero: number, nota: string, destaque = false): string {
    return `
      <div class="metric auditoria-cartao${destaque ? " destaque" : ""}">
        <span class="auditoria-cartao-titulo">${escapar(titulo)}</span>
        <strong>${numero.toLocaleString("pt-BR")}</strong>
        <span class="auditoria-detalhe">${escapar(nota)}</span>
      </div>`;
}

function renderResumo(dados: ResumoDeAuditoria): void {
    resumo.innerHTML = [
        cartao(
            "Eventos hoje",
            dados.eventosHoje,
            plural(dados.pessoasHoje, "pessoa", "pessoas"),
        ),
        cartao(
            "Entradas hoje",
            dados.entradasHoje,
            plural(dados.ipsHoje, "IP diferente", "IPs diferentes"),
        ),
        cartao(
            "Senhas erradas",
            dados.falhasDeLogin24h,
            "nas últimas 24 horas",
            dados.falhasDeLogin24h > 0,
        ),
        cartao(
            "Acessos negados",
            dados.negados24h,
            "nas últimas 24 horas",
            dados.negados24h > 0,
        ),
        cartao(
            "Alertas em aberto",
            dados.alertasAbertos,
            "para conferir",
            dados.alertasAbertos > 0,
        ),
    ].join("");

    contadorAlertas.hidden = dados.alertasAbertos === 0;
    contadorAlertas.textContent = String(dados.alertasAbertos);
}

async function carregarResumo(): Promise<void> {
    try {
        renderResumo(await carregarResumoDeAuditoria());
    } catch {
        resumo.innerHTML = `<div class="estado-erro">Não foi possível carregar o resumo.</div>`;
    }
}

async function carregar(): Promise<void> {
    exportar.href = enderecoDaExportacao(filtros());

    let resposta: Awaited<ReturnType<typeof carregarAuditoria>>;
    try {
        resposta = await carregarAuditoria(filtros(), pagina);
    } catch (erro) {
        // Sem isso a tabela ficaria parada em "Carregando…" para sempre.
        const mensagem =
            erro instanceof Error ? erro.message : "Não foi possível carregar a trilha.";
        corpo.innerHTML = `<tr><td colspan="${COLUNAS}"><div class="empty-state">${escapar(mensagem)}</div></td></tr>`;
        return;
    }
    registros = resposta.data;
    aberto = null;

    preencherEntidades(resposta.entidades);
    porId("auditoriaTotal").textContent =
        aba === "alertas"
            ? plural(resposta.meta.total, "alerta", "alertas")
            : plural(resposta.meta.total, "registro", "registros");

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

/* ---------- Redes confiáveis ---------- */

function renderRedes(): void {
    if (!redes) return;

    porId("auditoriaMeuIp").innerHTML = redes.meuIp
        ? `Você está acessando do IP <code>${escapar(redes.meuIp)}</code> — ${
              redes.meuIpConfiavel
                  ? `<span class="tag green">rede confiável</span>`
                  : `<span class="tag yellow">fora das redes cadastradas</span>`
          }`
        : "Não foi possível identificar o seu IP.";

    porId("auditoriaNovaRede").hidden = !redes.podeGerenciar;

    const lista = porId("auditoriaRedes");
    if (!redes.podeGerenciar) {
        lista.innerHTML = `<p class="muted">Só o Desenvolvedor e a Gestão veem e cuidam da lista de redes.</p>`;
        return;
    }

    lista.innerHTML = redes.redes.length
        ? `<table class="tabela">
             <thead><tr><th>Nome</th><th>IP ou faixa</th><th>Cadastrada por</th><th></th></tr></thead>
             <tbody>${redes.redes
                 .map(
                     (rede) => `
                <tr>
                  <td>${escapar(rede.nome)}</td>
                  <td><code>${escapar(rede.faixa)}</code></td>
                  <td>${escapar(rede.criadaPor ?? "—")}<span class="auditoria-detalhe">${escapar(rede.criadaEm ?? "")}</span></td>
                  <td class="auditoria-acoes-rede">
                    <button type="button" class="icon-button" data-remover-rede="${rede.id}" aria-label="Remover a rede ${escapar(rede.nome)}">${icone("trash-2")}</button>
                  </td>
                </tr>`,
                 )
                 .join("")}</tbody>
           </table>`
        : `<div class="empty-state">Nenhuma rede cadastrada: hoje o IP não gera alerta. Cadastre o IP do escritório para começar.</div>`;

    desenharIcones(lista);
}

async function carregarRedes(): Promise<void> {
    try {
        redes = await carregarRedesConfiaveis();
        renderRedes();
    } catch {
        porId("auditoriaRedes").innerHTML =
            `<div class="estado-erro">Não foi possível carregar as redes.</div>`;
    }
}

porId("auditoriaNovaRede").addEventListener("click", async () => {
    const salvou = await abrirFormulario({
        titulo: "Adicionar rede confiável",
        descricao:
            "Um IP (189.10.20.30) ou uma faixa (189.10.20.0/24). O IP do escritório é o IP público da internet de lá.",
        campos: [
            { nome: "nome", rotulo: "Nome", valor: "Escritório", obrigatorio: true },
            {
                nome: "faixa",
                rotulo: "IP ou faixa",
                valor: redes?.meuIp ?? "",
                obrigatorio: true,
                dica: "Já vem com o IP de onde você está acessando agora.",
            },
        ],
        confirmar: "Adicionar",
        async aoSalvar(valores) {
            await salvarRedeConfiavel({
                nome: valores.texto("nome"),
                faixa: valores.texto("faixa"),
            });
        },
    });
    if (salvou) void carregarRedes();
});

porId("auditoriaRedes").addEventListener("click", async (evento) => {
    const botao = alvoMaisProximo<HTMLButtonElement>(evento, "[data-remover-rede]");
    if (!botao) return;

    const id = Number(dado(botao, "removerRede"));
    const rede = redes?.redes.find((item) => item.id === id);
    const confirmou = await confirmarAcao(
        "Remover rede confiável",
        `Acessos de ${rede?.faixa ?? "esta rede"} passarão a gerar alerta.`,
        "Remover",
    );
    if (!confirmou) return;

    try {
        await removerRedeConfiavel(id);
        void carregarRedes();
    } catch (erro) {
        showModal(
            "Não foi possível remover a rede",
            erro instanceof ErroDeApi ? erro.message : "Tente novamente em instantes.",
        );
    }
});

/* ---------- Abas ---------- */

function trocarAba(nova: Aba): void {
    aba = nova;
    todos<HTMLButtonElement>("[data-aba]").forEach((botao) => {
        const ativa = dado(botao, "aba") === nova;
        botao.classList.toggle("active", ativa);
        botao.setAttribute("aria-selected", String(ativa));
    });

    painelTrilha.hidden = nova === "redes";
    painelRedes.hidden = nova !== "redes";

    if (nova === "redes") {
        void carregarRedes();
        return;
    }

    porId("auditoriaTituloLista").textContent = nova === "alertas" ? "Alertas" : "Trilha";
    porId("auditoriaDescricaoLista").textContent =
        nova === "alertas"
            ? "Acessos fora do esperado: IP fora das redes confiáveis, dispositivo novo e senha errada repetida."
            : "Do mais recente ao mais antigo. Clique numa linha para ver todos os detalhes.";
    recomecar();
}

todos<HTMLButtonElement>("[data-aba]").forEach((botao) => {
    botao.addEventListener("click", () => trocarAba(dado(botao, "aba") as Aba));
});

/* ---------- Filtros ---------- */

// A busca vai ao servidor: espera a pessoa parar de digitar.
for (const texto of [busca, ip]) {
    texto.addEventListener("input", () => {
        window.clearTimeout(espera);
        espera = window.setTimeout(recomecar, 300);
    });
}

for (const controle of [acao, entidade, origem, de, ate]) {
    controle.addEventListener("change", recomecar);
}

porId("auditoriaFiltros").addEventListener("submit", (evento) => {
    evento.preventDefault();
    recomecar();
});

porId("auditoriaLimpar").addEventListener("click", () => {
    for (const controle of [busca, ip, de, ate]) controle.value = "";
    for (const controle of [acao, entidade, origem]) controle.value = "";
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

void carregarResumo();
await carregar();
