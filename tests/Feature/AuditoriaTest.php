<?php

namespace Tests\Feature;

use App\Models\Documento;
use App\Models\Pasta;
use App\Models\RedeConfiavel;
use App\Models\RegistroAuditoria;
use App\Models\User;
use App\Notifications\AlertaDeAuditoria;
use App\Support\Auditoria;
use App\Support\SofiaContexto;
use App\Support\SofiaTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Trilha de auditoria: cada criação, alteração, exclusão, abertura de
 * documento, entrada e saída fica registrada com quem fez e por onde (tela
 * ou Sofia), e cada pessoa só lê a parte da trilha que o perfil permite.
 */
class AuditoriaTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const DISPOSITIVO = '9b2f3c1e-6a3d-4c5e-9f1a-2b3c4d5e6f70';

    private const OUTRO_DISPOSITIVO = '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d';

    private function usuario(string $perfil, string $area, string $nome = ''): User
    {
        return User::create([
            'name' => $nome ?: fake()->unique()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'senha-forte-123',
            'perfil' => $perfil,
            'area' => $area,
            'status' => 'Ativo',
        ]);
    }

    public function test_cadastro_pela_tela_registra_quem_fez_sem_guardar_a_senha(): void
    {
        $beatriz = $this->usuario('Desenvolvedor', 'Gestão', 'Beatriz');

        $this->actingAs($beatriz)->postJson('/api/usuarios', [
            'nome' => 'Joana Mendes',
            'email' => 'joana@healthcare.com.br',
            'perfil' => 'Colaborador',
            'area' => 'Comercial',
            'status' => 'Ativo',
            'senha' => 'senha-da-joana-123',
        ])->assertCreated();

        $registro = RegistroAuditoria::sole();
        $this->assertSame('Beatriz criou o usuário Joana Mendes', Auditoria::frase($registro));
        $this->assertSame(RegistroAuditoria::ORIGEM_TELA, $registro->origem);
        $this->assertSame($beatriz->id, $registro->user_id);

        $senha = collect($registro->alteracoes)->firstWhere('campo', 'password');
        $this->assertSame('valor protegido', $senha['depois']);
        $this->assertStringNotContainsString('senha-da-joana-123', json_encode($registro->alteracoes));
    }

    public function test_usuario_criado_pela_sofia_fica_registrado_como_feito_pela_sofia_em_nome_de_quem_pediu(): void
    {
        $beatriz = $this->usuario('Desenvolvedor', 'Gestão', 'Beatriz');
        $this->actingAs($beatriz);
        Cache::flush();

        SofiaContexto::definir($beatriz, 'base');
        SofiaTools::executar('criar_usuario', ['nome' => 'Joana Mendes', 'email' => 'joana@healthcare.com.br', 'area' => 'Comercial']);
        $this->assertSame(0, RegistroAuditoria::count());

        SofiaContexto::definir($beatriz, 'base');
        SofiaContexto::registrarPergunta('confirmo');
        SofiaTools::executar('criar_usuario', ['confirmar' => true]);

        $registro = RegistroAuditoria::sole();
        $this->assertSame('Beatriz criou o usuário Joana Mendes pela Sofia', Auditoria::frase($registro));
        $this->assertSame(RegistroAuditoria::ORIGEM_SOFIA, $registro->origem);
    }

    public function test_alteracao_guarda_o_antes_e_o_depois_e_ignora_o_ultimo_acesso(): void
    {
        $beatriz = $this->usuario('Desenvolvedor', 'Gestão');
        $joana = $this->usuario('Colaborador', 'Comercial', 'Joana');
        $this->actingAs($beatriz);

        $joana->forceFill(['ultimo_acesso' => now()])->save();
        $this->assertSame(0, RegistroAuditoria::count());

        $joana->update(['area' => 'Financeiro']);

        $this->assertSame(
            [['campo' => 'area', 'antes' => 'Comercial', 'depois' => 'Financeiro']],
            RegistroAuditoria::sole()->alteracoes,
        );
    }

    public function test_sem_ninguem_logado_ou_em_sincronizacao_nada_e_registrado(): void
    {
        $desenvolvedor = $this->usuario('Desenvolvedor', 'Gestão');

        $this->actingAs($desenvolvedor);
        Auditoria::semRegistro(fn () => $this->usuario('Colaborador', 'Comercial'));

        $this->assertSame(0, RegistroAuditoria::count());
    }

    public function test_entrada_saida_e_abertura_de_documento_entram_na_trilha(): void
    {
        $joana = $this->usuario('Colaborador', 'Comercial', 'Joana');

        $this->post('/login', ['email' => $joana->email, 'password' => 'senha-forte-123'])->assertRedirect('/');

        $documento = Auditoria::semRegistro(fn () => Documento::create([
            'pasta_id' => Pasta::create(['nome' => 'Geral', 'ordem' => 1])->id,
            'nome' => 'Contrato',
            'extensao' => 'pdf',
            'conteudo' => '%PDF-1.4',
            'tamanho' => 8,
            'mime' => 'application/pdf',
        ]));
        $this->get("/api/documentos/{$documento->id}/arquivo")->assertOk();
        $this->post('/logout')->assertRedirect('/login');

        $this->assertSame(
            ['Joana entrou no HC Brain', 'Joana abriu o documento Contrato', 'Joana saiu do HC Brain'],
            RegistroAuditoria::orderBy('id')->get()->map(fn (RegistroAuditoria $registro) => Auditoria::frase($registro))->all(),
        );
    }

    public function test_colaborador_nao_abre_a_auditoria(): void
    {
        $this->actingAs($this->usuario('Colaborador', 'Gestão'))
            ->getJson('/api/auditoria')
            ->assertForbidden();
    }

    public function test_administrador_le_so_o_que_o_proprio_setor_fez_e_desenvolvedor_le_tudo(): void
    {
        $comercial = $this->usuario('Administrador', 'Comercial', 'Ana do Comercial');
        $financeiro = $this->usuario('Administrador', 'Financeiro', 'Bruno do Financeiro');
        $desenvolvedor = $this->usuario('Desenvolvedor', 'Projetos');
        $administradorDaGestao = $this->usuario('Administrador', 'Gestão');

        $this->actingAs($comercial);
        $this->usuario('Colaborador', 'Comercial', 'Novo no Comercial');
        $this->actingAs($financeiro);
        $this->usuario('Colaborador', 'Financeiro', 'Novo no Financeiro');

        $this->actingAs($comercial)->getJson('/api/auditoria')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.registro', 'Novo no Comercial');

        $this->actingAs($desenvolvedor)->getJson('/api/auditoria')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($administradorDaGestao)->getJson('/api/auditoria')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_filtra_por_origem_e_busca(): void
    {
        $beatriz = $this->usuario('Desenvolvedor', 'Gestão', 'Beatriz');
        $this->actingAs($beatriz);
        $this->usuario('Colaborador', 'Comercial', 'Pela Tela');
        Auditoria::pelaSofia(fn () => $this->usuario('Colaborador', 'Comercial', 'Pela Sofia'));

        $this->getJson('/api/auditoria?origem=Sofia')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.frase', 'Beatriz criou o usuário Pela Sofia pela Sofia');

        $this->getJson('/api/auditoria?busca=Tela')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.registro', 'Pela Tela');

        $this->getJson('/api/auditoria?origem=Outra')->assertJsonValidationErrors('origem');
    }

    public function test_sofia_responde_quem_cadastrou_respeitando_o_setor_de_quem_pergunta(): void
    {
        $beatriz = $this->usuario('Desenvolvedor', 'Gestão', 'Beatriz');
        $this->actingAs($beatriz);
        $this->usuario('Colaborador', 'Comercial', 'Joana Mendes');

        SofiaContexto::definir($beatriz, 'base');
        $resposta = json_decode(SofiaTools::executar('consultar_auditoria', ['busca' => 'Joana']), true);
        $this->assertSame('Beatriz criou o usuário Joana Mendes', $resposta['registros'][0]['frase']);

        $administrador = $this->usuario('Administrador', 'Comercial');
        SofiaContexto::definir($administrador, 'base');
        $resposta = json_decode(SofiaTools::executar('consultar_auditoria', ['busca' => 'Joana']), true);
        $this->assertSame(0, $resposta['total']);

        SofiaContexto::definir($this->usuario('Colaborador', 'Gestão'), 'base');
        $this->assertArrayHasKey('erro', json_decode(SofiaTools::executar('consultar_auditoria', []), true));
    }

    public function test_cada_registro_guarda_rota_funcao_ip_navegador_e_dispositivo(): void
    {
        $beatriz = $this->usuario('Desenvolvedor', 'Gestão', 'Beatriz');

        $this->actingAs($beatriz)
            ->withServerVariables(['REMOTE_ADDR' => '189.10.20.30'])
            ->withHeader('User-Agent', self::CHROME_WINDOWS)
            ->withCookie(Auditoria::COOKIE_DISPOSITIVO, self::DISPOSITIVO)
            ->withCredentials()
            ->postJson('/api/usuarios', [
                'nome' => 'Joana Mendes',
                'email' => 'joana@healthcare.com.br',
                'perfil' => 'Colaborador',
                'area' => 'Comercial',
                'status' => 'Ativo',
                'senha' => 'senha-da-joana-123',
            ])->assertCreated();

        $this->getJson('/api/auditoria')
            ->assertOk()
            ->assertJsonPath('data.0.metodo', 'POST')
            ->assertJsonPath('data.0.rota', '/api/usuarios')
            ->assertJsonPath('data.0.funcao', 'Api\UsuarioController@store')
            ->assertJsonPath('data.0.ip', '189.10.20.30')
            ->assertJsonPath('data.0.navegador', 'Chrome 131 · Windows')
            ->assertJsonPath('data.0.dispositivo', self::DISPOSITIVO);
    }

    public function test_tela_aberta_e_tela_barrada_entram_na_trilha(): void
    {
        $joana = $this->usuario('Colaborador', 'Comercial', 'Joana');

        $this->actingAs($joana)->get('/sofia-ia')->assertOk();
        $this->get('/auditoria')->assertForbidden();

        $this->assertSame(
            ['Joana abriu a tela Sofia IA', 'Joana tentou abrir Auditoria sem permissão'],
            RegistroAuditoria::orderBy('id')->get()->map(fn (RegistroAuditoria $registro) => Auditoria::frase($registro))->all(),
        );
    }

    public function test_chamada_get_da_api_nao_enche_a_trilha(): void
    {
        $this->actingAs($this->usuario('Desenvolvedor', 'Gestão'))->getJson('/api/auditoria')->assertOk();

        $this->assertSame(0, RegistroAuditoria::count());
    }

    public function test_terceira_senha_errada_seguida_gera_um_alerta_e_avisa_quem_cuida_da_auditoria(): void
    {
        Notification::fake();
        $desenvolvedor = $this->usuario('Desenvolvedor', 'Projetos');
        $joana = $this->usuario('Colaborador', 'Comercial', 'Joana');

        foreach (range(1, 4) as $tentativa) {
            $this->post('/login', ['email' => $joana->email, 'password' => 'errada'])->assertSessionHasErrors('email');
        }

        $this->assertSame(4, RegistroAuditoria::where('acao', 'falhou')->count());
        $alerta = RegistroAuditoria::whereNotNull('alerta')->sole();
        $this->assertSame('3 senhas erradas em 15 minutos para '.$joana->email, $alerta->alerta);
        Notification::assertSentToTimes($desenvolvedor, AlertaDeAuditoria::class, 1);
        Notification::assertNotSentTo($joana, AlertaDeAuditoria::class);
    }

    public function test_entrada_fora_das_redes_confiaveis_gera_alerta_e_dentro_nao(): void
    {
        Notification::fake();
        $desenvolvedor = $this->usuario('Desenvolvedor', 'Gestão');
        $joana = $this->usuario('Colaborador', 'Comercial', 'Joana');
        RedeConfiavel::create(['nome' => 'Escritório', 'faixa' => '10.20.0.0/16']);
        $this->withCookie(Auditoria::COOKIE_DISPOSITIVO, self::DISPOSITIVO);

        $this->withServerVariables(['REMOTE_ADDR' => '10.20.5.9'])
            ->post('/login', ['email' => $joana->email, 'password' => 'senha-forte-123'])->assertRedirect('/');
        $this->post('/logout');
        $this->withServerVariables(['REMOTE_ADDR' => '200.1.2.3'])
            ->post('/login', ['email' => $joana->email, 'password' => 'senha-forte-123'])->assertRedirect('/');

        $entradas = RegistroAuditoria::where('acao', 'entrou')->orderBy('id')->get();
        $this->assertNull($entradas[0]->alerta);
        $this->assertSame('Entrada de um IP fora das redes confiáveis (200.1.2.3)', $entradas[1]->alerta);
        Notification::assertSentToTimes($desenvolvedor, AlertaDeAuditoria::class, 1);
    }

    public function test_dispositivo_novo_gera_alerta_a_partir_da_segunda_entrada(): void
    {
        Notification::fake();
        $joana = $this->usuario('Colaborador', 'Comercial', 'Joana');
        $entrar = function (string $dispositivo) use ($joana): void {
            $this->withCookie(Auditoria::COOKIE_DISPOSITIVO, $dispositivo)
                ->post('/login', ['email' => $joana->email, 'password' => 'senha-forte-123'])->assertRedirect('/');
            $this->post('/logout');
        };

        $entrar(self::DISPOSITIVO);
        $entrar(self::DISPOSITIVO);
        $entrar(self::OUTRO_DISPOSITIVO);

        $this->assertSame(
            [null, null, 'Primeira entrada por este dispositivo'],
            RegistroAuditoria::where('acao', 'entrou')->orderBy('id')->pluck('alerta')->all(),
        );
    }

    public function test_alerta_conferido_guarda_quem_viu_e_administrador_de_outro_setor_nao_alcanca(): void
    {
        $joana = $this->usuario('Colaborador', 'Comercial', 'Joana');
        $alerta = RegistroAuditoria::create([
            'user_id' => $joana->id, 'autor' => 'Joana', 'autor_area' => 'Comercial', 'origem' => 'Tela',
            'acao' => 'entrou', 'entidade' => 'Acesso', 'registro' => 'Joana', 'alerta' => 'Primeira entrada por este dispositivo',
            'created_at' => now(),
        ]);

        $this->actingAs($this->usuario('Administrador', 'Financeiro'))
            ->postJson("/api/auditoria/{$alerta->id}/conferir")
            ->assertNotFound();

        $this->actingAs($this->usuario('Desenvolvedor', 'Gestão', 'Beatriz'))
            ->postJson("/api/auditoria/{$alerta->id}/conferir")
            ->assertOk()
            ->assertJsonPath('data.alertaConferidoPor', 'Beatriz');

        $this->getJson('/api/auditoria/resumo')->assertJsonPath('alertasAbertos', 0);
    }

    public function test_so_desenvolvedor_e_gestao_cadastram_redes_confiaveis(): void
    {
        $this->actingAs($this->usuario('Administrador', 'Comercial'))
            ->postJson('/api/auditoria/redes', ['nome' => 'Escritório', 'faixa' => '189.10.20.0/24'])
            ->assertForbidden();

        $this->actingAs($this->usuario('Desenvolvedor', 'Projetos'));
        $this->postJson('/api/auditoria/redes', ['nome' => 'Escritório', 'faixa' => '189.10.20.0/33'])
            ->assertJsonValidationErrors(['faixa' => 'Use um IP (189.10.20.30) ou uma faixa no formato 189.10.20.0/24.']);
        $this->postJson('/api/auditoria/redes', ['nome' => 'Escritório', 'faixa' => '189.10.20.0/24'])->assertCreated();

        $this->withServerVariables(['REMOTE_ADDR' => '189.10.20.77'])
            ->getJson('/api/auditoria/redes')
            ->assertOk()
            ->assertJsonPath('meuIp', '189.10.20.77')
            ->assertJsonPath('meuIpConfiavel', true)
            ->assertJsonPath('redes.0.faixa', '189.10.20.0/24');
    }

    public function test_exportacao_respeita_o_setor_neutraliza_formulas_e_fica_registrada(): void
    {
        $this->post('/login', ['email' => '=1+2@healthcare.com.br', 'password' => 'errada']);
        $comercial = $this->usuario('Administrador', 'Comercial', 'Ana');
        $this->actingAs($comercial);
        $this->usuario('Colaborador', 'Comercial', 'Novo no Comercial');
        $this->actingAs($this->usuario('Administrador', 'Financeiro'));
        $this->usuario('Colaborador', 'Financeiro', 'Novo no Financeiro');

        $planilha = $this->actingAs($comercial)->get('/api/auditoria/exportar')->assertOk()->streamedContent();
        $this->assertStringContainsString('Novo no Comercial', $planilha);
        $this->assertStringNotContainsString('Novo no Financeiro', $planilha);
        $this->assertStringNotContainsString('=1+2', $planilha);

        $this->actingAs($this->usuario('Desenvolvedor', 'Gestão'));
        $planilhaCompleta = $this->get('/api/auditoria/exportar')->streamedContent();
        $this->assertStringContainsString(";'=1+2@healthcare.com.br;", $planilhaCompleta);

        $this->assertSame(2, RegistroAuditoria::where('acao', 'exportou')->count());
    }
}
