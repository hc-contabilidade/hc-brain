<?php

namespace App\Support;

/**
 * Traduz o "user agent" do navegador para o que a equipe reconhece, como
 * "Chrome 131 · Windows". É só uma leitura do que o navegador declara: serve
 * para a auditoria, não para segurança.
 */
final class Navegador
{
    /**
     * Ordem importa: o Edge e o Opera também dizem "Chrome", e o Chrome
     * também diz "Safari".
     *
     * @var array<string, string>
     */
    private const NAVEGADORES = [
        'Edge' => '/Edg(?:e|A|iOS)?\/(\d+)/',
        'Opera' => '/OPR\/(\d+)/',
        'Firefox' => '/(?:Firefox|FxiOS)\/(\d+)/',
        'Chrome' => '/(?:Chrome|CriOS)\/(\d+)/',
        'Safari' => '/Version\/(\d+)[\d.]* .*Safari/',
    ];

    /** @var array<string, string> */
    private const SISTEMAS = [
        'Android' => '/Android/',
        'iOS' => '/iPhone|iPad|iPod/',
        'Windows' => '/Windows/',
        'macOS' => '/Mac OS X|Macintosh/',
        'Linux' => '/Linux/',
    ];

    public static function descrever(?string $userAgent): string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return 'Navegador não informado';
        }

        $navegador = 'Navegador desconhecido';
        foreach (self::NAVEGADORES as $nome => $padrao) {
            if (preg_match($padrao, $userAgent, $versao) === 1) {
                $navegador = $nome.' '.$versao[1];
                break;
            }
        }

        foreach (self::SISTEMAS as $nome => $padrao) {
            if (preg_match($padrao, $userAgent) === 1) {
                return $navegador.' · '.$nome;
            }
        }

        return $navegador;
    }
}
