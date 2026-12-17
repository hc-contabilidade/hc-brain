<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RegistroAuditoriaResource;
use App\Models\RegistroAuditoria;
use App\Support\Auditoria;
use App\Support\GoogleAgenda;
use App\Support\Navegador;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Leitura da trilha de auditoria. A trilha só cresce, então ela sai paginada
 * e filtrada no servidor, e não inteira para o navegador filtrar.
 */
class AuditoriaController extends Controller
{
    public const POR_PAGINA = 50;

    /** Teto da planilha: acima disso, a pessoa deve estreitar os filtros. */
    public const LIMITE_EXPORTACAO = 10_000;

    public function index(Request $request): AnonymousResourceCollection
    {
        $consulta = $this->consulta($request, $this->filtros($request));

        return RegistroAuditoriaResource::collection($consulta->paginate(self::POR_PAGINA))
            ->additional(['entidades' => [
                ...array_column(Auditoria::ENTIDADES, 0),
                Auditoria::ENTIDADE_ACESSO,
                Auditoria::ENTIDADE_TELA,
                Auditoria::ENTIDADE_AUDITORIA,
            ]]);
    }

    /** Os números do topo da tela, no mesmo recorte de quem está lendo. */
    public function resumo(Request $request): JsonResponse
    {
        $hoje = $this->emFusoDaAplicacao(Carbon::now(GoogleAgenda::FUSO)->startOfDay());
        $visivel = fn (): Builder => RegistroAuditoria::query()->visivelPara($request->user());

        return response()->json([
            'eventosHoje' => $visivel()->where('created_at', '>=', $hoje)->count(),
            'entradasHoje' => $visivel()->where('created_at', '>=', $hoje)->where('acao', 'entrou')->count(),
            'pessoasHoje' => $visivel()->where('created_at', '>=', $hoje)->whereNotNull('user_id')->distinct()->count('user_id'),
            'ipsHoje' => $visivel()->where('created_at', '>=', $hoje)->whereNotNull('ip')->distinct()->count('ip'),
            'falhasDeLogin24h' => $visivel()->where('acao', 'falhou')->where('created_at', '>=', now()->subDay())->count(),
            'negados24h' => $visivel()->where('acao', 'negado')->where('created_at', '>=', now()->subDay())->count(),
            'alertasAbertos' => $visivel()->alertasAbertos()->count(),
        ]);
    }

    /**
     * A trilha filtrada em CSV (separado por ponto e vírgula, para abrir
     * direto no Excel em português). A exportação também entra na trilha.
     */
    public function exportar(Request $request): StreamedResponse
    {
        $filtros = $this->filtros($request);
        $registros = $this->consulta($request, $filtros)->limit(self::LIMITE_EXPORTACAO)->get();

        Auditoria::registrarExportacao($registros->count(), $filtros);

        $arquivo = 'auditoria-hc-brain-'.Carbon::now(GoogleAgenda::FUSO)->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($registros): void {
            $saida = fopen('php://output', 'w');
            // BOM: sem ele o Excel lê os acentos errado.
            fwrite($saida, "\xEF\xBB\xBF");
            fputcsv($saida, [
                'Data e hora', 'Pessoa', 'Área', 'Ação', 'Tipo', 'Registro', 'Descrição', 'Origem',
                'Método', 'Rota', 'Função', 'IP', 'Navegador', 'Dispositivo', 'Alerta', 'Alerta conferido por',
            ], ';');

            foreach ($registros as $registro) {
                fputcsv($saida, array_map(self::celulaSegura(...), [
                    $registro->created_at->setTimezone(GoogleAgenda::FUSO)->format('d/m/Y H:i:s'),
                    $registro->autor,
                    $registro->autor_area,
                    $registro->acao,
                    $registro->entidade,
                    $registro->registro,
                    Auditoria::frase($registro),
                    $registro->origem,
                    $registro->metodo,
                    $registro->rota,
                    $registro->funcao,
                    $registro->ip,
                    $registro->navegador === null ? null : Navegador::descrever($registro->navegador),
                    $registro->dispositivo,
                    $registro->alerta,
                    $registro->alerta_conferido_por,
                ]), ';');
            }

            fclose($saida);
        }, $arquivo, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Texto que começa com = + - @ vira fórmula no Excel. Na trilha entra até o
     * e-mail digitado numa tentativa de login, então nada é confiável aqui.
     */
    private static function celulaSegura(mixed $valor): mixed
    {
        if (is_string($valor) && $valor !== '' && in_array($valor[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$valor;
        }

        return $valor;
    }

    /** Marca o alerta como visto: quem conferiu e quando ficam no registro. */
    public function conferir(Request $request, RegistroAuditoria $registroAuditoria): RegistroAuditoriaResource
    {
        $visivel = RegistroAuditoria::query()->visivelPara($request->user())->whereKey($registroAuditoria->id)->exists();
        abort_unless($visivel, 404);
        abort_if($registroAuditoria->alerta === null, 422, 'Este registro não tem alerta.');

        if ($registroAuditoria->alerta_conferido_em === null) {
            $registroAuditoria->forceFill([
                'alerta_conferido_em' => now(),
                'alerta_conferido_por' => $request->user()->name,
            ])->save();
        }

        return new RegistroAuditoriaResource($registroAuditoria);
    }

    /**
     * @return array<string, mixed>
     */
    private function filtros(Request $request): array
    {
        return $request->validate([
            'busca' => ['nullable', 'string', 'max:255'],
            'acao' => ['nullable', Rule::in(RegistroAuditoria::ACOES)],
            'origem' => ['nullable', Rule::in(RegistroAuditoria::ORIGENS)],
            'entidade' => ['nullable', 'string', 'max:255'],
            'ip' => ['nullable', 'string', 'max:45'],
            'alertas' => ['nullable', Rule::in(['abertos', 'todos'])],
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @return Builder<RegistroAuditoria>
     */
    private function consulta(Request $request, array $filtros): Builder
    {
        $consulta = RegistroAuditoria::query()
            ->visivelPara($request->user())
            ->busca((string) ($filtros['busca'] ?? ''))
            ->latest('created_at')
            ->latest('id');

        foreach (['acao', 'origem', 'entidade', 'ip'] as $coluna) {
            if (! empty($filtros[$coluna])) {
                $consulta->where($coluna, $filtros[$coluna]);
            }
        }

        match ($filtros['alertas'] ?? null) {
            'abertos' => $consulta->alertasAbertos(),
            'todos' => $consulta->whereNotNull('alerta'),
            default => null,
        };

        // As datas da tela são dias de Brasília; o banco guarda no fuso da aplicação.
        if (! empty($filtros['de'])) {
            $consulta->where('created_at', '>=', $this->emFusoDaAplicacao(Carbon::parse($filtros['de'], GoogleAgenda::FUSO)->startOfDay()));
        }

        if (! empty($filtros['ate'])) {
            $consulta->where('created_at', '<=', $this->emFusoDaAplicacao(Carbon::parse($filtros['ate'], GoogleAgenda::FUSO)->endOfDay()));
        }

        return $consulta;
    }

    private function emFusoDaAplicacao(Carbon $momento): Carbon
    {
        return $momento->setTimezone(config('app.timezone'));
    }
}
