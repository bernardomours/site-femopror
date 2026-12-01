<?php

namespace App\Support;

use App\Models\Delegate;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Quem vai ao congresso, agrupado por igreja, para a lista de assinaturas.
 *
 * O documento que a secretaria leva ao evento precisa de **todo mundo**, e o
 * congresso recebe gente por dois caminhos: a delegação que a UMP envia pelo
 * `/ump` e a inscrição individual pela página do evento. Uma lista com só uma
 * das origens deixaria metade das pessoas sem linha para assinar.
 *
 * A conta mora aqui, fora da view e fora do controller, pelo mesmo motivo das
 * outras contas do projeto: é o que dá para testar sem renderizar PDF.
 */
class ListaDeInscritos
{
    /**
     * @return array{
     *     igrejas: list<array{nome: string, participantes: list<array<string, string>>}>,
     *     total: int,
     * }
     */
    public static function paraEvento(Event $evento): array
    {
        $porIgreja = static::participantes($evento)->groupBy('igreja');

        $igrejas = $porIgreja
            ->map(fn (Collection $participantes, string $igreja) => [
                'nome' => $igreja,
                'participantes' => $participantes
                    ->sortBy('nome', SORT_NATURAL | SORT_FLAG_CASE)
                    ->values()
                    ->all(),
            ])
            // Ordena ignorando o prefixo "Igreja Presbiteriana", igual à home.
            ->sortBy(fn (array $g) => static::chaveDeOrdem($g['nome']), SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        return [
            'igrejas' => $igrejas,
            'total' => $porIgreja->flatten(1)->count(),
        ];
    }

    /**
     * Todo mundo que vai ao congresso, de qualquer um dos dois caminhos.
     *
     * É a **lista completa de participantes** do evento, e é pública porque o
     * painel de Acompanhamento conta a mesma gente: o total de inscritos e o
     * gráfico por igreja contavam só `registrations`, então a delegação que a
     * UMP enviou pelo `/ump` ficava de fora e o painel mostrava menos gente do
     * que existe. Duas implementações divergiriam, e o sintoma seria o painel
     * e a folha de assinaturas discordando sobre quantos vêm.
     *
     * @return Collection<int, array{nome: string, email: string, categoria: string, igreja: string, origem: string}>
     */
    public static function participantes(Event $evento): Collection
    {
        return static::daDelegacao($evento)
            ->merge(static::doSite($evento))
            /*
             * Duplicidade já gravada: a mesma pessoa na delegação e inscrita
             * sozinha. Hoje as duas pontas barram isso (ver
             * `App\Support\InscricaoDuplicada`), mas o que já estava no banco
             * continua lá, e a pessoa apareceria duas vezes: duas linhas para
             * assinar na folha, e uma a mais na contagem do painel.
             *
             * Fica a da delegação, que vem primeiro no merge: é o documento
             * oficial que a UMP enviou.
             */
            ->unique(fn (array $p) => mb_strtolower($p['email'] ?: $p['nome']))
            ->values();
    }

    /**
     * Os delegados credenciados pelas UMPs.
     *
     * O `toBase()` não é enfeite. `EloquentCollection::map()` devolve uma
     * coleção **base** quando os itens deixam de ser models — mas só quando há
     * itens: vazia, ela continua sendo `EloquentCollection`, e o `merge()`
     * dessa classe chama `getKey()` em cada item. Com arrays isso é fatal, e
     * só acontece no caso sem nenhum delegado, que é justamente o congresso
     * que ainda não recebeu delegação nenhuma.
     */
    private static function daDelegacao(Event $evento): Collection
    {
        return Delegate::query()
            ->whereHas('congressSubscription', fn ($q) => $q->where('event_id', $evento->id))
            ->with(['congressSubscription.church:id,name', 'user:id,name'])
            ->get()
            ->map(fn (Delegate $d) => [
                'nome' => static::nomeAtual($d->user, $d->name),
                'email' => (string) $d->email,
                'categoria' => $d->type === 'visitante' ? 'Visitante' : 'Delegado',
                'igreja' => $d->congressSubscription?->church?->name ?: static::SEM_IGREJA,
                'origem' => static::ORIGEM_UMP,
            ])
            ->toBase();
    }

    /** Quem se inscreveu sozinho pela página do evento. */
    private static function doSite(Event $evento): Collection
    {
        return Registration::where('event_id', $evento->id)
            ->with(['church:id,name', 'user:id,name'])
            ->get()
            ->map(fn (Registration $r) => [
                'nome' => static::nomeAtual($r->user, $r->name),
                'email' => (string) $r->email,
                'categoria' => static::categoriaRespondida($r),
                'igreja' => $r->church?->name ?: static::SEM_IGREJA,
                'origem' => static::ORIGEM_SITE,
            ])
            ->toBase();
    }

    /**
     * O nome que vai para a folha: o da **conta**, quando existe.
     *
     * `registrations.name` e `delegates.name` são cópias do momento em que a
     * inscrição foi feita. A pessoa que depois completou o nome no perfil
     * (*Bernardo Moura* → *Bernardo Moura Bandeira Araújo*) continuava saindo
     * com o antigo, e no caso do delegado o nome nem foi ela quem digitou: foi
     * o presidente da UMP, de cabeça. A conta é a fonte viva, e é o nome que a
     * pessoa reconhece ao assinar.
     *
     * Sem conta vinculada, vale a cópia gravada: é o caso normal da delegação,
     * cadastrada antes de o jovem criar o acesso.
     */
    private static function nomeAtual(?User $conta, ?string $gravado): string
    {
        return NomeProprio::formatar(filled($conta?->name) ? $conta->name : $gravado);
    }

    /**
     * A categoria que a pessoa declarou no formulário.
     *
     * No congresso ela é **pergunta**, não coluna: todo mundo preenche o mesmo
     * formulário e responde "Você vai como delegado ou visitante?". A resposta
     * é indexada pelo texto da pergunta, então a procura é pelo texto.
     *
     * **A procura não pode depender da redação.** Exigir que a pergunta citasse
     * delegado *e* visitante deixou uma folha inteira saindo com "Não
     * informado": o congresso tinha perguntado de outro jeito ("Qual a sua
     * categoria?", "Você é delegado?"), e quem monta o formulário é a diretoria,
     * que escreve diferente a cada ano. Por isso são três tentativas, da mais
     * específica para a mais frouxa:
     *
     * 1. a pergunta cita delegado **e** visitante — a redação padrão;
     * 2. a pergunta cita **um** dos dois, ou fala em categoria;
     * 3. nenhuma pergunta serve, mas alguma **resposta** é "Delegado",
     *    "Visitante" ou "Diretoria…" — o rótulo das opções do padrão.
     *
     * Só depois disso sai "Não informado", que aí é verdade: a inscrição é
     * anterior à pergunta existir. Coluna em branco na folha impressa parece
     * erro de geração, então o texto é explícito.
     */
    private static function categoriaRespondida(Registration $registro): string
    {
        $respostas = collect((array) $registro->custom_answers)
            ->filter(fn ($resposta) => is_string($resposta) && filled($resposta));

        $porPergunta = function (callable $casa) use ($respostas): ?string {
            foreach ($respostas as $pergunta => $resposta) {
                if ($casa(mb_strtolower((string) $pergunta))) {
                    return $resposta;
                }
            }

            return null;
        };

        $citaDelegado = fn (string $p) => str_contains($p, 'delegado');
        $citaVisitante = fn (string $p) => str_contains($p, 'visitante');

        $categoria = $porPergunta(fn (string $p) => $citaDelegado($p) && $citaVisitante($p))
            ?? $porPergunta(fn (string $p) => $citaDelegado($p) || $citaVisitante($p) || str_contains($p, 'categoria'))
            ?? $respostas->first(fn (string $r) => static::pareceCategoria($r));

        return $categoria ?? 'Não informado';
    }

    /** A resposta é o rótulo de uma das categorias, venha da pergunta que vier. */
    private static function pareceCategoria(string $resposta): bool
    {
        $r = mb_strtolower(trim($resposta));

        return in_array($r, ['delegado', 'delegada', 'visitante'], true)
            || str_starts_with($r, 'diretoria');
    }

    private static function chaveDeOrdem(string $nome): string
    {
        if ($nome === static::SEM_IGREJA) {
            // Sempre por último: é a sobra, não uma igreja.
            return 'zzzz';
        }

        $n = mb_strtolower($nome);
        $n = preg_replace('/^igreja\s+(presbiteriana\s+)?/u', '', $n);
        $n = preg_replace('/\b(d[aeo]s?)\s+/u', '', $n);

        return trim($n ?? '');
    }

    public const SEM_IGREJA = 'Sem igreja informada';

    /** Por qual caminho a pessoa entrou: a delegação da UMP ou a inscrição pelo site. */
    public const ORIGEM_UMP = 'ump';

    public const ORIGEM_SITE = 'site';
}
