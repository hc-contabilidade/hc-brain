<?php

namespace App\Support;

use App\Models\Empresa;
use App\Models\EmpresaFinanceiro;
use App\Models\IndicadorComercial;
use App\Models\MarketingMetrica;
use App\Models\Projeto;
use App\Models\ReceitaMensal;
use App\Models\Reuniao;
use App\Models\SolicitacaoRelatorio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Painel da diretoria: junta, por mês (AAAA-MM), o que Financeiro, Empresas,
 * Comercial, Marketing e a operação já guardam. Não sincroniza nada; só lê.
 */
final class GestaoEstrategica
{
    /** Quantos meses o seletor da tela oferece. */
    public const MESES_NO_SELETOR = 24;

    /** Quantos meses cada minigráfico mostra, terminando no mês escolhido. */
    public const MESES_NA_SERIE = 12;

    /** @return list<array{id: string, rotulo: string}> */
    public static function periodos(): array
    {
        $mes = now()->startOfMonth();
        $periodos = [];

        for ($i = 0; $i < self::MESES_NO_SELETOR; $i++) {
            $periodo = $mes->copy()->subMonthsNoOverflow($i)->format('Y-m');
            $periodos[] = ['id' => $periodo, 'rotulo' => self::rotulo($periodo)];
        }

        return $periodos;
    }

    /** Período válido (AAAA-MM, até o mês atual) ou o mês atual. */
    public static function periodoOuAtual(string $periodo): string
    {
        $atual = now()->format('Y-m');

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodo) !== 1 || $periodo > $atual) {
            return $atual;
        }

        return $periodo;
    }

    /** @return array<string, mixed> */
    public static function resumo(string $periodo): array
    {
        $meses = self::meses($periodo);
        $anterior = $meses[count($meses) - 2];
        $comercial = IndicadorComercial::query()->whereIn('periodo', $meses)->get()->keyBy('periodo');
        $leads = $comercial->map(fn (IndicadorComercial $mes) => (int) $mes->leads)->all();
        $vendas = $comercial->map(fn (IndicadorComercial $mes) => (int) $mes->closed)->all();
        $leadsDoMes = $leads[$periodo] ?? 0;

        return [
            'periodo' => $periodo,
            'rotulo' => self::rotulo($periodo),
            'financeiro' => [
                'receita' => self::indicador(self::receitaPorMes($meses), $meses, $anterior),
            ],
            'clientes' => [
                'ativos' => Empresa::query()->where('status', 'Ativo')->count(),
                'emAbertura' => Empresa::query()->where('status', 'Em abertura')->count(),
                'emDesligamento' => Empresa::query()->where('status', 'Em desligamento')->count(),
                'novos' => self::indicador(self::novosClientesPorMes($meses), $meses, $anterior),
            ],
            'comercial' => [
                'leads' => self::indicador($leads, $meses, $anterior),
                'vendas' => self::indicador($vendas, $meses, $anterior),
                'reunioes' => self::indicador(
                    $comercial->map(fn (IndicadorComercial $mes) => (int) $mes->meetings)->all(),
                    $meses,
                    $anterior,
                ),
                'conversao' => $leadsDoMes > 0 ? round(($vendas[$periodo] ?? 0) / $leadsDoMes * 100, 1) : null,
            ],
            'marketing' => [
                'views' => self::indicador(
                    MarketingMetrica::query()
                        ->whereIn('periodo', $meses)
                        ->get(['periodo', 'views'])
                        ->groupBy('periodo')
                        ->map(fn (Collection $plataformas) => (int) $plataformas->sum('views'))
                        ->all(),
                    $meses,
                    $anterior,
                ),
                'seguidores' => MarketingMetrica::query()
                    ->where('periodo', $periodo)
                    ->pluck('seguidores', 'plataforma')
                    ->map(fn ($total) => (int) $total)
                    ->all(),
            ],
            'operacao' => [
                'reunioes' => self::indicador(self::reunioesRealizadasPorMes($meses), $meses, $anterior),
                'relatoriosEntregues' => self::indicador(
                    self::contarPorMes(
                        SolicitacaoRelatorio::query()
                            ->whereBetween('entregue_em', self::intervalo($meses))
                            ->pluck('entregue_em'),
                    ),
                    $meses,
                    $anterior,
                ),
                'relatoriosAtrasados' => SolicitacaoRelatorio::query()
                    ->whereIn('status', ['Pendente', 'Em produção'])
                    ->whereDate('prazo', '<', today())
                    ->count(),
                'projetos' => collect(Projeto::STATUS)
                    ->mapWithKeys(fn (string $status) => [$status => Projeto::query()->where('status', $status)->count()])
                    ->all(),
            ],
        ];
    }

    /**
     * Os meses da série, do mais antigo ao escolhido.
     *
     * @return list<string>
     */
    public static function meses(string $periodo): array
    {
        $fim = Carbon::createFromFormat('Y-m-d', "{$periodo}-01")->startOfDay();

        return collect(range(self::MESES_NA_SERIE - 1, 0))
            ->map(fn (int $atras) => $fim->copy()->subMonthsNoOverflow($atras)->format('Y-m'))
            ->all();
    }

    /**
     * @param  list<string>  $meses
     * @return array{Carbon, Carbon}
     */
    public static function intervalo(array $meses): array
    {
        return [
            Carbon::createFromFormat('Y-m-d', "{$meses[0]}-01")->startOfDay(),
            Carbon::createFromFormat('Y-m-d', end($meses).'-01')->endOfMonth(),
        ];
    }

    /**
     * As sincronizações de honorários gravam o mês como rótulo ("nov/26"),
     * então a busca usa o mesmo formato que elas.
     *
     * @param  list<string>  $meses
     * @return array<string, int>
     */
    private static function receitaPorMes(array $meses): array
    {
        $rotulos = collect($meses)->mapWithKeys(fn (string $mes) => [
            Carbon::createFromFormat('Y-m-d', "{$mes}-01")->locale('pt_BR')->isoFormat('MMM/YY') => $mes,
        ]);

        return ReceitaMensal::query()
            ->whereIn('mes', $rotulos->keys())
            ->get(['mes', 'valor'])
            ->groupBy(fn (ReceitaMensal $receita) => $rotulos[$receita->mes])
            ->map(fn (Collection $receitas) => (int) $receitas->sum('valor'))
            ->all();
    }

    /**
     * Sem data de contrato e sem nenhum recebimento, a sincronização de
     * honorários grava "desde" com o dia em que rodou. Esses registros não
     * são clientes novos daquele mês e ficam de fora.
     *
     * @param  list<string>  $meses
     * @return array<string, int>
     */
    private static function novosClientesPorMes(array $meses): array
    {
        return self::contarPorMes(self::novosClientes($meses)->pluck('desde'));
    }

    /**
     * Contratos que começaram dentro dos meses, sem os "desde" que a
     * sincronização preencheu com o dia em que rodou.
     *
     * @param  list<string>  $meses
     * @return Collection<int, EmpresaFinanceiro>
     */
    public static function novosClientes(array $meses): Collection
    {
        return EmpresaFinanceiro::query()
            ->whereBetween('desde', self::intervalo($meses))
            ->get(['empresa_id', 'desde', 'total', 'updated_at'])
            ->reject(fn (EmpresaFinanceiro $financeiro) => (int) $financeiro->total === 0
                && $financeiro->desde->isSameDay($financeiro->updated_at))
            ->values();
    }

    /**
     * A agenda grava "Agendada" e não muda o status depois que a reunião
     * acontece, então vale o mesmo critério do Início: já passou e não foi
     * cancelada, ou foi marcada como concluída.
     *
     * @param  list<string>  $meses
     * @return array<string, int>
     */
    private static function reunioesRealizadasPorMes(array $meses): array
    {
        $agora = now(GoogleAgenda::FUSO);

        return self::contarPorMes(
            Reuniao::query()
                ->where('status', '!=', 'Cancelada')
                ->whereBetween('data', self::intervalo($meses))
                ->get(['data', 'horario', 'status'])
                ->filter(fn (Reuniao $reuniao) => $reuniao->status === 'Concluída'
                    || $reuniao->data->toDateString() < $agora->toDateString()
                    || ($reuniao->data->isSameDay($agora) && $reuniao->horario !== null && $reuniao->horario <= $agora->format('H:i')))
                ->pluck('data'),
        );
    }

    /**
     * @param  Collection<int, Carbon|null>  $datas
     * @return array<string, int>
     */
    public static function contarPorMes(Collection $datas): array
    {
        return $datas
            ->filter()
            ->countBy(fn (Carbon $data) => $data->format('Y-m'))
            ->all();
    }

    /**
     * @param  array<string, int>  $porMes
     * @param  list<string>  $meses
     * @return array{atual: int, anterior: int, serie: list<array{periodo: string, valor: int}>}
     */
    public static function indicador(array $porMes, array $meses, string $anterior): array
    {
        return [
            'atual' => $porMes[end($meses)] ?? 0,
            'anterior' => $porMes[$anterior] ?? 0,
            'serie' => array_map(fn (string $mes) => ['periodo' => $mes, 'valor' => $porMes[$mes] ?? 0], $meses),
        ];
    }

    public static function rotulo(string $periodo): string
    {
        $nome = Carbon::createFromFormat('Y-m-d', "{$periodo}-01")->locale('pt_BR')->translatedFormat('F');

        return ucfirst($nome).' '.substr($periodo, 0, 4);
    }
}
