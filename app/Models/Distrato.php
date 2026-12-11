<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['empresa_id', 'data', 'motivo', 'detalhe', 'aprendizado', 'registrado_por'])]
class Distrato extends Model
{
    protected $table = 'distratos';

    public const MOTIVOS = [
        'Preço / honorários',
        'Insatisfação com o atendimento',
        'Troca de contador',
        'Encerramento da empresa',
        'Venda ou incorporação',
        'Contabilidade interna',
        'Inadimplência',
        'Outro',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }
}
