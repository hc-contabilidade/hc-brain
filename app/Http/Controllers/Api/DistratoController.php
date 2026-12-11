<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalvarDistratoRequest;
use App\Http\Resources\DistratoResource;
use App\Models\Distrato;
use App\Support\GestaoEstrategica;
use App\Support\MovimentacaoClientes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class DistratoController extends Controller
{
    public function movimentacao(string $periodo): JsonResponse
    {
        return response()->json(MovimentacaoClientes::resumo(GestaoEstrategica::periodoOuAtual($periodo)));
    }

    public function empresas(): JsonResponse
    {
        return response()->json(MovimentacaoClientes::empresasParaDistrato());
    }

    public function store(SalvarDistratoRequest $request): JsonResponse
    {
        $distrato = Distrato::create([
            ...$request->paraOBanco(),
            'registrado_por' => $request->user()->id,
        ]);

        return (new DistratoResource($distrato->load(['empresa', 'registradoPor'])))
            ->response()
            ->setStatusCode(201);
    }

    public function update(SalvarDistratoRequest $request, Distrato $distrato): DistratoResource
    {
        $distrato->update($request->paraOBanco());

        return new DistratoResource($distrato->load(['empresa', 'registradoPor']));
    }

    public function destroy(Distrato $distrato): Response
    {
        $distrato->delete();

        return response()->noContent();
    }
}
