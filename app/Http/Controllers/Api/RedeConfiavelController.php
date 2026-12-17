<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalvarRedeConfiavelRequest;
use App\Models\RedeConfiavel;
use App\Models\RegistroAuditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Redes de onde o acesso é esperado. Quem lê a trilha inteira (Desenvolvedor
 * e Gestão) cuida da lista; o Administrador de outro setor só vê o próprio
 * IP, para saber se está numa rede confiável.
 */
class RedeConfiavelController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $ip = $request->ip();
        $gerencia = RegistroAuditoria::leTudo($request->user());

        return response()->json([
            'meuIp' => $ip,
            'meuIpConfiavel' => RedeConfiavel::contem($ip),
            'podeGerenciar' => $gerencia,
            'redes' => $gerencia
                ? RedeConfiavel::query()->orderBy('nome')->get()->map(fn (RedeConfiavel $rede): array => [
                    'id' => $rede->id,
                    'nome' => $rede->nome,
                    'faixa' => $rede->faixa,
                    'criadaPor' => $rede->criada_por,
                    'criadaEm' => $rede->created_at?->format('d/m/Y'),
                ])->all()
                : [],
        ]);
    }

    public function store(SalvarRedeConfiavelRequest $request): JsonResponse
    {
        abort_unless(RegistroAuditoria::leTudo($request->user()), 403, 'Só o Desenvolvedor e a Gestão cuidam das redes confiáveis.');

        $rede = RedeConfiavel::create([
            ...$request->validated(),
            'criada_por' => $request->user()->name,
        ]);

        return response()->json(['id' => $rede->id], 201);
    }

    public function destroy(Request $request, RedeConfiavel $redeConfiavel): Response
    {
        abort_unless(RegistroAuditoria::leTudo($request->user()), 403, 'Só o Desenvolvedor e a Gestão cuidam das redes confiáveis.');

        $redeConfiavel->delete();

        return response()->noContent();
    }
}
