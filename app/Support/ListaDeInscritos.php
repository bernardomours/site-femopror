<?php

namespace App\Support;

use App\Models\Delegate;
use App\Models\Event;
use App\Models\Registration;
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
        $porIgreja = static::daDelegacao($evento)
            ->merge(static::doSite($evento))
            /*
             * Duplicidade já gravada: a mesma pessoa na delegação e inscrita
             * sozinha. Hoje as duas pontas barram isso (ver
             * `App\Support\InscricaoDuplicada`), mas o que já estava no banco
             * continua lá — e numa lista de assinaturas a pessoa apareceria
             * duas vezes, com duas linhas para assinar.
             *
             * Fica a da delegação, que vem primeiro no merge: é o documento
             * oficial que a UMP enviou.
             */
            ->unique(fn (array $p) => mb_strtolower($p['email'] ?: $p['nome']))
            ->groupBy('igreja');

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
            ->with('congressSubscription.church:id,name')
            ->get()
            ->map(fn (Delegate $d) => [
                'nome' => trim((string) $d->name),
                'email' => (string) $d->email,
                'categoria' => $d->type === 'visitante' ? 'Visitante' : 'Delegado',
                'igreja' => $d->congressSubscription?->church?->name ?: static::SEM_IGREJA,
            ])
            ->toBase();
    }

    /** Quem se inscreveu sozinho pela página do evento. */
    private static function doSite(Event $evento): Collection
    {
        return Registration::where('event_id', $evento->id)
            ->with('church:id,name')
            ->get()
            ->map(fn (Registration $r) => [
                'nome' => trim((string) $r->name),
                'email' => (string) $r->email,
                'categoria' => static::categoriaRespondida($r),
                'igreja' => $r->church?->name ?: static::SEM_IGREJA,
            ])
            ->toBase();
    }

    /**
     * A categoria que a pessoa declarou no formulário.
     *
     * No congresso ela é **pergunta**, não coluna: todo mundo preenche o mesmo
     * formulário e responde "Você vai como delegado ou visitante?". A resposta
     * é indexada pelo texto da pergunta, então basta procurar a pergunta que
     * fala de delegado — assim um congresso que redigiu a pergunta com outras
     * palavras continua funcionando.
     */
    private static function categoriaRespondida(Registration $registro): string
    {
        foreach ((array) $registro->custom_answers as $pergunta => $resposta) {
            if (! is_string($resposta) || blank($resposta)) {
                continue;
            }

            $p = mb_strtolower((string) $pergunta);

            if (str_contains($p, 'delegado') && str_contains($p, 'visitante')) {
                return $resposta;
            }
        }

        return 'Não informado';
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
}
