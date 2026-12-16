<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class FalarSofiaRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // O teto real da leitura é o de config/hc.php; este só barra abuso.
            'texto' => ['required', 'string', 'max:20000'],
        ];
    }

    public function messages(): array
    {
        return [
            'texto.required' => 'Não há texto para a Sofia ler.',
            'texto.max' => 'O texto é longo demais para a Sofia ler.',
        ];
    }

    public function texto(): string
    {
        return (string) $this->validated('texto');
    }
}
