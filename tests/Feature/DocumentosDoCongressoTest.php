<?php

namespace Tests\Feature;

use App\Filament\Resources\CongressSubscriptions\Pages\EditCongressSubscription as EditDaFederacao;
use App\Filament\Ump\Resources\CongressSubscriptions\Pages\CreateCongressSubscription;
use App\Models\Church;
use App\Models\CongressDocument;
use App\Models\CongressSubscription;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Os relatórios que a UMP envia com a inscrição do congresso.
 *
 * A lista de tipos vivia escrita no Select do `/ump`, e o painel da federação
 * imprimia a chave crua em caixa alta. Duas listas: acrescentar um tipo e
 * esquecer o outro lado não quebra nada — só mostra errado, para a secretaria.
 */
class DocumentosDoCongressoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('femopror.uploads.disk'));
    }

    private function congresso(): Event
    {
        return Event::factory()->congress()->create(['title' => 'Congresso 2026']);
    }

    private function presidente(Church $igreja): User
    {
        return User::factory()->create([
            'name' => 'Ana Presidente',
            'email' => 'ana@exemplo.test',
            'church_id' => $igreja->id,
            'is_church_president' => true,
        ]);
    }

    private function pdf(string $nome): UploadedFile
    {
        return UploadedFile::fake()->create($nome, 50, 'application/pdf');
    }

    // ------------------------------------------------------- a lista de tipos

    public function test_relatorio_financeiro_e_estatistico_estao_na_lista(): void
    {
        $tipos = CongressDocument::tipos();

        $this->assertArrayHasKey('financeiro', $tipos);
        $this->assertArrayHasKey('estatistico', $tipos);
        $this->assertSame('Relatório Financeiro', $tipos['financeiro']);
        $this->assertSame('Relatório Estatístico', $tipos['estatistico']);
    }

    public function test_os_tipos_que_ja_existiam_continuam(): void
    {
        // Acrescentar não pode tirar: documento gravado com um tipo antigo
        // perderia o rótulo e voltaria a aparecer como chave crua.
        foreach (['delegados', 'ata', 'presidente', 'tesouraria'] as $tipo) {
            $this->assertArrayHasKey($tipo, CongressDocument::tipos());
        }
    }

    public function test_tipo_fora_da_lista_nao_derruba_a_tela(): void
    {
        /*
         * `match` sem `default` estoura com UnhandledMatchError no primeiro
         * valor fora da lista, e quem levaria o erro é a secretaria abrindo
         * uma inscrição que ela não cadastrou.
         */
        $this->assertSame('tipo_antigo', CongressDocument::tipoLabel('tipo_antigo'));
        $this->assertSame('-', CongressDocument::tipoLabel(null));
    }

    // ------------------------------------------------- envio pelo painel /ump

    public function test_presidente_envia_relatorio_financeiro_e_estatistico(): void
    {
        $igreja = Church::factory()->create();
        $presidente = $this->presidente($igreja);
        $evento = $this->congresso();

        Livewire::actingAs($presidente)
            ->test(CreateCongressSubscription::class)
            ->fillForm([
                'event_id' => $evento->id,
                'receipt_path' => [$this->pdf('pix.pdf')],
                'documents' => [
                    ['document_type' => 'financeiro', 'file_path' => [$this->pdf('financeiro.pdf')]],
                    ['document_type' => 'estatistico', 'file_path' => [$this->pdf('estatistico.pdf')]],
                ],
                'delegates' => [
                    ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $inscricao = CongressSubscription::where('church_id', $igreja->id)->sole();

        $this->assertEqualsCanonicalizing(
            ['financeiro', 'estatistico'],
            $inscricao->documents->pluck('document_type')->all(),
        );
    }

    public function test_os_dois_tipos_novos_aparecem_na_tela_do_presidente(): void
    {
        /*
         * A opção tem que estar no formulário, não só no array: foi o Select
         * que ficou para trás da lista quando ela existia em dois lugares.
         *
         * A linha é acrescentada antes porque o repeater de documentos abre
         * **vazio** — `defaultItems()` é ignorado em repeater com
         * `relationship()`, e no Create não há relação de onde hidratar. Sem a
         * linha não existe Select nenhum no HTML, e o teste passaria achando
         * que conferiu alguma coisa.
         */
        $igreja = Church::factory()->create();
        $evento = $this->congresso();

        $html = Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm([
                'event_id' => $evento->id,
                'documents' => [['document_type' => 'financeiro', 'file_path' => []]],
            ])
            ->html();

        $this->assertStringContainsString('Relatório Financeiro', $html);
        $this->assertStringContainsString('Relatório Estatístico', $html);
        // Os antigos seguem na mesma lista.
        $this->assertStringContainsString('Credencial dos Delegados', $html);
    }

    public function test_tipo_forjado_e_recusado(): void
    {
        /*
         * O Select some do HTML, mas o valor viaja pelo estado do Livewire
         * como qualquer outro — é o mesmo caminho pelo qual `status` e
         * `church_id` já foram forjados nesta mesma tela.
         */
        $igreja = Church::factory()->create();
        $evento = $this->congresso();

        Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm([
                'event_id' => $evento->id,
                'receipt_path' => [$this->pdf('pix.pdf')],
                'documents' => [
                    ['document_type' => 'qualquer_coisa', 'file_path' => [$this->pdf('x.pdf')]],
                ],
                'delegates' => [
                    ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ],
            ])
            ->call('create')
            ->assertHasFormErrors();

        $this->assertSame(0, CongressSubscription::count());
    }

    // ------------------------------------------- leitura no painel da federação

    public function test_a_secretaria_le_o_nome_do_relatorio_e_nao_a_chave(): void
    {
        $igreja = Church::factory()->create();
        $evento = $this->congresso();

        $inscricao = CongressSubscription::create([
            'church_id' => $igreja->id,
            'event_id' => $evento->id,
            'status' => 'pendente',
            'receipt_path' => 'congress-receipts/pix.pdf',
        ]);
        $inscricao->documents()->createMany([
            ['document_type' => 'financeiro', 'file_path' => 'congress-documents/f.pdf'],
            ['document_type' => 'estatistico', 'file_path' => 'congress-documents/e.pdf'],
        ]);

        /*
         * A conferência é no estado do formulário, não no HTML: input com
         * `wire:model` não traz `value` no primeiro paint — o valor viaja no
         * snapshot e o Livewire aplica no init. Procurar no HTML daria
         * "não achou" com a tela certa.
         */
        $tipos = collect(
            Livewire::actingAs(User::factory()->create(['is_admin' => true]))
                ->test(EditDaFederacao::class, ['record' => $inscricao->id])
                ->get('data')['documents'] ?? []
        )->pluck('document_type')->all();

        $this->assertEqualsCanonicalizing(
            ['Relatório Financeiro', 'Relatório Estatístico'],
            array_values($tipos),
        );
        // Era `strtoupper()` da chave: a secretaria lia ESTATISTICO, sem acento.
        $this->assertNotContains('ESTATISTICO', $tipos);
    }
}
