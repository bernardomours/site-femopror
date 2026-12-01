<?php

namespace Tests\Feature;

use App\Filament\Resources\CongressSubscriptions\Pages\ListCongressSubscriptions;
use App\Models\Church;
use App\Models\CongressSubscription;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\ListaDeInscritos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * O documento de assinaturas que a secretaria leva ao congresso.
 *
 * Precisa de **todo mundo**, e o congresso recebe gente por dois caminhos: a
 * delegação enviada pelo `/ump` e a inscrição individual pela página do
 * evento. Uma lista com só uma das origens deixaria metade das pessoas sem
 * linha para assinar, e isso só apareceria com a folha impressa na mão.
 */
class ListaDeInscritosTest extends TestCase
{
    use RefreshDatabase;

    private function congresso(): Event
    {
        return Event::factory()->congress()->create(['title' => 'XIX Congresso']);
    }

    private function delegado(Event $evento, Church $igreja, string $nome, string $email, string $tipo = 'delegado'): void
    {
        $inscricao = CongressSubscription::firstOrCreate(
            ['church_id' => $igreja->id, 'event_id' => $evento->id],
            ['status' => 'pendente', 'receipt_path' => 'congress-receipts/pix.pdf'],
        );

        $inscricao->delegates()->create(['name' => $nome, 'email' => $email, 'type' => $tipo]);
    }

    private function inscritoPeloSite(Event $evento, ?Church $igreja, string $nome, string $email, array $respostas = [], ?User $conta = null): Registration
    {
        return Registration::create([
            'event_id' => $evento->id,
            'church_id' => $igreja?->id,
            'user_id' => $conta?->id,
            'name' => $nome,
            'email' => $email,
            'phone' => '84999990000',
            'amount_paid' => 80,
            'payment_status' => 'pending',
            'custom_answers' => $respostas,
        ]);
    }

    /** @return list<string> */
    private function nomesDe(array $dados, string $igreja): array
    {
        foreach ($dados['igrejas'] as $g) {
            if ($g['nome'] === $igreja) {
                return array_column($g['participantes'], 'nome');
            }
        }

        return [];
    }

    // ------------------------------------------------------- as duas origens

    public function test_a_lista_junta_delegacao_e_inscricao_pelo_site(): void
    {
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);

        $this->delegado($evento, $igreja, 'Ana Delegada', 'ana@exemplo.test');
        $this->inscritoPeloSite($evento, $igreja, 'Bruno do Site', 'bruno@exemplo.test');

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame(2, $dados['total']);
        $this->assertEqualsCanonicalizing(
            ['Ana Delegada', 'Bruno do Site'],
            $this->nomesDe($dados, 'Igreja Presbiteriana do Planalto'),
        );
    }

    public function test_cada_igreja_vira_um_grupo(): void
    {
        $evento = $this->congresso();
        $planalto = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);
        $assu = Church::factory()->create(['name' => 'Igreja Presbiteriana de Assú']);

        $this->delegado($evento, $planalto, 'Ana', 'ana@exemplo.test');
        $this->delegado($evento, $assu, 'Bruno', 'bruno@exemplo.test');

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertCount(2, $dados['igrejas']);
        $this->assertSame(['Ana'], $this->nomesDe($dados, 'Igreja Presbiteriana do Planalto'));
        $this->assertSame(['Bruno'], $this->nomesDe($dados, 'Igreja Presbiteriana de Assú'));
    }

    public function test_as_igrejas_saem_na_ordem_do_site_ignorando_o_prefixo(): void
    {
        // "Igreja Presbiteriana do Planalto" ordena por "planalto", igual à
        // home. Sem isso tudo começa com "Igreja Presbiteriana" e a ordem é a
        // de cadastro, que não ajuda quem procura a própria UMP na folha.
        $evento = $this->congresso();

        foreach (['Igreja Presbiteriana do Planalto', 'Igreja Presbiteriana de Assú', 'Igreja Presbiteriana das Barrocas'] as $i => $nome) {
            $igreja = Church::factory()->create(['name' => $nome]);
            $this->delegado($evento, $igreja, 'Pessoa '.$i, "p{$i}@exemplo.test");
        }

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame(
            ['Igreja Presbiteriana de Assú', 'Igreja Presbiteriana das Barrocas', 'Igreja Presbiteriana do Planalto'],
            array_column($dados['igrejas'], 'nome'),
        );
    }

    public function test_participantes_saem_em_ordem_alfabetica(): void
    {
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);

        $this->delegado($evento, $igreja, 'Zuleide', 'z@exemplo.test');
        $this->delegado($evento, $igreja, 'Ana', 'a@exemplo.test');
        $this->inscritoPeloSite($evento, $igreja, 'Marcos', 'm@exemplo.test');

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame(['Ana', 'Marcos', 'Zuleide'], $this->nomesDe($dados, 'Igreja Presbiteriana do Planalto'));
    }

    // ----------------------------------------------------------- a categoria

    public function test_a_categoria_do_delegado_vem_do_cadastro_da_ump(): void
    {
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);

        $this->delegado($evento, $igreja, 'Ana', 'ana@exemplo.test', 'delegado');
        $this->delegado($evento, $igreja, 'Bruno', 'bruno@exemplo.test', 'visitante');

        $dados = ListaDeInscritos::paraEvento($evento);
        $participantes = collect($dados['igrejas'][0]['participantes'])->keyBy('nome');

        $this->assertSame('Delegado', $participantes['Ana']['categoria']);
        $this->assertSame('Visitante', $participantes['Bruno']['categoria']);
    }

    public function test_a_categoria_de_quem_veio_pelo_site_vem_da_resposta(): void
    {
        /*
         * No congresso a categoria é **pergunta**, não coluna: todo mundo
         * preenche o mesmo formulário e declara. A resposta é indexada pelo
         * texto da pergunta.
         */
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);

        $this->inscritoPeloSite($evento, $igreja, 'Bruno', 'bruno@exemplo.test', [
            'Você vai como delegado ou visitante?' => 'Diretoria ou secretário (FEMOPROR)',
        ]);

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame('Diretoria ou secretário (FEMOPROR)', $dados['igrejas'][0]['participantes'][0]['categoria']);
    }

    public function test_sem_resposta_de_categoria_a_coluna_nao_fica_em_branco(): void
    {
        // Coluna vazia na folha impressa parece erro de geração. "Não
        // informado" diz que a pergunta não foi respondida.
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);

        $this->inscritoPeloSite($evento, $igreja, 'Bruno', 'bruno@exemplo.test');

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame('Não informado', $dados['igrejas'][0]['participantes'][0]['categoria']);
    }

    // ------------------------------------------------------------ as bordas

    public function test_duplicidade_ja_gravada_nao_vira_duas_linhas(): void
    {
        /*
         * Hoje as duas pontas barram a duplicidade, mas o que já estava no
         * banco continua lá. Numa lista de assinaturas a pessoa apareceria
         * duas vezes, com duas linhas para assinar.
         */
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);

        $this->delegado($evento, $igreja, 'Ana Delegada', 'ana@exemplo.test');
        $this->inscritoPeloSite($evento, $igreja, 'Ana Delegada', 'ANA@exemplo.test');

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame(1, $dados['total']);
        // Fica a da delegação, que é o documento oficial enviado pela UMP.
        $this->assertSame('Delegado', $dados['igrejas'][0]['participantes'][0]['categoria']);
    }

    public function test_inscrito_sem_igreja_fica_num_grupo_proprio_no_fim(): void
    {
        // `users.church_id` é opcional, então dá para se inscrever sem igreja.
        // Essa pessoa não pode sumir da folha.
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana de Assú']);

        $this->delegado($evento, $igreja, 'Ana', 'ana@exemplo.test');
        $this->inscritoPeloSite($evento, null, 'Sem Igreja', 'sem@exemplo.test');

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame(2, $dados['total']);
        $this->assertSame(ListaDeInscritos::SEM_IGREJA, end($dados['igrejas'])['nome']);
    }

    // ------------------------------------------- o nome que vai para a folha

    private function assú(): Church
    {
        return Church::factory()->create(['name' => 'Igreja Presbiteriana de Assú']);
    }

    public function test_nome_digitado_em_caixa_alta_sai_arrumado(): void
    {
        /*
         * Quem preenche o formulário com o caps lock ligado aparecia gritando
         * no meio de uma lista em caixa normal, e as partículas subiam junto
         * ("De Freitas"), que não é como nome português se escreve.
         */
        $evento = $this->congresso();
        $igreja = $this->assú();

        $this->delegado($evento, $igreja, 'ERICK PATRICK BORGES DE FREITAS', 'erick@exemplo.test');

        $this->assertSame(
            ['Erick Patrick Borges de Freitas'],
            $this->nomesDe(ListaDeInscritos::paraEvento($evento), 'Igreja Presbiteriana de Assú'),
        );
    }

    public function test_o_nome_sai_da_conta_quando_ela_existe(): void
    {
        // A pessoa completou o nome no perfil depois de se inscrever, e a
        // folha continuava com a cópia do dia da inscrição.
        $evento = $this->congresso();
        $igreja = $this->assú();

        $conta = User::factory()->create([
            'name' => 'Bernardo Moura Bandeira Araújo',
            'email' => 'bernardo@exemplo.test',
        ]);

        $this->inscritoPeloSite($evento, $igreja, 'Bernardo Moura', 'bernardo@exemplo.test', [], $conta);

        $this->assertSame(
            ['Bernardo Moura Bandeira Araújo'],
            $this->nomesDe(ListaDeInscritos::paraEvento($evento), 'Igreja Presbiteriana de Assú'),
        );
    }

    public function test_o_nome_da_conta_vale_tambem_para_o_delegado(): void
    {
        // Aqui a cópia gravada nem foi a pessoa que digitou: foi o presidente
        // da UMP, de cabeça, cadastrando a delegação inteira.
        $evento = $this->congresso();
        $igreja = $this->assú();

        User::factory()->create(['name' => 'Ana Carolina de Souza', 'email' => 'ana@exemplo.test']);
        $this->delegado($evento, $igreja, 'ana', 'ana@exemplo.test');

        $this->assertSame(
            ['Ana Carolina de Souza'],
            $this->nomesDe(ListaDeInscritos::paraEvento($evento), 'Igreja Presbiteriana de Assú'),
        );
    }

    public function test_quem_ainda_nao_tem_conta_mantem_o_nome_cadastrado(): void
    {
        // O caso normal da delegação: a UMP cadastra antes de o jovem criar o
        // acesso. Sem conta não há de onde tirar nome mais novo.
        $evento = $this->congresso();
        $igreja = $this->assú();

        $this->delegado($evento, $igreja, 'joão pedro da silva', 'jp@exemplo.test');

        $this->assertSame(
            ['João Pedro da Silva'],
            $this->nomesDe(ListaDeInscritos::paraEvento($evento), 'Igreja Presbiteriana de Assú'),
        );
    }

    // ------------------------------------------------------- a categoria

    /** @return list<string> */
    private function categoriasDe(array $dados, string $igreja): array
    {
        foreach ($dados['igrejas'] as $g) {
            if ($g['nome'] === $igreja) {
                return array_column($g['participantes'], 'categoria');
            }
        }

        return [];
    }

    public function test_a_categoria_sai_mesmo_com_a_pergunta_redigida_de_outro_jeito(): void
    {
        /*
         * Quem monta o formulário é a diretoria, e ela escreve diferente a
         * cada ano. Exigir que a pergunta citasse delegado **e** visitante
         * deixou uma folha inteira saindo com "Não informado".
         */
        $evento = $this->congresso();
        $igreja = $this->assú();

        $this->inscritoPeloSite($evento, $igreja, 'Ana', 'ana@exemplo.test', [
            // O rótulo da opção também é escolha da diretoria: sai como está.
            'Qual a sua categoria no congresso?' => 'Delegado da UMP local',
        ]);

        $this->assertSame(['Delegado da UMP local'], $this->categoriasDe(ListaDeInscritos::paraEvento($evento), 'Igreja Presbiteriana de Assú'));
    }

    public function test_a_categoria_sai_da_resposta_quando_nenhuma_pergunta_ajuda(): void
    {
        $evento = $this->congresso();
        $igreja = $this->assú();

        $this->inscritoPeloSite($evento, $igreja, 'Ana', 'ana@exemplo.test', [
            'Tamanho da camisa?' => 'M',
            'Como você participa do evento?' => 'Visitante',
        ]);

        $this->assertSame(['Visitante'], $this->categoriasDe(ListaDeInscritos::paraEvento($evento), 'Igreja Presbiteriana de Assú'));
    }

    public function test_sem_nenhuma_resposta_de_categoria_continua_nao_informado(): void
    {
        // Inscrição anterior à pergunta existir. Aí "Não informado" é verdade,
        // e coluna em branco na folha impressa pareceria erro de geração.
        $evento = $this->congresso();
        $igreja = $this->assú();

        $this->inscritoPeloSite($evento, $igreja, 'Ana', 'ana@exemplo.test', ['Tamanho da camisa?' => 'M']);

        $this->assertSame(['Não informado'], $this->categoriasDe(ListaDeInscritos::paraEvento($evento), 'Igreja Presbiteriana de Assú'));
    }

    public function test_a_lista_e_de_um_congresso_so(): void
    {
        $evento = $this->congresso();
        $outro = Event::factory()->congress()->create(['title' => 'Congresso passado']);
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana de Assú']);

        $this->delegado($evento, $igreja, 'Ana Deste Ano', 'a@exemplo.test');
        $this->delegado($outro, $igreja, 'Do ano passado', 'b@exemplo.test');
        $this->inscritoPeloSite($outro, $igreja, 'Site do passado', 'c@exemplo.test');

        $dados = ListaDeInscritos::paraEvento($evento);

        $this->assertSame(1, $dados['total']);
        $this->assertSame(['Ana Deste Ano'], $this->nomesDe($dados, 'Igreja Presbiteriana de Assú'));
    }

    public function test_evento_sem_inscritos_nao_quebra(): void
    {
        $dados = ListaDeInscritos::paraEvento($this->congresso());

        $this->assertSame(0, $dados['total']);
        $this->assertSame([], $dados['igrejas']);
    }

    // ------------------------------------------------------------- o PDF

    public function test_a_diretoria_baixa_o_pdf(): void
    {
        $evento = $this->congresso();
        $igreja = Church::factory()->create(['name' => 'Igreja Presbiteriana do Planalto']);
        $this->delegado($evento, $igreja, 'Ana Delegada', 'ana@exemplo.test');

        $resposta = $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('eventos.inscritos.pdf', $evento));

        $resposta->assertOk();
        $resposta->assertHeader('content-type', 'application/pdf');
    }

    public function test_usuario_comum_nao_baixa_o_pdf(): void
    {
        /*
         * A folha traz o nome de todo inscrito do congresso, de todas as
         * igrejas. É dado da federação inteira, e a rota é endereçável por
         * quem souber a URL.
         */
        $evento = $this->congresso();

        $this->actingAs(User::factory()->create())
            ->get(route('eventos.inscritos.pdf', $evento))
            ->assertForbidden();
    }

    public function test_visitante_deslogado_nao_baixa_o_pdf(): void
    {
        // Em teste separado de propósito: `actingAs` vale para o resto do
        // método, então um `get()` depois dele continua autenticado e o
        // deslogado nunca seria exercitado.
        $evento = $this->congresso();

        $this->get(route('eventos.inscritos.pdf', $evento))
            ->assertRedirect(route('login'));
    }

    public function test_presidente_de_ump_tambem_nao_baixa(): void
    {
        // Ele vê a delegação da própria UMP; a lista da federação inteira não
        // é dele.
        $evento = $this->congresso();
        $igreja = Church::factory()->create();

        $this->actingAs(User::factory()->create(['church_id' => $igreja->id, 'is_church_president' => true]))
            ->get(route('eventos.inscritos.pdf', $evento))
            ->assertForbidden();
    }

    public function test_o_botao_aparece_na_listagem_do_painel(): void
    {
        // Regressão: a tela do painel não era coberta, e um método que não
        // existe no Filament 5 derrubava a página sem nenhum teste acusar.
        $this->congresso();

        Livewire::actingAs(User::factory()->create(['is_admin' => true]))
            ->test(ListCongressSubscriptions::class)
            ->assertSuccessful()
            ->assertSee('Emitir documento com inscritos');
    }

    public function test_o_botao_aponta_para_o_congresso_escolhido(): void
    {
        /*
         * O botão abre o PDF em aba nova, por JS, que o teste de componente
         * não executa. O que dá para garantir é a URL: é dela que depende
         * emitir a lista do congresso certo, e o painel guarda os de anos
         * anteriores.
         */
        $esteAno = $this->congresso();
        $anoPassado = Event::factory()->congress()->create(['title' => 'Congresso passado']);

        $pagina = Livewire::actingAs(User::factory()->create(['is_admin' => true]))
            ->test(ListCongressSubscriptions::class)
            ->instance();

        $this->assertStringEndsWith("/eventos/{$esteAno->id}/inscritos.pdf", $pagina->urlDaLista($esteAno->id));
        $this->assertStringEndsWith("/eventos/{$anoPassado->id}/inscritos.pdf", $pagina->urlDaLista($anoPassado->id));
    }
}
