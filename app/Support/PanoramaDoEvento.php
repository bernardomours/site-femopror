<?php

namespace App\Support;

use App\Models\Delegate;
use App\Models\Event;
use App\Models\Registration;
use Illuminate\Support\Collection;

/**
 * Os números de acompanhamento de um evento.
 *
 * O ponto desta classe é **não** ter nada específico de evento nenhum. A Copa
 * pergunta modalidade e restrição alimentar; o congresso pergunta outra coisa;
 * o próximo evento vai perguntar o que a diretoria inventar. Se cada um virasse
 * um widget escrito à mão, o painel nasceria desatualizado — e quem cadastra o
 * evento não mexe em código.
 *
 * Então a lista de gráficos é **derivada do próprio evento**: as perguntas
 * personalizadas (`custom_fields`) viram um gráfico cada, automaticamente. As
 * dimensões que existem em qualquer evento (igreja, e a delegação quando é
 * congresso) entram fixas.
 *
 * Fica aqui, e não no widget, pelo mesmo motivo das outras contas do projeto:
 * uma implementação só, testável sem subir o Filament.
 */
class PanoramaDoEvento
{
    private function __construct(
        public readonly Event $evento,
        private readonly Collection $inscricoes,
        private readonly Collection $participantes,
    ) {}

    public static function para(Event $evento): self
    {
        /*
         * Só as colunas usadas. `custom_answers` é JSON e a contagem acontece
         * em PHP: agrupar por chave de JSON em SQL não é portátil entre o
         * SQLite do dev e o MySQL de produção, e o volume aqui é de centenas de
         * linhas por evento, não de milhões.
         */
        $inscricoes = Registration::query()
            ->where('event_id', $evento->id)
            ->get(['id', 'church_id', 'payment_status', 'amount_paid', 'receipt_path', 'custom_answers']);

        /*
         * Quem vai ao evento são as duas origens somadas: a inscrição feita na
         * página do evento e a delegação que a UMP enviou pelo `/ump`. Contar
         * só `registrations` deixava a delegação inteira de fora do painel, e
         * o número de inscritos não batia nem com a tela de Inscrição -
         * Congresso nem com a folha de assinaturas.
         *
         * A lista vem de `ListaDeInscritos` e não de uma consulta daqui: é a
         * mesma gente da folha de assinaturas, com a mesma regra de
         * duplicidade. Duas implementações divergiriam, e o sintoma seria o
         * painel e o documento oficial discordando sobre quantos vêm.
         */
        return new self($evento, $inscricoes, ListaDeInscritos::participantes($evento));
    }

    // ------------------------------------------------------------- totais

    /**
     * @return array{
     *     inscritos: int, pela_delegacao: int, pelo_site: int,
     *     confirmados: int, aguardando: int, arrecadado: float, a_receber: float,
     * }
     */
    public function totais(): array
    {
        $confirmadas = $this->inscricoes->filter(fn (Registration $i) => $i->payment_status === 'paid');
        $canceladas = $this->inscricoes->filter(fn (Registration $i) => $i->payment_status === 'failed');

        return [
            'inscritos' => $this->participantes->count(),
            'pela_delegacao' => $this->pelaDelegacao(),
            // Pela diferença, e não por `$this->inscricoes->count()`: quem está
            // nas duas origens já foi descontado, e as duas parcelas precisam
            // somar o total exibido.
            'pelo_site' => $this->participantes->count() - $this->pelaDelegacao(),

            /*
             * Daqui para baixo é sobre **dinheiro de inscrição individual**. A
             * delegação é paga em lote pela UMP, com um comprovante só, e o
             * sistema não guarda o valor desse lote: entrar na conta aqui seria
             * inventar número. O widget diz isso na descrição dos cartões.
             */
            'confirmados' => $confirmadas->count(),
            'aguardando' => $this->inscricoes->count() - $confirmadas->count() - $canceladas->count(),
            'arrecadado' => (float) $confirmadas->sum(fn (Registration $i) => $i->valorCobrado()),
            // O que ainda não entrou no caixa: nem confirmado, nem cancelado.
            'a_receber' => (float) $this->inscricoes
                ->reject(fn (Registration $i) => in_array($i->payment_status, ['paid', 'failed'], true))
                ->sum(fn (Registration $i) => $i->valorCobrado()),
        ];
    }

    private function pelaDelegacao(): int
    {
        return $this->participantes
            ->where('origem', ListaDeInscritos::ORIGEM_UMP)
            ->count();
    }

    // ------------------------------------------------------------ gráficos

    /**
     * Cada item é um gráfico de colunas pronto para a tela.
     *
     * @return list<array{id: string, titulo: string, subtitulo: string, rotulos: list<string>, valores: list<int>}>
     */
    public function graficos(): array
    {
        $graficos = [$this->porIgreja()];

        if ($this->evento->is_congress) {
            $graficos[] = $this->porTipoDeDelegado();
        }

        foreach ($this->evento->customFieldDefinitions() as $campo) {
            /*
             * Pergunta de arquivo guarda o **caminho** como resposta. Um
             * gráfico disso seria uma coluna de altura 1 por inscrito, com
             * `respostas/xY3k....pdf` no eixo — e ainda exporia o caminho de
             * um documento pessoal numa tela que é só de números.
             */
            if ($campo['type'] === 'file') {
                continue;
            }

            $graficos[] = $this->porPergunta($campo);
        }

        // Gráfico sem nenhuma resposta não comunica nada — só ocupa espaço e
        // faz o painel parecer quebrado.
        return array_values(array_filter($graficos, fn (array $g) => $g['valores'] !== []));
    }

    /**
     * De onde vem cada participante, somando as duas origens.
     *
     * A igreja do delegado é a da UMP que o enviou; a de quem se inscreveu
     * sozinho é a que ele escolheu na inscrição. Antes só a segunda entrava, e
     * uma UMP que mandou a delegação inteira pelo `/ump` não aparecia no
     * gráfico — justamente a que fez o trabalho completo.
     */
    private function porIgreja(): array
    {
        $contagem = $this->participantes
            ->countBy(fn (array $p) => $p['igreja'])
            ->sortDesc();

        return $this->montar(
            id: 'igreja',
            titulo: 'Inscritos por igreja',
            subtitulo: 'De onde vem cada participante',
            contagem: $contagem,
        );
    }

    /**
     * Quem é delegado oficial e quem é visitante. Só existe em congresso: a
     * delegação é credenciada pela UMP local, não pelo site.
     */
    private function porTipoDeDelegado(): array
    {
        $contagem = Delegate::query()
            ->whereHas('congressSubscription', fn ($q) => $q->where('event_id', $this->evento->id))
            ->get(['type'])
            ->countBy(fn (Delegate $d) => match ($d->type) {
                'delegado' => 'Delegados oficiais',
                'visitante' => 'Visitantes pela UMP',
                default => (string) $d->type,
            })
            ->sortDesc();

        return $this->montar(
            id: 'delegacao',
            titulo: 'Delegação oficial',
            subtitulo: 'Credenciados pelas UMPs locais',
            contagem: $contagem,
        );
    }

    /**
     * Um gráfico para uma pergunta personalizada.
     *
     * `custom_answers` é gravado **com o texto da pergunta como chave**, não com
     * a `key` estável. Renomear a pergunta depois de alguém se inscrever deixa
     * as respostas antigas órfãs — por isso a contagem parte do que está
     * gravado, e não da lista de opções: opção renomeada continua aparecendo,
     * com o rótulo que a pessoa realmente escolheu.
     *
     * @param  array{key: string, question: string, type: string, options: array<int, array{label: string, surcharge: float}>}  $campo
     */
    private function porPergunta(array $campo): array
    {
        $respostas = $this->inscricoes
            ->flatMap(function (Registration $inscricao) use ($campo) {
                $valor = ((array) $inscricao->custom_answers)[$campo['question']] ?? null;

                // Checkbox chega como lista; select e texto, como string.
                return collect(is_array($valor) ? $valor : [$valor])
                    ->map(fn ($v) => trim((string) $v))
                    ->filter();
            })
            ->countBy()
            ->sortDesc();

        /*
         * Campo de texto livre é resposta única por pessoa: o gráfico inteiro
         * viraria uma coluna de altura 1 para cada inscrito. As mais frequentes
         * é o que responde "o que aparece com frequência?" — que é a pergunta
         * real de quem organiza (alergia repetida, pedido repetido).
         */
        $limitado = $campo['type'] === 'text';

        if ($limitado) {
            $respostas = $respostas->take(10);
        }

        $semResposta = $this->inscricoes->count() - $this->inscricoes
            ->filter(fn (Registration $i) => filled(((array) $i->custom_answers)[$campo['question']] ?? null))
            ->count();

        $subtitulo = $limitado
            ? 'As 10 respostas mais frequentes'
            : 'Respostas marcadas na inscrição';

        /*
         * Quem vem pela delegação da UMP não preenche o formulário do site,
         * então não tem resposta nenhuma para contar. Sem este aviso, o
         * gráfico somaria menos gente que o cartão "Inscritos" logo acima e
         * pareceria que faltou resposta de alguém.
         */
        if ($this->pelaDelegacao() > 0) {
            $subtitulo .= ' · apenas inscrições pelo site';
        }

        if ($semResposta > 0) {
            $subtitulo .= ' · '.$semResposta.' sem resposta';
        }

        return $this->montar(
            id: $campo['key'],
            titulo: $campo['question'],
            subtitulo: $subtitulo,
            contagem: $respostas,
        );
    }

    private function montar(string $id, string $titulo, string $subtitulo, Collection $contagem): array
    {
        return [
            'id' => $id,
            'titulo' => $titulo,
            'subtitulo' => $subtitulo,
            'rotulos' => $contagem->keys()->map(fn ($r) => (string) $r)->values()->all(),
            'valores' => $contagem->values()->map(fn ($v) => (int) $v)->values()->all(),
        ];
    }
}
