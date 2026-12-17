<?php

namespace App\Support;

use App\Models\ContaGoogle;
use App\Models\Distrato;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\MarketingIdeia;
use App\Models\OmieApp;
use App\Models\Pasta;
use App\Models\Processo;
use App\Models\Projeto;
use App\Models\RedeConfiavel;
use App\Models\RegistroAuditoria;
use App\Models\Reuniao;
use App\Models\SolicitacaoRelatorio;
use App\Models\Treinamento;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * TRILHA DE AUDITORIA
 * Quem criou, alterou, excluiu ou abriu o quê, quando e por onde. Os modelos
 * com a trait Auditavel chegam aqui sozinhos; entrada, saída e abertura de
 * documento são registradas por quem as executa.
 *
 * Só há registro quando existe alguém logado: as sincronizações agendadas e
 * os comandos de terminal não são ações de uma pessoa e encheriam a trilha.
 */
final class Auditoria
{
    /**
     * Nome de cada tipo de registro na trilha, com o artigo usado na frase
     * ("criou **o usuário** Joana").
     *
     * @var array<class-string<Model>, array{0: string, 1: string}>
     */
    public const ENTIDADES = [
        User::class => ['Usuário', 'o'],
        Empresa::class => ['Empresa', 'a'],
        Reuniao::class => ['Reunião', 'a'],
        Projeto::class => ['Projeto', 'o'],
        Processo::class => ['Processo', 'o'],
        Documento::class => ['Documento', 'o'],
        Pasta::class => ['Pasta', 'a'],
        Treinamento::class => ['Treinamento', 'o'],
        Distrato::class => ['Distrato', 'o'],
        SolicitacaoRelatorio::class => ['Solicitação de relatório', 'a'],
        MarketingIdeia::class => ['Ideia de marketing', 'a'],
        OmieApp::class => ['App Omie', 'o'],
        ContaGoogle::class => ['Conta Google', 'a'],
        RedeConfiavel::class => ['Rede confiável', 'a'],
    ];

    /** Entrada e saída do sistema não têm um registro alterado: a entidade é o acesso. */
    public const ENTIDADE_ACESSO = 'Acesso';

    /** Tela aberta ou barrada: a entidade é a própria tela do HC Brain. */
    public const ENTIDADE_TELA = 'Tela';

    /** Exportação da própria trilha: quem levou a auditoria para fora do sistema. */
    public const ENTIDADE_AUDITORIA = 'Auditoria';

    /** Cookie com o identificador aleatório do navegador (o "dispositivo"). */
    public const COOKIE_DISPOSITIVO = 'hc_dispositivo';

    /** Atributo do request onde o middleware deixa o dispositivo já resolvido. */
    public const ATRIBUTO_DISPOSITIVO = 'hc_dispositivo';

    /** Prefixo dos controladores, tirado da "função" para a coluna ficar legível. */
    private const PREFIXO_CONTROLADOR = 'App\\Http\\Controllers\\';

    /** Colunas que mudam sozinhas e não dizem nada sobre o que a pessoa fez. */
    private const IGNORADAS = ['created_at', 'updated_at', 'ultimo_acesso', 'remember_token', 'email_verified_at', 'sincronizada_em'];

    private const LIMITE_VALOR = 300;

    private static string $origem = RegistroAuditoria::ORIGEM_TELA;

    private static bool $silenciada = false;

    /** Ferramenta da Sofia em execução: vira a "função" do registro. */
    private static ?string $ferramenta = null;

    /**
     * Executa o que a Sofia faz em nome de quem pergunta: tudo o que for
     * gravado aqui dentro sai na trilha com a origem "Sofia" e, na função, a
     * ferramenta que ela usou.
     *
     * @template T
     *
     * @param  callable(): T  $acao
     * @return T
     */
    public static function pelaSofia(callable $acao, ?string $ferramenta = null): mixed
    {
        $anterior = self::$origem;
        $ferramentaAnterior = self::$ferramenta;
        self::$origem = RegistroAuditoria::ORIGEM_SOFIA;
        self::$ferramenta = $ferramenta;

        try {
            return $acao();
        } finally {
            self::$origem = $anterior;
            self::$ferramenta = $ferramentaAnterior;
        }
    }

    /**
     * Sincronização disparada por um botão: quem clicou pediu para buscar os
     * dados de fora, não escreveu cada registro que veio junto.
     *
     * @template T
     *
     * @param  callable(): T  $acao
     * @return T
     */
    public static function semRegistro(callable $acao): mixed
    {
        $anterior = self::$silenciada;
        self::$silenciada = true;

        try {
            return $acao();
        } finally {
            self::$silenciada = $anterior;
        }
    }

    /** Chamado pela trait Auditavel nos eventos created, updated e deleted. */
    public static function registrarModelo(string $acao, Model $modelo): void
    {
        $alteracoes = self::alteracoes($acao, $modelo);

        // Só mudou o que a trilha ignora (o "último acesso", por exemplo).
        if ($acao === 'alterou' && $alteracoes === []) {
            return;
        }

        [$entidade] = self::ENTIDADES[$modelo::class] ?? [class_basename($modelo), 'o'];

        self::registrar($acao, $entidade, (string) $modelo->getKey(), self::rotulo($modelo), $alteracoes ?: null);
    }

    /** Entrada e saída do HC Brain: o próprio acesso de quem entrou ou saiu. */
    public static function registrarAcesso(string $acao, User $usuario): ?RegistroAuditoria
    {
        return self::registrar($acao, self::ENTIDADE_ACESSO, (string) $usuario->id, $usuario->name, null, $usuario);
    }

    /**
     * Senha errada. Não há ninguém logado, então o autor é a conta que
     * tentaram usar — ou só o e-mail digitado, quando ele não existe.
     */
    public static function registrarFalhaDeLogin(string $email, ?User $conta): ?RegistroAuditoria
    {
        if (self::$silenciada) {
            return null;
        }

        return self::gravar([
            'user_id' => $conta?->id,
            'autor' => $conta->name ?? $email,
            'autor_area' => $conta?->area,
            'acao' => 'falhou',
            'entidade' => self::ENTIDADE_ACESSO,
            'registro_id' => $conta?->id === null ? null : (string) $conta->id,
            'registro' => Str::limit($email, 250),
            'alteracoes' => null,
        ]);
    }

    /** Tela aberta ("acessou") ou barrada por falta de permissão ("negado"). */
    public static function registrarTela(string $acao, string $tela): ?RegistroAuditoria
    {
        return self::registrar($acao, self::ENTIDADE_TELA, null, $tela, null);
    }

    /**
     * Download da trilha em planilha: os filtros usados ficam no detalhe.
     *
     * @param  array<string, mixed>  $filtros
     */
    public static function registrarExportacao(int $linhas, array $filtros): ?RegistroAuditoria
    {
        $detalhes = [['campo' => 'linhas', 'antes' => null, 'depois' => $linhas]];
        foreach (array_filter($filtros, fn (mixed $valor): bool => $valor !== null && $valor !== '') as $campo => $valor) {
            $detalhes[] = ['campo' => 'filtro '.$campo, 'antes' => null, 'depois' => self::valor($valor)];
        }

        return self::registrar('exportou', self::ENTIDADE_AUDITORIA, null, 'Trilha de auditoria', $detalhes);
    }

    /** Documento aberto ou baixado: é aqui que a trilha registra quem viu o quê. */
    public static function registrarAbertura(Model $modelo): void
    {
        [$entidade] = self::ENTIDADES[$modelo::class] ?? [class_basename($modelo), 'o'];

        self::registrar('abriu', $entidade, (string) $modelo->getKey(), self::rotulo($modelo), null);
    }

    /**
     * Frase pronta para a tela e para a Sofia, como "Beatriz criou o usuário
     * Joana Mendes pela Sofia".
     */
    public static function frase(RegistroAuditoria $registro): string
    {
        // Quem errou a senha não está identificado: pode não ser o dono da conta.
        if ($registro->acao === 'falhou') {
            return 'Tentativa de entrar com '.$registro->registro.' recusada (senha errada ou acesso inativo)';
        }

        $complemento = match ($registro->acao) {
            'entrou' => 'entrou no HC Brain',
            'saiu' => 'saiu do HC Brain',
            'acessou' => 'abriu a tela '.$registro->registro,
            'negado' => 'tentou abrir '.$registro->registro.' sem permissão',
            'exportou' => 'exportou a trilha de auditoria',
            default => $registro->acao.' '.self::artigo($registro->entidade).' '.mb_strtolower($registro->entidade).' '.$registro->registro,
        };

        $origem = $registro->origem === RegistroAuditoria::ORIGEM_SOFIA ? ' pela Sofia' : '';

        return $registro->autor.' '.$complemento.$origem;
    }

    private static function artigo(string $entidade): string
    {
        foreach (self::ENTIDADES as [$nome, $artigo]) {
            if ($nome === $entidade) {
                return $artigo;
            }
        }

        return 'o';
    }

    /**
     * @param  list<array{campo: string, antes: mixed, depois: mixed}>|null  $alteracoes
     */
    private static function registrar(
        string $acao,
        string $entidade,
        ?string $registroId,
        string $rotulo,
        ?array $alteracoes,
        ?User $autor = null,
    ): ?RegistroAuditoria {
        $autor ??= Auth::user();

        if (self::$silenciada || ! $autor instanceof User) {
            return null;
        }

        return self::gravar([
            'user_id' => $autor->id,
            'autor' => $autor->name,
            'autor_area' => $autor->area,
            'acao' => $acao,
            'entidade' => $entidade,
            'registro_id' => $registroId,
            'registro' => Str::limit($rotulo, 250),
            'alteracoes' => $alteracoes,
        ]);
    }

    /**
     * Grava a linha com os detalhes técnicos do pedido em curso: rota,
     * função, IP, navegador e dispositivo. Fora de uma rota (terminal, fila)
     * esses campos ficam vazios.
     *
     * @param  array<string, mixed>  $dados
     */
    private static function gravar(array $dados): RegistroAuditoria
    {
        $request = request();
        $tecnico = $request->route() === null ? [] : self::detalhesDoPedido($request);

        return RegistroAuditoria::create([
            ...$dados,
            ...$tecnico,
            'origem' => self::$origem,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{ip: ?string, metodo: string, rota: string, funcao: ?string, navegador: ?string, dispositivo: ?string}
     */
    private static function detalhesDoPedido(Request $request): array
    {
        return [
            'ip' => $request->ip(),
            'metodo' => $request->method(),
            'rota' => Str::limit('/'.ltrim($request->path(), '/'), 250),
            'funcao' => self::funcao($request),
            'navegador' => Str::limit((string) $request->userAgent(), 490) ?: null,
            'dispositivo' => self::dispositivo($request),
        ];
    }

    /** O identificador do navegador: o que o middleware resolveu ou o cookie. */
    public static function dispositivo(Request $request): ?string
    {
        $dispositivo = $request->attributes->get(self::ATRIBUTO_DISPOSITIVO) ?? $request->cookie(self::COOKIE_DISPOSITIVO);

        return is_string($dispositivo) && $dispositivo !== '' ? Str::limit($dispositivo, 64, '') : null;
    }

    /**
     * A função do sistema que atendeu o pedido, como "Api\EmpresaController@store".
     * Pela Sofia, é a ferramenta que ela usou.
     */
    private static function funcao(Request $request): ?string
    {
        if (self::$origem === RegistroAuditoria::ORIGEM_SOFIA && self::$ferramenta !== null) {
            return 'Sofia · '.self::$ferramenta;
        }

        $acao = $request->route()?->getActionName();
        if ($acao === null || $acao === 'Closure') {
            return null;
        }

        return Str::limit(Str::after($acao, self::PREFIXO_CONTROLADOR), 250);
    }

    /**
     * Campo a campo, o antes e o depois. Senha, token e conteúdo de arquivo
     * (os atributos ocultos do modelo) entram só como "valor protegido".
     *
     * @return list<array{campo: string, antes: mixed, depois: mixed}>
     */
    private static function alteracoes(string $acao, Model $modelo): array
    {
        $campos = match ($acao) {
            'alterou' => array_keys($modelo->getChanges()),
            'excluiu' => array_keys($modelo->getOriginal()),
            default => array_keys($modelo->getAttributes()),
        };

        $ocultos = $modelo->getHidden();
        $lista = [];

        foreach ($campos as $campo) {
            if (in_array($campo, self::IGNORADAS, true) || $campo === $modelo->getKeyName()) {
                continue;
            }

            $protegido = in_array($campo, $ocultos, true);
            $antes = $acao === 'criou' ? null : $modelo->getOriginal($campo);
            $depois = $acao === 'excluiu' ? null : $modelo->getAttribute($campo);

            // Na criação e na exclusão, campo vazio não diz nada.
            if ($acao !== 'alterou' && ($antes ?? $depois) === null) {
                continue;
            }

            $lista[] = [
                'campo' => $campo,
                'antes' => $protegido ? ($antes === null ? null : 'valor protegido') : self::valor($antes),
                'depois' => $protegido ? ($depois === null ? null : 'valor protegido') : self::valor($depois),
            ];
        }

        return $lista;
    }

    private static function valor(mixed $valor): mixed
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d H:i');
        }

        if ($valor instanceof BackedEnum) {
            $valor = $valor->value;
        }

        if (is_array($valor) || is_object($valor)) {
            $valor = json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }

        return is_string($valor) ? Str::limit($valor, self::LIMITE_VALOR) : $valor;
    }

    /** O nome pelo qual a equipe reconhece o registro. */
    private static function rotulo(Model $modelo): string
    {
        if ($modelo instanceof Distrato) {
            return (string) ($modelo->empresa?->nome ?? $modelo->empresa_id);
        }

        foreach (['titulo', 'nome', 'name', 'tipo', 'email'] as $atributo) {
            $valor = $modelo->getAttribute($atributo);
            if (is_string($valor) && trim($valor) !== '') {
                return $valor;
            }
        }

        return (string) $modelo->getKey();
    }
}
