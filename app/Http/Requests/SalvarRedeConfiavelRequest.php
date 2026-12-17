<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Uma rede confiável: um IP (189.10.20.30) ou uma faixa CIDR (189.10.20.0/24),
 * em IPv4 ou IPv6.
 */
class SalvarRedeConfiavelRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'nome' => ['required', 'string', 'max:80'],
            'faixa' => [
                'required',
                'string',
                'max:64',
                Rule::unique('redes_confiaveis', 'faixa'),
                function (string $atributo, mixed $valor, Closure $falhar): void {
                    if (! self::faixaValida((string) $valor)) {
                        $falhar('Use um IP (189.10.20.30) ou uma faixa no formato 189.10.20.0/24.');
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'nome.required' => 'Dê um nome à rede, como "Escritório".',
            'faixa.required' => 'Informe o IP ou a faixa da rede.',
            'faixa.unique' => 'Esta rede já está cadastrada.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['faixa' => trim((string) $this->input('faixa'))]);
    }

    private static function faixaValida(string $faixa): bool
    {
        [$ip, $mascara] = array_pad(explode('/', $faixa, 2), 2, null);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($mascara === null) {
            return true;
        }

        $maximo = str_contains($ip, ':') ? 128 : 32;

        return ctype_digit($mascara) && (int) $mascara >= 0 && (int) $mascara <= $maximo;
    }
}
