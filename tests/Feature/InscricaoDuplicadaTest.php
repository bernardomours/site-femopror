<?php

namespace Tests\Feature;

use App\Filament\Ump\Resources\CongressSubscriptions\Pages\CreateCongressSubscription;
use App\Filament\Ump\Resources\CongressSubscriptions\Pages\EditCongressSubscription;
use App\Models\Church;
use App\Models\CongressSubscription;
use App\Models\Delegate;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A mesma pessoa inscrita pelos dois caminhos do congresso.
 *
 * A delegação sai pelo `/ump` e a inscrição individual pela página do evento —
 * e nada impedia os dois ao mesmo tempo. A pessoa contava duas vezes no painel
 * (`CongressStatsWidget` soma delegados + visitantes da UMP + inscritos pelo
 * site) e **pagava duas vezes**: a UMP paga o lote com ela dentro, e ela já
 * tinha mandado o PIX da inscrição individual.
 */
class InscricaoDuplicadaTest extends TestCase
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

    private function inscricaoIndividual(Event $evento, User $pessoa): Registration
    {
        return Registration::create([
            'event_id' => $evento->id,
            'user_id' => $pessoa->id,
            'name' => $pessoa->name,
            'email' => $pessoa->email,
            'phone' => '84999990000',
            'church_id' => $pessoa->church_id,
            'amount_paid' => 100,
            'payment_status' => 'pending',
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $delegados */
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

    // =================================================== lado /ump

    public function test_a_lista_marca_quem_ja_se_inscreveu_pelo_site(): void
    {
        // Melhor ver antes de preencher o resto do que levar erro no envio.
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);
        $maria = User::factory()->create(['name' => 'Maria Membro', 'email' => 'maria@exemplo.test', 'church_id' => $igreja->id]);

        $this->inscricaoIndividual($evento, $joao);

        $html = Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm(['event_id' => $evento->id])
            ->html();

        $this->assertStringContainsString('João Membro (joao@exemplo.test) (já inscrito pelo site)', $html);
        $this->assertStringContainsString('Maria Membro ('.$maria->email.')', $html);
        $this->assertStringNotContainsString('Maria Membro ('.$maria->email.') (já inscrito', $html);
    }

    public function test_a_marcacao_e_por_congresso_e_nao_por_pessoa(): void
    {
        // Inscrição numa Copa não diz nada sobre o congresso: marcar aí seria
        // barrar gente por um evento que não tem relação nenhuma.
        $igreja = Church::factory()->create();
        $congresso = Event::factory()->congress()->create();
        $outroEvento = Event::factory()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $this->inscricaoIndividual($outroEvento, $joao);

        $html = Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm(['event_id' => $congresso->id])
            ->html();

        $this->assertStringNotContainsString('(já inscrito pelo site)', $html);
    }

    public function test_enviar_delegacao_com_quem_ja_se_inscreveu_e_recusado(): void
    {
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $this->inscricaoIndividual($evento, $joao);

        Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm($this->dados($evento, [
                ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'type' => 'delegado'],
            ]))
            ->call('create')
            ->assertHasFormErrors();

        // Nada é gravado: a inscrição inteira para, não só a linha do João.
        $this->assertSame(0, CongressSubscription::count());
        $this->assertSame(0, Delegate::count());
    }

    public function test_o_erro_aparece_na_linha_da_pessoa(): void
    {
        /*
         * A regra fica no campo de e-mail **daquela linha**, não no repeater
         * inteiro: erro de repeater não tem onde ser desenhado, e o save era
         * recusado sem nada aparecer na tela — recusa silenciosa é o pior
         * resultado possível. Com a regra na linha, a mensagem cai ao lado da
         * pessoa certa, e o presidente não precisa conferir trinta nomes.
         */
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $this->inscricaoIndividual($evento, $joao);

        $componente = Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm($this->dados($evento, [
                ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'type' => 'delegado'],
            ]))
            ->call('create');

        $comErro = collect($componente->errors()->messages())
            ->filter(fn ($msgs, $campo) => str_starts_with($campo, 'data.delegates.') && str_ends_with($campo, '.email'));

        $this->assertCount(1, $comErro, 'o erro tem que marcar uma linha só — a do duplicado');
        $this->assertStringContainsString('já realizou sua inscrição', $comErro->flatten()->first());
    }

    public function test_delegacao_sem_duplicidade_passa_normalmente(): void
    {
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();

        Livewire::actingAs($this->presidente($igreja))
            ->test(CreateCongressSubscription::class)
            ->fillForm($this->dados($evento, [
                ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ['name' => 'Sara Nova', 'email' => 'sara@exemplo.test', 'type' => 'delegado'],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(2, CongressSubscription::sole()->delegates()->count());
    }

    public function test_a_trava_tambem_vale_na_edicao(): void
    {
        /*
         * O caso mais provável de todos: a UMP envia a lista, e **depois** o
         * jovem se inscreve sozinho. Na próxima vez que a UMP abrir a
         * inscrição para acrescentar alguém, a duplicidade entraria sem aviso.
         */
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();
        $presidente = $this->presidente($igreja);
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $inscricao = CongressSubscription::create([
            'church_id' => $igreja->id,
            'event_id' => $evento->id,
            'status' => 'pendente',
            'receipt_path' => 'congress-receipts/pix.pdf',
        ]);
        $inscricao->delegates()->create(['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado']);

        $this->inscricaoIndividual($evento, $joao);

        $componente = Livewire::actingAs($presidente)
            ->test(EditCongressSubscription::class, ['record' => $inscricao->id])
            ->fillForm($this->dados($evento, [
                ['name' => 'Ana Presidente', 'email' => 'ana@exemplo.test', 'type' => 'delegado'],
                ['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'type' => 'delegado'],
            ]))
            ->call('save')
            ->assertHasFormErrors();

        /*
         * O erro é o da duplicidade, e não qualquer outro. Uma primeira versão
         * deste teste passava com a trava desligada: o save falhava por falta
         * de comprovante no `fillForm`, e `assertHasFormErrors()` sem argumento
         * aceita qualquer erro.
         */
        $erros = collect($componente->errors()->all())->implode(' | ');
        $this->assertStringContainsString('já realizou sua inscrição', $erros);

        $this->assertSame(1, $inscricao->fresh()->delegates()->count());
    }

    // =================================================== lado do site

    private function delegar(Event $evento, Church $igreja, array $delegado): Delegate
    {
        $inscricao = CongressSubscription::firstOrCreate([
            'church_id' => $igreja->id,
            'event_id' => $evento->id,
        ], ['status' => 'pendente', 'receipt_path' => 'congress-receipts/pix.pdf']);

        return $inscricao->delegates()->create($delegado + ['type' => 'delegado']);
    }

    public function test_quem_esta_na_delegacao_ve_o_aviso_no_lugar_do_formulario(): void
    {
        $igreja = Church::factory()->create(['name' => 'IP do Planalto']);
        $evento = Event::factory()->congress()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $this->delegar($evento, $igreja, ['name' => 'João Membro', 'email' => 'joao@exemplo.test']);

        Livewire::actingAs($joao)
            ->test('event-show', ['id' => $evento->id])
            ->assertSee('Sua UMP já realizou sua inscrição')
            ->assertSee('IP do Planalto')
            // O formulário não aparece: a vaga já existe.
            ->assertDontSee('Finalizar inscrição');
    }

    public function test_quem_esta_na_delegacao_nao_consegue_se_inscrever_nem_forcando(): void
    {
        /*
         * Método de componente Livewire é endereçável por /livewire/update
         * mesmo sem botão em tela — esconder o formulário não é a trava.
         */
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $this->delegar($evento, $igreja, ['name' => 'João Membro', 'email' => 'joao@exemplo.test']);

        Livewire::actingAs($joao)
            ->test('event-show', ['id' => $evento->id])
            ->set('name', 'João Membro')
            ->set('email', 'joao@exemplo.test')
            ->set('phone', '(84) 99999-0000')
            ->call('salvarDados')
            ->assertHasErrors('name');

        $this->assertSame(0, Registration::count());
    }

    public function test_o_aviso_casa_por_email_quando_o_delegado_ainda_nao_tinha_conta(): void
    {
        /*
         * A UMP cadastra a delegação **antes** de o jovem criar o acesso, então
         * o delegado nasce sem `user_id`. Casar só por conta deixaria passar
         * justamente o caso mais comum.
         */
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();

        $delegado = $this->delegar($evento, $igreja, ['name' => 'Sara Nova', 'email' => 'sara@exemplo.test']);
        $this->assertNull($delegado->user_id);

        // A conta nasce depois. (`Delegate::linkToNewUser` amarra na criação,
        // então o casamento por e-mail é o que vale antes disso.)
        $sara = User::factory()->create(['name' => 'Sara Nova', 'email' => 'sara@exemplo.test', 'church_id' => $igreja->id]);

        Livewire::actingAs($sara)
            ->test('event-show', ['id' => $evento->id])
            ->assertSee('Sua UMP já realizou sua inscrição');
    }

    public function test_quem_nao_esta_em_delegacao_se_inscreve_normalmente(): void
    {
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();
        $outro = User::factory()->create(['name' => 'Fora da Lista', 'email' => 'fora@exemplo.test', 'church_id' => $igreja->id]);

        $this->delegar($evento, $igreja, ['name' => 'João Membro', 'email' => 'joao@exemplo.test']);

        Livewire::actingAs($outro)
            ->test('event-show', ['id' => $evento->id])
            ->assertDontSee('Sua UMP já realizou sua inscrição')
            ->set('name', 'Fora da Lista')
            ->set('email', 'fora@exemplo.test')
            ->set('phone', '(84) 99999-0000')
            ->call('salvarDados')
            ->assertHasNoErrors();

        $this->assertSame(1, Registration::where('user_id', $outro->id)->count());
    }

    public function test_quem_ja_tinha_inscricao_individual_continua_vendo_a_dela(): void
    {
        /*
         * Duplicidade que já existe no banco não é desfeita pela tela: o
         * dinheiro já se moveu, e sumir com a inscrição dela seria pior. Ela
         * continua vendo a própria — desfazer é caso para a secretaria.
         */
        $igreja = Church::factory()->create();
        $evento = Event::factory()->congress()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $this->inscricaoIndividual($evento, $joao);
        $this->delegar($evento, $igreja, ['name' => 'João Membro', 'email' => 'joao@exemplo.test']);

        Livewire::actingAs($joao)
            ->test('event-show', ['id' => $evento->id])
            ->assertDontSee('Sua UMP já realizou sua inscrição');

        $this->assertSame(1, Registration::where('user_id', $joao->id)->count());
    }

    public function test_delegacao_de_outro_congresso_nao_bloqueia(): void
    {
        // Delegado no congresso do ano passado não é delegado neste.
        $igreja = Church::factory()->create();
        $esteAno = Event::factory()->congress()->create();
        $anoPassado = Event::factory()->congress()->create();
        $joao = User::factory()->create(['name' => 'João Membro', 'email' => 'joao@exemplo.test', 'church_id' => $igreja->id]);

        $this->delegar($anoPassado, $igreja, ['name' => 'João Membro', 'email' => 'joao@exemplo.test']);

        Livewire::actingAs($joao)
            ->test('event-show', ['id' => $esteAno->id])
            ->assertDontSee('Sua UMP já realizou sua inscrição')
            ->set('name', 'João Membro')
            ->set('email', 'joao@exemplo.test')
            ->set('phone', '(84) 99999-0000')
            ->call('salvarDados')
            ->assertHasNoErrors();

        $this->assertSame(1, Registration::where('event_id', $esteAno->id)->count());
    }
}
