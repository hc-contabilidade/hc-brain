<?php

namespace App\Http\Resources;

use App\Models\Distrato;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Distrato */
class DistratoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'empresaId' => $this->empresa_id,
            'empresa' => $this->whenLoaded('empresa', fn () => $this->empresa?->nome, null),
            'codigo' => $this->whenLoaded('empresa', fn () => $this->empresa?->codigo, null),
            'dataDistrato' => $this->data->toDateString(),
            'motivo' => $this->motivo,
            'detalhe' => $this->detalhe,
            'aprendizado' => $this->aprendizado,
            'registradoPor' => $this->whenLoaded('registradoPor', fn () => $this->registradoPor?->name, null),
        ];
    }
}
