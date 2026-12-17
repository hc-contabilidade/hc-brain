<?php

namespace Tests\Unit;

use App\Support\Navegador;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * O "user agent" vira o nome que a equipe reconhece na Auditoria. Edge e
 * Opera também se declaram Chrome, e o Chrome também se declara Safari.
 */
class NavegadorTest extends TestCase
{
    /**
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function navegadores(): array
    {
        return [
            'chrome no windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome 131 · Windows'],
            'edge no windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.2903.86', 'Edge 131 · Windows'],
            'safari no iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'Safari 18 · iOS'],
            'firefox no mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14.7; rv:133.0) Gecko/20100101 Firefox/133.0', 'Firefox 133 · macOS'],
            'chrome no android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'Chrome 131 · Android'],
            'sem user agent' => [null, 'Navegador não informado'],
            'desconhecido' => ['curl/8.5.0', 'Navegador desconhecido'],
        ];
    }

    #[DataProvider('navegadores')]
    public function test_descreve_navegador_e_sistema(?string $userAgent, string $esperado): void
    {
        $this->assertSame($esperado, Navegador::descrever($userAgent));
    }
}
