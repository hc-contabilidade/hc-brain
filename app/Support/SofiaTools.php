<?php

namespace App\Support;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Pasta;
use App\Models\Processo;
use App\Models\Projeto;
use App\Models\RegistroAuditoria;
use App\Models\ResultadoPesquisa;
use App\Models\Reuniao;
use App\Models\Socio;
use App\Models\Treinamento;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Consultas e ações que a Sofia faz na mesma base das outras telas. O modelo
 * não recebe a carteira inteira: ele pede o que precisa, lê o JSON e, quando
 * pedirem, cria usuário/projeto/processo/documento/imagem ou entrega links.
 * Usuário também pode ser excluído, sempre com confirmação em outra mensagem.
 * Empresas e reuniões ficam só na consulta.
 */
final class SofiaTools
{
    public const LIMITE_BUSCA = 10;

    public const LIMITE_LISTA = 20;

    public const LIMITE_TREINAMENTO = 6;

    /** Ferramentas que pertencem a uma tela: só existem para quem abre essa tela. */
    private const TELA_DA_FERRAMENTA = [
        'listar_usuarios' => 'usuarios',
        'criar_usuario' => 'usuarios',
        'excluir_usuarios' => 'usuarios',
        'gerar_pdf_usuarios' => 'usuarios',
        'listar_reunioes' => 'reunioes',
        'listar_projetos' => 'projetos',
        'criar_projeto' => 'projetos',
        'listar_processos' => 'processos',
        'criar_processo' => 'processos',
        'consultar_auditoria' => 'auditoria',
    ];

    /**
     * Definições oferecidas ao modelo para quem está perguntando. Ferramenta
     * que o perfil não pode usar nem é oferecida.
     *
     * @return list<array{type: string, function: array<string, mixed>}>
     */
    public static function definicoes(): array
    {
        return array_values(array_filter(
            self::todasAsDefinicoes(),
            fn (array $definicao) => self::podeUsar($definicao['function']['name']),
        ));
    }

    private static function podeUsar(string $ferramenta): bool
    {
        $tela = self::TELA_DA_FERRAMENTA[$ferramenta] ?? null;

        return $tela === null || SofiaContexto::acessaTela($tela);
    }

    /**
     * @return list<array{type: string, function: array<string, mixed>}>
     */
    private static function todasAsDefinicoes(): array
    {
        return [
            self::funcao(
                'contar',
                'Devolve os totais atuais da base HC: empresas, reuniões, documentos, usuários, fontes, treinamentos, projetos e processos. "reunioes" é o total de todas as situações; para agendadas, concluídas ou canceladas use "reunioes_por_status".',
                [],
            ),
            self::funcao(
                'pesquisar',
                'Busca ampla no índice interno, em documentos e em empresas. Use no modo Pesquisar ou quando a pessoa não souber o cadastro exato.',
                [
                    'termo' => ['type' => 'string', 'description' => 'O que procurar: nome, tema, documento, pessoa ou processo.'],
                ],
                ['termo'],
            ),
            self::funcao(
                'buscar_empresas',
                'Busca empresas da carteira pelo nome. Use antes de detalhar quando a pessoa citar um cliente. Não lista a carteira inteira.',
                [
                    'nome' => ['type' => 'string', 'description' => 'Trecho do nome da empresa ou cliente.'],
                ],
                ['nome'],
            ),
            self::funcao(
                'detalhar_empresa',
                'Detalha uma empresa: status, sócio, fontes, última reunião, treinamentos, financeiro e o caminho da tela.',
                [
                    'empresa_id' => ['type' => 'string', 'description' => 'Id da empresa, se já conhecido.'],
                    'nome' => ['type' => 'string', 'description' => 'Nome da empresa, se o id ainda não for conhecido.'],
                ],
            ),
            self::funcao(
                'listar_reunioes',
                'Lista reuniões. Para hoje/amanhã/esta semana/semana que vem, passe data. Para as que ainda vão acontecer, passe proximas=true. Sem filtro devolve as mais recentes.',
                [
                    'data' => ['type' => 'string', 'description' => 'hoje, amanhã, ontem, esta semana, semana que vem, próxima segunda, YYYY-MM-DD ou dd/mm/aaaa.'],
                    'de' => ['type' => 'string', 'description' => 'Início do período, inclusive. Mesmos formatos de data.'],
                    'ate' => ['type' => 'string', 'description' => 'Fim do período, inclusive. Mesmos formatos de data.'],
                    'proximas' => ['type' => 'boolean', 'description' => 'Só as reuniões de hoje em diante, da mais cedo para a mais tarde.'],
                    'minhas' => ['type' => 'boolean', 'description' => 'Só as reuniões em que quem pergunta é responsável.'],
                    'tipo' => ['type' => 'string', 'enum' => Reuniao::TIPOS, 'description' => 'Tipo da reunião.'],
                    'status' => ['type' => 'string', 'enum' => Reuniao::STATUS, 'description' => 'Status da reunião.'],
                    'empresa' => ['type' => 'string', 'description' => 'Id ou nome da empresa.'],
                    'responsavel' => ['type' => 'string', 'description' => 'Nome de quem conduz a reunião.'],
                ],
            ),
            self::funcao(
                'listar_projetos',
                'Lista projetos da carteira da HC, com filtro opcional de status, termo ou responsável.',
                [
                    'status' => ['type' => 'string', 'enum' => Projeto::STATUS, 'description' => 'Status do projeto.'],
                    'termo' => ['type' => 'string', 'description' => 'Trecho do nome ou da descrição.'],
                    'minhas' => ['type' => 'boolean', 'description' => 'Só os projetos em que quem pergunta é responsável.'],
                ],
            ),
            self::funcao(
                'listar_processos',
                'Lista processos internos documentados, com as etapas na ordem de execução.',
                [
                    'termo' => ['type' => 'string', 'description' => 'Trecho do nome, da área ou da descrição.'],
                ],
            ),
            self::funcao(
                'buscar_documentos',
                'Busca arquivos da base de documentos pelo nome ou pela pasta. Cada item traz o link de download (arquivo) para colar na resposta.',
                [
                    'termo' => ['type' => 'string', 'description' => 'Trecho do nome do arquivo.'],
                    'pasta' => ['type' => 'string', 'description' => 'Nome da pasta (Comercial, Projetos, Financeiro…).'],
                ],
            ),
            self::funcao(
                'buscar_pessoas',
                'Busca sócios de clientes e pessoas da equipe pelo nome.',
                [
                    'nome' => ['type' => 'string', 'description' => 'Trecho do nome da pessoa.'],
                ],
                ['nome'],
            ),
            self::funcao(
                'buscar_treinamentos',
                'Busca conteúdos de capacitação (cursos, trilhas, manuais, fluxogramas).',
                [
                    'termo' => ['type' => 'string', 'description' => 'Tema, título ou processo.'],
                    'empresa' => ['type' => 'string', 'description' => 'Id ou nome da empresa para conteúdos vinculados a ela.'],
                ],
            ),
            self::funcao(
                'listar_usuarios',
                'Lista os usuários cadastrados no HC Brain (equipe com acesso). Use quando pedirem a lista de usuários/colaboradores ou antes de montar um PDF com eles.',
                [
                    'termo' => ['type' => 'string', 'description' => 'Trecho do nome ou e-mail.'],
                    'perfil' => ['type' => 'string', 'enum' => User::PERFIS, 'description' => 'Filtrar por perfil.'],
                    'area' => ['type' => 'string', 'enum' => User::AREAS, 'description' => 'Filtrar por área.'],
                    'status' => ['type' => 'string', 'enum' => User::STATUS, 'description' => 'Filtrar por status. Padrão: todos.'],
                ],
            ),
            self::funcao(
                'criar_usuario',
                'Cadastra uma pessoa no HC Brain (acesso ao sistema) em duas etapas. 1) Chame com nome, e-mail e os demais dados: nada é cadastrado, volta o resumo, que fica guardado. Mostre o resumo e peça para a pessoa responder "confirmo". 2) Quando a mensagem seguinte da pessoa for "confirmo", chame só com confirmar=true para cadastrar. Nunca faça as duas etapas na mesma resposta. A senha é sempre gerada pelo sistema.',
                [
                    'nome' => ['type' => 'string', 'description' => 'Nome completo (etapa 1).'],
                    'email' => ['type' => 'string', 'description' => 'E-mail de acesso (etapa 1).'],
                    'perfil' => ['type' => 'string', 'enum' => User::PERFIS, 'description' => 'Padrão: Colaborador.'],
                    'area' => ['type' => 'string', 'enum' => User::AREAS, 'description' => 'Área. Se omitida, usa a de quem pergunta ou Gestão.'],
                    'status' => ['type' => 'string', 'enum' => User::STATUS, 'description' => 'Padrão: Ativo.'],
                    'confirmar' => ['type' => 'boolean', 'description' => 'true para cadastrar o que foi preparado na etapa 1 (etapa 2).'],
                ],
            ),
            self::funcao(
                'excluir_usuarios',
                'Exclui usuários do HC Brain em duas etapas. 1) Chame com ids (de listar_usuarios): nada é apagado, volta a lista de quem sairá, que fica guardada. Mostre essa lista e peça para a pessoa responder "confirmo". 2) Quando a mensagem seguinte da pessoa for "confirmo", chame só com confirmar=true (sem ids) para excluir a lista guardada. Nunca faça as duas etapas na mesma resposta.',
                [
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Ids dos usuários a excluir (etapa 1).'],
                    'confirmar' => ['type' => 'boolean', 'description' => 'true para excluir a lista preparada na etapa 1 (etapa 2).'],
                ],
            ),
            self::funcao(
                'gerar_pdf_usuarios',
                'Gera um PDF novo com a lista atual de usuários do HC Brain e grava em Documentos. Use quando pedirem PDF/lista/relatório dos usuários para baixar. Não use entregar_documento nem diga que não consegue acessar a lista.',
                [
                    'nome' => ['type' => 'string', 'description' => 'Nome do PDF (sem extensão). Padrão: Lista de Usuários.'],
                    'status' => ['type' => 'string', 'enum' => User::STATUS, 'description' => 'Filtrar por status. Padrão: todos.'],
                    'pasta' => ['type' => 'string', 'description' => 'Pasta de destino. Se omitida, usa/cria "Sofia".'],
                ],
            ),
            self::funcao(
                'entregar_documento',
                'Localiza um arquivo que JÁ existe na base e devolve o link de download. Use só quando pedirem um documento existente pelo nome. Não use para criar lista/relatório novo em PDF.',
                [
                    'termo' => ['type' => 'string', 'description' => 'Trecho do nome do arquivo.'],
                    'pasta' => ['type' => 'string', 'description' => 'Pasta opcional para afunilar (Comercial, Projetos…).'],
                ],
                ['termo'],
            ),
            self::funcao(
                'criar_documento',
                'Cria um arquivo PDF novo na base de Documentos. Use para checklist, ata, roteiro ou texto que você já tenha. Para PDF da lista de usuários, prefira gerar_pdf_usuarios.',
                [
                    'nome' => ['type' => 'string', 'description' => 'Nome do documento (sem extensão). O arquivo será nome.pdf.'],
                    'conteudo' => ['type' => 'string', 'description' => 'Texto puro do PDF, sem markdown (sem **negrito** nem [texto](url)). Links como "rótulo: https://…".'],
                    'pasta' => ['type' => 'string', 'description' => 'Pasta de destino. Se omitida ou inexistente, usa/cria "Sofia".'],
                ],
                ['nome', 'conteudo'],
            ),
            self::funcao(
                'criar_imagem',
                'Gera uma imagem com IA e grava na base de Documentos. Use quando pedirem para criar/gerar uma imagem, ilustração ou arte.',
                [
                    'prompt' => ['type' => 'string', 'description' => 'Descrição visual clara do que gerar.'],
                    'nome' => ['type' => 'string', 'description' => 'Nome do arquivo (sem extensão). Se omitido, deriva do prompt.'],
                    'pasta' => ['type' => 'string', 'description' => 'Pasta de destino. Se omitida ou inexistente, usa/cria "Sofia".'],
                ],
                ['prompt'],
            ),
            self::funcao(
                'criar_projeto',
                'Cadastra um projeto na base. Use quando pedirem para criar um projeto.',
                [
                    'nome' => ['type' => 'string', 'description' => 'Nome do projeto.'],
                    'descricao' => ['type' => 'string', 'description' => 'Descrição curta do objetivo.'],
                    'responsavel' => ['type' => 'string', 'description' => 'Quem conduz. Se omitido, usa quem está perguntando.'],
                    'area' => ['type' => 'string', 'description' => 'Área (Comercial, Operações…). Padrão: a área de quem pergunta, ou Geral.'],
                    'status' => ['type' => 'string', 'enum' => Projeto::STATUS, 'description' => 'Padrão: Planejado.'],
                    'prioridade' => ['type' => 'string', 'enum' => Projeto::PRIORIDADES, 'description' => 'Padrão: Média.'],
                    'inicio' => ['type' => 'string', 'description' => 'Data de início. Padrão: hoje.'],
                    'prazo' => ['type' => 'string', 'description' => 'Prazo. Padrão: 30 dias após o início.'],
                    'empresa' => ['type' => 'string', 'description' => 'Id ou nome da empresa vinculada, se houver.'],
                ],
                ['nome', 'descricao'],
            ),
            self::funcao(
                'criar_processo',
                'Documenta um processo interno com etapas. Use quando pedirem para criar/cadastrar um processo.',
                [
                    'nome' => ['type' => 'string', 'description' => 'Nome do processo.'],
                    'descricao' => ['type' => 'string', 'description' => 'O que o processo cobre.'],
                    'etapas' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Etapas na ordem de execução (pelo menos uma).'],
                    'responsavel' => ['type' => 'string', 'description' => 'Quem é dono do processo. Se omitido, usa quem está perguntando.'],
                    'area' => ['type' => 'string', 'description' => 'Área. Padrão: a área de quem pergunta, ou Geral.'],
                    'frequencia' => ['type' => 'string', 'description' => 'Com que frequência roda. Padrão: Sob demanda.'],
                ],
                ['nome', 'descricao', 'etapas'],
            ),
            self::funcao(
                'consultar_auditoria',
                'Consulta a trilha de auditoria: quem criou, alterou, excluiu ou abriu cada registro, quem entrou, saiu, errou a senha, abriu uma tela ou teve acesso negado, quando (com segundos), por qual rota e função, de qual IP e navegador, e os alertas de acesso suspeito. Use para "quem cadastrou o usuário X?", "o que a Joana alterou hoje?", "de qual IP a Joana entrou?", "teve algum alerta hoje?". Devolve os mais recentes primeiro.',
                [
                    'busca' => ['type' => 'string', 'description' => 'Trecho do nome de quem fez, do registro mexido (ex.: nome do usuário) ou do tipo (Usuário, Projeto…).'],
                    'acao' => ['type' => 'string', 'enum' => RegistroAuditoria::ACOES, 'description' => 'Filtrar por ação.'],
                    'origem' => ['type' => 'string', 'enum' => RegistroAuditoria::ORIGENS, 'description' => 'Filtrar por onde foi feito.'],
                    'desde' => ['type' => 'string', 'description' => 'Data inicial (AAAA-MM-DD, DD/MM/AAAA, hoje, ontem).'],
                ],
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     */
    public static function executar(string $nome, array $argumentos): string
    {
        // O modelo pode chamar uma ferramenta que não foi oferecida a ele.
        if (! self::podeUsar($nome)) {
            return json_encode(
                ['erro' => 'Quem pergunta não tem acesso a '.Telas::porId(self::TELA_DA_FERRAMENTA[$nome])['titulo'].' no HC Brain.'],
                JSON_UNESCAPED_UNICODE,
            ) ?: '{"erro":"sem permissão"}';
        }

        try {
            // O que a Sofia grava entra na trilha de auditoria como feito
            // pela Sofia, em nome de quem pergunta.
            $resultado = Auditoria::pelaSofia(fn (): array => match ($nome) {
                'contar' => self::contar(),
                'pesquisar' => self::pesquisar($argumentos),
                'buscar_empresas' => self::buscarEmpresas($argumentos),
                'detalhar_empresa' => self::detalharEmpresa($argumentos),
                'listar_reunioes' => self::listarReunioes($argumentos),
                'listar_projetos' => self::listarProjetos($argumentos),
                'listar_processos' => self::listarProcessos($argumentos),
                'buscar_documentos' => self::buscarDocumentos($argumentos),
                'buscar_pessoas' => self::buscarPessoas($argumentos),
                'buscar_treinamentos' => self::buscarTreinamentos($argumentos),
                'listar_usuarios' => self::listarUsuarios($argumentos),
                'criar_usuario' => self::criarUsuario($argumentos),
                'excluir_usuarios' => self::excluirUsuarios($argumentos),
                'gerar_pdf_usuarios' => self::gerarPdfUsuarios($argumentos),
                'entregar_documento' => self::entregarDocumento($argumentos),
                'criar_documento' => self::criarDocumento($argumentos),
                'criar_imagem' => self::criarImagem($argumentos),
                'criar_projeto' => self::criarProjeto($argumentos),
                'criar_processo' => self::criarProcesso($argumentos),
                'consultar_auditoria' => self::consultarAuditoria($argumentos),
                default => ['erro' => 'ferramenta não encontrada'],
            }, $nome);
        } catch (Throwable $excecao) {
            report($excecao);

            $resultado = ['erro' => 'falha ao executar na base'];
        }

        return json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"erro":"falha ao serializar"}';
    }

    /**
     * @param  array<string, array<string, mixed>>  $propriedades
     * @param  list<string>  $obrigatorios
     * @return array{type: string, function: array<string, mixed>}
     */
    private static function funcao(string $nome, string $descricao, array $propriedades, array $obrigatorios = []): array
    {
        $parametros = [
            'type' => 'object',
            'properties' => $propriedades === [] ? new stdClass : $propriedades,
        ];

        if ($obrigatorios !== []) {
            $parametros['required'] = $obrigatorios;
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => $nome,
                'description' => $descricao,
                'parameters' => $parametros,
            ],
        ];
    }

    /** @return array<string, int|array<string, int>> */
    private static function contar(): array
    {
        return [
            ...Contadores::doInicio(),
            'reunioes_por_status' => Reuniao::query()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(fn (mixed $total): int => (int) $total)
                ->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function pesquisar(array $argumentos): array
    {
        $termo = self::texto($argumentos, 'termo');
        if ($termo === '') {
            return ['erro' => 'Informe o que procurar.'];
        }

        $como = self::contem($termo);

        $indice = ResultadoPesquisa::query()
            ->where(function (Builder $consulta) use ($como): void {
                $consulta->where('titulo', 'like', $como)
                    ->orWhere('texto', 'like', $como)
                    ->orWhere('meta', 'like', $como)
                    ->orWhere('area', 'like', $como);
            })
            ->orderBy('ordem')
            ->limit(self::LIMITE_BUSCA)
            ->get();

        $empresas = Empresa::query()
            ->where('nome', 'like', $como)
            ->orderBy('nome')
            ->limit(5)
            ->get(['id', 'nome', 'status']);

        $documentos = Documento::query()
            ->with('pasta')
            ->where('nome', 'like', $como)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get();

        return [
            'caminho' => Telas::caminho('pesquisa'),
            'indice' => $indice->map(fn (ResultadoPesquisa $item) => [
                'tipo' => $item->tipo,
                'area' => $item->area,
                'titulo' => $item->titulo,
                'texto' => self::trecho($item->texto, 280),
                'meta' => $item->meta,
            ])->all(),
            'empresas' => $empresas->map(fn (Empresa $empresa) => [
                'nome' => $empresa->nome,
                'status' => $empresa->status,
                'caminho' => Telas::caminho('cliente', ['id' => $empresa->id]),
            ])->all(),
            'documentos' => $documentos->map(fn (Documento $documento) => self::resumoDocumento($documento))->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function buscarEmpresas(array $argumentos): array
    {
        $nome = self::texto($argumentos, 'nome');

        if ($nome === '') {
            return ['erro' => 'Informe um trecho do nome da empresa.'];
        }

        $empresas = Empresa::query()
            ->where('nome', 'like', self::contem($nome))
            ->orderBy('nome')
            ->limit(self::LIMITE_BUSCA)
            ->get(['id', 'nome', 'setor', 'status']);

        return [
            'total' => $empresas->count(),
            'empresas' => $empresas->map(fn (Empresa $empresa) => [
                'id' => $empresa->id,
                'nome' => $empresa->nome,
                'setor' => $empresa->setor,
                'status' => $empresa->status,
                'caminho' => Telas::caminho('cliente', ['id' => $empresa->id]),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function detalharEmpresa(array $argumentos): array
    {
        $empresa = self::encontrarEmpresa(
            self::texto($argumentos, 'empresa_id'),
            self::texto($argumentos, 'nome'),
        );

        if ($empresa === null) {
            return ['erro' => 'Empresa não encontrada na base.'];
        }

        $veFinanceiro = SofiaContexto::acessaTela('financeiro');
        $empresa->load(['socio', 'fontes', 'treinamentos', 'ultimaReuniao', ...($veFinanceiro ? ['financeiro'] : [])]);
        $socio = $empresa->socio;
        $ultima = $empresa->ultimaReuniao;
        $financeiro = $veFinanceiro ? $empresa->financeiro : null;

        return [
            'id' => $empresa->id,
            'nome' => $empresa->nome,
            'setor' => $empresa->setor,
            'status' => $empresa->status,
            'caminho' => Telas::caminho('cliente', ['id' => $empresa->id]),
            'caminho_financeiro' => $veFinanceiro ? Telas::caminho('financeiro') : null,
            'socio' => $socio === null ? null : [
                'nome' => $socio->nome,
                'cargo' => $socio->cargo,
                'email' => $socio->email,
                'telefone' => $socio->telefone,
                'participacao' => $socio->participacao,
            ],
            'fontes' => $empresa->fontes->map(fn ($fonte) => $fonte->nome)->all(),
            'ultima_reuniao' => $ultima === null ? null : [
                'tipo' => $ultima->tipo,
                'data' => $ultima->data?->format('d/m/Y'),
                'status' => $ultima->status,
            ],
            'financeiro' => $financeiro === null ? null : [
                'regime' => $financeiro->regime,
                'desde' => $financeiro->desde?->format('d/m/Y'),
                'meses' => $financeiro->mesesDeVida(),
                'honorario_atual' => $financeiro->atual,
                'honorario_primeiro' => $financeiro->primeiro,
                'total' => $financeiro->total,
                'saldo' => $financeiro->saldo,
                'receber' => $financeiro->receber,
                'despesas' => $financeiro->despesas,
                'margem' => $financeiro->margem,
            ],
            'treinamentos' => $empresa->treinamentos
                ->take(self::LIMITE_TREINAMENTO)
                ->map(fn (Treinamento $item) => [
                    'titulo' => $item->titulo,
                    'tipo' => $item->tipo,
                ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function listarReunioes(array $argumentos): array
    {
        $consulta = Reuniao::query()->with('empresa');
        $hoje = now(GoogleAgenda::FUSO)->toDateString();
        $ordemDoDia = false;
        $proximas = self::booleano($argumentos, 'proximas');
        $quando = null;

        $data = self::texto($argumentos, 'data');
        if ($data !== '') {
            $quando = self::interpretarQuando($data);
            if ($quando === null) {
                return self::erroDeData('Data inválida. Use hoje, amanhã, ontem, esta semana, semana que vem, próxima segunda, YYYY-MM-DD ou dd/mm/aaaa.');
            }

            if (($quando['tipo'] ?? '') === 'proximas') {
                $proximas = true;
            } elseif (($quando['tipo'] ?? '') === 'dia') {
                $consulta->whereDate('data', $quando['iso']);
                $ordemDoDia = true;
            } else {
                $consulta->whereDate('data', '>=', $quando['de']);
                $consulta->whereDate('data', '<=', $quando['ate']);
            }
        } else {
            $de = self::texto($argumentos, 'de');
            if ($de !== '') {
                $isoDe = self::dataDoArgumento($de);
                if ($isoDe === null) {
                    return self::erroDeData('Data inicial inválida. Use hoje, amanhã, ontem, YYYY-MM-DD ou dd/mm/aaaa.');
                }
                $consulta->whereDate('data', '>=', $isoDe);
            }

            $ate = self::texto($argumentos, 'ate');
            if ($ate !== '') {
                $isoAte = self::dataDoArgumento($ate);
                if ($isoAte === null) {
                    return self::erroDeData('Data final inválida. Use hoje, amanhã, ontem, YYYY-MM-DD ou dd/mm/aaaa.');
                }
                $consulta->whereDate('data', '<=', $isoAte);
            }
        }

        if ($proximas && $data === '') {
            $consulta->whereDate('data', '>=', $hoje);
        } elseif ($proximas && ($quando['tipo'] ?? '') === 'proximas') {
            $consulta->whereDate('data', '>=', $hoje);
        }

        $tipo = self::texto($argumentos, 'tipo');
        if ($tipo !== '' && in_array($tipo, Reuniao::TIPOS, true)) {
            $consulta->where('tipo', $tipo);
        }

        $status = self::texto($argumentos, 'status');
        if ($status !== '' && in_array($status, Reuniao::STATUS, true)) {
            $consulta->where('status', $status);
        } elseif ($proximas) {
            $consulta->where('status', '!=', 'Cancelada');
        }

        $empresaFiltro = self::texto($argumentos, 'empresa');
        if ($empresaFiltro !== '') {
            $empresa = self::encontrarEmpresa($empresaFiltro, $empresaFiltro);
            if ($empresa === null) {
                return ['erro' => 'Empresa não encontrada na base.', 'reunioes' => []];
            }
            $consulta->where('empresa_id', $empresa->id);
        }

        $responsavel = self::texto($argumentos, 'responsavel');
        if (self::booleano($argumentos, 'minhas')) {
            $nome = SofiaContexto::nome();
            if ($nome === '') {
                return ['erro' => 'Não sei quem está perguntando para filtrar as suas reuniões.', 'reunioes' => []];
            }
            $consulta->where('responsavel', 'like', self::contem($nome));
        } elseif ($responsavel !== '') {
            $consulta->where('responsavel', 'like', self::contem($responsavel));
        }

        if ($ordemDoDia) {
            $consulta->orderBy('horario')->orderBy('id');
        } elseif ($proximas || $data !== '') {
            $consulta->orderBy('data')->orderBy('horario')->orderBy('id');
        } else {
            $consulta->orderByDesc('data')->orderByDesc('id');
        }

        $total = (clone $consulta)->count();
        $reunioes = $consulta->limit(self::LIMITE_LISTA)->get();

        return [
            'hoje' => now(GoogleAgenda::FUSO)->format('d/m/Y'),
            'caminho' => Telas::caminho('reunioes'),
            'total' => $total,
            'mostradas' => $reunioes->count(),
            'reunioes' => $reunioes->map(fn (Reuniao $reuniao) => [
                'id' => $reuniao->id,
                'titulo' => $reuniao->titulo,
                'tipo' => $reuniao->tipo,
                'data' => $reuniao->data?->format('d/m/Y'),
                'horario' => $reuniao->horario,
                'status' => $reuniao->status,
                'empresa' => $reuniao->nomeDaEmpresa(),
                'responsavel' => $reuniao->responsavel,
                'participantes' => $reuniao->participantes,
                'resumo' => self::trecho($reuniao->resumo),
                'decisoes' => self::lista($reuniao->decisoes),
                'proximos_passos' => self::lista($reuniao->proximos_passos),
                // Meet abre a videochamada; caminho leva ao card dessa reunião.
                'link_meet' => $reuniao->link_meet,
                'caminho' => Telas::caminho('reunioes').'?reuniao='.$reuniao->id,
                'caminho_rotulo' => 'Abrir card no HC Brain',
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function listarProjetos(array $argumentos): array
    {
        $consulta = Projeto::query()->with('empresa')->orderBy('ordem');
        $hoje = today();

        $status = self::texto($argumentos, 'status');
        if ($status !== '' && in_array($status, Projeto::STATUS, true)) {
            $consulta->where('status', $status);
        }

        $termo = self::texto($argumentos, 'termo');
        if ($termo !== '') {
            $consulta->where(function (Builder $q) use ($termo): void {
                $q->where('nome', 'like', self::contem($termo))
                    ->orWhere('descricao', 'like', self::contem($termo));
            });
        }

        if (self::booleano($argumentos, 'minhas')) {
            $nome = SofiaContexto::nome();
            if ($nome === '') {
                return ['erro' => 'Não sei quem está perguntando para filtrar os seus projetos.', 'projetos' => []];
            }
            $consulta->where('responsavel', 'like', self::contem($nome));
        }

        $total = (clone $consulta)->count();
        $projetos = $consulta->limit(self::LIMITE_LISTA)->get();

        return [
            'caminho' => Telas::caminho('projetos'),
            'total' => $total,
            'mostradas' => $projetos->count(),
            'projetos' => $projetos->map(fn (Projeto $projeto) => [
                'id' => $projeto->id,
                'nome' => $projeto->nome,
                'descricao' => self::trecho($projeto->descricao),
                'status' => $projeto->status,
                'progresso' => $projeto->progresso,
                'responsavel' => $projeto->responsavel,
                'prazo' => $projeto->prazo?->format('d/m/Y'),
                'dias_restantes' => $projeto->prazo === null ? null : (int) $hoje->diffInDays($projeto->prazo, false),
                'empresa' => $projeto->empresa?->nome,
                'caminho' => Telas::caminho('projetos'),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function listarProcessos(array $argumentos): array
    {
        $consulta = Processo::query()->orderBy('ordem');
        $termo = self::texto($argumentos, 'termo');

        if ($termo !== '') {
            $consulta->where(function (Builder $q) use ($termo): void {
                $q->where('nome', 'like', self::contem($termo))
                    ->orWhere('descricao', 'like', self::contem($termo))
                    ->orWhere('area', 'like', self::contem($termo));
            });
        }

        $total = (clone $consulta)->count();
        $processos = $consulta->limit(self::LIMITE_LISTA)->get();

        return [
            'caminho' => Telas::caminho('processos'),
            'total' => $total,
            'mostradas' => $processos->count(),
            'processos' => $processos->map(fn (Processo $processo) => [
                'id' => $processo->id,
                'nome' => $processo->nome,
                'descricao' => self::trecho($processo->descricao),
                'area' => $processo->area,
                'responsavel' => $processo->responsavel,
                'etapas' => is_array($processo->etapas) ? array_values($processo->etapas) : [],
                'caminho' => Telas::caminho('processos'),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function buscarDocumentos(array $argumentos): array
    {
        $consulta = Documento::query()->with(['pasta', 'enviadoPor'])->orderByDesc('updated_at');
        $termo = self::texto($argumentos, 'termo');
        $pasta = self::texto($argumentos, 'pasta');

        if ($termo !== '') {
            $consulta->where('nome', 'like', self::contem($termo));
        }

        if ($pasta !== '') {
            $consulta->whereHas('pasta', function (Builder $q) use ($pasta): void {
                $q->where('nome', 'like', self::contem($pasta));
            });
        }

        if ($termo === '' && $pasta === '') {
            return ['erro' => 'Informe um trecho do nome ou a pasta do documento.'];
        }

        $total = (clone $consulta)->count();
        $documentos = $consulta->limit(self::LIMITE_LISTA)->get();

        return [
            'caminho' => Telas::caminho('documentos'),
            'total' => $total,
            'mostradas' => $documentos->count(),
            'documentos' => $documentos->map(fn (Documento $documento) => self::resumoDocumento($documento))->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function buscarPessoas(array $argumentos): array
    {
        $nome = self::texto($argumentos, 'nome');
        if ($nome === '') {
            return ['erro' => 'Informe um trecho do nome da pessoa.'];
        }

        $como = self::contem($nome);

        $socios = Socio::query()
            ->with('empresa')
            ->where('nome', 'like', $como)
            ->orderBy('nome')
            ->limit(self::LIMITE_BUSCA)
            ->get();

        $equipe = User::query()
            ->where('name', 'like', $como)
            ->orderBy('name')
            ->limit(self::LIMITE_BUSCA)
            ->get(['id', 'name', 'perfil', 'area', 'email']);

        return [
            'socios' => $socios->map(fn (Socio $socio) => [
                'nome' => $socio->nome,
                'cargo' => $socio->cargo,
                'email' => $socio->email,
                'empresa' => $socio->empresa?->nome,
                'caminho' => $socio->empresa_id
                    ? Telas::caminho('cliente', ['id' => $socio->empresa_id])
                    : Telas::caminho('clientes'),
            ])->all(),
            'equipe' => $equipe->map(fn (User $usuario) => [
                'nome' => $usuario->name,
                'perfil' => $usuario->perfil,
                'area' => $usuario->area,
                'email' => $usuario->email,
                'caminho' => SofiaContexto::acessaTela('usuarios') ? Telas::caminho('usuarios') : null,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function buscarTreinamentos(array $argumentos): array
    {
        $empresaFiltro = self::texto($argumentos, 'empresa');
        if ($empresaFiltro !== '') {
            $empresa = self::encontrarEmpresa($empresaFiltro, $empresaFiltro);
            if ($empresa === null) {
                return ['erro' => 'Empresa não encontrada na base.', 'treinamentos' => []];
            }

            return [
                'empresa' => $empresa->nome,
                'caminho' => Telas::caminho('treinamentos'),
                'treinamentos' => $empresa->treinamentos
                    ->take(self::LIMITE_TREINAMENTO)
                    ->map(fn (Treinamento $item) => self::resumoTreinamento($item))
                    ->all(),
            ];
        }

        $termo = self::texto($argumentos, 'termo');
        $consulta = Treinamento::query()->orderBy('ordem');

        if ($termo !== '') {
            $consulta->where(function (Builder $q) use ($termo): void {
                $q->where('titulo', 'like', self::contem($termo))
                    ->orWhere('descricao', 'like', self::contem($termo))
                    ->orWhere('categoria', 'like', self::contem($termo))
                    ->orWhere('tipo', 'like', self::contem($termo))
                    ->orWhere('processo', 'like', self::contem($termo));
            });
        }

        $encontrados = $consulta->limit(self::LIMITE_TREINAMENTO)->get();

        return [
            'caminho' => Telas::caminho('treinamentos'),
            'total' => $encontrados->count(),
            'treinamentos' => $encontrados->map(fn (Treinamento $item) => self::resumoTreinamento($item))->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function listarUsuarios(array $argumentos): array
    {
        $quem = self::quemPergunta();
        $consulta = User::query()
            ->when(! $quem->ehDesenvolvedor(), fn (Builder $q) => $q->where('area', $quem->area))
            ->orderBy('name');

        $termo = self::texto($argumentos, 'termo');
        if ($termo !== '') {
            $consulta->where(function (Builder $q) use ($termo): void {
                $q->where('name', 'like', self::contem($termo))
                    ->orWhere('email', 'like', self::contem($termo));
            });
        }

        $perfil = self::texto($argumentos, 'perfil');
        if ($perfil !== '') {
            if (! in_array($perfil, User::PERFIS, true)) {
                return ['erro' => 'Perfil inválido.', 'perfis' => User::PERFIS];
            }
            $consulta->where('perfil', $perfil);
        }

        $area = self::texto($argumentos, 'area');
        if ($area !== '') {
            if (! in_array($area, User::AREAS, true)) {
                return ['erro' => 'Área inválida.', 'areas' => User::AREAS];
            }
            $consulta->where('area', $area);
        }

        $status = self::texto($argumentos, 'status');
        if ($status !== '') {
            if (! in_array($status, User::STATUS, true)) {
                return ['erro' => 'Status inválido.', 'status' => User::STATUS];
            }
            $consulta->where('status', $status);
        }

        $total = (clone $consulta)->count();
        $usuarios = $consulta->limit(200)->get(['id', 'name', 'email', 'perfil', 'area', 'status']);

        return [
            'caminho' => Telas::caminho('usuarios'),
            'total' => $total,
            'mostradas' => $usuarios->count(),
            'instrucao' => 'Para entregar a lista em PDF novo, chame gerar_pdf_usuarios. Não diga que não consegue acessar os usuários.',
            'usuarios' => $usuarios->map(fn (User $usuario) => [
                'id' => $usuario->id,
                'nome' => $usuario->name,
                'email' => $usuario->email,
                'perfil' => $usuario->perfil,
                'area' => $usuario->area,
                'status' => $usuario->status,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function gerarPdfUsuarios(array $argumentos): array
    {
        $lista = self::listarUsuarios($argumentos);
        if (isset($lista['erro'])) {
            return $lista;
        }

        /** @var list<array{nome: string, email: string, perfil: string, area: string, status: string}> $usuarios */
        $usuarios = $lista['usuarios'] ?? [];
        if ($usuarios === []) {
            return [
                'erro' => 'Não há usuários na base com esse filtro.',
                'caminho' => Telas::caminho('usuarios'),
            ];
        }

        $linhas = [];
        foreach ($usuarios as $indice => $usuario) {
            $n = $indice + 1;
            $linhas[] = "{$n}. {$usuario['nome']} · {$usuario['email']} · {$usuario['perfil']} · {$usuario['area']} · {$usuario['status']}";
        }

        $nome = self::texto($argumentos, 'nome') ?: 'Lista de Usuários';
        $conteudo = "Total: {$lista['total']}\n\n".implode("\n", $linhas);

        $gravado = self::gravarNaBaseDeDocumentos(
            nome: $nome,
            extensao: 'pdf',
            bytes: TextoPdf::de($nome, $conteudo),
            mime: 'application/pdf',
            pastaNome: self::texto($argumentos, 'pasta'),
        );

        return [
            ...$gravado,
            'total_usuarios' => $lista['total'],
            'instrucao' => 'Mostre markdown_download na resposta. O arquivo é .pdf.',
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function criarUsuario(array $argumentos): array
    {
        $quemPergunta = SofiaContexto::usuarioId();
        if ($quemPergunta === null) {
            return ['erro' => 'Não sei quem está pedindo o cadastro.'];
        }

        $chave = 'sofia.criar_usuario.'.$quemPergunta;

        if (! self::booleano($argumentos, 'confirmar')) {
            $dados = self::dadosDoNovoUsuario($argumentos);
            if (isset($dados['erro'])) {
                return $dados;
            }

            Cache::put($chave, ['dados' => $dados, 'pedido' => SofiaContexto::pedido()], now()->addMinutes(10));

            return [
                'criado' => false,
                'vai_ser_criado' => $dados,
                'instrucao' => 'Nada foi cadastrado ainda. Mostre nome, e-mail, perfil, área e status e peça para a pessoa responder "confirmo" em até 10 minutos. Não chame confirmar=true nesta resposta.',
            ];
        }

        /** @var array{dados: array<string, string>, pedido: string}|null $pendente */
        $pendente = Cache::get($chave);
        if ($pendente === null) {
            return ['erro' => 'Não há cadastro preparado (ou passou de 10 minutos). Chame criar_usuario com os dados para preparar de novo.'];
        }

        if ($pendente['pedido'] === SofiaContexto::pedido() || ! self::confirmou(SofiaContexto::pergunta())) {
            return ['erro' => 'Nada foi cadastrado. A pessoa precisa responder "confirmo" numa nova mensagem antes do cadastro.'];
        }

        Cache::forget($chave);

        // O e-mail pode ter sido usado entre as duas mensagens.
        $dados = self::dadosDoNovoUsuario($pendente['dados']);
        if (isset($dados['erro'])) {
            return $dados;
        }

        $senha = Str::password(12);
        $usuario = User::create([
            'name' => $dados['nome'],
            'email' => $dados['email'],
            'password' => $senha,
            'perfil' => $dados['perfil'],
            'area' => $dados['area'],
            'status' => $dados['status'],
        ]);

        return [
            'criado' => true,
            'id' => $usuario->id,
            'nome' => $usuario->name,
            'email' => $usuario->email,
            'perfil' => $usuario->perfil,
            'area' => $usuario->area,
            'status' => $usuario->status,
            'senha_temporaria' => $senha,
            'aviso' => 'Mostre a senha_temporaria uma vez para quem pediu o cadastro e oriente a trocá-la no primeiro acesso.',
            'caminho' => Telas::caminho('usuarios'),
        ];
    }

    /**
     * Valida o cadastro pedido à Sofia com as mesmas travas da tela de Usuários.
     *
     * @param  array<string, mixed>  $argumentos
     * @return array{nome: string, email: string, perfil: string, area: string, status: string}|array{erro: string}
     */
    private static function dadosDoNovoUsuario(array $argumentos): array
    {
        $nome = self::texto($argumentos, 'nome');
        $email = self::texto($argumentos, 'email');
        if ($nome === '' || $email === '') {
            return ['erro' => 'Informe nome e e-mail do usuário.'];
        }

        if (mb_strlen($nome) > 255 || mb_strlen($email) > 255) {
            return ['erro' => 'Nome e e-mail têm no máximo 255 caracteres.'];
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['erro' => 'Informe um e-mail válido.'];
        }

        if (User::query()->where('email', $email)->exists()) {
            return ['erro' => 'Já existe um usuário com este e-mail na base.'];
        }

        $perfil = self::texto($argumentos, 'perfil') ?: 'Colaborador';
        if (! in_array($perfil, User::PERFIS, true)) {
            return ['erro' => 'Perfil inválido.', 'perfis' => User::PERFIS];
        }

        $area = self::texto($argumentos, 'area') ?: (SofiaContexto::area() ?: 'Gestão');
        if (! in_array($area, User::AREAS, true)) {
            return ['erro' => 'Área inválida.', 'areas' => User::AREAS];
        }

        $quem = self::quemPergunta();
        if (! $quem->podeAtribuirAcesso($perfil, $area)) {
            return [
                'erro' => "Como Administrador, você só cadastra Colaboradores do seu setor ({$quem->area}).",
                'perfis' => $quem->perfisAtribuiveis(),
            ];
        }

        $status = self::texto($argumentos, 'status') ?: 'Ativo';
        if (! in_array($status, User::STATUS, true)) {
            return ['erro' => 'Status inválido.', 'status' => User::STATUS];
        }

        return ['nome' => $nome, 'email' => $email, 'perfil' => $perfil, 'area' => $area, 'status' => $status];
    }

    /**
     * Exclusão em duas mensagens: a primeira só prepara e guarda o pedido; a
     * segunda precisa vir de uma nova mensagem da pessoa com "confirmo".
     *
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function excluirUsuarios(array $argumentos): array
    {
        $quemPergunta = SofiaContexto::usuarioId();
        if ($quemPergunta === null) {
            return ['erro' => 'Não sei quem está pedindo a exclusão.'];
        }

        $chave = 'sofia.excluir_usuarios.'.$quemPergunta;

        if (! self::booleano($argumentos, 'confirmar')) {
            return self::prepararExclusao($argumentos, $quemPergunta, $chave);
        }

        /** @var array{ids: list<int>, pedido: string}|null $pendente */
        $pendente = Cache::get($chave);
        if ($pendente === null) {
            return ['erro' => 'Não há exclusão preparada (ou passou de 10 minutos). Chame excluir_usuarios com os ids para preparar de novo.'];
        }

        if ($pendente['pedido'] === SofiaContexto::pedido() || ! self::confirmou(SofiaContexto::pergunta())) {
            return ['erro' => 'Nada foi excluído. A pessoa precisa responder "confirmo" numa nova mensagem antes da exclusão.'];
        }

        Cache::forget($chave);

        [$excluir, $mantidos] = self::separarExclusao(
            User::query()->whereKey($pendente['ids'])->orderBy('name')->get(),
            $quemPergunta,
        );

        DB::transaction(fn () => $excluir->each(fn (User $usuario) => $usuario->delete()));

        return [
            'excluidos' => $excluir->map(fn (User $usuario) => self::resumoUsuario($usuario))->values()->all(),
            'total_excluidos' => $excluir->count(),
            'mantidos' => $mantidos,
            'caminho' => Telas::caminho('usuarios'),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function prepararExclusao(array $argumentos, int $quemPergunta, string $chave): array
    {
        $ids = array_values(array_unique(array_filter(
            is_array($argumentos['ids'] ?? null) ? $argumentos['ids'] : [],
            fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)),
        )));

        if ($ids === []) {
            return ['erro' => 'Informe os ids dos usuários a excluir (use listar_usuarios).'];
        }

        $encontrados = User::query()->whereKey($ids)->orderBy('name')->get();
        [$excluir, $mantidos] = self::separarExclusao($encontrados, $quemPergunta);

        if ($excluir->isEmpty()) {
            Cache::forget($chave);

            return ['erro' => 'Nenhum dos usuários informados pode ser excluído.', 'mantidos' => $mantidos];
        }

        Cache::put($chave, [
            'ids' => $excluir->map(fn (User $usuario) => $usuario->id)->values()->all(),
            'pedido' => SofiaContexto::pedido(),
        ], now()->addMinutes(10));

        return [
            'excluido' => false,
            'vao_ser_excluidos' => $excluir->map(fn (User $usuario) => self::resumoUsuario($usuario))->values()->all(),
            'total' => $excluir->count(),
            'mantidos' => $mantidos,
            'nao_encontrados' => count($ids) - $encontrados->count(),
            'instrucao' => 'Nada foi apagado ainda. Liste nome e e-mail de quem será excluído, avise que não dá para desfazer e peça para a pessoa responder "confirmo" em até 10 minutos. Não chame confirmar=true nesta resposta.',
        ];
    }

    /**
     * Mesmas travas da tela Usuários: ninguém exclui o próprio acesso, o
     * Administrador só exclui Colaboradores do próprio setor e o sistema não
     * fica sem desenvolvedor ativo.
     *
     * @param  Collection<int, User>  $usuarios
     * @return array{0: Collection<int, User>, 1: list<array{nome: string, email: string, motivo: string}>}
     */
    private static function separarExclusao(Collection $usuarios, int $quemPergunta): array
    {
        $mantidos = [];
        $manter = function (User $usuario, string $motivo) use (&$mantidos): void {
            $mantidos[] = ['nome' => $usuario->name, 'email' => $usuario->email, 'motivo' => $motivo];
        };

        [$proprio, $excluir] = $usuarios->partition(fn (User $usuario) => $usuario->id === $quemPergunta);
        $proprio->each(fn (User $usuario) => $manter($usuario, 'Você não pode excluir o seu próprio acesso.'));

        $quem = self::quemPergunta();
        [$foraDoAlcance, $excluir] = $excluir->partition(fn (User $usuario) => ! $quem->gerenciaUsuario($usuario));
        $foraDoAlcance->each(fn (User $usuario) => $manter($usuario, 'Como Administrador, você só exclui Colaboradores do seu setor.'));

        $sobraDesenvolvedor = User::query()
            ->where('perfil', User::DESENVOLVEDOR)
            ->where('status', 'Ativo')
            ->whereKeyNot($excluir->modelKeys())
            ->exists();

        if (! $sobraDesenvolvedor) {
            [$desenvolvedores, $excluir] = $excluir->partition(
                fn (User $usuario) => $usuario->perfil === User::DESENVOLVEDOR && $usuario->status === 'Ativo',
            );
            $desenvolvedores->each(fn (User $usuario) => $manter($usuario, 'O sistema ficaria sem desenvolvedor ativo.'));
        }

        return [$excluir->values(), $mantidos];
    }

    /** Quem conversa com a Sofia, com o perfil e o setor que valem para as travas de Usuários. */
    private static function quemPergunta(): User
    {
        return new User(['perfil' => SofiaContexto::perfil(), 'area' => SofiaContexto::area()]);
    }

    /** Só "confirmo" sozinho vale: "não confirmo" ou "preciso confirmar a reunião" não liberam nada. */
    private static function confirmou(string $mensagem): bool
    {
        return preg_match('/^confirmo[\s.!]*$/u', mb_strtolower(trim($mensagem))) === 1;
    }

    /** @return array{id: int, nome: string, email: string, perfil: string} */
    private static function resumoUsuario(User $usuario): array
    {
        return [
            'id' => $usuario->id,
            'nome' => $usuario->name,
            'email' => $usuario->email,
            'perfil' => (string) $usuario->perfil,
        ];
    }

    /**
     * A mesma trilha da tela de Auditoria, com o mesmo recorte: o
     * Administrador só lê o que as pessoas do próprio setor fizeram.
     *
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function consultarAuditoria(array $argumentos): array
    {
        $quem = User::find(SofiaContexto::usuarioId());
        if ($quem === null) {
            return ['erro' => 'Não sei quem está consultando a auditoria.'];
        }

        $consulta = RegistroAuditoria::query()
            ->visivelPara($quem)
            ->busca(self::texto($argumentos, 'busca'))
            ->latest('created_at')
            ->latest('id');

        $acao = self::texto($argumentos, 'acao');
        if (in_array($acao, RegistroAuditoria::ACOES, true)) {
            $consulta->where('acao', $acao);
        }

        $origem = self::texto($argumentos, 'origem');
        if (in_array($origem, RegistroAuditoria::ORIGENS, true)) {
            $consulta->where('origem', $origem);
        }

        $desde = self::texto($argumentos, 'desde');
        if ($desde !== '') {
            $data = self::dataDoArgumento($desde);
            if ($data === null) {
                return ['erro' => 'Data inicial inválida. Use hoje, ontem, YYYY-MM-DD ou dd/mm/aaaa.'];
            }

            $consulta->where(
                'created_at',
                '>=',
                Carbon::parse($data, GoogleAgenda::FUSO)->startOfDay()->setTimezone(config('app.timezone')),
            );
        }

        $registros = $consulta->limit(self::LIMITE_LISTA)->get();

        return [
            'total' => $registros->count(),
            'registros' => $registros->map(fn (RegistroAuditoria $registro): array => [
                'quando' => $registro->created_at->setTimezone(GoogleAgenda::FUSO)->format('d/m/Y H:i:s'),
                'frase' => Auditoria::frase($registro),
                'origem' => $registro->origem,
                'alteracoes' => $registro->alteracoes ?? [],
                'rota' => $registro->rota === null ? null : trim($registro->metodo.' '.$registro->rota),
                'funcao' => $registro->funcao,
                'ip' => $registro->ip,
                'navegador' => $registro->navegador === null ? null : Navegador::descrever($registro->navegador),
                'alerta' => $registro->alerta,
            ])->all(),
            'caminho' => Telas::caminho('auditoria'),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function entregarDocumento(array $argumentos): array
    {
        $termo = self::texto($argumentos, 'termo');
        if ($termo === '') {
            return ['erro' => 'Informe o nome (ou trecho) do documento.'];
        }

        $consulta = Documento::query()
            ->with(['pasta', 'enviadoPor'])
            ->where('nome', 'like', self::contem($termo))
            ->orderByDesc('updated_at');

        $pasta = self::texto($argumentos, 'pasta');
        if ($pasta !== '') {
            $consulta->whereHas('pasta', function (Builder $q) use ($pasta): void {
                $q->where('nome', 'like', self::contem($pasta));
            });
        }

        $documentos = $consulta->limit(self::LIMITE_BUSCA)->get();
        if ($documentos->isEmpty()) {
            return [
                'erro' => 'Nenhum documento encontrado com esse nome.',
                'caminho' => Telas::caminho('documentos'),
            ];
        }

        return [
            'caminho' => Telas::caminho('documentos'),
            'total' => $documentos->count(),
            'instrucao' => 'Na resposta, use markdown_download de cada item como link clicável. Se houver vários, liste os mais relevantes.',
            'documentos' => $documentos->map(function (Documento $documento): array {
                $resumo = self::resumoDocumento($documento);

                return [
                    ...$resumo,
                    'markdown_download' => '['.$documento->nomeDoArquivo().']('.$resumo['arquivo'].')',
                    'markdown_pasta' => '[Abrir documentos]('.Telas::caminho('documentos').')',
                ];
            })->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function criarDocumento(array $argumentos): array
    {
        $nome = self::texto($argumentos, 'nome');
        $conteudo = self::texto($argumentos, 'conteudo');
        if ($nome === '' || $conteudo === '') {
            return ['erro' => 'Informe o nome e o conteúdo do documento.'];
        }

        if (mb_strlen($conteudo) > 100_000) {
            return ['erro' => 'O conteúdo passa do limite de 100 mil caracteres.'];
        }

        return self::gravarNaBaseDeDocumentos(
            nome: $nome,
            extensao: 'pdf',
            bytes: TextoPdf::de($nome, $conteudo),
            mime: 'application/pdf',
            pastaNome: self::texto($argumentos, 'pasta'),
        );
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function criarImagem(array $argumentos): array
    {
        $prompt = self::texto($argumentos, 'prompt');
        if ($prompt === '') {
            return ['erro' => 'Descreva a imagem a gerar (prompt).'];
        }

        if (mb_strlen($prompt) > 1000) {
            return ['erro' => 'O prompt passa do limite de 1000 caracteres.'];
        }

        $chave = (string) (config('hc.sofia.provedores.openai.chave') ?: config('hc.sofia.chave') ?: '');
        if ($chave === '') {
            return [
                'erro' => 'OPENAI_API_KEY vazia neste ambiente. Coloque a chave no .env (local) ou nas Environment Variables do Render e reinicie.',
            ];
        }

        $modelo = (string) config('hc.sofia.imagem.modelo', 'dall-e-2');
        $url = (string) config('hc.sofia.imagem.url', 'https://api.openai.com/v1/images/generations');

        try {
            $http = Http::withToken($chave)
                ->acceptJson()
                ->timeout(120)
                ->post($url, [
                    'model' => $modelo,
                    'prompt' => $prompt,
                    'n' => 1,
                    'size' => (string) config('hc.sofia.imagem.tamanho', '1024x1024'),
                    'response_format' => 'b64_json',
                ]);

            if ($http->failed()) {
                $detalhe = data_get($http->json(), 'error.message');
                report(new \RuntimeException('Sofia criar_imagem HTTP '.$http->status().': '.(is_string($detalhe) ? $detalhe : $http->body())));

                return [
                    'erro' => is_string($detalhe) && $detalhe !== ''
                        ? 'Falha na API de imagem: '.$detalhe
                        : 'Falha na API de imagem (HTTP '.$http->status().').',
                ];
            }

            $resposta = $http->json();
        } catch (Throwable $excecao) {
            report($excecao);

            return ['erro' => 'Não consegui gerar a imagem agora: '.$excecao->getMessage()];
        }

        $b64 = data_get($resposta, 'data.0.b64_json');
        if (! is_string($b64) || $b64 === '') {
            // Alguns modelos devolvem URL em vez de base64.
            $urlImagem = data_get($resposta, 'data.0.url');
            if (is_string($urlImagem) && $urlImagem !== '') {
                try {
                    $baixada = Http::timeout(60)->get($urlImagem);
                    if ($baixada->successful() && $baixada->body() !== '') {
                        $bytes = $baixada->body();
                        $nome = self::texto($argumentos, 'nome');
                        if ($nome === '') {
                            $nome = Str::limit($prompt, 60, '');
                        }

                        $gravado = self::gravarNaBaseDeDocumentos(
                            nome: $nome,
                            extensao: 'png',
                            bytes: $bytes,
                            mime: 'image/png',
                            pastaNome: self::texto($argumentos, 'pasta'),
                        );

                        if (($gravado['criado'] ?? false) !== true) {
                            return $gravado;
                        }

                        return [
                            ...$gravado,
                            'prompt' => $prompt,
                            'markdown_imagem' => '!['.$gravado['nome'].']('.$gravado['arquivo'].')',
                            'instrucao' => 'Na resposta, inclua markdown_imagem para a pessoa ver a figura no chat, e markdown_download para baixar.',
                        ];
                    }
                } catch (Throwable $excecao) {
                    report($excecao);
                }
            }

            return ['erro' => 'A API de imagem não devolveu o arquivo.'];
        }

        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            return ['erro' => 'Falha ao decodificar a imagem gerada.'];
        }

        $nome = self::texto($argumentos, 'nome');
        if ($nome === '') {
            $nome = Str::limit($prompt, 60, '');
        }

        $gravado = self::gravarNaBaseDeDocumentos(
            nome: $nome,
            extensao: 'png',
            bytes: $bytes,
            mime: 'image/png',
            pastaNome: self::texto($argumentos, 'pasta'),
        );

        if (($gravado['criado'] ?? false) !== true) {
            return $gravado;
        }

        return [
            ...$gravado,
            'prompt' => $prompt,
            'markdown_imagem' => '!['.$gravado['nome'].']('.$gravado['arquivo'].')',
            'instrucao' => 'Na resposta, inclua markdown_imagem para a pessoa ver a figura no chat, e markdown_download para baixar.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function gravarNaBaseDeDocumentos(
        string $nome,
        string $extensao,
        string $bytes,
        string $mime,
        string $pastaNome,
    ): array {
        $pasta = self::encontrarOuCriarPasta($pastaNome !== '' ? $pastaNome : 'Sofia');
        $disco = Storage::disk(config('hc.documentos.disco'));
        $caminho = 'documentos/'.$pasta->id.'/'.Str::random(40).'.'.$extensao;

        $disco->put($caminho, $bytes);

        $documento = Documento::create([
            'pasta_id' => $pasta->id,
            'nome' => trim($nome) !== '' ? trim($nome) : 'Arquivo Sofia',
            'extensao' => $extensao,
            'arquivo' => $caminho,
            'conteudo' => $bytes,
            'tamanho' => strlen($bytes),
            'mime' => $mime,
            'enviado_por' => auth()->id(),
        ]);

        // Render perde o disco a cada deploy: o blob na base é a cópia que vale.
        if ($documento->lerBytes() === null) {
            $documento->guardarBytes($bytes);
        }

        $resumo = self::resumoDocumento($documento->load(['pasta', 'enviadoPor']));

        return [
            'criado' => true,
            'id' => $documento->id,
            'nome' => $documento->nomeDoArquivo(),
            'pasta' => $pasta->nome,
            'caminho' => Telas::caminho('documentos'),
            'arquivo' => $resumo['arquivo'],
            'markdown_download' => '['.$documento->nomeDoArquivo().']('.$resumo['arquivo'].')',
        ];
    }

    private static function encontrarOuCriarPasta(string $nome): Pasta
    {
        $existente = Pasta::query()
            ->where('nome', $nome)
            ->orderBy('ordem')
            ->first();

        if ($existente !== null) {
            return $existente;
        }

        return Pasta::create([
            'nome' => $nome,
            'ordem' => (int) Pasta::max('ordem') + 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function criarProjeto(array $argumentos): array
    {
        $nome = self::texto($argumentos, 'nome');
        $descricao = self::texto($argumentos, 'descricao');
        if ($nome === '' || $descricao === '') {
            return ['erro' => 'Informe nome e descrição do projeto.'];
        }

        $status = self::texto($argumentos, 'status') ?: 'Planejado';
        if (! in_array($status, Projeto::STATUS, true)) {
            return ['erro' => 'Status inválido.', 'status' => Projeto::STATUS];
        }

        $prioridade = self::texto($argumentos, 'prioridade') ?: 'Média';
        if (! in_array($prioridade, Projeto::PRIORIDADES, true)) {
            return ['erro' => 'Prioridade inválida.', 'prioridades' => Projeto::PRIORIDADES];
        }

        $inicioIso = self::dataDoArgumento(self::texto($argumentos, 'inicio') ?: 'hoje');
        if ($inicioIso === null) {
            return ['erro' => 'Data de início inválida.'];
        }

        $prazoTexto = self::texto($argumentos, 'prazo');
        $prazoIso = $prazoTexto === ''
            ? Carbon::parse($inicioIso, GoogleAgenda::FUSO)->addDays(30)->toDateString()
            : self::dataDoArgumento($prazoTexto);
        if ($prazoIso === null || $prazoIso < $inicioIso) {
            return ['erro' => 'Prazo inválido: use uma data igual ou posterior ao início.'];
        }

        $empresaId = null;
        $empresaRef = self::texto($argumentos, 'empresa');
        if ($empresaRef !== '') {
            $empresa = self::encontrarEmpresa($empresaRef, $empresaRef);
            if ($empresa === null) {
                return ['erro' => 'Empresa não encontrada na carteira.'];
            }
            $empresaId = $empresa->id;
        }

        $projeto = Projeto::create([
            'id' => Chave::apartirDe($nome, 'projetos'),
            'nome' => $nome,
            'descricao' => $descricao,
            'status' => $status,
            'prioridade' => $prioridade,
            'responsavel' => self::texto($argumentos, 'responsavel') ?: (SofiaContexto::nome() ?: 'Equipe HC'),
            'area' => self::texto($argumentos, 'area') ?: (SofiaContexto::area() ?: 'Geral'),
            'progresso' => 0,
            'inicio' => $inicioIso,
            'prazo' => $prazoIso,
            'empresa_id' => $empresaId,
            'ordem' => (int) Projeto::max('ordem') + 1,
        ]);

        return [
            'criado' => true,
            'id' => $projeto->id,
            'nome' => $projeto->nome,
            'status' => $projeto->status,
            'prioridade' => $projeto->prioridade,
            'caminho' => Telas::caminho('projetos'),
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private static function criarProcesso(array $argumentos): array
    {
        $nome = self::texto($argumentos, 'nome');
        $descricao = self::texto($argumentos, 'descricao');
        $etapas = self::lista($argumentos['etapas'] ?? null);

        if ($nome === '' || $descricao === '') {
            return ['erro' => 'Informe nome e descrição do processo.'];
        }

        if ($etapas === []) {
            return ['erro' => 'Descreva ao menos uma etapa do processo.'];
        }

        $processo = Processo::create([
            'id' => Chave::apartirDe($nome, 'processos'),
            'nome' => $nome,
            'descricao' => $descricao,
            'area' => self::texto($argumentos, 'area') ?: (SofiaContexto::area() ?: 'Geral'),
            'responsavel' => self::texto($argumentos, 'responsavel') ?: (SofiaContexto::nome() ?: 'Equipe HC'),
            'frequencia' => self::texto($argumentos, 'frequencia') ?: 'Sob demanda',
            'etapas' => $etapas,
            'atualizado_em' => today()->format('d/m/Y'),
            'ordem' => (int) Processo::max('ordem') + 1,
        ]);

        return [
            'criado' => true,
            'id' => $processo->id,
            'nome' => $processo->nome,
            'area' => $processo->area,
            'etapas' => $processo->etapas,
            'caminho' => Telas::caminho('processos'),
        ];
    }

    /** @return array{titulo: string, tipo: string, categoria: string, descricao: ?string, nivel: string, caminho: string} */
    private static function resumoTreinamento(Treinamento $item): array
    {
        return [
            'titulo' => $item->titulo,
            'tipo' => $item->tipo,
            'categoria' => $item->categoria,
            'descricao' => self::trecho($item->descricao),
            'nivel' => $item->nivel,
            'link' => $item->link,
            'caminho' => Telas::caminho('treinamentos'),
        ];
    }

    /** @return array<string, mixed> */
    private static function resumoDocumento(Documento $documento): array
    {
        return [
            'nome' => $documento->nomeDoArquivo(),
            'pasta' => $documento->pasta?->nome,
            'enviado_por' => $documento->enviadoPor?->name,
            'caminho' => Telas::caminho('documentos'),
            'arquivo' => route('documentos.arquivo', $documento, false),
        ];
    }

    private static function encontrarEmpresa(string $id, string $nome): ?Empresa
    {
        if ($id !== '') {
            $porId = Empresa::find($id);
            if ($porId !== null) {
                return $porId;
            }
        }

        $busca = $nome !== '' ? $nome : $id;
        if ($busca === '') {
            return null;
        }

        return Empresa::query()
            ->where('nome', 'like', self::contem($busca))
            ->orderBy('nome')
            ->first();
    }

    /** @return array{erro: string, hoje: string, reunioes: array<empty>} */
    private static function erroDeData(string $erro): array
    {
        return [
            'erro' => $erro,
            'hoje' => now(GoogleAgenda::FUSO)->format('d/m/Y'),
            'reunioes' => [],
        ];
    }

    /**
     * @return array{tipo: 'dia', iso: string}|array{tipo: 'periodo', de: string, ate: string}|array{tipo: 'proximas'}|null
     */
    private static function interpretarQuando(string $valor): ?array
    {
        $normalizado = self::normalizarData($valor);

        if (in_array($normalizado, ['proximas', 'proxima', 'a seguir', 'que vem'], true)) {
            return ['tipo' => 'proximas'];
        }

        if (in_array($normalizado, ['esta semana', 'essa semana'], true)) {
            $inicio = now(GoogleAgenda::FUSO)->startOfWeek(CarbonInterface::MONDAY);

            return [
                'tipo' => 'periodo',
                'de' => $inicio->toDateString(),
                'ate' => $inicio->copy()->endOfWeek(CarbonInterface::SUNDAY)->toDateString(),
            ];
        }

        if (in_array($normalizado, ['semana que vem', 'proxima semana', 'a proxima semana'], true)) {
            $inicio = now(GoogleAgenda::FUSO)->startOfWeek(CarbonInterface::MONDAY)->addWeek();

            return [
                'tipo' => 'periodo',
                'de' => $inicio->toDateString(),
                'ate' => $inicio->copy()->endOfWeek(CarbonInterface::SUNDAY)->toDateString(),
            ];
        }

        if (in_array($normalizado, ['este mes', 'esse mes', 'neste mes'], true)) {
            $agora = now(GoogleAgenda::FUSO);

            return [
                'tipo' => 'periodo',
                'de' => $agora->copy()->startOfMonth()->toDateString(),
                'ate' => $agora->copy()->endOfMonth()->toDateString(),
            ];
        }

        if (in_array($normalizado, ['mes que vem', 'proximo mes'], true)) {
            $inicio = now(GoogleAgenda::FUSO)->addMonthNoOverflow()->startOfMonth();

            return [
                'tipo' => 'periodo',
                'de' => $inicio->toDateString(),
                'ate' => $inicio->copy()->endOfMonth()->toDateString(),
            ];
        }

        $diaDaSemana = self::proximoDiaDaSemana($normalizado);
        if ($diaDaSemana !== null) {
            return ['tipo' => 'dia', 'iso' => $diaDaSemana];
        }

        $iso = self::dataDoArgumento($valor);

        return $iso === null ? null : ['tipo' => 'dia', 'iso' => $iso];
    }

    private static function proximoDiaDaSemana(string $normalizado): ?string
    {
        $dias = [
            'segunda' => CarbonInterface::MONDAY,
            'terca' => CarbonInterface::TUESDAY,
            'quarta' => CarbonInterface::WEDNESDAY,
            'quinta' => CarbonInterface::THURSDAY,
            'sexta' => CarbonInterface::FRIDAY,
            'sabado' => CarbonInterface::SATURDAY,
            'domingo' => CarbonInterface::SUNDAY,
        ];

        foreach ($dias as $nome => $indice) {
            if (preg_match('/^(proxim[oa]s?\s+)?'.$nome.'(-feira)?$/', $normalizado) === 1) {
                return now(GoogleAgenda::FUSO)->next($indice)->toDateString();
            }
        }

        return null;
    }

    /** Aceita hoje/amanhã/ontem, YYYY-MM-DD ou dd/mm/aaaa no fuso de Brasília. */
    private static function dataDoArgumento(string $valor): ?string
    {
        $normalizado = self::normalizarData($valor);

        if (in_array($normalizado, ['hoje', 'today'], true)) {
            return now(GoogleAgenda::FUSO)->toDateString();
        }

        if (in_array($normalizado, ['amanha', 'tomorrow'], true)) {
            return now(GoogleAgenda::FUSO)->addDay()->toDateString();
        }

        if (in_array($normalizado, ['ontem', 'yesterday'], true)) {
            return now(GoogleAgenda::FUSO)->subDay()->toDateString();
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $partes) === 1) {
            return checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])
                ? $valor
                : null;
        }

        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $valor, $partes) === 1) {
            $dia = (int) $partes[1];
            $mes = (int) $partes[2];
            $ano = (int) $partes[3];

            return checkdate($mes, $dia, $ano)
                ? sprintf('%04d-%02d-%02d', $ano, $mes, $dia)
                : null;
        }

        return null;
    }

    private static function normalizarData(string $valor): string
    {
        $minusculo = mb_strtolower(trim($valor));
        $semAcento = strtr($minusculo, ['á' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);

        return trim(preg_replace('/\s+/', ' ', $semAcento) ?? $semAcento);
    }

    /** @param  array<string, mixed>  $argumentos */
    private static function texto(array $argumentos, string $chave): string
    {
        $valor = $argumentos[$chave] ?? '';

        return is_string($valor) ? trim($valor) : '';
    }

    /** @param  array<string, mixed>  $argumentos */
    private static function booleano(array $argumentos, string $chave): bool
    {
        $valor = $argumentos[$chave] ?? false;

        if (is_bool($valor)) {
            return $valor;
        }

        if (is_string($valor)) {
            return in_array(mb_strtolower(trim($valor)), ['1', 'true', 'sim', 'yes'], true);
        }

        return (bool) $valor;
    }

    private static function trecho(?string $texto, int $limite = 360): ?string
    {
        if ($texto === null) {
            return null;
        }

        $limpo = trim($texto);
        if ($limpo === '') {
            return null;
        }

        if (mb_strlen($limpo) <= $limite) {
            return $limpo;
        }

        return mb_substr($limpo, 0, $limite - 1).'…';
    }

    /**
     * @return list<string>
     */
    private static function lista(mixed $itens): array
    {
        if (! is_array($itens)) {
            return [];
        }

        $linhas = [];
        foreach (array_slice(array_values($itens), 0, 8) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $linhas[] = trim($item);
            }
        }

        return $linhas;
    }

    private static function contem(string $valor): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valor).'%';
    }
}
