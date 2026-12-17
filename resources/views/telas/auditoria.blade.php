@extends('layouts.app', [
    'tela' => 'auditoria',
    'titulo' => 'Auditoria',
    'descricao' => 'Trilha oficial do HC Brain: quem fez o quê, quando, por qual rota, de qual IP e navegador, com alertas de acesso suspeito.',
])

@section('conteudo')
  {{-- Trilha de auditoria: as linhas, o resumo e as redes vêm da API. --}}
  <section class="page active" id="auditoria">
    <div class="page-header">
      <div class="page-header-copy">
        <span class="page-overline">Administração</span>
        <h1>Auditoria</h1>
        <p class="muted">
          Cada ação no HC Brain com data e hora, pessoa, rota e função do sistema, IP,
          navegador e dispositivo. Acessos fora do esperado viram alerta.
        </p>
      </div>
      <a class="secondary auditoria-exportar" id="auditoriaExportar" href="/api/auditoria/exportar" download>
        <i data-lucide="download"></i>
        <span>Exportar planilha</span>
      </a>
    </div>

    <div class="auditoria-resumo" id="auditoriaResumo" aria-live="polite">
      <div class="estado-carregando">Carregando o resumo…</div>
    </div>

    <div class="auditoria-abas" role="tablist" aria-label="Partes da auditoria">
      <button type="button" class="auditoria-aba active" role="tab" aria-selected="true" data-aba="trilha">Trilha</button>
      <button type="button" class="auditoria-aba" role="tab" aria-selected="false" data-aba="alertas">
        Alertas <span class="auditoria-aba-contador" id="auditoriaContadorAlertas" hidden></span>
      </button>
      <button type="button" class="auditoria-aba" role="tab" aria-selected="false" data-aba="redes">Redes confiáveis</button>
    </div>

    <div id="auditoriaPainelTrilha">
      <form class="filtros" id="auditoriaFiltros">
        <div class="campo">
          <label for="auditoriaBusca">Buscar</label>
          <input id="auditoriaBusca" placeholder="Pessoa, registro, rota, função ou IP..." autocomplete="off" />
        </div>
        <div class="campo">
          <label for="auditoriaAcao">Ação</label>
          <select id="auditoriaAcao">
            <option value="">Todas</option>
            <option value="criou">Criou</option>
            <option value="alterou">Alterou</option>
            <option value="excluiu">Excluiu</option>
            <option value="abriu">Abriu documento</option>
            <option value="acessou">Abriu tela</option>
            <option value="negado">Acesso negado</option>
            <option value="entrou">Entrou</option>
            <option value="saiu">Saiu</option>
            <option value="falhou">Senha errada</option>
            <option value="exportou">Exportou</option>
          </select>
        </div>
        <div class="campo">
          <label for="auditoriaEntidade">Tipo de registro</label>
          <select id="auditoriaEntidade">
            <option value="">Todos</option>
          </select>
        </div>
        <div class="campo">
          <label for="auditoriaOrigem">Origem</label>
          <select id="auditoriaOrigem">
            <option value="">Tela e Sofia</option>
            <option value="Tela">Tela</option>
            <option value="Sofia">Sofia</option>
          </select>
        </div>
        <div class="campo">
          <label for="auditoriaIp">IP</label>
          <input id="auditoriaIp" placeholder="Ex.: 189.10.20.30" autocomplete="off" />
        </div>
        <div class="campo">
          <label for="auditoriaDe">De</label>
          <input id="auditoriaDe" type="date" />
        </div>
        <div class="campo">
          <label for="auditoriaAte">Até</label>
          <input id="auditoriaAte" type="date" />
        </div>
        <button class="clear-filters" id="auditoriaLimpar" type="button">Limpar filtros</button>
      </form>

      <div class="panel">
        <div class="panel-head">
          <div>
            <h2 id="auditoriaTituloLista">Trilha</h2>
            <p id="auditoriaDescricaoLista">Do mais recente ao mais antigo. Clique numa linha para ver todos os detalhes.</p>
          </div>
          <span class="panel-count" id="auditoriaTotal">0 registros</span>
        </div>
        <div class="tabela-wrap">
          <table class="tabela auditoria-tabela">
            <thead>
              <tr>
                <th>Data e hora</th>
                <th>Pessoa</th>
                <th>Evento</th>
                <th>Rota e função</th>
                <th>IP</th>
                <th>Navegador</th>
                <th>Origem</th>
              </tr>
            </thead>
            <tbody id="auditoriaLista">
              <tr><td colspan="7"><div class="estado-carregando">Carregando a trilha…</div></td></tr>
            </tbody>
          </table>
        </div>
        <div class="auditoria-paginacao" id="auditoriaPaginacao" hidden>
          <button class="secondary" id="auditoriaAnterior" type="button">Anterior</button>
          <span id="auditoriaPagina"></span>
          <button class="secondary" id="auditoriaProxima" type="button">Próxima</button>
        </div>
      </div>
    </div>

    <div id="auditoriaPainelRedes" hidden>
      <div class="panel">
        <div class="panel-head">
          <div>
            <h2>Redes confiáveis</h2>
            <p>
              Entrar no HC Brain de um IP fora destas redes gera um alerta e um e-mail para o
              Desenvolvedor e a Gestão. Sem nenhuma rede cadastrada, o IP não gera alerta.
            </p>
          </div>
          <button class="primary" id="auditoriaNovaRede" type="button" hidden>
            <i data-lucide="plus"></i>
            <span>Adicionar rede</span>
          </button>
        </div>
        <div class="panel-body">
          <p class="auditoria-meu-ip" id="auditoriaMeuIp"></p>
          <div id="auditoriaRedes"><div class="estado-carregando">Carregando as redes…</div></div>
          <p class="auditoria-nota">
            O endereço MAC do computador não chega a nenhum site: o navegador não o informa. Para
            reconhecer o computador, o HC Brain guarda um identificador aleatório no navegador
            (a coluna "dispositivo"). Ele muda se a pessoa limpar os dados do navegador ou usar
            outro navegador.
          </p>
        </div>
      </div>
    </div>
  </section>
@endsection
