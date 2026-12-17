/* =========================================================
   TELA SOFIA (IA)
   Vários chats, como um assistente de verdade: a lista fica na
   lateral, um chat novo começa em branco e a conversa aberta
   continua no navegador — inclusive em outra aba.

   O microfone dita a pergunta. Se o navegador reconhece voz, o
   texto cai no campo quando o ditado para, dá para editar e
   retomar de onde ficou. Se não reconhece, o áudio vai para o
   servidor e volta transcrito. Quando não há nenhum dos dois
   caminhos, a tela nem oferece o áudio: o microfone fica
   desabilitado e explica o que fazer, em vez de falhar depois do
   clique.

   A conversa por voz é o ditado em ciclo: ouvir, perguntar, falar
   a resposta em voz alta e voltar a ouvir. Ela toma a tela inteira,
   com uma esfera que se move conforme o estado — não há o que ler
   nem onde clicar enquanto se fala. Ouvir a resposta usa
   só a síntese de fala, que existe em todo navegador moderno —
   por isso o botão "Ouvir" das respostas funciona mesmo onde o
   reconhecimento não existe.
   ========================================================= */

import { ErroDeApi } from "../comum/api.ts";
import {
    apagarConversaSofia,
    carregarConversasSofia,
    carregarSugestoes,
    enviarAudioSofia,
    foiInterrompida,
    historicoDaConversa,
    importarConversasSofia,
    perguntarSofia,
    tituloDaConversa,
    vozDaSofiaEmAudio,
    type AutorMensagem,
    type ConversaSofia,
    type MensagemSofia,
} from "../dados/sofia.ts";
import { combina, termoDeBusca } from "../comum/busca.ts";
import { alvoMaisProximo, campo, dado, porId, talvez, todos } from "../comum/dom.ts";
import {
    atualizarSecao,
    observarEstado,
    obterSecao,
    type ModoSofia,
} from "../comum/estado.ts";
import { escapar } from "../comum/formato.ts";
import { confirmarAcao } from "../comum/formulario.ts";
import { desenharIcones, icone, iconeSeguro } from "../comum/icones.ts";
import { htmlDeMarkdown, textoParaFala } from "../comum/markdown.ts";
import { iniciarPagina } from "../comum/shell.ts";

interface ModeloSofia {
    id: string;
    rotulo: string;
    subtitulo: string;
    provedor: string;
    provedorNome?: string;
}

/** O reconhecimento de voz não é padrão em todos os navegadores. */
interface AlternativaDeVoz {
    transcript: string;
}

interface ResultadoDeVoz {
    isFinal: boolean;
    readonly length: number;
    [indice: number]: AlternativaDeVoz;
}

interface EventoDeVoz {
    resultIndex: number;
    results: ArrayLike<ResultadoDeVoz>;
}

interface ErroDeVoz {
    error: string;
}

interface ReconhecimentoDeVoz {
    lang: string;
    continuous: boolean;
    interimResults: boolean;
    onresult: ((evento: EventoDeVoz) => void) | null;
    onerror: ((evento: ErroDeVoz) => void) | null;
    onend: (() => void) | null;
    start(): void;
    stop(): void;
    abort(): void;
}

type ConstrutorDeReconhecimento = new () => ReconhecimentoDeVoz;

type ModoGravacao = "fala" | "arquivo";

/** Os três momentos do ciclo da conversa por voz. */
type EstadoDeVoz = "ouvindo" | "pensando" | "falando";

const LIMITE_GRAVACAO_MS = 120_000;

/** Silêncios seguidos antes de sair sozinha da conversa por voz. */
const LIMITE_DE_SILENCIOS = 3;

const usuario = iniciarPagina("sofia-ia");

const tela = porId("sofiaTela");
const coluna = porId("sofiaColuna");
const lista = porId("sofiaConversas");
const titulo = porId("sofiaTituloConversa");
const chat = porId("chat");
const boasVindas = porId("sofiaWelcome");
const boasVindasTexto = porId("sofiaWelcomeTexto");
const entrada = porId<HTMLTextAreaElement>("question");
const envio = porId<HTMLButtonElement>("sofiaSend");
const micWrap = porId("sofiaMicWrap");
const micBtn = porId<HTMLButtonElement>("sofiaMicBtn");
const anexarBtn = porId<HTMLButtonElement>("sofiaAttachBtn");
const anexo = porId("sofiaAttachment");
const anexoNome = porId("sofiaAttachmentName");
const arquivos = campo("sofiaFileInput");
const modoPesquisa = porId("sofiaSearchMode");
const modoBase = porId("sofiaComputerMode");
const fundoHistorico = porId("sofiaHistoricoFundo");
const buscaWrap = porId("sofiaBuscaWrap");
const buscaChats = porId<HTMLInputElement>("sofiaBuscaChats");
const gravacao = porId("sofiaGravacao");
const gravacaoEstado = porId("sofiaGravacaoEstado");
const gravacaoTempo = porId("sofiaGravacaoTempo");
const gravacaoParcial = porId("sofiaGravacaoParcial");
const gravacaoParar = porId<HTMLButtonElement>("sofiaGravacaoParar");
const gravacaoEnviar = porId<HTMLButtonElement>("sofiaGravacaoEnviar");
const vozWrap = porId("sofiaVozWrap");
const vozBtn = porId<HTMLButtonElement>("sofiaVozBtn");
const vozTela = porId("sofiaVozTela");
const vozFechar = porId<HTMLButtonElement>("sofiaVozFechar");
const vozEstado = porId("sofiaVozEstado");
const vozParcial = porId("sofiaVozParcial");
const vozInterromper = porId<HTMLButtonElement>("sofiaVozInterromper");
const esfera = porId("sofiaEsfera");
const dicaVoz = porId("sofiaDicaVoz");
const aviso = porId("sofiaAviso");
const parar = porId<HTMLButtonElement>("sofiaParar");
const irAoFim = porId<HTMLButtonElement>("sofiaIrAoFim");
const statusDaResposta = porId("sofiaStatus");
const sugestoes = porId("sofiaSugestoes");
const compor = porId("sofiaCompose");

/** Distância do fim (px) em que a conversa ainda conta como "acompanhando". */
const MARGEM_DO_FIM = 80;

/* Os dois caminhos do áudio, decididos antes do primeiro clique: ditar no
   próprio navegador, ou mandar o arquivo para o servidor transcrever. */
const transcricaoNoServidor = dado(tela, "transcricaoServidor") === "1";
const ditadoNoNavegador = reconhecimentoDisponivel() !== null;
const audioDisponivel = ditadoNoNavegador || transcricaoNoServidor;

/* Com a voz do ElevenLabs configurada no servidor, a Sofia fala com ela; se
   ela falhar (créditos do mês acabaram, por exemplo), cai para a voz do
   navegador sem a pessoa precisar fazer nada. */
let vozElevenLabs = dado(tela, "vozElevenlabs") === "1";

const modelosSofia: ModeloSofia[] = lerModelos(dado(tela, "modelos"));
const modeloPadraoServidor = dado(tela, "modeloPadrao");

const modeloBtn = porId<HTMLButtonElement>("sofiaModelBtn");
const modeloNome = porId("sofiaModeloNome");
const modeloDetalhe = porId("sofiaModeloDetalhe");
const modeloLista = porId("sofiaModeloLista");
const modeloOpcoes = porId("sofiaModeloOpcoes");
const modeloBusca = porId<HTMLInputElement>("sofiaModeloBusca");
const modeloWrap = porId("sofiaModeloWrap");

/* A síntese de fala é independente do reconhecimento: o Firefox não ouve,
   mas fala — então "Ouvir" continua lá mesmo sem ditado. */
const sinteseDeVoz: SpeechSynthesis | null =
    typeof window.speechSynthesis === "undefined" ? null : window.speechSynthesis;

const SEM_VOZ =
    "Este navegador não reconhece voz. Abra a Sofia no Chrome ou no Edge para " +
    "falar a pergunta, ou escreva aqui mesmo.";

const SEM_CONVERSA_POR_VOZ =
    "A conversa por voz precisa do reconhecimento de fala do navegador. Abra a " +
    "Sofia no Chrome ou no Edge, ou escreva a pergunta.";

porId("sofiaUsuarioAvatar").textContent = usuario.iniciais;
porId("sofiaUsuarioNome").textContent = usuario.nome;
porId("sofiaUsuarioPerfil").textContent = usuario.perfil;

const primeiroNome = usuario.nome.trim().split(/\s+/)[0];
if (primeiroNome) {
    porId("sofiaSaudacao").textContent = `Olá, ${primeiroNome}. O que você quer saber?`;
}

function lerModelos(bruto: string): ModeloSofia[] {
    try {
        const lido = JSON.parse(bruto || "[]") as unknown;
        if (!Array.isArray(lido)) {
            return [];
        }

        return lido.filter((item): item is ModeloSofia => {
            if (!item || typeof item !== "object") {
                return false;
            }
            const modelo = item as ModeloSofia;
            return (
                typeof modelo.id === "string" &&
                typeof modelo.rotulo === "string" &&
                typeof modelo.subtitulo === "string"
            );
        });
    } catch {
        return [];
    }
}

function modeloAtual(): ModeloSofia | null {
    const id = obterSecao("sofia").modelo;
    return modelosSofia.find((modelo) => modelo.id === id) ?? modelosSofia[0] ?? null;
}

function garantirModeloEscolhido(): void {
    if (modelosSofia.length === 0) {
        return;
    }

    const atual = obterSecao("sofia").modelo;
    const valido = modelosSofia.some((modelo) => modelo.id === atual);
    if (valido) {
        return;
    }

    const preferido =
        modelosSofia.find((modelo) => modelo.id === modeloPadraoServidor)?.id ??
        modelosSofia[0].id;
    atualizarSecao("sofia", { modelo: preferido });
}

function fecharMenuModelo(): void {
    modeloLista.hidden = true;
    modeloBtn.setAttribute("aria-expanded", "false");
    modeloBusca.value = "";
}

function abrirMenuModelo(): void {
    renderMenuModelo();
    modeloLista.hidden = false;
    modeloBtn.setAttribute("aria-expanded", "true");
    desenharIcones(modeloLista);
    modeloBusca.focus();
}

function modelosFiltrados(): ModeloSofia[] {
    const palavras = termoDeBusca(modeloBusca.value);
    if (palavras.length === 0) {
        return modelosSofia;
    }

    return modelosSofia.filter((modelo) =>
        combina(
            `${modelo.rotulo} ${modelo.subtitulo} ${modelo.provedorNome ?? ""} ${modelo.provedor}`,
            palavras,
        ),
    );
}

function renderMenuModelo(): void {
    const escolhido = modeloAtual();
    const filtrados = modelosFiltrados();

    if (modelosSofia.length === 0) {
        modeloOpcoes.innerHTML = `<p class="sofia-modelo-vazio">Nenhum modelo configurado. Defina no ambiente a chave de um provedor (OpenAI, Gemini, OpenRouter, DeepSeek, xAI, Mistral ou Groq).</p>`;
        return;
    }

    if (filtrados.length === 0) {
        modeloOpcoes.innerHTML = `<p class="sofia-modelo-vazio">Nenhum modelo encontrado para “${escapar(modeloBusca.value.trim())}”.</p>`;
        return;
    }

    const grupos = new Map<string, ModeloSofia[]>();
    for (const modelo of filtrados) {
        const lista = grupos.get(modelo.rotulo) ?? [];
        lista.push(modelo);
        grupos.set(modelo.rotulo, lista);
    }

    modeloOpcoes.innerHTML = [...grupos.entries()]
        .map(
            ([rotulo, opcoes]) => `
              <p class="sofia-modelo-grupo">${escapar(rotulo)}</p>
              ${opcoes
                  .map(
                      (modelo) => `
                <button
                  type="button"
                  class="sofia-modelo-opcao"
                  role="option"
                  data-modelo="${escapar(modelo.id)}"
                  aria-selected="${modelo.id === escolhido?.id ? "true" : "false"}"
                >
                  <span class="sofia-modelo-opcao-texto">
                    <strong>${escapar(modelo.rotulo)}</strong>
                    <small>${escapar(modelo.subtitulo)}</small>
                  </span>
                  <i data-lucide="check" class="sofia-modelo-check" aria-hidden="true"></i>
                </button>`,
                  )
                  .join("")}
            `,
        )
        .join("");

    todos("[data-modelo]", modeloOpcoes).forEach((botao) => {
        botao.addEventListener("click", () => {
            atualizarSecao("sofia", { modelo: dado(botao, "modelo") });
            fecharMenuModelo();
        });
    });

    desenharIcones(modeloOpcoes);
}

function renderModelo(): void {
    garantirModeloEscolhido();
    const escolhido = modeloAtual();
    modeloNome.textContent = escolhido?.rotulo ?? "—";
    modeloDetalhe.textContent = escolhido?.subtitulo ?? "";
    modeloDetalhe.hidden = !escolhido?.subtitulo;
    modeloBtn.disabled = modelosSofia.length === 0;
    if (!modeloLista.hidden) {
        renderMenuModelo();
    }
}

/** Chats que ainda estão esperando a resposta da Sofia. */
const aguardando = new Set<string>();

/**
 * Chats com resposta em curso (do envio até o último pedaço), com o
 * controlador que a interrompe. `aguardando` termina no primeiro pedaço;
 * este só termina quando a resposta acaba — é ele que impede uma segunda
 * pergunta no meio do fluxo.
 */
const respondendo = new Map<string, AbortController>();

/**
 * Texto que está chegando, por chat. Durante o fluxo só o último balão é
 * redesenhado; o estado (e o localStorage) recebe o texto uma vez, no fim.
 */
const parciais = new Map<string, string>();

/** Quadro pendente que redesenha o balão em fluxo — um por quadro, não um por pedaço. */
let quadroDoFluxo: number | null = null;

/** A pessoa está no fim da conversa: a rolagem acompanha a resposta. */
let acompanhandoFim = true;

/** Chat que estava aberto no último desenho: ao trocar, a rolagem vai ao fim. */
let conversaDesenhada: string | null = null;

/** Chat que está esperando a transcrição de um arquivo de áudio. */
let transcrevendoId: string | null = null;

/** Arquivo de áudio escolhido no anexo, pronto para enviar. */
let audioAnexado: File | null = null;

let modoGravacao: ModoGravacao | null = null;
let reconhecimentoAtivo: ReconhecimentoDeVoz | null = null;
let gravador: MediaRecorder | null = null;
let streamMic: MediaStream | null = null;
let pedacos: Blob[] = [];
let cancelouGravacao = false;
let paradaPedida = false;
/** Parada que só encerra a escuta: o texto vai para o campo, sem enviar. */
let pausaParaEditar = false;
let timerGravacao: number | null = null;
let inicioGravacao = 0;
let transcricaoFinal = "";
let transcricaoParcial = "";

let conversaPorVoz = false;
let reconhecimentoDaConversa: ReconhecimentoDeVoz | null = null;
let silenciosSeguidos = 0;

/* A esfera: o nível vem do microfone enquanto ela ouve, e de uma onda
   aproximada enquanto a Sofia fala. */
let contextoDeAudio: AudioContext | null = null;
let analisador: AnalyserNode | null = null;
let amostras: Uint8Array<ArrayBuffer> | null = null;
let streamDaEsfera: MediaStream | null = null;
let quadroDaEsfera: number | null = null;
let inicioDaFala = 0;

/** Voz em português escolhida para a Sofia, quando o sistema tem uma. */
let vozDaSofia: SpeechSynthesisVoice | null = null;

/** Encerra a espera da fala em curso, inclusive quando ela é interrompida. */
let encerrarFalaAtual: (() => void) | null = null;

/** Índice da mensagem que está sendo lida em voz alta. */
let mensagemFalando: number | null = null;

function novoId(): string {
    return crypto.randomUUID();
}

function conversaAberta(): ConversaSofia | null {
    const { conversaAtiva, conversas } = obterSecao("sofia");
    return conversas.find((conversa) => conversa.id === conversaAtiva) ?? null;
}

function fecharHistorico(): void {
    tela.classList.remove("historico-aberto");
    fundoHistorico.hidden = true;
}

function abrirHistorico(): void {
    tela.classList.add("historico-aberto");
    fundoHistorico.hidden = false;
}

function ajustarCampo(): void {
    entrada.style.height = "auto";
    entrada.style.height = `${Math.min(entrada.scrollHeight, 160)}px`;
}

function esperandoResposta(): boolean {
    const aberta = conversaAberta();
    return aberta !== null && (aguardando.has(aberta.id) || respondendo.has(aberta.id));
}

/** Resposta de texto em curso no chat aberto — a que o botão "Parar" interrompe. */
function respostaInterrompivel(): boolean {
    const aberta = conversaAberta();
    return aberta !== null && respondendo.has(aberta.id);
}

function atualizarEnvio(): void {
    const interrompivel = respostaInterrompivel();
    parar.hidden = !interrompivel;
    envio.hidden = interrompivel;
    envio.disabled =
        esperandoResposta() ||
        modoGravacao !== null ||
        (entrada.value.trim() === "" && audioAnexado === null);
    micBtn.disabled = !audioDisponivel || esperandoResposta() || conversaPorVoz;
    /* Em conversa por voz o botão continua ativo mesmo enquanto a Sofia pensa:
       é por ele que se sai do modo. */
    vozBtn.disabled =
        !conversaPorVoz &&
        (!ditadoNoNavegador || esperandoResposta() || modoGravacao !== null);
}

function mostrarAviso(texto: string): void {
    aviso.textContent = texto;
    aviso.hidden = false;
}

function limparAviso(): void {
    aviso.textContent = "";
    aviso.hidden = true;
}

function limparAnexo(): void {
    audioAnexado = null;
    arquivos.value = "";
    anexo.classList.remove("show");
    anexoNome.textContent = "";
    atualizarEnvio();
}

/** Nomes comuns de vozes femininas em pt-BR / pt-PT nos navegadores. */
const VOZ_FEMININA =
    /maria|francisca|fernanda|luciana|helena|thalita|vit[oó]ria|camila|julia|ana\b|sofia|natália|natalia|female|feminina/i;

/** Nomes comuns de vozes masculinas — a Sofia evita estas. */
const VOZ_MASCULINA =
    /daniel|ricardo|felipe|ant[oô]nio|jo[aã]o|male|masculina|microsoft david|microsoft mark/i;

/** Vozes neurais / online soam bem mais naturais que as locais do Windows. */
const VOZ_NATURAL = /natural|neural|online|premium|enhanced|google|microsoft .+ online/i;

/** Vozes compactas / desktop antigas ficam metálicas. */
const VOZ_ROBOTICA = /desktop|compact|espeak|sapi|mobile/i;

/**
 * Pontua a voz: português do Brasil feminino e, acima de tudo, neurais
 * (Maria Online Natural, Google…). Evita o Daniel e as vozes desktop.
 */
function pontuacaoDaVoz(voz: SpeechSynthesisVoice): number {
    const rotulo = `${voz.name} ${voz.voiceURI}`;
    let pontos = 0;

    if (/^pt[-_]br$/i.test(voz.lang)) {
        pontos += 40;
    } else if (/^pt/i.test(voz.lang)) {
        pontos += 18;
    } else {
        return -100;
    }

    if (VOZ_FEMININA.test(rotulo)) {
        pontos += 45;
    }
    if (VOZ_MASCULINA.test(rotulo)) {
        pontos -= 80;
    }
    if (VOZ_NATURAL.test(rotulo)) {
        pontos += 55;
    }
    if (VOZ_ROBOTICA.test(rotulo)) {
        pontos -= 30;
    }
    // Locais antigas perdem para as online; as neurais locais ainda valem.
    if (voz.localService && !VOZ_NATURAL.test(rotulo)) {
        pontos -= 20;
    }

    return pontos;
}

/**
 * `getVoices()` costuma devolver uma lista vazia na primeira chamada, porque o
 * sistema ainda está carregando as vozes — o evento avisa quando elas chegam.
 */
function escolherVozPortuguesa(): void {
    if (!sinteseDeVoz) return;

    const ranqueadas = sinteseDeVoz
        .getVoices()
        .map((voz) => ({ voz, pontos: pontuacaoDaVoz(voz) }))
        .filter(({ pontos }) => pontos > 0)
        .sort((a, b) => b.pontos - a.pontos);

    vozDaSofia = ranqueadas[0]?.voz ?? null;
}

/**
 * Ritmo um pouco abaixo de 1 deixa a fala menos atropelada. Sem alterar o
 * pitch: subir o tom deixa a voz artificial (“esquilo”).
 */
function ritmoDaSofia(): number {
    if (!vozDaSofia) {
        return 0.95;
    }

    const rotulo = `${vozDaSofia.name} ${vozDaSofia.voiceURI}`;
    if (VOZ_NATURAL.test(rotulo)) {
        return 0.96;
    }

    return 0.92;
}

/** Partes curtas por frase — pausa natural e evita o Chrome cortar falas longas. */
function fatiarParaFala(texto: string): string[] {
    const frases =
        texto.match(/[^.!?…]+(?:[.!?…]+|$)/g)?.map((parte) => parte.trim()) ?? [];
    const partes = frases.filter(Boolean);

    return partes.length > 0 ? partes : [texto];
}

/** Fala o texto e resolve quando termina — ou quando alguém interrompe. */
async function falar(texto: string): Promise<void> {
    const limpo = textoParaFala(texto);
    if (!limpo) return;

    if (vozElevenLabs && (await falarComElevenLabs(limpo))) return;

    await falarNoNavegador(limpo);
}

/**
 * Toca a fala gerada pelo ElevenLabs. Devolve `false` quando não deu para
 * tocar, para a voz do navegador assumir; interromper conta como `true`.
 */
function falarComElevenLabs(texto: string): Promise<boolean> {
    return new Promise((resolver) => {
        let audio: HTMLAudioElement | null = null;
        let endereco: string | null = null;
        let terminou = false;

        const encerrar = (tocou: boolean): void => {
            if (terminou) return;
            terminou = true;
            if (encerrarFalaAtual === interromper) {
                encerrarFalaAtual = null;
            }
            audio?.pause();
            if (endereco) URL.revokeObjectURL(endereco);
            resolver(tocou);
        };
        const interromper = (): void => encerrar(true);
        encerrarFalaAtual = interromper;

        vozDaSofiaEmAudio(texto)
            .then((mp3) => {
                if (terminou) return;
                endereco = URL.createObjectURL(mp3);
                audio = new Audio(endereco);
                audio.onended = () => encerrar(true);
                audio.onerror = () => encerrar(false);
                return audio.play();
            })
            .catch((erro: unknown) => {
                // Sem configuração no servidor, nem adianta tentar de novo nesta página.
                if (erro instanceof ErroDeApi && erro.status === 503) {
                    vozElevenLabs = false;
                }
                encerrar(false);
            });
    });
}

/** A voz do próprio navegador, frase a frase. */
function falarNoNavegador(limpo: string): Promise<void> {
    if (!sinteseDeVoz) return Promise.resolve();

    if (!vozDaSofia) {
        escolherVozPortuguesa();
    }

    const partes = fatiarParaFala(limpo);
    const sintese = sinteseDeVoz;

    return new Promise((resolver) => {
        let indice = 0;
        let cancelado = false;
        // Chrome às vezes “trava” falas longas; pause/resume desbloqueia.
        const despertar = window.setInterval(() => {
            if (!sintese.speaking) {
                return;
            }
            sintese.pause();
            sintese.resume();
        }, 10_000);

        const concluir = (): void => {
            cancelado = true;
            window.clearInterval(despertar);
            if (encerrarFalaAtual === concluir) {
                encerrarFalaAtual = null;
            }
            sintese.cancel();
            resolver();
        };
        encerrarFalaAtual = concluir;

        const falarProxima = (): void => {
            if (cancelado) {
                return;
            }
            if (indice >= partes.length) {
                window.clearInterval(despertar);
                if (encerrarFalaAtual === concluir) {
                    encerrarFalaAtual = null;
                }
                resolver();
                return;
            }

            const fala = new SpeechSynthesisUtterance(partes[indice]);
            indice += 1;
            fala.lang = vozDaSofia?.lang ?? "pt-BR";
            if (vozDaSofia) {
                fala.voice = vozDaSofia;
            }
            fala.pitch = 1;
            fala.rate = ritmoDaSofia();
            fala.onend = falarProxima;
            fala.onerror = concluir;
            sintese.speak(fala);
        };

        sintese.cancel();
        falarProxima();
    });
}

function marcarLeitura(botao: HTMLButtonElement, falando: boolean): void {
    botao.textContent = falando ? "Parar" : "Ouvir";
    botao.setAttribute("aria-pressed", falando ? "true" : "false");
    botao.classList.toggle("falando", falando);
}

/**
 * Cala a Sofia agora. Resolve a espera na mão porque nem todo navegador
 * dispara `end` na fala que foi cancelada.
 */
function pararFala(): void {
    const concluir = encerrarFalaAtual;
    encerrarFalaAtual = null;
    mensagemFalando = null;
    sinteseDeVoz?.cancel();
    concluir?.();
    todos<HTMLButtonElement>("[data-ouvir]", chat).forEach((botao) => {
        marcarLeitura(botao, false);
    });
}

async function alternarLeitura(botao: HTMLButtonElement): Promise<void> {
    const indice = Number(dado(botao, "ouvir"));
    const estavaFalando = mensagemFalando === indice;
    pararFala();
    if (estavaFalando) return;

    const texto = conversaAberta()?.mensagens[indice]?.texto ?? "";
    if (!texto) return;

    mensagemFalando = indice;
    marcarLeitura(botao, true);
    await falar(texto);
    if (mensagemFalando !== indice) return;
    mensagemFalando = null;
    marcarLeitura(botao, false);
}

function mensagemDe(autor: AutorMensagem, texto: string, voz: boolean): MensagemSofia {
    return voz ? { autor, texto, voz: true } : { autor, texto };
}

function htmlMensagem(mensagem: MensagemSofia, indice: number): string {
    if (mensagem.autor === "user") {
        if (mensagem.voz) {
            return `
              <div class="message user message-voz">
                <div class="message-texto">
                  <span class="sofia-voz-etiqueta">${icone("mic")} Áudio</span>
                  <p>${escapar(mensagem.texto)}</p>
                </div>
              </div>
            `;
        }

        return `<div class="message user"><div class="message-texto">${escapar(mensagem.texto)}</div></div>`;
    }

    const ouvir =
        sinteseDeVoz || vozElevenLabs
            ? `<button type="button" class="sofia-ouvir" data-ouvir="${indice}" aria-pressed="false">Ouvir</button>`
            : "";

    return `
      <div class="message bot">
        <span class="sofia-avatar" aria-hidden="true">S</span>
        <div class="message-corpo">
          <div class="message-texto">${htmlDaSofia(mensagem.texto)}</div>
          <div class="message-acoes">
            <button type="button" class="sofia-copiar" data-copiar="${indice}">Copiar</button>
            ${ouvir}
          </div>
        </div>
      </div>
    `;
}

function htmlAudioPendente(): string {
    return `
      <div class="message user message-voz">
        <div class="message-texto">
          <span class="sofia-voz-etiqueta">${icone("mic")} Áudio</span>
          <p>Transcrevendo áudio…</p>
        </div>
      </div>
    `;
}

/** Mensagens do chat com o texto em fluxo no lugar do que o estado ainda guarda. */
function mensagensParaDesenhar(conversa: ConversaSofia | null): MensagemSofia[] {
    const mensagens = conversa?.mensagens ?? [];
    const parcial = conversa ? parciais.get(conversa.id) : undefined;
    const ultima = mensagens.at(-1);
    if (parcial === undefined || !ultima || ultima.autor !== "bot") return mensagens;
    return [...mensagens.slice(0, -1), { ...ultima, texto: parcial }];
}

function pertoDoFim(): boolean {
    return chat.scrollHeight - chat.scrollTop - chat.clientHeight <= MARGEM_DO_FIM;
}

function rolarAoFim(): void {
    chat.scrollTop = chat.scrollHeight;
    acompanhandoFim = true;
    irAoFim.hidden = true;
}

/** Só puxa a rolagem quando a pessoa já estava no fim — quem subiu para reler fica onde está. */
function acompanharFim(): void {
    if (acompanhandoFim) {
        rolarAoFim();
        return;
    }
    irAoFim.hidden = false;
}

function anunciar(texto: string): void {
    statusDaResposta.textContent = texto;
}

/** Redesenha só o último balão da Sofia; o resto do chat não muda durante o fluxo. */
function desenharFluxo(): void {
    quadroDoFluxo = null;
    const aberta = conversaAberta();
    const parcial = aberta ? parciais.get(aberta.id) : undefined;
    if (parcial === undefined) return;

    const balao = chat.querySelector<HTMLElement>(
        ".message.bot:last-child .message-texto",
    );
    if (!balao) return;
    balao.innerHTML = htmlDaSofia(parcial);
    acompanharFim();
}

function agendarFluxo(): void {
    if (quadroDoFluxo === null) {
        quadroDoFluxo = window.requestAnimationFrame(desenharFluxo);
    }
}

function renderConversa(): void {
    const aberta = conversaAberta();
    const mensagens = mensagensParaDesenhar(aberta);
    const pensando = aberta !== null && aguardando.has(aberta.id);
    const transcrevendo = aberta !== null && transcrevendoId === aberta.id;
    const conversando = mensagens.length > 0 || pensando || transcrevendo;
    const trocouDeConversa = (aberta?.id ?? null) !== conversaDesenhada;
    conversaDesenhada = aberta?.id ?? null;

    chat.innerHTML =
        mensagens.map(htmlMensagem).join("") +
        (transcrevendo ? htmlAudioPendente() : "") +
        (pensando
            ? `<div class="message bot"><span class="sofia-avatar" aria-hidden="true">S</span><div class="message-corpo"><div class="message-texto"><span class="sofia-digitando"><i></i><i></i><i></i></span></div></div></div>`
            : "");

    desenharIcones(chat);
    /* O HTML foi refeito: o botão da mensagem que está sendo lida precisa
       voltar a mostrar "Parar", senão o clique seguinte recomeçaria a leitura. */
    if (mensagemFalando !== null) {
        const botao = talvez<HTMLButtonElement>(
            `[data-ouvir="${mensagemFalando}"]`,
            chat,
        );
        if (botao) marcarLeitura(botao, true);
    }
    chat.classList.toggle("active", conversando);
    coluna.classList.toggle("em-conversa", conversando);
    coluna.classList.toggle("enviando-audio", transcrevendo);
    boasVindas.hidden = conversando;
    titulo.hidden = !conversando;
    titulo.textContent = aberta?.titulo ?? "Novo chat";

    if (!conversando || trocouDeConversa) {
        rolarAoFim();
    } else {
        acompanharFim();
    }
    atualizarEnvio();
}

function previaDa(conversa: ConversaSofia): string {
    const ultima = conversa.mensagens.at(-1);
    if (!ultima) return "Chat novo";

    const texto = ultima.texto.replace(/\s+/g, " ").trim();
    const prefixo = ultima.autor === "bot" ? "Sofia: " : ultima.voz ? "Áudio: " : "";
    const linha = `${prefixo}${texto}`;
    return linha.length > 42 ? `${linha.slice(0, 39).trimEnd()}…` : linha;
}

/** Faixa de data do chat na lateral, contada em dias de calendário. */
function grupoDaData(atualizadoEm: number): string {
    const hoje = new Date();
    hoje.setHours(0, 0, 0, 0);
    const dia = new Date(atualizadoEm);
    dia.setHours(0, 0, 0, 0);
    const dias = Math.round((hoje.getTime() - dia.getTime()) / 86_400_000);

    if (dias <= 0) return "Hoje";
    if (dias === 1) return "Ontem";
    if (dias < 7) return "Últimos 7 dias";
    if (dias < 30) return "Últimos 30 dias";
    return "Mais antigos";
}

/** A busca olha o título e o texto das mensagens, não só o nome do chat. */
function textoPesquisavel(conversa: ConversaSofia): string {
    return [
        conversa.titulo,
        ...conversa.mensagens.map((mensagem) => mensagem.texto),
    ].join(" ");
}

function renderHistorico(): void {
    const { conversaAtiva, conversas } = obterSecao("sofia");
    const palavras = termoDeBusca(buscaChats.value);
    const ordem = [...conversas]
        .sort((a, b) => b.atualizadoEm - a.atualizadoEm)
        .filter((conversa) => combina(textoPesquisavel(conversa), palavras));

    if (!ordem.length) {
        lista.innerHTML = `<p class="sofia-historico-vazio">${
            palavras.length ? "Nenhum chat encontrado." : "Nenhum chat ainda."
        }</p>`;
        return;
    }

    let grupoAnterior = "";
    lista.innerHTML = ordem
        .map((conversa) => {
            const ativa = conversa.id === conversaAtiva ? " ativa" : "";
            const grupo = grupoDaData(conversa.atualizadoEm);
            const rotulo =
                grupo === grupoAnterior
                    ? ""
                    : `<p class="sofia-historico-rotulo">${grupo}</p>`;
            grupoAnterior = grupo;
            return `${rotulo}
              <div class="sofia-conversa${ativa}">
                <button type="button" class="sofia-conversa-abrir" data-conversa="${escapar(conversa.id)}">
                  <span class="sofia-conversa-titulo">${escapar(conversa.titulo)}</span>
                  <span class="sofia-conversa-previa">${escapar(previaDa(conversa))}</span>
                </button>
                <button
                  type="button"
                  class="icon-button sofia-conversa-apagar"
                  data-apagar="${escapar(conversa.id)}"
                  aria-label="Apagar chat ${escapar(conversa.titulo)}"
                >
                  ${icone("trash-2")}
                </button>
              </div>
            `;
        })
        .join("");

    desenharIcones(lista);
}

function anexar(id: string, autor: AutorMensagem, texto: string, voz = false): void {
    atualizarSecao("sofia", (atual) => ({
        conversas: atual.conversas
            .map((conversa) => {
                if (conversa.id !== id) return conversa;
                const mensagens = [...conversa.mensagens, mensagemDe(autor, texto, voz)];
                const primeiraPergunta = !conversa.mensagens.some(
                    (mensagem) => mensagem.autor === "user",
                );
                return {
                    ...conversa,
                    mensagens,
                    titulo:
                        autor === "user" && primeiraPergunta
                            ? tituloDaConversa(mensagens)
                            : conversa.titulo,
                    atualizadoEm: Date.now(),
                };
            })
            .sort((a, b) => b.atualizadoEm - a.atualizadoEm),
    }));
}

function conversaAindaExiste(id: string): boolean {
    return obterSecao("sofia").conversas.some((conversa) => conversa.id === id);
}

/** Garante um chat para a pergunta e devolve o id dele. */
function registrarPergunta(texto: string, voz = false): string {
    const atual = obterSecao("sofia");
    const existente = atual.conversas.find(
        (conversa) => conversa.id === atual.conversaAtiva,
    );

    if (existente) {
        anexar(existente.id, "user", texto, voz);
        return existente.id;
    }

    const id = novoId();
    const mensagem = mensagemDe("user", texto, voz);
    atualizarSecao("sofia", (estado) => ({
        conversaAtiva: id,
        conversas: [
            {
                id,
                titulo: tituloDaConversa([mensagem]),
                atualizadoEm: Date.now(),
                mensagens: [mensagem],
            },
            ...estado.conversas,
        ],
    }));
    return id;
}

function podePerguntar(pergunta: string): boolean {
    return pergunta.trim() !== "" && !esperandoResposta() && !modoGravacao;
}

/**
 * Registra a pergunta, consulta a base e devolve a resposta — a conversa por
 * voz precisa do texto de volta para ler em voz alta.
 */
async function enviarPergunta(pergunta: string, voz: boolean): Promise<string | null> {
    const texto = pergunta.trim();
    if (!podePerguntar(texto)) return null;

    limparAviso();
    const controle = new AbortController();
    /* Quem pergunta quer ver a resposta: volta ao fim mesmo se estava relendo. */
    acompanhandoFim = true;
    const id = registrarPergunta(texto, voz);
    aguardando.add(id);
    respondendo.set(id, controle);
    anunciar("A Sofia está respondendo…");
    renderConversa();

    const conversa = obterSecao("sofia").conversas.find((item) => item.id === id);
    const historico = historicoDaConversa((conversa?.mensagens ?? []).slice(0, -1));

    let resposta = "";
    let comecou = false;
    const { modo, modelo } = obterSecao("sofia");

    /** Grava o texto final no estado: uma única vez, no fim do fluxo. */
    const concluir = (texto: string): void => {
        aguardando.delete(id);
        respondendo.delete(id);
        parciais.delete(id);
        if (!conversaAindaExiste(id)) return;
        if (comecou) {
            substituirUltima(id, texto);
        } else {
            anexar(id, "bot", texto);
        }
        /* Se nada no estado mudou (mesmo texto), o observador não redesenha. */
        renderConversa();
    };

    try {
        const resultado = await perguntarSofia(texto, historico, {
            modo,
            modelo,
            conversaId: id,
            tela: "sofia-ia",
            sinal: controle.signal,
            aoToken(token) {
                if (!conversaAindaExiste(id) || controle.signal.aborted) return;
                resposta += token;
                parciais.set(id, resposta);
                if (!comecou) {
                    comecou = true;
                    aguardando.delete(id);
                    anexar(id, "bot", resposta);
                    return;
                }
                agendarFluxo();
            },
        });
        resposta = resultado.resposta;
        concluir(resposta);
        anunciar("A Sofia respondeu.");
        return conversaAindaExiste(id) ? resposta : null;
    } catch (erro) {
        if (foiInterrompida(erro) || controle.signal.aborted) {
            const parcial = resposta.trim();
            concluir(
                parcial
                    ? `${parcial}\n\n_Resposta interrompida._`
                    : "_Resposta interrompida._",
            );
            anunciar("Resposta interrompida.");
            return null;
        }

        resposta =
            erro instanceof ErroDeApi
                ? erro.message
                : "Não consegui consultar a base agora. Tente novamente em instantes.";
        concluir(resposta);
        anunciar("A Sofia não conseguiu responder.");
        return conversaAindaExiste(id) ? resposta : null;
    }
}

/** Interrompe a resposta em curso no chat aberto, guardando o que já chegou. */
function pararResposta(): void {
    const aberta = conversaAberta();
    if (!aberta) return;
    respondendo.get(aberta.id)?.abort();
}

async function perguntar(pergunta: string, voz = false): Promise<void> {
    if (!podePerguntar(pergunta)) return;
    entrada.value = "";
    ajustarCampo();
    await enviarPergunta(pergunta, voz);
}

async function enviarBlob(arquivo: Blob, nome: string): Promise<void> {
    if (!transcricaoNoServidor || esperandoResposta() || transcrevendoId !== null) return;

    limparAviso();
    const aberta = conversaAberta();
    const id = aberta?.id ?? novoId();
    transcrevendoId = id;
    aguardando.add(id);

    if (!aberta) {
        atualizarSecao("sofia", (estado) => ({
            conversaAtiva: id,
            conversas: [
                {
                    id,
                    titulo: "Novo chat",
                    atualizadoEm: Date.now(),
                    mensagens: [],
                },
                ...estado.conversas,
            ],
        }));
    } else {
        renderConversa();
    }

    try {
        const historico = historicoDaConversa(
            obterSecao("sofia").conversas.find((item) => item.id === id)?.mensagens ?? [],
        );
        const estadoSofia = obterSecao("sofia");
        const resultado = await enviarAudioSofia(arquivo, nome, historico, {
            modo: estadoSofia.modo,
            modelo: estadoSofia.modelo,
            conversaId: id,
        });
        transcrevendoId = null;
        aguardando.delete(id);
        if (!conversaAindaExiste(id)) return;

        const texto = resultado.transcricao.trim();
        if (!texto) {
            anexar(id, "user", "Mensagem de áudio", true);
            anexar(
                id,
                "bot",
                "Não consegui entender o áudio. Grave de novo ou escreva a pergunta.",
            );
            return;
        }

        anexar(id, "user", texto, true);
        anexar(id, "bot", resultado.resposta);
    } catch (erro) {
        transcrevendoId = null;
        aguardando.delete(id);
        if (!conversaAindaExiste(id)) return;

        const mensagem =
            erro instanceof ErroDeApi
                ? (erro.primeiroErro("audio") ?? erro.message)
                : "Não consegui enviar o áudio. Tente novamente em instantes.";
        anexar(id, "user", "Mensagem de áudio", true);
        anexar(id, "bot", mensagem);
    }
}

function novoChat(): void {
    sairDaConversaPorVoz();
    cancelarGravacao();
    pararFala();
    limparAnexo();
    limparAviso();
    if (obterSecao("sofia").conversaAtiva !== null) {
        atualizarSecao("sofia", { conversaAtiva: null });
    }
    entrada.value = "";
    ajustarCampo();
    fecharHistorico();
    renderConversa();
    entrada.focus();
}

function abrirConversa(id: string): void {
    sairDaConversaPorVoz();
    cancelarGravacao();
    pararFala();
    limparAviso();
    atualizarSecao("sofia", { conversaAtiva: id });
    fecharHistorico();
    entrada.focus();
}

function substituirUltima(id: string, texto: string): void {
    atualizarSecao("sofia", (atual) => ({
        conversas: atual.conversas.map((conversa) => {
            if (conversa.id !== id || conversa.mensagens.length === 0) return conversa;
            const mensagens = [...conversa.mensagens];
            const ultima = mensagens[mensagens.length - 1];
            if (!ultima || ultima.autor !== "bot") return conversa;
            mensagens[mensagens.length - 1] = { ...ultima, texto };
            return { ...conversa, mensagens, atualizadoEm: Date.now() };
        }),
    }));
}

function aplicarConversas(conversas: ConversaSofia[]): void {
    const ativa = obterSecao("sofia").conversaAtiva;
    atualizarSecao("sofia", {
        conversas,
        conversaAtiva: conversas.some((conversa) => conversa.id === ativa) ? ativa : null,
    });
}

async function hidratarConversas(): Promise<void> {
    try {
        const servidor = await carregarConversasSofia();
        const locais = obterSecao("sofia").conversas;
        if (servidor.length === 0 && locais.length > 0) {
            aplicarConversas(
                await importarConversasSofia(locais, obterSecao("sofia").modo),
            );
            return;
        }
        if (servidor.length > 0) {
            aplicarConversas(servidor);
        }
    } catch {
        // Sem o servidor, o cache do navegador continua valendo.
    }
}

async function apagarConversa(id: string): Promise<void> {
    const conversa = obterSecao("sofia").conversas.find((item) => item.id === id);
    if (!conversa) return;

    const confirmou = await confirmarAcao(
        "Apagar chat",
        `O chat "${conversa.titulo}" e todas as mensagens dele serão apagados. Não dá para desfazer.`,
        "Apagar",
    );
    if (!confirmou) return;

    respondendo.get(id)?.abort();
    respondendo.delete(id);
    parciais.delete(id);
    aguardando.delete(id);
    if (transcrevendoId === id) transcrevendoId = null;
    void apagarConversaSofia(id).catch(() => undefined);
    atualizarSecao("sofia", (atual) => {
        const conversas = atual.conversas.filter((conversa) => conversa.id !== id);
        return {
            conversas,
            conversaAtiva: atual.conversaAtiva === id ? null : atual.conversaAtiva,
        };
    });
}

function htmlDaSofia(texto: string): string {
    return htmlDeMarkdown(texto);
}

function aplicarModo(modo: ModoSofia): void {
    modoPesquisa.classList.toggle("active", modo === "search");
    modoBase.classList.toggle("active", modo === "base");
    boasVindasTexto.textContent =
        modo === "search"
            ? "Modo Pesquisar: busca ampla na base — documentos, índice interno, empresas e o restante do HC Brain."
            : "Modo Base HC: consulta os cadastros — reuniões, clientes, financeiro, projetos e processos.";
}

function enviarFormulario(): void {
    if (modoGravacao) {
        pararEEnviar();
        return;
    }

    if (audioAnexado) {
        const arquivo = audioAnexado;
        limparAnexo();
        void enviarBlob(arquivo, arquivo.name);
        return;
    }

    void perguntar(entrada.value);
}

function reconhecimentoDisponivel(): ConstrutorDeReconhecimento | null {
    const janela = window as unknown as {
        SpeechRecognition?: ConstrutorDeReconhecimento;
        webkitSpeechRecognition?: ConstrutorDeReconhecimento;
    };
    return janela.SpeechRecognition ?? janela.webkitSpeechRecognition ?? null;
}

function formatarTempo(totalSegundos: number): string {
    const minutos = Math.floor(totalSegundos / 60);
    const segundos = totalSegundos % 60;
    return `${minutos}:${segundos.toString().padStart(2, "0")}`;
}

function pararStream(): void {
    streamMic?.getTracks().forEach((faixa) => faixa.stop());
    streamMic = null;
}

function abrirPainel(aoVivo: boolean): void {
    coluna.classList.add("gravando");
    gravacao.hidden = false;
    /* Parar para editar só faz sentido no ditado: no caminho do servidor o
       texto só existe depois do envio. */
    gravacaoParar.hidden = !aoVivo;
    gravacaoEstado.textContent = aoVivo ? "Ouvindo…" : "Gravando…";
    gravacaoTempo.textContent = "0:00";
    gravacaoParcial.textContent = aoVivo
        ? "Fale sua pergunta."
        : "Gravando. O áudio será transcrito quando você enviar.";
    micBtn.setAttribute("aria-pressed", "true");
    micBtn.setAttribute(
        "aria-label",
        aoVivo ? "Pausar o ditado e editar o texto" : "Parar gravação e enviar",
    );
    inicioGravacao = Date.now();
    if (timerGravacao !== null) window.clearInterval(timerGravacao);
    timerGravacao = window.setInterval(() => {
        const segundos = Math.floor((Date.now() - inicioGravacao) / 1000);
        gravacaoTempo.textContent = formatarTempo(segundos);
        /* No limite o ditado pausa em vez de enviar: a pergunta não sai sem a
           pessoa ver o que foi entendido. */
        if (Date.now() - inicioGravacao < LIMITE_GRAVACAO_MS) return;
        if (aoVivo) pausarDitado();
        else pararEEnviar();
    }, 250);
    atualizarEnvio();
    (aoVivo ? gravacaoParar : gravacaoEnviar).focus();
}

function encerrarPainel(): void {
    if (timerGravacao !== null) {
        window.clearInterval(timerGravacao);
        timerGravacao = null;
    }
    reconhecimentoAtivo = null;
    gravador = null;
    modoGravacao = null;
    paradaPedida = false;
    pausaParaEditar = false;
    pararStream();
    gravacao.hidden = true;
    coluna.classList.remove("gravando");
    micBtn.setAttribute("aria-pressed", "false");
    micBtn.setAttribute("aria-label", "Gravar pergunta em áudio");
    atualizarEnvio();
}

function textoOuvido(): string {
    return `${transcricaoFinal} ${transcricaoParcial}`.replace(/\s+/g, " ").trim();
}

/** Retomar o ditado soma ao que já está escrito, em vez de trocar o campo. */
function juntarTextos(anterior: string, novo: string): string {
    const base = anterior.replace(/\s+$/, "");
    if (!base) return novo;
    if (!novo) return base;
    return `${base} ${novo}`;
}

function focarFimDoCampo(): void {
    entrada.focus();
    const fim = entrada.value.length;
    entrada.setSelectionRange(fim, fim);
}

function pararEEnviar(): void {
    if (!modoGravacao || paradaPedida) return;
    paradaPedida = true;
    cancelouGravacao = false;

    if (reconhecimentoAtivo) {
        reconhecimentoAtivo.stop();
        return;
    }

    if (gravador && gravador.state !== "inactive") {
        gravador.stop();
    }
}

/** Encerra a escuta e devolve o texto ao campo, sem enviar nada. */
function pausarDitado(): void {
    if (modoGravacao !== "fala" || paradaPedida) return;
    paradaPedida = true;
    pausaParaEditar = true;
    cancelouGravacao = false;
    reconhecimentoAtivo?.stop();
}

function cancelarGravacao(): void {
    if (!modoGravacao) return;
    cancelouGravacao = true;
    paradaPedida = true;

    if (reconhecimentoAtivo) {
        reconhecimentoAtivo.abort();
        return;
    }

    if (gravador && gravador.state !== "inactive") {
        gravador.stop();
        return;
    }

    encerrarPainel();
    entrada.focus();
}

function avisoDoMicrofone(nome: string): string {
    if (nome === "NotAllowedError" || nome === "PermissionDeniedError") {
        return "O microfone está bloqueado. Permita o acesso nas configurações do navegador e tente de novo.";
    }
    if (nome === "NotFoundError" || nome === "DevicesNotFoundError") {
        return "Não encontrei um microfone neste dispositivo. Anexe um arquivo de áudio ou escreva a pergunta.";
    }
    return "Não foi possível usar o microfone. Tente de novo ou anexe um arquivo de áudio.";
}

function avisoDoReconhecimento(codigo: string): string | null {
    if (codigo === "aborted" || codigo === "no-speech") return null;
    if (codigo === "not-allowed") {
        return "O microfone está bloqueado. Permita o acesso nas configurações do navegador e tente de novo.";
    }
    if (codigo === "audio-capture") {
        return "Não encontrei um microfone neste dispositivo. Anexe um arquivo de áudio ou escreva a pergunta.";
    }
    if (codigo === "network" || codigo === "service-not-allowed") {
        return "O reconhecimento de voz não está disponível neste navegador. Anexe um arquivo de áudio ou escreva a pergunta.";
    }
    return "Não consegui ouvir o áudio. Tente de novo ou anexe um arquivo de áudio.";
}

function iniciarReconhecimento(Construtor: ConstrutorDeReconhecimento): void {
    transcricaoFinal = "";
    transcricaoParcial = "";
    cancelouGravacao = false;
    paradaPedida = false;
    modoGravacao = "fala";

    const reconhecimento = new Construtor();
    reconhecimento.lang = "pt-BR";
    reconhecimento.continuous = true;
    reconhecimento.interimResults = true;
    reconhecimento.onresult = (evento) => {
        let parcial = "";
        for (
            let indice = evento.resultIndex;
            indice < evento.results.length;
            indice += 1
        ) {
            const resultado = evento.results[indice];
            const trecho = resultado?.[0]?.transcript ?? "";
            if (resultado?.isFinal) transcricaoFinal = `${transcricaoFinal} ${trecho}`;
            else parcial = trecho;
        }
        transcricaoParcial = parcial;
        const ouvido = textoOuvido();
        gravacaoParcial.textContent = ouvido || "Fale sua pergunta.";
    };
    reconhecimento.onerror = (evento) => {
        const texto = avisoDoReconhecimento(evento.error);
        if (!texto) return;
        cancelouGravacao = true;
        mostrarAviso(texto);
    };
    reconhecimento.onend = () => {
        if (modoGravacao !== "fala") return;
        const ouvido = textoOuvido();
        const cancelou = cancelouGravacao;
        const paraEditar = pausaParaEditar;
        encerrarPainel();

        /* Cancelar não encosta no campo: o que já estava escrito continua lá. */
        if (cancelou) {
            focarFimDoCampo();
            return;
        }

        if (!ouvido) {
            focarFimDoCampo();
            mostrarAviso("Não ouvi nada. Fale de novo ou escreva a pergunta.");
            return;
        }

        const texto = juntarTextos(entrada.value, ouvido);

        if (paraEditar) {
            entrada.value = texto;
            ajustarCampo();
            atualizarEnvio();
            focarFimDoCampo();
            return;
        }

        void perguntar(texto, true);
    };

    reconhecimentoAtivo = reconhecimento;
    abrirPainel(true);

    try {
        reconhecimento.start();
    } catch {
        encerrarPainel();
        mostrarAviso(
            "Não consegui começar a gravação. Anexe um arquivo de áudio ou escreva a pergunta.",
        );
        entrada.focus();
    }
}

function tipoDeGravacao(): string {
    if (typeof MediaRecorder === "undefined") return "";
    const candidatos = ["audio/webm;codecs=opus", "audio/webm", "audio/mp4", "audio/ogg"];
    return candidatos.find((tipo) => MediaRecorder.isTypeSupported(tipo)) ?? "";
}

function extensaoDoTipo(tipo: string): string {
    if (tipo.includes("mp4")) return "m4a";
    if (tipo.includes("ogg")) return "ogg";
    return "webm";
}

async function iniciarGravador(): Promise<void> {
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === "undefined") {
        mostrarAviso(
            "Este navegador não grava áudio. Anexe um arquivo de áudio ou escreva a pergunta.",
        );
        return;
    }

    cancelouGravacao = false;
    paradaPedida = false;
    pedacos = [];

    try {
        streamMic = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (erro) {
        const nome = erro instanceof DOMException ? erro.name : "";
        mostrarAviso(avisoDoMicrofone(nome));
        entrada.focus();
        return;
    }

    const tipo = tipoDeGravacao();
    try {
        gravador = tipo
            ? new MediaRecorder(streamMic, { mimeType: tipo })
            : new MediaRecorder(streamMic);
    } catch {
        pararStream();
        mostrarAviso(
            "Este navegador não grava áudio. Anexe um arquivo de áudio ou escreva a pergunta.",
        );
        return;
    }

    modoGravacao = "arquivo";
    const recorder = gravador;
    recorder.ondataavailable = (evento) => {
        if (evento.data.size > 0) pedacos.push(evento.data);
    };
    recorder.onstop = () => {
        const mime = recorder.mimeType || "audio/webm";
        const blob = new Blob(pedacos, { type: mime });
        pedacos = [];
        const cancelou = cancelouGravacao;
        encerrarPainel();
        entrada.focus();
        if (cancelou) return;
        if (!blob.size) {
            mostrarAviso("A gravação ficou vazia. Tente de novo.");
            return;
        }
        void enviarBlob(blob, `pergunta.${extensaoDoTipo(mime)}`);
    };

    recorder.start();
    abrirPainel(false);
}

function explicarSemVoz(): void {
    mostrarAviso(SEM_VOZ);
    entrada.focus();
}

function explicarSemConversaPorVoz(): void {
    mostrarAviso(audioDisponivel ? SEM_CONVERSA_POR_VOZ : SEM_VOZ);
    entrada.focus();
}

function movimentoReduzido(): boolean {
    return window.matchMedia("(prefers-reduced-motion: reduce)").matches;
}

/**
 * Nível 0–1 do que entra pelo microfone, para a esfera acompanhar a voz.
 */
function nivelDoMicrofone(): number {
    if (!analisador || !amostras) return 0;

    analisador.getByteTimeDomainData(amostras);
    let soma = 0;
    for (let indice = 0; indice < amostras.length; indice += 1) {
        const desvio = ((amostras[indice] ?? 128) - 128) / 128;
        soma += desvio * desvio;
    }

    return Math.min(1, Math.sqrt(soma / amostras.length) * 4);
}

/**
 * A síntese de fala não expõe o nível do áudio que está saindo, então esta
 * onda é uma aproximação montada no tempo: a esfera respira enquanto a Sofia
 * fala, mas o desenho não corresponde ao som de verdade.
 */
function nivelAproximadoDaFala(agora: number): number {
    const tempo = (agora - inicioDaFala) / 1000;
    const onda =
        Math.sin(tempo * 7.1) * 0.5 +
        Math.sin(tempo * 11.7) * 0.3 +
        Math.sin(tempo * 3.3) * 0.2;
    return Math.min(1, Math.abs(onda));
}

function animarEsfera(agora: number): void {
    const estado = esfera.dataset.estado;
    const nivel =
        estado === "ouvindo"
            ? nivelDoMicrofone()
            : estado === "falando"
              ? nivelAproximadoDaFala(agora)
              : 0;

    esfera.style.setProperty("--nivel", nivel.toFixed(3));
    quadroDaEsfera = window.requestAnimationFrame(animarEsfera);
}

function pararAnimacaoDaEsfera(): void {
    if (quadroDaEsfera !== null) window.cancelAnimationFrame(quadroDaEsfera);
    quadroDaEsfera = null;
    esfera.style.setProperty("--nivel", "0");
}

/**
 * Liga o analisador do microfone. A permissão é a mesma que o ditado já pede,
 * então o navegador não pergunta de novo onde ela já foi concedida. Se faltar
 * qualquer peça, a esfera segue só com a animação ociosa: nada aqui é
 * essencial para a conversa acontecer.
 */
async function ligarAnalisador(): Promise<void> {
    if (!navigator.mediaDevices?.getUserMedia || typeof AudioContext === "undefined") {
        return;
    }

    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        if (!conversaPorVoz) {
            stream.getTracks().forEach((faixa) => faixa.stop());
            return;
        }

        streamDaEsfera = stream;
        contextoDeAudio = new AudioContext();
        analisador = contextoDeAudio.createAnalyser();
        analisador.fftSize = 512;
        analisador.smoothingTimeConstant = 0.8;
        contextoDeAudio.createMediaStreamSource(stream).connect(analisador);
        amostras = new Uint8Array(analisador.frequencyBinCount);
    } catch {
        desligarAnalisador();
    }
}

function desligarAnalisador(): void {
    streamDaEsfera?.getTracks().forEach((faixa) => faixa.stop());
    streamDaEsfera = null;
    analisador = null;
    amostras = null;
    if (contextoDeAudio) void contextoDeAudio.close().catch(() => undefined);
    contextoDeAudio = null;
}

function definirEstadoDeVoz(estado: EstadoDeVoz): void {
    esfera.dataset.estado = estado;
    if (estado === "falando") inicioDaFala = performance.now();
    vozEstado.textContent =
        estado === "ouvindo"
            ? "Ouvindo você…"
            : estado === "pensando"
              ? "Pensando na resposta…"
              : "Sofia falando…";
    vozInterromper.hidden = estado !== "falando";
}

function sairDaConversaPorVoz(): void {
    if (!conversaPorVoz) return;

    /* A bandeira cai antes de tudo: é ela que faz o ciclo parar quando a
       escuta e a fala em andamento forem encerradas logo abaixo. */
    conversaPorVoz = false;
    reconhecimentoDaConversa?.abort();
    reconhecimentoDaConversa = null;
    pararFala();
    pararAnimacaoDaEsfera();
    desligarAnalisador();

    vozTela.hidden = true;
    vozInterromper.hidden = true;
    tela.classList.remove("em-voz");
    vozBtn.classList.remove("ativa");
    vozBtn.setAttribute("aria-pressed", "false");
    vozBtn.setAttribute("aria-label", "Iniciar conversa por voz");
    vozBtn.title = "Iniciar conversa por voz";
    atualizarEnvio();

    const foco = document.activeElement;
    if (foco === document.body || (foco instanceof Node && vozTela.contains(foco))) {
        vozBtn.focus();
    }
}

/**
 * Um turno de escuta. Devolve a pergunta ouvida, texto vazio quando foi só
 * silêncio, ou `null` quando deu erro — e aí a conversa por voz já saiu.
 */
function ouvirTurnoDeVoz(Construtor: ConstrutorDeReconhecimento): Promise<string | null> {
    return new Promise((resolver) => {
        const reconhecimento = new Construtor();
        reconhecimento.lang = "pt-BR";
        /* Sem `continuous`, o reconhecimento termina sozinho na pausa da fala —
           é o que marca o fim da pergunta sem precisar de nenhum botão. */
        reconhecimento.continuous = false;
        reconhecimento.interimResults = true;

        let ouvido = "";
        let falha: string | null = null;

        reconhecimento.onresult = (evento) => {
            let parcial = "";
            for (
                let indice = evento.resultIndex;
                indice < evento.results.length;
                indice += 1
            ) {
                const resultado = evento.results[indice];
                const trecho = resultado?.[0]?.transcript ?? "";
                if (resultado?.isFinal) ouvido = `${ouvido} ${trecho}`;
                else parcial = trecho;
            }
            const texto = `${ouvido} ${parcial}`.replace(/\s+/g, " ").trim();
            vozParcial.textContent = texto || "Fale sua pergunta.";
        };

        reconhecimento.onerror = (evento) => {
            falha = avisoDoReconhecimento(evento.error);
        };

        reconhecimento.onend = () => {
            reconhecimentoDaConversa = null;
            if (falha) {
                mostrarAviso(falha);
                sairDaConversaPorVoz();
                resolver(null);
                return;
            }
            resolver(ouvido.replace(/\s+/g, " ").trim());
        };

        reconhecimentoDaConversa = reconhecimento;

        try {
            reconhecimento.start();
        } catch {
            reconhecimentoDaConversa = null;
            mostrarAviso("Não consegui começar a conversa por voz. Tente de novo.");
            sairDaConversaPorVoz();
            resolver(null);
        }
    });
}

/** Ouvir, perguntar, falar a resposta, ouvir de novo — até alguém sair. */
async function rodarConversaPorVoz(
    Construtor: ConstrutorDeReconhecimento,
): Promise<void> {
    while (conversaPorVoz) {
        definirEstadoDeVoz("ouvindo");
        vozParcial.textContent = "Fale sua pergunta.";

        const pergunta = await ouvirTurnoDeVoz(Construtor);
        if (!conversaPorVoz || pergunta === null) return;

        if (!pergunta) {
            silenciosSeguidos += 1;
            if (silenciosSeguidos < LIMITE_DE_SILENCIOS) continue;
            mostrarAviso(
                "Não ouvi nada. Comece a conversa por voz de novo quando quiser falar.",
            );
            sairDaConversaPorVoz();
            return;
        }

        silenciosSeguidos = 0;
        definirEstadoDeVoz("pensando");
        vozParcial.textContent = pergunta;

        const resposta = await enviarPergunta(pergunta, true);
        if (!conversaPorVoz) return;
        if (resposta === null) continue;

        /* A resposta inteira já está na conversa; repeti-la aqui empurraria o
           chat para fora da tela bem na hora de ler. */
        definirEstadoDeVoz("falando");
        vozParcial.textContent = "A resposta está na conversa. Interrompa quando quiser.";
        await falar(resposta);
    }
}

function entrarNaConversaPorVoz(): void {
    if (conversaPorVoz || modoGravacao || esperandoResposta()) return;

    const Construtor = reconhecimentoDisponivel();
    if (!Construtor) {
        explicarSemConversaPorVoz();
        return;
    }

    limparAviso();
    pararFala();
    conversaPorVoz = true;
    silenciosSeguidos = 0;

    vozTela.hidden = false;
    tela.classList.add("em-voz");
    vozBtn.classList.add("ativa");
    vozBtn.setAttribute("aria-pressed", "true");
    vozBtn.setAttribute("aria-label", "Sair da conversa por voz");
    vozBtn.title = "Sair da conversa por voz";
    atualizarEnvio();

    /* Com movimento reduzido a esfera fica parada, então não há por que abrir
       o microfone só para medir o nível. */
    if (!movimentoReduzido()) {
        quadroDaEsfera = window.requestAnimationFrame(animarEsfera);
        void ligarAnalisador();
    }

    void rodarConversaPorVoz(Construtor);
}

function iniciarGravacao(): void {
    if (modoGravacao || esperandoResposta()) return;

    if (!audioDisponivel) {
        explicarSemVoz();
        return;
    }

    limparAviso();

    const Construtor = reconhecimentoDisponivel();
    if (Construtor) {
        iniciarReconhecimento(Construtor);
        return;
    }

    void iniciarGravador();
}

/**
 * O que a tela oferece depende do que existe de verdade: sem reconhecimento
 * no navegador e sem transcrição no servidor, o microfone fica desabilitado
 * e o anexo some — nenhum áudio chega a sair daqui. A conversa por voz é mais
 * exigente: ela depende do reconhecimento, que a transcrição no servidor não
 * substitui, porque ninguém fica apertando botão numa conversa sem as mãos.
 */
function prepararEntradaDeVoz(): void {
    anexarBtn.hidden = !transcricaoNoServidor;

    if (!ditadoNoNavegador) {
        const explicacao = audioDisponivel ? SEM_CONVERSA_POR_VOZ : SEM_VOZ;
        vozWrap.classList.add("sem-voz");
        vozBtn.setAttribute("aria-disabled", "true");
        vozBtn.setAttribute("aria-describedby", "sofiaDicaVoz");
        vozBtn.setAttribute(
            "aria-label",
            "Iniciar conversa por voz — indisponível neste navegador",
        );
        vozBtn.title = explicacao;
        dicaVoz.textContent = explicacao;
        dicaVoz.hidden = false;
    }

    if (audioDisponivel) return;

    micWrap.classList.add("sem-voz");
    micBtn.setAttribute("aria-disabled", "true");
    micBtn.setAttribute("aria-describedby", "sofiaDicaVoz");
    micBtn.setAttribute(
        "aria-label",
        "Gravar pergunta em áudio — indisponível neste navegador",
    );
    micBtn.title = SEM_VOZ;
    dicaVoz.textContent = SEM_VOZ;
    dicaVoz.hidden = false;
    entrada.placeholder = "Pergunte à Sofia";
}

function arquivoEhAudio(arquivo: File): boolean {
    if (arquivo.type.startsWith("audio/") || arquivo.type === "video/webm") return true;
    return /\.(webm|mp3|mpeg|mpga|m4a|mp4|wav|ogg|oga)$/i.test(arquivo.name);
}

/** Anexo pelo botão ou arrastado para o campo: só o primeiro áudio vale. */
function anexarArquivos(selecionados: File[]): void {
    if (!selecionados.length) return;

    if (!transcricaoNoServidor) {
        arquivos.value = "";
        mostrarAviso(
            "A transcrição de áudio não está configurada no servidor. Escreva a pergunta ou use o microfone.",
        );
        return;
    }

    const audio = selecionados.find(arquivoEhAudio) ?? null;
    if (!audio) {
        arquivos.value = "";
        mostrarAviso(
            "Anexe um áudio em webm, mp3, m4a, wav ou ogg — ou escreva a pergunta.",
        );
        return;
    }

    audioAnexado = audio;
    anexo.classList.add("show");
    anexoNome.textContent = `Áudio · ${audio.name}`;
    limparAviso();
    atualizarEnvio();
}

/** Perguntas de exemplo da tela inicial. Sem elas, a tela continua igual. */
async function carregarPerguntasDeExemplo(): Promise<void> {
    try {
        const lista = await carregarSugestoes();
        if (!lista.length) return;
        sugestoes.innerHTML = lista
            .map(
                (sugestao) => `
                  <button type="button" class="sofia-suggestion" data-sugestao="${escapar(sugestao.text)}">
                    <span class="sofia-suggestion-icon">${iconeSeguro(sugestao.icon)}</span>
                    <span>${escapar(sugestao.text)}</span>
                  </button>
                `,
            )
            .join("");
        desenharIcones(sugestoes);
        sugestoes.hidden = false;
    } catch {
        // As sugestões são um atalho; sem elas o campo continua funcionando.
    }
}

porId<HTMLFormElement>("chatForm").addEventListener("submit", (evento) => {
    evento.preventDefault();
    enviarFormulario();
});

entrada.addEventListener("input", () => {
    ajustarCampo();
    atualizarEnvio();
});

entrada.addEventListener("keydown", (evento) => {
    if (evento.key === "Enter" && !evento.shiftKey) {
        evento.preventDefault();
        enviarFormulario();
        return;
    }

    /* Seta para cima no campo vazio traz a última pergunta de volta, para corrigir e reenviar. */
    if (evento.key === "ArrowUp" && entrada.value === "") {
        const ultima = conversaAberta()
            ?.mensagens.filter((mensagem) => mensagem.autor === "user")
            .at(-1);
        if (!ultima) return;
        evento.preventDefault();
        entrada.value = ultima.texto;
        ajustarCampo();
        atualizarEnvio();
        focarFimDoCampo();
    }
});

parar.addEventListener("click", () => {
    pararResposta();
    entrada.focus();
});

irAoFim.addEventListener("click", () => {
    chat.scrollTo({
        top: chat.scrollHeight,
        behavior: movimentoReduzido() ? "auto" : "smooth",
    });
    acompanhandoFim = true;
    irAoFim.hidden = true;
});

chat.addEventListener(
    "scroll",
    () => {
        acompanhandoFim = pertoDoFim();
        if (acompanhandoFim) irAoFim.hidden = true;
    },
    { passive: true },
);

sugestoes.addEventListener("click", (evento) => {
    const botao = alvoMaisProximo<HTMLButtonElement>(evento, "[data-sugestao]");
    if (!botao) return;
    /* Os exemplos trazem "Empresa X": preencher em vez de enviar deixa trocar o nome antes. */
    entrada.value = dado(botao, "sugestao");
    ajustarCampo();
    atualizarEnvio();
    focarFimDoCampo();
});

/* Arrastar um áudio para a área do campo faz o mesmo que o botão de anexar. */
compor.addEventListener("dragover", (evento) => {
    if (!evento.dataTransfer?.types.includes("Files")) return;
    evento.preventDefault();
    compor.classList.add("arrastando");
});

compor.addEventListener("dragleave", (evento) => {
    if (compor.contains(evento.relatedTarget as Node | null)) return;
    compor.classList.remove("arrastando");
});

compor.addEventListener("drop", (evento) => {
    if (!evento.dataTransfer?.files.length) return;
    evento.preventDefault();
    compor.classList.remove("arrastando");
    anexarArquivos(Array.from(evento.dataTransfer.files));
});

porId("sofiaNovaConversa").addEventListener("click", novoChat);
porId("sofiaAbrirHistorico").addEventListener("click", abrirHistorico);
fundoHistorico.addEventListener("click", fecharHistorico);

porId("sofiaBuscaBtn").addEventListener("click", () => {
    buscaWrap.hidden = !buscaWrap.hidden;
    if (buscaWrap.hidden) {
        buscaChats.value = "";
        renderHistorico();
        return;
    }
    buscaChats.focus();
});

buscaChats.addEventListener("input", () => renderHistorico());

chat.addEventListener("click", (evento) => {
    const leitura = alvoMaisProximo<HTMLButtonElement>(evento, "[data-ouvir]");
    if (leitura) {
        void alternarLeitura(leitura);
        return;
    }

    const botao = alvoMaisProximo<HTMLButtonElement>(evento, "[data-copiar]");
    if (!botao) return;
    const indice = Number(dado(botao, "copiar"));
    const texto = mensagensParaDesenhar(conversaAberta())[indice]?.texto ?? "";
    if (!texto) return;

    void navigator.clipboard.writeText(texto).then(() => {
        botao.textContent = "Copiado";
        botao.classList.add("copiado");
        window.setTimeout(() => {
            botao.textContent = "Copiar";
            botao.classList.remove("copiado");
        }, 1500);
    });
});

lista.addEventListener("click", (evento) => {
    const apagar = alvoMaisProximo(evento, "[data-apagar]");
    if (apagar) {
        void apagarConversa(dado(apagar, "apagar"));
        return;
    }

    const abrir = alvoMaisProximo(evento, "[data-conversa]");
    if (abrir) abrirConversa(dado(abrir, "conversa"));
});

anexarBtn.addEventListener("click", () => arquivos.click());

arquivos.addEventListener("change", () => {
    anexarArquivos(Array.from(arquivos.files ?? []));
});

porId("removeSofiaAttachment").addEventListener("click", () => {
    limparAnexo();
});

modoPesquisa.addEventListener("click", () => atualizarSecao("sofia", { modo: "search" }));
modoBase.addEventListener("click", () => atualizarSecao("sofia", { modo: "base" }));

modeloBtn.addEventListener("click", () => {
    if (modeloLista.hidden) {
        abrirMenuModelo();
    } else {
        fecharMenuModelo();
    }
});

modeloBusca.addEventListener("input", () => {
    renderMenuModelo();
});

modeloBusca.addEventListener("keydown", (evento) => {
    if (evento.key === "Escape") {
        evento.stopPropagation();
        fecharMenuModelo();
        modeloBtn.focus();
    }
});

document.addEventListener("click", (evento) => {
    if (!modeloLista.hidden && !modeloWrap.contains(evento.target as Node)) {
        fecharMenuModelo();
    }
});

document.addEventListener("keydown", (evento) => {
    if (evento.key === "Escape" && !modeloLista.hidden) {
        fecharMenuModelo();
    }
});

/* No ditado o microfone vira pausa: a fala para e o texto fica no campo. */
micBtn.addEventListener("click", () => {
    if (modoGravacao === "fala") {
        pausarDitado();
        return;
    }
    if (modoGravacao) {
        pararEEnviar();
        return;
    }
    iniciarGravacao();
});

/* O microfone desabilitado não recebe clique, então quem responde é o
   invólucro — e a explicação chega de qualquer jeito. */
micWrap.addEventListener("click", () => {
    if (audioDisponivel) return;
    explicarSemVoz();
});

vozBtn.addEventListener("click", () => {
    if (conversaPorVoz) {
        sairDaConversaPorVoz();
        return;
    }
    entrarNaConversaPorVoz();
});

vozWrap.addEventListener("click", () => {
    if (ditadoNoNavegador) return;
    explicarSemConversaPorVoz();
});

vozInterromper.addEventListener("click", () => {
    pararFala();
});

vozFechar.addEventListener("click", sairDaConversaPorVoz);

porId("sofiaGravacaoCancelar").addEventListener("click", () => {
    cancelarGravacao();
});

gravacaoParar.addEventListener("click", () => {
    pausarDitado();
});

gravacaoEnviar.addEventListener("click", () => {
    pararEEnviar();
});

document.addEventListener("keydown", (evento) => {
    if (evento.key !== "Escape") return;
    if (modoGravacao) {
        evento.preventDefault();
        cancelarGravacao();
        return;
    }
    if (conversaPorVoz) {
        evento.preventDefault();
        sairDaConversaPorVoz();
        return;
    }
    if (!buscaWrap.hidden) {
        buscaWrap.hidden = true;
        buscaChats.value = "";
        renderHistorico();
        return;
    }
    fecharHistorico();
});

/* Sair da página não pode deixar o microfone aberto nem a Sofia falando
   sozinha: `pagehide` cobre tanto a navegação quanto o fechamento da aba. */
window.addEventListener("pagehide", () => {
    sairDaConversaPorVoz();
    cancelarGravacao();
    pararFala();
    pararStream();
    desligarAnalisador();
    if (timerGravacao !== null) {
        window.clearInterval(timerGravacao);
        timerGravacao = null;
    }
});

observarEstado(["sofia"], () => {
    aplicarModo(obterSecao("sofia").modo);
    renderModelo();
    renderHistorico();
    renderConversa();
});

if (sinteseDeVoz) {
    escolherVozPortuguesa();
    sinteseDeVoz.addEventListener("voiceschanged", escolherVozPortuguesa);
}

prepararEntradaDeVoz();
aplicarModo(obterSecao("sofia").modo);
renderModelo();
desenharIcones(modeloBtn);
void carregarPerguntasDeExemplo();
await hidratarConversas();
renderHistorico();
renderConversa();
entrada.focus();
