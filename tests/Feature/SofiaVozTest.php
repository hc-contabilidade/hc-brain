<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Voz da Sofia pelo ElevenLabs: a chave fica no servidor, o navegador recebe
 * o MP3 e, sem configuração ou com falha, a tela cai para a voz do navegador.
 */
class SofiaVozTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.elevenlabs.io/v1/text-to-speech/voz-teste*';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        config()->set('hc.sofia.voz.chave', 'chave-elevenlabs');
        config()->set('hc.sofia.voz.voz_id', 'voz-teste');
        config()->set('hc.sofia.voz.modelo', 'eleven_flash_v2_5');
        config()->set('hc.sofia.voz.limite_caracteres', 20);
    }

    private function logado(): static
    {
        return $this->actingAs(User::create([
            'name' => 'Beatriz',
            'email' => 'beatriz@healthcare.com.br',
            'password' => 'senha-forte-123',
            'perfil' => 'Colaborador',
            'area' => 'Gestão',
            'status' => 'Ativo',
        ]));
    }

    public function test_falar_exige_sessao(): void
    {
        $this->postJson('/api/sofia/falar', ['texto' => 'Olá'])->assertUnauthorized();
    }

    public function test_devolve_o_mp3_do_elevenlabs_com_o_texto_recortado_no_limite(): void
    {
        Http::fake([self::URL => Http::response('MP3-FALSO', 200, ['Content-Type' => 'audio/mpeg'])]);

        $this->logado()
            ->postJson('/api/sofia/falar', ['texto' => 'Bom dia, a reunião de hoje foi remarcada para amanhã.'])
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/mpeg')
            ->assertContent('MP3-FALSO');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('xi-api-key', 'chave-elevenlabs')
            && $request['model_id'] === 'eleven_flash_v2_5'
            && $request['language_code'] === 'pt'
            && $request['text'] === 'Bom dia, a reunião d');
    }

    public function test_o_mesmo_texto_nao_gasta_credito_duas_vezes(): void
    {
        Http::fake([self::URL => Http::response('MP3-FALSO', 200)]);

        $this->logado()->postJson('/api/sofia/falar', ['texto' => 'Olá'])->assertOk();
        $this->postJson('/api/sofia/falar', ['texto' => 'Olá'])->assertOk()->assertContent('MP3-FALSO');

        Http::assertSentCount(1);
    }

    public function test_sem_chave_avisa_para_a_tela_usar_a_voz_do_navegador(): void
    {
        config()->set('hc.sofia.voz.chave', null);

        $this->logado()
            ->postJson('/api/sofia/falar', ['texto' => 'Olá'])
            ->assertServiceUnavailable();

        Http::assertNothingSent();
    }

    public function test_creditos_esgotados_no_elevenlabs_viram_502(): void
    {
        Http::fake([self::URL => Http::response(['detail' => ['status' => 'quota_exceeded']], 401)]);

        $this->logado()
            ->postJson('/api/sofia/falar', ['texto' => 'Olá'])
            ->assertStatus(502)
            ->assertJsonPath('message', 'A voz do ElevenLabs não respondeu agora. A Sofia vai ler com a voz do navegador.');
    }

    public function test_texto_vazio_e_recusado(): void
    {
        $this->logado()
            ->postJson('/api/sofia/falar', ['texto' => ''])
            ->assertJsonValidationErrors(['texto' => 'Não há texto para a Sofia ler.']);
    }
}
