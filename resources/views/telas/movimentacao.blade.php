@extends('layouts.app', [
    'tela' => 'movimentacao',
    'titulo' => 'Novos clientes & distratos',
    'descricao' => 'Entradas e saídas da carteira por mês, com o motivo e o aprendizado de cada distrato.',
])

@section('conteudo')
  <section class="page movimentacao-page active" id="movimentacao">
    <div class="movimentacao-head">
      <div>
        <span class="page-overline">CLIENTES • ENTRADAS E SAÍDAS</span>
        <h1>Novos clientes & distratos</h1>
        <p class="muted">
          Quem entrou e quem saiu da carteira no mês, quem está em abertura e o que
          a HC aprendeu com cada desligamento.
        </p>
      </div>
      <div class="movimentacao-acoes">
        <div class="movimentacao-period">
          <label for="movimentacaoMonthFilter">Período</label>
          <select id="movimentacaoMonthFilter"></select>
        </div>
        <button class="primary" id="novoDistrato" type="button">Registrar distrato</button>
      </div>
    </div>

    <div class="movimentacao-kpis" id="movimentacaoKpis">
      <div class="estado-carregando">Carregando período…</div>
    </div>

    <div class="movimentacao-grid">
      <div class="movimentacao-panel">
        <div class="movimentacao-card-head">
          <div>
            <h2>Novos clientes no mês</h2>
            <p>Pela data de início do contrato.</p>
          </div>
          <span class="panel-count" id="novosCount"></span>
        </div>
        <div class="movimentacao-lista" id="novosLista"></div>
      </div>

      <div class="movimentacao-panel">
        <div class="movimentacao-card-head">
          <div>
            <h2>Onboarding</h2>
            <p>Empresas em abertura na automação.</p>
          </div>
          <span class="panel-count" id="aberturaCount"></span>
        </div>
        <div class="movimentacao-lista" id="aberturaLista"></div>
      </div>
    </div>

    <div class="movimentacao-grid">
      <div class="movimentacao-panel">
        <div class="movimentacao-card-head">
          <div>
            <h2>Desligamentos sem registro</h2>
            <p>Em desligamento e ainda sem motivo registrado.</p>
          </div>
          <span class="panel-count" id="semRegistroCount"></span>
        </div>
        <div class="movimentacao-lista" id="semRegistroLista"></div>
      </div>

      <div class="movimentacao-panel">
        <div class="movimentacao-card-head">
          <div>
            <h2>Motivos de saída</h2>
            <p>Distratos dos últimos 12 meses até o período.</p>
          </div>
        </div>
        <div class="movimentacao-bars" id="motivosBarras"></div>
      </div>
    </div>

    <div class="movimentacao-panel">
      <div class="movimentacao-card-head">
        <div>
          <h2>Distratos e aprendizados</h2>
          <p>Últimos 12 meses até o período. Clique em um distrato para editar.</p>
        </div>
        <span class="panel-count" id="distratosCount"></span>
      </div>
      <div class="movimentacao-distratos" id="distratosLista"></div>
    </div>
  </section>
@endsection
