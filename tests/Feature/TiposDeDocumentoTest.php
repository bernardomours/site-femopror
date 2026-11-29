<?php

namespace Tests\Feature;

use App\Filament\Resources\CongressDocumentTypes\Pages\CreateCongressDocumentType;
use App\Filament\Resources\CongressDocumentTypes\Pages\EditCongressDocumentType;
use App\Filament\Resources\CongressDocumentTypes\Pages\ListCongressDocumentTypes;
use App\Filament\Ump\Resources\CongressSubscriptions\Pages\CreateCongressSubscription;
use Filament\Actions\Testing\TestAction;
use App\Models\Church;
use App\Models\CongressDocument;
use App\Models\CongressDocumentType;
use App\Models\CongressSubscription;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Os tipos de documento viraram tabela, editável pela diretoria.
 *
 * Eram um array em `CongressDocument::tipos()`: acrescentar um relatório
 * exigia deploy. Mesma história dos modelos de formulário, que eram uma classe
 * PHP pelo mesmo motivo.
 */
class TiposDeDocumentoTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    // --------------------------------------------------- o que a migration deixou

    public function test_a_tabela_nasce_com_os_tipos_que_ja_existiam(): void
    {
        /*
         * As chaves precisam ser as mesmas de antes: é a chave que está em
         * `congress_documents.document_type`, e qualquer divergência deixaria
         * os documentos já enviados sem rótulo.
         */
        foreach (['delegados', 'ata', 'presidente', 'tesouraria', 'financeiro', 'estatistico'] as $chave) {
            $this->assertDatabaseHas('congress_document_types', ['key' => $chave, 'is_active' => true]);
        }
    }

    public function test_o_cadastro_da_nova_diretoria_entrou(): void
    {
        $this->assertSame('Cadastro da Nova Diretoria', CongressDocument::tipoLabel('cadastro_nova_diretoria'));
        $this->assertContains('Cadastro da Nova Diretoria', CongressDocument::tipos());
    }

    // ------------------------------------------------- a lista vem da tabela

    public function test_tipo_novo_aparece_para_a_ump_sem_deploy(): void
    {
        // O ponto da mudança inteira: a diretoria cadastra e a UMP já vê.
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();

        CongressDocumentType::create([
            'key' => 'plano_de_trabalho',
            'label' => 'Plano de Trabalho',
            'sort_order' => 80,
            'is_active' => true,
        ]);

        $presidente = User::factory()->create([
            'church_id' => $igreja->id,
            'is_church_president' => true,
        ]);

        Storage::fake(config('femopror.uploads.disk'));

        $html = Livewire::actingAs($presidente)
            ->test(CreateCongressSubscription::class)
            ->fillForm([
                'event_id' => $evento->id,
                'documents' => [['document_type' => null, 'file_path' => []]],
            ])
            ->html();

        $this->assertStringContainsString('Plano de Trabalho', $html);
    }

    public function test_tipo_desativado_some_da_lista_mas_mantem_o_rotulo(): void
    {
        /*
         * Desativar é o caminho para tirar da lista sem perder o passado: o
         * documento enviado antes continua no banco e aparece na tela da
         * secretaria, que precisa do nome.
         */
        CongressDocumentType::where('key', 'ata')->update(['is_active' => false]);
        CongressDocument::esquecerTipos();

        $this->assertArrayNotHasKey('ata', CongressDocument::tipos());
        $this->assertSame('Relatório de Atas', CongressDocument::tipoLabel('ata'));
    }

    public function test_a_lista_respeita_a_ordem_cadastrada(): void
    {
        CongressDocumentType::create(['key' => 'primeiro', 'label' => 'Vem antes de tudo', 'sort_order' => 1]);
        CongressDocument::esquecerTipos();

        $this->assertSame('primeiro', array_key_first(CongressDocument::tipos()));
    }

    public function test_chave_apagada_nao_derruba_a_tela(): void
    {
        // `match` sem `default` estouraria no primeiro documento órfão, e quem
        // levaria o erro é a secretaria.
        CongressDocumentType::where('key', 'ata')->delete();
        CongressDocument::esquecerTipos();

        $this->assertSame('ata', CongressDocument::tipoLabel('ata'));
    }

    public function test_a_lista_e_relida_quando_a_diretoria_muda(): void
    {
        /*
         * A lista é memorizada por requisição para não virar N+1 no painel.
         * Se a memória não caísse ao salvar, a diretoria cadastraria um tipo e
         * ele só apareceria na requisição seguinte.
         */
        $antes = count(CongressDocument::tipos());

        CongressDocumentType::create(['key' => 'novo', 'label' => 'Novo documento', 'sort_order' => 99]);

        $this->assertCount($antes + 1, CongressDocument::tipos());
    }

    // ------------------------------------------------------ o painel

    public function test_a_diretoria_cadastra_um_tipo_pelo_painel(): void
    {
        Livewire::actingAs($this->admin())
            ->test(CreateCongressDocumentType::class)
            ->fillForm(['label' => 'Cadastro da Nova Diretoria 2027', 'sort_order' => 90, 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('congress_document_types', [
            'label' => 'Cadastro da Nova Diretoria 2027',
            // A chave é gerada do nome, no servidor.
            'key' => 'cadastro_da_nova_diretoria_2027',
        ]);
    }

    public function test_a_chave_nao_e_campo_do_formulario_de_criacao(): void
    {
        /*
         * Digitada, ela poderia repetir uma existente, e os dois tipos
         * passariam a dividir os mesmos documentos. A trava testável é a
         * ausência do campo: `->set('data.key', ...)` não simula adulteração,
         * porque `getState()` devolve só o que está no schema.
         */
        Livewire::actingAs($this->admin())
            ->test(CreateCongressDocumentType::class)
            ->assertFormFieldDoesNotExist('key');
    }

    public function test_dois_tipos_com_o_mesmo_nome_nao_dividem_a_chave(): void
    {
        foreach ([1, 2] as $_) {
            Livewire::actingAs($this->admin())
                ->test(CreateCongressDocumentType::class)
                ->fillForm(['label' => 'Relatório Extra', 'sort_order' => 90, 'is_active' => true])
                ->call('create')
                ->assertHasNoFormErrors();
        }

        $chaves = CongressDocumentType::where('label', 'Relatório Extra')->pluck('key');

        $this->assertCount(2, $chaves);
        $this->assertCount(2, $chaves->unique(), 'os dois tipos ficaram com a mesma chave');
    }

    public function test_a_chave_nao_muda_na_edicao(): void
    {
        // Renomear a chave órfã todos os documentos já enviados com ela.
        $tipo = CongressDocumentType::where('key', 'tesouraria')->sole();

        Livewire::actingAs($this->admin())
            ->test(EditCongressDocumentType::class, ['record' => $tipo->id])
            ->fillForm(['label' => 'Relatório da Tesouraria Local'])
            ->call('save')
            ->assertHasNoFormErrors();

        $tipo->refresh();

        $this->assertSame('tesouraria', $tipo->key);
        $this->assertSame('Relatório da Tesouraria Local', $tipo->label);
    }

    public function test_tipo_com_documento_enviado_nao_e_apagado(): void
    {
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();

        $inscricao = CongressSubscription::create([
            'church_id' => $igreja->id,
            'event_id' => $evento->id,
            'status' => 'pendente',
            'receipt_path' => 'congress-receipts/pix.pdf',
        ]);
        $inscricao->documents()->create(['document_type' => 'tesouraria', 'file_path' => 'congress-documents/t.pdf']);

        $tipo = CongressDocumentType::where('key', 'tesouraria')->sole();

        $this->assertTrue($tipo->emUso());
        $this->assertSame(1, $tipo->documentosEnviados());

        // A trava de verdade é na ação da listagem: apagar deixaria aqueles
        // documentos sem rótulo na tela da secretaria.
        Livewire::actingAs($this->admin())
            ->test(ListCongressDocumentTypes::class)
            ->callAction(TestAction::make('delete')->table($tipo));

        $this->assertDatabaseHas('congress_document_types', ['id' => $tipo->id]);
    }

    public function test_tipo_sem_documento_e_apagado_normalmente(): void
    {
        // A trava é sobre perder rótulo, não sobre proibir faxina: tipo que
        // ninguém usou sai sem cerimônia.
        $tipo = CongressDocumentType::create([
            'key' => 'engano', 'label' => 'Cadastrado por engano', 'sort_order' => 99,
        ]);

        Livewire::actingAs($this->admin())
            ->test(ListCongressDocumentTypes::class)
            ->callAction(TestAction::make('delete')->table($tipo));

        $this->assertDatabaseMissing('congress_document_types', ['id' => $tipo->id]);
    }

    public function test_as_telas_do_painel_abrem(): void
    {
        // Regressão: um método que não existe no Filament 5 já derrubou uma
        // tela com a suíte inteira verde, porque nenhum teste renderizava
        // formulário de painel.
        $admin = $this->admin();
        $tipo = CongressDocumentType::first();

        Livewire::actingAs($admin)->test(ListCongressDocumentTypes::class)->assertSuccessful();
        Livewire::actingAs($admin)->test(CreateCongressDocumentType::class)->assertSuccessful();
        Livewire::actingAs($admin)->test(EditCongressDocumentType::class, ['record' => $tipo->id])->assertSuccessful();
    }

    public function test_usuario_comum_nao_acessa_a_tela(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/area-da-diretoria/congress-document-types')
            ->assertForbidden();
    }
}
