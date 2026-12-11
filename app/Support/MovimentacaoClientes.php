<?php

namespace App\Support;

use App\Http\Resources\DistratoResource;
use App\Models\Distrato;
use App\Models\Empresa;
use App\Models\EmpresaFinanceiro;
use Illuminate\Support\Collection;

/**
 * Entradas e saídas da carteira por mês (AAAA-MM): quem começou o contrato,
 * quem está em abertura ou em desligamento e os distratos registrados com
 * motivo e aprendizado. Os meses seguem a mesma régua da Gestão estratégica.
 */
final class MovimentacaoClientes
{
    /** Status do automacao-2-hc que indicam que o cliente saiu ou está saindo. */
    public const STATUS_DE_SAIDA = ['Em desligamento', 'Inativo', 'Excluída'];

    /** @return array<string, mixed> */
    public static function resumo(string $periodo): array
    {
        $meses = GestaoEstrategica::meses($periodo);
        $anterior = $meses[count($meses) - 2];

        $novos = GestaoEstrategica::novosClientes($meses);
        $distratos = Distrato::query()
            ->with(['empresa', 'registradoPor'])
            ->whereBetween('data', GestaoEstrategica::intervalo($meses))
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->get();

        $novosDoMes = $novos->filter(fn (EmpresaFinanceiro $financeiro) => $financeiro->desde->format('Y-m') === $periodo);
        $empresasNovas = Empresa::query()
            ->whereIn('id', $novosDoMes->pluck('empresa_id'))
            ->get()
            ->keyBy('id');

        return [
            'periodo' => $periodo,
            'rotulo' => GestaoEstrategica::rotulo($periodo),
            'periodos' => GestaoEstrategica::periodos(),
            'motivos' => Distrato::MOTIVOS,
            'indicadores' => [
                'novos' => GestaoEstrategica::indicador(
                    GestaoEstrategica::contarPorMes($novos->pluck('desde')),
                    $meses,
                    $anterior,
                ),
                'distratos' => GestaoEstrategica::indicador(
                    GestaoEstrategica::contarPorMes($distratos->pluck('data')),
                    $meses,
                    $anterior,
                ),
                'ativos' => Empresa::query()->where('status', 'Ativo')->count(),
                'emAbertura' => Empresa::query()->where('status', 'Em abertura')->count(),
                'emDesligamento' => Empresa::query()->where('status', 'Em desligamento')->count(),
            ],
            'novos' => $novosDoMes
                ->sortByDesc('desde')
                ->map(fn (EmpresaFinanceiro $financeiro) => [
                    ...self::empresa($empresasNovas->get($financeiro->empresa_id)),
                    'desde' => $financeiro->desde->toDateString(),
                ])
                ->filter(fn (array $linha) => $linha['empresaId'] !== null)
                ->values()
                ->all(),
            'emAbertura' => self::empresasCom(['Em abertura']),
            // Quem está saindo e ainda não teve o distrato registrado.
            'semRegistro' => self::empresasCom(['Em desligamento'], semDistrato: true),
            'distratosDoMes' => DistratoResource::collection(
                $distratos->filter(fn (Distrato $distrato) => $distrato->data->format('Y-m') === $periodo)->values(),
            )->resolve(),
            'distratosDoAno' => DistratoResource::collection($distratos)->resolve(),
            'porMotivo' => self::porMotivo($distratos),
        ];
    }

    /**
     * Empresas para o seletor do formulário: as que saíram ou estão saindo
     * primeiro, mas qualquer uma da carteira pode receber um distrato.
     *
     * @return list<array{empresaId: string, nome: string, codigo: ?string, status: string, statusTag: string, temDistrato: bool}>
     */
    public static function empresasParaDistrato(): array
    {
        return Empresa::query()
            ->withExists('distrato')
            ->orderByRaw('case when status in (?, ?, ?) then 0 else 1 end', self::STATUS_DE_SAIDA)
            ->orderBy('nome')
            ->get()
            ->map(fn (Empresa $empresa) => [
                ...self::empresa($empresa),
                'temDistrato' => (bool) $empresa->distrato_exists,
            ])
            ->all();
    }

    /**
     * @param  list<string>  $status
     * @return list<array<string, mixed>>
     */
    private static function empresasCom(array $status, bool $semDistrato = false): array
    {
        return Empresa::query()
            ->whereIn('status', $status)
            ->when($semDistrato, fn ($query) => $query->whereDoesntHave('distrato'))
            ->orderBy('nome')
            ->get()
            ->map(fn (Empresa $empresa) => self::empresa($empresa))
            ->all();
    }

    /** @return array{empresaId: ?string, nome: string, codigo: ?string, status: string, statusTag: string} */
    private static function empresa(?Empresa $empresa): array
    {
        return [
            'empresaId' => $empresa?->id,
            'nome' => $empresa->nome ?? '—',
            'codigo' => $empresa?->codigo,
            'status' => $empresa->status ?? '—',
            'statusTag' => $empresa->status_tag ?? 'gray',
        ];
    }

    /**
     * @param  Collection<int, Distrato>  $distratos
     * @return list<array{motivo: string, total: int}>
     */
    private static function porMotivo(Collection $distratos): array
    {
        return $distratos
            ->countBy('motivo')
            ->sortDesc()
            ->map(fn (int $total, string $motivo) => ['motivo' => $motivo, 'total' => $total])
            ->values()
            ->all();
    }
}
