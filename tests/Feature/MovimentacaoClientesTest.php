<?php

namespace Tests\Feature;

use App\Models\Distrato;
use App\Models\Empresa;
use App\Models\EmpresaFinanceiro;
use App\Models\User;
use Database\Seeders\UsuarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MovimentacaoClientesTest extends TestCase
{
    use RefreshDatabase;

    private User $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UsuarioSeeder::class);
        $this->travelTo('2026-11-15 12:00:00');
        $this->usuario = User::query()->where('perfil', 'Colaborador')->firstOrFail();
    }

    public function test_painel_do_mes_separa_entradas_onboarding_e_saidas(): void
    {
        $this->financeiro($this->empresa('nova', 'Ativo'), '2026-11-03');
        $this->financeiro($this->empresa('antiga', 'Ativo'), '2026-10-10');
        $this->financeiro($this->empresa('sem-contrato', 'Ativo'), today()->toDateString(), total: 0);
        $this->empresa('abrindo', 'Em abertura');
        $this->empresa('saindo', 'Em desligamento');
        $registrada = $this->empresa('saindo-registrada', 'Em desligamento');
        $inativa = $this->empresa('inativa', 'Inativo');

        $this->distrato($registrada, '2026-11-05', 'Preço / honorários', aprendizado: 'Rever reajuste anual.');
        $this->distrato($inativa, '2026-10-20', 'Preço / honorários');
        $this->distrato($this->empresa('excluida', 'Excluída'), '2025-06-01', 'Outro');

        $this->actingAs($this->usuario)
            ->getJson('/api/movimentacao/2026-11')
            ->assertOk()
            ->assertJsonPath('rotulo', 'Novembro 2026')
            ->assertJsonPath('indicadores.novos.atual', 1)
            ->assertJsonPath('indicadores.novos.anterior', 1)
            ->assertJsonPath('indicadores.distratos.atual', 1)
            ->assertJsonPath('indicadores.distratos.anterior', 1)
            ->assertJsonPath('indicadores.emAbertura', 1)
            ->assertJsonPath('indicadores.emDesligamento', 2)
            ->assertJsonPath('novos.0.empresaId', 'nova')
            ->assertJsonPath('novos.0.desde', '2026-11-03')
            ->assertJsonCount(1, 'novos')
            ->assertJsonPath('emAbertura.0.empresaId', 'abrindo')
            ->assertJsonPath('semRegistro.0.empresaId', 'saindo')
            ->assertJsonCount(1, 'semRegistro')
            ->assertJsonPath('distratosDoMes.0.empresaId', 'saindo-registrada')
            ->assertJsonPath('distratosDoMes.0.aprendizado', 'Rever reajuste anual.')
            ->assertJsonCount(2, 'distratosDoAno')
            ->assertJsonPath('porMotivo', [['motivo' => 'Preço / honorários', 'total' => 2]]);
    }

    public function test_registra_distrato_com_quem_registrou(): void
    {
        $this->empresa('saindo', 'Em desligamento');

        $this->actingAs($this->usuario)
            ->postJson('/api/distratos', [
                'empresaId' => 'saindo',
                'dataDistrato' => '2026-11-10',
                'motivo' => 'Troca de contador',
                'detalhe' => 'Foi para um escritório mais barato.',
                'aprendizado' => '',
            ])
            ->assertCreated()
            ->assertJsonPath('data.empresa', 'Saindo')
            ->assertJsonPath('data.registradoPor', $this->usuario->name)
            ->assertJsonPath('data.aprendizado', null);

        $this->assertSame($this->usuario->id, Distrato::query()->sole()->registrado_por);
    }

    public function test_recusa_segundo_distrato_data_futura_e_motivo_fora_da_lista(): void
    {
        $empresa = $this->empresa('saindo', 'Em desligamento');
        $this->distrato($empresa, '2026-11-01', 'Outro');

        $this->actingAs($this->usuario)
            ->postJson('/api/distratos', [
                'empresaId' => 'saindo',
                'dataDistrato' => '2026-12-01',
                'motivo' => 'Porque sim',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['empresaId', 'dataDistrato', 'motivo']);
    }

    public function test_edita_e_exclui_distrato(): void
    {
        $distrato = $this->distrato($this->empresa('saindo', 'Inativo'), '2026-11-01', 'Outro');

        $this->actingAs($this->usuario)
            ->putJson("/api/distratos/{$distrato->id}", [
                'empresaId' => 'saindo',
                'dataDistrato' => '2026-11-02',
                'motivo' => 'Inadimplência',
                'aprendizado' => 'Cobrar antes de acumular.',
            ])
            ->assertOk()
            ->assertJsonPath('data.motivo', 'Inadimplência')
            ->assertJsonPath('data.dataDistrato', '2026-11-02');

        $this->deleteJson("/api/distratos/{$distrato->id}")->assertNoContent();
        $this->assertDatabaseCount('distratos', 0);
    }

    public function test_lista_de_empresas_traz_quem_esta_saindo_primeiro(): void
    {
        $this->empresa('ativa', 'Ativo');
        $this->distrato($this->empresa('inativa', 'Inativo'), '2026-11-01', 'Outro');

        $this->actingAs($this->usuario)
            ->getJson('/api/movimentacao/empresas')
            ->assertOk()
            ->assertJsonPath('0.empresaId', 'inativa')
            ->assertJsonPath('0.temDistrato', true)
            ->assertJsonPath('1.empresaId', 'ativa')
            ->assertJsonPath('1.temDistrato', false);
    }

    public function test_exige_sessao(): void
    {
        $this->getJson('/api/movimentacao/2026-11')->assertUnauthorized();
        $this->postJson('/api/distratos', [])->assertUnauthorized();
    }

    private function empresa(string $id, string $status): Empresa
    {
        return Empresa::query()->create([
            'id' => $id,
            'nome' => ucfirst($id),
            'setor' => 'Saúde',
            'status' => $status,
            'status_tag' => 'gray',
        ]);
    }

    private function financeiro(Empresa $empresa, string $desde, int $total = 500): void
    {
        EmpresaFinanceiro::query()->create([
            'empresa_id' => $empresa->id,
            'regime' => 'Simples Nacional',
            'desde' => $desde,
            'primeiro' => 500,
            'atual' => 500,
            'total' => $total,
            'saldo' => 0,
            'receber' => 0,
            'despesas' => 0,
            'margem' => 100,
        ]);
    }

    private function distrato(Empresa $empresa, string $data, string $motivo, ?string $aprendizado = null): Distrato
    {
        return Distrato::query()->create([
            'empresa_id' => $empresa->id,
            'data' => $data,
            'motivo' => $motivo,
            'aprendizado' => $aprendizado,
        ]);
    }
}
