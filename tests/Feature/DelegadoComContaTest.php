<?php

namespace Tests\Feature;

use App\Filament\Ump\Resources\CongressSubscriptions\Pages\CreateCongressSubscription;
use App\Models\Church;
use App\Models\CongressSubscription;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Escolher da lista quem já tem conta, em vez de digitar.
 *
 * A UMP digitava nome e e-mail de cada jovem, e errar uma letra no e-mail é o
 * erro caro: `Delegate::booted()` casa delegado com conta **pelo e-mail**, o
 * vínculo não fecha, e a pessoa não vê a própria inscrição no portal.
 *
 * Quem não tem conta continua sendo cadastrado na mão — é o caso normal, a UMP
 * manda a delegação antes de os jovens criarem acesso.
 */
class DelegadoComContaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('femopror.uploads.disk'));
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

    private function dados(Event $evento, array $delegados): array
    {
        return [
            'event_id' => $evento->id,
            'receipt_path' => [UploadedFile::fake()->create('pix.pdf', 50, 'application/pdf')],
            'documents' => [
                ['document_type' => 'delegados', 'file_path' => [UploadedFile::fake()->create('lista.pdf', 50, 'application/pdf')]],
            ],
            'delegates' => $delegados,
        ];
    }

    // ------------------------------------------------------- o que a lista traz

    public function test_a_lista_traz_quem_e_da_mesma_ump(): void
    {
        $igreja = Church::factory()->create();
        $presidente = $this->presidente($igreja);
        $membro = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $html = Livewire::actingAs($presidente)
            ->test(CreateCongressSubscription::class)
            ->html();

        // O e-mail entra no rótulo: numa UMP é comum ter dois "João".
        $this->assertStringContainsString('João Membro (joao@exemplo.test)', $html);
        $this->assertStringContainsString('Ana Presidente (ana@exemplo.test)', $html);
        $this->assertSame($igreja->id, $membro->church_id);
    }

    public function test_a_lista_nao_traz_quem_e_de_outra_ump(): void
    {
        /*
         * A igreja sai de `auth()`, não do formulário. Listar por um id vindo
         * da tela deixaria o presidente enxergar os membros de outra UMP — e
         * a lista de quem é de cada igreja não é dele.
         */
        $igreja = Church::factory()->create();
        $outra = Church::factory()->create();
        User::factory()->create(['name' => 'Alheio da Silva', 'email' => 'alheio@outra.test', 'church_id' => $outra->id]);

        $html = Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->html();

        $this->assertStringNotContainsString('Alheio da Silva', $html);
        $this->assertStringNotContainsString('alheio@outra.test', $html);
    }

    public function test_a_lista_nao_traz_quem_nao_escolheu_igreja(): void
    {
        // `users.church_id` nulo é quem ainda não completou o perfil; não é
        // membro de UMP nenhuma, e apareceria em todas se o filtro falhasse.
        $igreja = Church::factory()->create();
        User::factory()->create(['name' => 'Sem Igreja', 'email' => 'sem@exemplo.test', 'church_id' => null]);

        $html = Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->html();

        $this->assertStringNotContainsString('Sem Igreja', $html);
    }

    // --------------------------------------------------- escolher preenche

    public function test_escolher_da_lista_preenche_nome_e_email(): void
    {
        $igreja = Church::factory()->create();
        $presidente = $this->presidente($igreja);
        $membro = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        Livewire::actingAs($presidente)
            ->test(CreateCongressSubscription::class)
            ->set('data.delegates.0.conta_do_portal', $membro->id)
            ->assertSet('data.delegates.0.name', 'João Membro')
            ->assertSet('data.delegates.0.email', 'joao@exemplo.test');
    }

    public function test_escolher_alguem_de_outra_ump_nao_preenche_nada(): void
    {
        /*
         * O id viaja no estado do Livewire e é adulterável, como `status` e
         * `church_id` já foram nesta mesma tela. A reconferência é no servidor:
         * o membro é buscado **dentro** da igreja de quem está logado.
         */
        $igreja = Church::factory()->create();
        $outra = Church::factory()->create();
        $alheio = User::factory()->create(['name' => 'Alheio da Silva', 'email' => 'alheio@outra.test', 'church_id' => $outra->id]);

        Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->set('data.delegates.0.conta_do_portal', $alheio->id)
            // A linha do presidente continua como estava.
            ->assertSet('data.delegates.0.name', 'Ana Presidente')
            ->assertSet('data.delegates.0.email', 'ana@exemplo.test');
    }

    // ------------------------------------------------ o que vai para o banco

    public function test_escolher_da_lista_e_enviar_grava_o_delegado_vinculado(): void
    {
        // O caminho inteiro: escolhe da lista, os campos preenchem, envia — e
        // o delegado nasce amarrado àquela conta.
        $igreja = Church::factory()->create();
        $presidente = $this->presidente($igreja);
        $membro = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);
        $evento = Event::factory()->congress()->create();

        Livewire::actingAs($presidente)
            ->test(CreateCongressSubscription::class)
            ->fillForm($this->dados($evento, [
                ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ['name' => '', 'email' => '', 'type' => 'delegado'],
            ]))
            // A segunda linha é preenchida pelo atalho, não digitada.
            ->set('data.delegates.1.conta_do_portal', $membro->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $inscricao = CongressSubscription::sole();

        $joao = $inscricao->delegates()->where('email', 'joao@exemplo.test')->sole();
        $this->assertSame('João Membro', $joao->name);
        $this->assertSame($membro->id, $joao->user_id);

        $ana = $inscricao->delegates()->where('email', 'ana@exemplo.test')->sole();
        $this->assertSame($presidente->id, $ana->user_id);
    }

    public function test_o_vinculo_segue_o_email_e_nao_a_escolha_da_lista(): void
    {
        /*
         * O atalho **só preenche**. Quem define `user_id` continua sendo o
         * e-mail gravado, em `Delegate::booted()` — e `user_id` é o que dá
         * acesso à inscrição no portal.
         *
         * A prova: escolher a Maria na lista e depois corrigir o e-mail para o
         * do João tem que amarrar o **João**. Se um dia alguém ligar o select
         * direto no `user_id`, este teste quebra — que é o ponto.
         *
         * (Um `assertArrayNotHasKey('conta_do_portal', ...)` não serviria:
         * passa com ou sem `dehydrated(false)`, porque o campo não está no
         * `$fillable` de `Delegate` e o Eloquent já o descarta em silêncio.
         * Verificado por mutação.)
         */
        $igreja = Church::factory()->create();
        $presidente = $this->presidente($igreja);
        $maria = User::factory()->create(['name' => 'Maria Membro', 'email' => 'maria@exemplo.test', 'church_id' => $igreja->id]);
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);
        $evento = Event::factory()->congress()->create();

        Livewire::actingAs($presidente)
            ->test(CreateCongressSubscription::class)
            ->fillForm($this->dados($evento, [
                ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ['name' => '', 'email' => '', 'type' => 'delegado'],
            ]))
            ->set('data.delegates.1.conta_do_portal', $maria->id)
            ->assertSet('data.delegates.1.email', 'maria@exemplo.test')
            // A UMP se corrige: era o João.
            ->set('data.delegates.1.name', 'João Membro')
            ->set('data.delegates.1.email', 'joao@exemplo.test')
            ->call('create')
            ->assertHasNoFormErrors();

        $delegado = CongressSubscription::sole()->delegates()->where('email', 'joao@exemplo.test')->sole();

        $this->assertSame($joao->id, $delegado->user_id);
        $this->assertDatabaseMissing('delegates', ['user_id' => $maria->id]);
    }

    public function test_quem_nao_tem_conta_continua_sendo_digitado(): void
    {
        // É o caso normal: a UMP manda a delegação antes de os jovens criarem
        // acesso. O e-mail funciona como vale até a conta nascer.
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();

        Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm($this->dados($evento, [
                ['name' => 'Sara Nova', 'email' => 'sara@exemplo.test', 'type' => 'delegado'],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $delegado = CongressSubscription::sole()->delegates()->sole();

        $this->assertSame('Sara Nova', $delegado->name);
        $this->assertNull($delegado->user_id);

        // E o vale é compensado quando a conta aparece.
        $sara = User::factory()->create(['name' => 'Sara Nova', 'email' => 'sara@exemplo.test']);

        $this->assertSame($sara->id, $delegado->fresh()->user_id);
    }

    public function test_admin_sem_igreja_nao_ve_o_atalho(): void
    {
        // O admin da federação alcança este painel e não tem igreja: a lista
        // sairia vazia, e select vazio só atrapalha.
        $html = Livewire::actingAs(User::factory()->create(['is_admin' => true, 'church_id' => null]))
            ->test(CreateCongressSubscription::class)
            ->html();

        $this->assertStringNotContainsString('Membro cadastrado no site', $html);
    }
}
