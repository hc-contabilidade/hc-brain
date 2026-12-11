/* =========================================================
   TELA NOVOS CLIENTES & DISTRATOS
   Um painel por mês: entradas pela data de início do contrato,
   empresas em abertura, desligamentos ainda sem registro e os
   distratos com motivo e aprendizado.
   ========================================================= */

import {
    cadastrarDistrato,
    carregarEmpresasParaDistrato,
    carregarMovimentacao,
    excluirDistrato,
    salvarDistrato,
    type DadosDeDistrato,
    type Distrato,
    type EmpresaMovimentada,
    type Movimentacao,
} from "../dados/movimentacao.ts";
import type { Indicador } from "../dados/gestao.ts";
import { dado, porId, selecao, todos } from "../comum/dom.ts";
import { atualizarSecao, observarEstado, obterSecao } from "../comum/estado.ts";
import { dataCurta, escapar, numero, percentual, plural } from "../comum/formato.ts";
import { abrirFormulario } from "../comum/formulario.ts";
import { desenharIcones, icone } from "../comum/icones.ts";
import { caminhoDaPagina } from "../comum/paginas.ts";
import { iniciarPagina } from "../comum/shell.ts";

iniciarPagina("movimentacao");

const filtroPeriodo = selecao("movimentacaoMonthFilter");
const MESES_CURTOS = ["jan", "fev", "mar", "abr", "mai", "jun", "jul", "ago", "set", "out", "nov", "dez"];

let dados: Movimentacao | null = null;

function mesCurto(periodo: string): string {
    const [ano, mes] = periodo.split("-");
    return `${MESES_CURTOS[Number(mes) - 1]}/${ano.slice(2)}`;
}

function variacao(indicador: Indicador): string {
    if (!indicador.anterior) {
        return `<span class="movimentacao-delta neutral">sem base no mês anterior</span>`;
    }

    const diferenca = ((indicador.atual - indicador.anterior) / indicador.anterior) * 100;
    const direcao = diferenca > 0 ? "up" : diferenca < 0 ? "down" : "neutral";
    const sinal = diferenca > 0 ? "+" : "";

    return `<span class="movimentacao-delta ${direcao}">${sinal}${percentual(diferenca)}</span><span>vs. mês anterior</span>`;
}

function serie(indicador: Indicador): string {
    const maximo = Math.max(1, ...indicador.serie.map((ponto) => ponto.valor));

    return `<div class="movimentacao-spark" aria-hidden="true">${indicador.serie
        .map(
            (ponto, indice) =>
                `<span class="movimentacao-spark-bar${indice === indicador.serie.length - 1 ? " current" : ""}" style="height:${Math.max(4, (ponto.valor / maximo) * 100)}%" title="${escapar(`${mesCurto(ponto.periodo)}: ${numero(ponto.valor)}`)}"></span>`,
        )
        .join("")}</div>`;
}

function cartaoComSerie(rotulo: string, indicador: Indicador): string {
    return `<div class="movimentacao-kpi">
      <span class="movimentacao-kpi-label">${escapar(rotulo)}</span>
      <strong class="movimentacao-kpi-value">${numero(indicador.atual)}</strong>
      <div class="movimentacao-kpi-foot">${variacao(indicador)}</div>
      ${serie(indicador)}
    </div>`;
}

function cartao(rotulo: string, valor: number, apoio: string): string {
    return `<div class="movimentacao-kpi">
      <span class="movimentacao-kpi-label">${escapar(rotulo)}</span>
      <strong class="movimentacao-kpi-value">${numero(valor)}</strong>
      <div class="movimentacao-kpi-foot"><span>${escapar(apoio)}</span></div>
    </div>`;
}

function linkDaEmpresa(empresaId: string, nome: string): string {
    return `<a href="${escapar(caminhoDaPagina("cliente", { id: empresaId }))}">${escapar(nome)}</a>`;
}

function linhaDeEmpresa(empresa: EmpresaMovimentada, detalhe: string, acao = ""): string {
    return `<div class="movimentacao-item">
      <div class="movimentacao-item-copy">
        <strong>${linkDaEmpresa(empresa.empresaId, empresa.nome)}</strong>
        <small>${empresa.codigo ? `Código ${escapar(empresa.codigo)} · ` : ""}${escapar(detalhe)}</small>
      </div>
      <span class="tag ${empresa.statusTag}">${escapar(empresa.status)}</span>
      ${acao}
    </div>`;
}

function listaOuVazio(itens: string[], vazio: string): string {
    return itens.length ? itens.join("") : `<div class="empty-state">${escapar(vazio)}</div>`;
}

function render(movimentacao: Movimentacao): void {
    const { indicadores } = movimentacao;

    porId("movimentacaoKpis").innerHTML = [
        cartaoComSerie("Novos clientes", indicadores.novos),
        cartaoComSerie("Distratos", indicadores.distratos),
        cartao("Clientes ativos", indicadores.ativos, "situação atual"),
        cartao("Em abertura", indicadores.emAbertura, "onboarding em curso"),
        cartao("Em desligamento", indicadores.emDesligamento, `${numero(movimentacao.semRegistro.length)} sem registro`),
    ].join("");

    porId("novosCount").textContent = plural(movimentacao.novos.length, "cliente", "clientes");
    porId("novosLista").innerHTML = listaOuVazio(
        movimentacao.novos.map((novo) => linhaDeEmpresa(novo, `Contrato desde ${dataCurta(novo.desde)}`)),
        `Nenhum contrato começou em ${movimentacao.rotulo}.`,
    );

    porId("aberturaCount").textContent = plural(movimentacao.emAbertura.length, "empresa", "empresas");
    porId("aberturaLista").innerHTML = listaOuVazio(
        movimentacao.emAbertura.map((empresa) => linhaDeEmpresa(empresa, "Em abertura")),
        "Nenhuma empresa em abertura agora.",
    );

    porId("semRegistroCount").textContent = plural(movimentacao.semRegistro.length, "empresa", "empresas");
    porId("semRegistroLista").innerHTML = listaOuVazio(
        movimentacao.semRegistro.map((empresa) =>
            linhaDeEmpresa(
                empresa,
                "Falta registrar o motivo",
                `<button class="secondary movimentacao-registrar" type="button" data-registrar="${escapar(empresa.empresaId)}">Registrar</button>`,
            ),
        ),
        "Todo desligamento já tem o distrato registrado.",
    );

    const maiorMotivo = Math.max(1, ...movimentacao.porMotivo.map((item) => item.total));
    porId("motivosBarras").innerHTML = movimentacao.porMotivo.length
        ? movimentacao.porMotivo
              .map(
                  (item) => `
        <div class="movimentacao-bar-row">
          <span>${escapar(item.motivo)}</span>
          <div class="movimentacao-bar-track"><div class="movimentacao-bar-fill" style="width:${(item.total / maiorMotivo) * 100}%"></div></div>
          <strong>${numero(item.total)}</strong>
        </div>`,
              )
              .join("")
        : `<div class="empty-state">Nenhum distrato registrado nos últimos 12 meses.</div>`;

    porId("distratosCount").textContent = plural(movimentacao.distratosDoAno.length, "distrato", "distratos");
    porId("distratosLista").innerHTML = listaOuVazio(
        movimentacao.distratosDoAno.map(cartaoDeDistrato),
        "Nenhum distrato registrado nos últimos 12 meses.",
    );

    const pagina = porId("movimentacao");
    todos("[data-registrar]", pagina).forEach((botao) => {
        botao.addEventListener("click", () => void abrirFormularioDe(undefined, dado(botao, "registrar")));
    });
    todos("[data-distrato-id]", pagina).forEach((cartaoDistrato) => {
        cartaoDistrato.addEventListener("click", (evento) => {
            if ((evento.target as HTMLElement).closest("a")) return;
            const distrato = movimentacao.distratosDoAno.find(
                (registro) => String(registro.id) === dado(cartaoDistrato, "distratoId"),
            );
            if (distrato) void abrirFormularioDe(distrato);
        });
    });

    desenharIcones(pagina);
}

function cartaoDeDistrato(distrato: Distrato): string {
    return `<article class="movimentacao-distrato" data-distrato-id="${distrato.id}">
      <div class="movimentacao-distrato-top">
        <div>
          <h3>${linkDaEmpresa(distrato.empresaId, distrato.empresa ?? distrato.empresaId)}</h3>
          <small>${dataCurta(distrato.dataDistrato)}${distrato.codigo ? ` · Código ${escapar(distrato.codigo)}` : ""}${distrato.registradoPor ? ` · por ${escapar(distrato.registradoPor)}` : ""}</small>
        </div>
        <span class="tag red">${escapar(distrato.motivo)}</span>
      </div>
      ${distrato.detalhe ? `<p>${escapar(distrato.detalhe)}</p>` : ""}
      ${
          distrato.aprendizado
              ? `<div class="movimentacao-aprendizado">${icone("lightbulb")}<p>${escapar(distrato.aprendizado)}</p></div>`
              : `<div class="movimentacao-aprendizado vazio">${icone("lightbulb")}<p>Sem aprendizado registrado.</p></div>`
      }
    </article>`;
}

/** `toISOString` é em UTC: à noite no Brasil ele já daria o dia seguinte. */
function hojeLocal(): string {
    const hoje = new Date();
    const mes = String(hoje.getMonth() + 1).padStart(2, "0");
    const dia = String(hoje.getDate()).padStart(2, "0");
    return `${hoje.getFullYear()}-${mes}-${dia}`;
}

async function abrirFormularioDe(distrato?: Distrato, empresaId?: string): Promise<void> {
    if (!dados) return;

    const empresas = await carregarEmpresasParaDistrato();
    const escolhida = distrato?.empresaId ?? empresaId ?? "";
    const opcoesDeEmpresa = empresas
        .filter((empresa) => !empresa.temDistrato || empresa.empresaId === escolhida)
        .map((empresa) => ({
            valor: empresa.empresaId,
            rotulo: `${empresa.nome}${empresa.codigo ? ` (${empresa.codigo})` : ""} — ${empresa.status}`,
        }));

    const salvou = await abrirFormulario({
        titulo: distrato ? "Editar distrato" : "Registrar distrato",
        descricao: "O status da empresa continua vindo da automação. Aqui fica o porquê da saída e o que a HC aprende com ela.",
        campos: [
            {
                nome: "empresaId",
                rotulo: "Empresa",
                tipo: "selecao",
                valor: escolhida,
                opcoes: [{ valor: "", rotulo: "Escolha a empresa" }, ...opcoesDeEmpresa],
                obrigatorio: true,
                largo: true,
            },
            {
                nome: "dataDistrato",
                rotulo: "Data do distrato",
                tipo: "data",
                valor: distrato?.dataDistrato ?? hojeLocal(),
                obrigatorio: true,
            },
            {
                nome: "motivo",
                rotulo: "Motivo principal",
                tipo: "selecao",
                valor: distrato?.motivo ?? dados.motivos[0],
                opcoes: dados.motivos.map((motivo) => ({ valor: motivo, rotulo: motivo })),
                obrigatorio: true,
            },
            {
                nome: "detalhe",
                rotulo: "O que aconteceu",
                tipo: "longo",
                valor: distrato?.detalhe ?? "",
                largo: true,
            },
            {
                nome: "aprendizado",
                rotulo: "Aprendizado",
                tipo: "longo",
                valor: distrato?.aprendizado ?? "",
                dica: "O que a HC pode mudar para evitar uma saída parecida.",
                largo: true,
            },
        ],
        excluir: distrato
            ? {
                  confirmacao: `Excluir o distrato de "${distrato.empresa ?? distrato.empresaId}"? Essa ação não pode ser desfeita.`,
                  aoExcluir: () => excluirDistrato(distrato.id),
              }
            : undefined,
        async aoSalvar(valores) {
            const dadosDoDistrato: DadosDeDistrato = {
                empresaId: valores.texto("empresaId"),
                dataDistrato: valores.texto("dataDistrato"),
                motivo: valores.texto("motivo"),
                detalhe: valores.texto("detalhe"),
                aprendizado: valores.texto("aprendizado"),
            };
            await (distrato ? salvarDistrato(distrato.id, dadosDoDistrato) : cadastrarDistrato(dadosDoDistrato));
        },
    });

    if (salvou) await carregarEExibir();
}

async function carregarEExibir(): Promise<void> {
    dados = await carregarMovimentacao(obterSecao("movimentacao").periodo);

    if (!filtroPeriodo.options.length) {
        filtroPeriodo.innerHTML = dados.periodos
            .map(({ id, rotulo }) => `<option value="${id}">${escapar(rotulo)}</option>`)
            .join("");
    }
    filtroPeriodo.value = dados.periodo;

    render(dados);
}

filtroPeriodo.addEventListener("change", () =>
    atualizarSecao("movimentacao", { periodo: filtroPeriodo.value }),
);

porId("novoDistrato").addEventListener("click", () => void abrirFormularioDe());

observarEstado(["movimentacao"], () => {
    void carregarEExibir();
});

await carregarEExibir();
