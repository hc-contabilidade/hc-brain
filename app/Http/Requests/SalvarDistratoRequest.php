<?php

namespace App\Http\Requests;

use App\Models\Distrato;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SalvarDistratoRequest extends FormRequest
{
    public function rules(): array
    {
        $distrato = $this->route('distrato');

        return [
            'empresaId' => [
                'required',
                'string',
                'exists:empresas,id',
                Rule::unique('distratos', 'empresa_id')->ignore($distrato instanceof Distrato ? $distrato->id : null),
            ],
            'dataDistrato' => ['required', 'date', 'before_or_equal:today'],
            'motivo' => ['required', Rule::in(Distrato::MOTIVOS)],
            'detalhe' => ['nullable', 'string', 'max:2000'],
            'aprendizado' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function attributes(): array
    {
        return ['empresaId' => 'empresa'];
    }

    public function messages(): array
    {
        return [
            'empresaId.exists' => 'A empresa escolhida não está na carteira.',
            'empresaId.unique' => 'Essa empresa já tem um distrato registrado. Edite o que já existe.',
            'dataDistrato.before_or_equal' => 'A data do distrato não pode estar no futuro.',
        ];
    }

    public function paraOBanco(): array
    {
        return [
            'empresa_id' => $this->string('empresaId')->toString(),
            'data' => $this->date('dataDistrato'),
            'motivo' => $this->string('motivo')->toString(),
            'detalhe' => $this->filled('detalhe') ? $this->string('detalhe')->toString() : null,
            'aprendizado' => $this->filled('aprendizado') ? $this->string('aprendizado')->toString() : null,
        ];
    }
}
