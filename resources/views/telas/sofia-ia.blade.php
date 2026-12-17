@extends('layouts.app', [
    'tela' => 'sofia-ia',
    'titulo' => 'Sofia IA',
    'descricao' => 'Converse com a Sofia e pesquise na base de conhecimento da HC.',
])

@section('conteudo')
  {{-- Interface da assistente, no formato de um chat de IA. --}}
  <section class="page page-cheia active" id="sofia">
    <div
      class="sofia-ai-screen"
      id="sofiaTela"
      data-transcricao-servidor="{{ $transcricaoConfigurada ? '1' : '0' }}"
      data-voz-elevenlabs="{{ $vozElevenLabs ? '1' : '0' }}"
      data-modelos='@json($modelosSofia)'
      data-modelo-padrao="{{ $modeloSofiaPadrao ?? '' }}"
    >
      <button
        type="button"
        class="sofia-historico-fundo"
        id="sofiaHistoricoFundo"
        aria-label="Fechar lista de chats"
        hidden
      ></button>

      <aside class="sofia-historico" id="sofiaHistorico" aria-label="Chats com a Sofia">
        <div class="sofia-historico-topo">
          <button type="button" class="icon-button" id="sofiaBuscaBtn" aria-label="Buscar chats" title="Buscar chats">
            <i data-lucide="search"></i>
          </button>
        </div>

        <button type="button" class="sofia-nova-conversa" id="sofiaNovaConversa">
          <i data-lucide="plus"></i>
          <span>Novo chat</span>
        </button>

        <label class="sofia-busca" id="sofiaBuscaWrap" hidden>
          <span class="sr-only">Buscar chats</span>
          <input id="sofiaBuscaChats" type="search" placeholder="Buscar em chats" autocomplete="off" />
        </label>

        {{-- Os rótulos por data (Hoje, Ontem…) são desenhados junto com a lista. --}}
        <div class="sofia-conversas" id="sofiaConversas"></div>

        <div class="sofia-usuario">
          <span class="avatar sofia-usuario-avatar" id="sofiaUsuarioAvatar" aria-hidden="true"></span>
          <span class="sofia-usuario-texto">
            <strong id="sofiaUsuarioNome"></strong>
            <small id="sofiaUsuarioPerfil"></small>
          </span>
        </div>
      </aside>

      <div class="sofia-ai-main">
        <header class="sofia-topo">
          <div class="sofia-topo-esq">
            <button
              type="button"
              class="icon-button sofia-abrir-historico"
              id="sofiaAbrirHistorico"
              aria-label="Abrir chats"
            >
              <i data-lucide="list"></i>
            </button>
            <h2 class="sofia-titulo-conversa" id="sofiaTituloConversa" hidden>Novo chat</h2>
          </div>

          <div class="sofia-modos" role="group" aria-label="Modo da Sofia">
            <button type="button" class="active" id="sofiaSearchMode">Pesquisar</button>
            <button type="button" id="sofiaComputerMode">Base HC</button>
          </div>

          <div class="sofia-topo-dir">
            <div class="sofia-modelo-wrap" id="sofiaModeloWrap">
              <button
                type="button"
                class="sofia-modelo"
                id="sofiaModelBtn"
                aria-haspopup="listbox"
                aria-expanded="false"
                aria-controls="sofiaModeloLista"
                title="Escolher modelo de IA"
              >
                <span class="sofia-modelo-rotulo">Modelo</span>
                <span class="sofia-modelo-valor">
                  <span class="sofia-modelo-nome" id="sofiaModeloNome">—</span>
                  <span class="sofia-modelo-detalhe" id="sofiaModeloDetalhe"></span>
                  <i data-lucide="chevron-right" aria-hidden="true"></i>
                </span>
              </button>

              <div
                class="sofia-modelo-menu"
                id="sofiaModeloLista"
                role="listbox"
                aria-label="Modelo de IA"
                hidden
              >
                <label class="sofia-modelo-busca" for="sofiaModeloBusca">
                  <i data-lucide="search" aria-hidden="true"></i>
                  <span class="sr-only">Buscar modelos</span>
                  <input
                    id="sofiaModeloBusca"
                    type="search"
                    placeholder="Buscar modelos…"
                    autocomplete="off"
                  />
                </label>
                <div class="sofia-modelo-opcoes" id="sofiaModeloOpcoes"></div>
                <p class="sofia-modelo-rodape">
                  Só aparecem modelos com chave no ambiente.
                </p>
              </div>
            </div>
          </div>
        </header>

        <div class="sofia-coluna" id="sofiaColuna">
          <div class="sofia-palco" id="sofiaPalco">
            {{--
              O chat não é região "ao vivo": ele muda a cada pedaço da resposta e o
              leitor de tela repetiria tudo. Quem avisa o andamento é o status abaixo.
            --}}
            <div class="chat" id="chat"></div>
            <p class="sr-only" id="sofiaStatus" role="status" aria-live="polite"></p>

            <button type="button" class="sofia-ir-ao-fim" id="sofiaIrAoFim" hidden>
              <i data-lucide="arrow-down"></i>
              <span>Ir para o fim</span>
            </button>
          </div>

          <div class="sofia-centro">
            <div class="sofia-welcome" id="sofiaWelcome">
              <div class="sofia-marca" aria-hidden="true"><span>S</span></div>
              <p class="sofia-kicker">Sofia · assistente de IA do HC Brain</p>
              <h1 id="sofiaSaudacao">O que você quer saber?</h1>
              <p class="sofia-welcome-texto" id="sofiaWelcomeTexto">
                Escolha o modelo no topo, pergunte por texto, grave um áudio ou anexe um arquivo.
                Pesquisar busca amplo; Base HC consulta os cadastros da empresa.
              </p>

              {{-- Perguntas de exemplo vindas de /api/sofia/sugestoes: o clique só preenche o campo. --}}
              <div class="sofia-suggestions" id="sofiaSugestoes" hidden></div>
            </div>

            <div class="sofia-compose-wrap" id="sofiaCompose">
              {{-- Bolinha acima do campo, alinhada à coluna — sem cobrir o chat. --}}
              <div
                class="sofia-voz-tela"
                id="sofiaVozTela"
                hidden
                role="dialog"
                aria-modal="false"
                aria-labelledby="sofiaVozTitulo"
              >
                <h2 class="sr-only" id="sofiaVozTitulo">Conversa por voz com a Sofia</h2>

                <button
                  type="button"
                  class="sofia-voz-fechar"
                  id="sofiaVozFechar"
                  title="Sair da conversa por voz"
                  aria-label="Sair da conversa por voz"
                >
                  <i data-lucide="x"></i>
                </button>

                <div class="sofia-esfera" id="sofiaEsfera" data-estado="ouvindo" aria-hidden="true">
                  <span class="sofia-esfera-brilho"></span>
                  <span class="sofia-esfera-anel"></span>
                  <span class="sofia-esfera-nucleo">
                    <i></i>
                    <i></i>
                    <i></i>
                  </span>
                </div>

                <p class="sofia-voz-estado" id="sofiaVozEstado" role="status" aria-live="polite">
                  Ouvindo você…
                </p>

                <p class="sofia-voz-legenda" id="sofiaVozParcial">Fale sua pergunta.</p>

                <button type="button" class="sofia-voz-interromper" id="sofiaVozInterromper" hidden>
                  <i data-lucide="square"></i>
                  <span>Interromper</span>
                </button>
              </div>

              <form class="chat-form" id="chatForm">
                <div class="sofia-attachment" id="sofiaAttachment">
                  <i data-lucide="paperclip"></i>
                  <span class="sofia-attachment-name" id="sofiaAttachmentName"></span>
                  <button
                    type="button"
                    class="icon-button"
                    id="removeSofiaAttachment"
                    aria-label="Remover arquivo"
                  >
                    <i data-lucide="x"></i>
                  </button>
                </div>

                {{--
                  A gravação ocupa o lugar da pílula: cancelar à esquerda, a onda e o
                  tempo no meio, parar e enviar à direita. Parar devolve o texto ao
                  campo para edição; só a seta envia.
                --}}
                <div class="sofia-gravacao" id="sofiaGravacao" hidden role="region" aria-label="Gravação de áudio">
                  <div class="sofia-gravacao-linha">
                    <button
                      type="button"
                      class="sofia-gravacao-botao"
                      id="sofiaGravacaoCancelar"
                      title="Cancelar gravação"
                      aria-label="Cancelar gravação"
                    >
                      <i data-lucide="x"></i>
                    </button>

                    <span class="sofia-gravacao-pulso" aria-hidden="true"></span>
                    <strong class="sofia-gravacao-estado" id="sofiaGravacaoEstado">Ouvindo…</strong>

                    <span class="sofia-onda" aria-hidden="true">
                      @for ($barra = 0; $barra < 9; $barra++)
                        <i></i>
                      @endfor
                    </span>

                    <span class="sofia-gravacao-tempo" id="sofiaGravacaoTempo">0:00</span>

                    <button
                      type="button"
                      class="sofia-gravacao-botao"
                      id="sofiaGravacaoParar"
                      title="Parar e editar o texto"
                      aria-label="Parar e editar o texto"
                    >
                      <i data-lucide="square"></i>
                    </button>

                    <button
                      type="button"
                      class="sofia-gravacao-enviar"
                      id="sofiaGravacaoEnviar"
                      title="Enviar pergunta"
                      aria-label="Enviar pergunta"
                    >
                      <i data-lucide="arrow-up"></i>
                    </button>
                  </div>

                  <p class="sofia-gravacao-parcial" id="sofiaGravacaoParcial" aria-live="polite">
                    Fale sua pergunta.
                  </p>
                </div>

                <div class="sofia-pill">
                  <input type="file" id="sofiaFileInput" hidden multiple accept="audio/*,.webm,.mp3,.m4a,.wav,.ogg,.mpeg,.mp4" />

                  <button type="button" class="sofia-pill-btn" id="sofiaAttachBtn" title="Anexar áudio">
                    <i data-lucide="plus"></i>
                    <span class="sr-only">Anexar áudio</span>
                  </button>

                  <label class="sr-only" for="question">Sua pergunta</label>
                  <textarea
                    id="question"
                    rows="1"
                    autocomplete="off"
                    placeholder="Pergunte à Sofia ou grave um áudio"
                  ></textarea>

                  {{--
                    O invólucro do microfone existe para o estado sem voz: um botão
                    desabilitado não recebe clique, então é ele quem explica o que fazer.
                  --}}
                  <span class="sofia-mic-wrap" id="sofiaMicWrap">
                    <button
                      type="button"
                      class="sofia-pill-btn sofia-mic"
                      id="sofiaMicBtn"
                      title="Gravar áudio"
                      aria-pressed="false"
                      aria-label="Gravar pergunta em áudio"
                    >
                      <i data-lucide="mic"></i>
                    </button>
                  </span>

                  {{-- Mesmo arranjo do microfone: o invólucro explica quando o botão não pode agir. --}}
                  <span class="sofia-voz-wrap" id="sofiaVozWrap">
                    <button
                      type="button"
                      class="sofia-pill-btn sofia-voz-btn"
                      id="sofiaVozBtn"
                      title="Iniciar conversa por voz"
                      aria-pressed="false"
                      aria-label="Iniciar conversa por voz"
                    >
                      <i data-lucide="audio-lines"></i>
                    </button>
                  </span>

                  <button class="sofia-send" id="sofiaSend" type="submit" aria-label="Enviar pergunta" disabled>
                    <i data-lucide="arrow-up"></i>
                  </button>

                  {{-- Toma o lugar do enviar enquanto a Sofia responde. --}}
                  <button
                    class="sofia-send sofia-parar"
                    id="sofiaParar"
                    type="button"
                    title="Parar resposta"
                    aria-label="Parar resposta"
                    hidden
                  >
                    <i data-lucide="square"></i>
                  </button>
                </div>
              </form>

              <p class="sofia-dica" id="sofiaDicaVoz" hidden></p>

              <p class="sofia-aviso" id="sofiaAviso" role="alert" hidden></p>

              <small class="sofia-disclaimer">
                Assistente oficial do HC Brain. Confira informações importantes na base antes de decidir.
                @if ($vozElevenLabs)
                  {{-- O plano gratuito do ElevenLabs exige o crédito à voz gerada. --}}
                  Voz da Sofia gerada com ElevenLabs (elevenlabs.io).
                @endif
              </small>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
@endsection
