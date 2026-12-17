<?php

namespace App\Http\Resources;

use App\Models\RegistroAuditoria;
use App\Support\Auditoria;
use App\Support\GoogleAgenda;
use App\Support\Navegador;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RegistroAuditoria */
class RegistroAuditoriaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'quando' => $this->created_at->setTimezone(GoogleAgenda::FUSO)->format('d/m/Y H:i:s'),
            'autor' => $this->autor,
            'autorArea' => $this->autor_area,
            'origem' => $this->origem,
            'acao' => $this->acao,
            'entidade' => $this->entidade,
            'registro' => $this->registro,
            'frase' => Auditoria::frase($this->resource),
            'alteracoes' => $this->alteracoes ?? [],
            'metodo' => $this->metodo,
            'rota' => $this->rota,
            'funcao' => $this->funcao,
            'ip' => $this->ip,
            'navegador' => $this->navegador === null ? null : Navegador::descrever($this->navegador),
            'userAgent' => $this->navegador,
            'dispositivo' => $this->dispositivo,
            'alerta' => $this->alerta,
            'alertaConferidoEm' => $this->alerta_conferido_em?->setTimezone(GoogleAgenda::FUSO)->format('d/m/Y H:i'),
            'alertaConferidoPor' => $this->alerta_conferido_por,
        ];
    }
}
