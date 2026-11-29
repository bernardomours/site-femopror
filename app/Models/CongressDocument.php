<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CongressDocument extends Model
{
    use HasFactory;

    protected $fillable = [
        'congress_subscription_id',
        'document_type',
        'file_path',
    ];

    /**
     * Os tipos que o formulário oferece: os **ativos**, na ordem cadastrada.
     *
     * **Fonte única.** A lista estava escrita no Select do painel `/ump`, e o
     * painel da federação imprimia a chave crua em caixa alta — a secretaria
     * via `TESOURARIA` no meio de um formulário em português. Hoje as duas
     * telas leem daqui, e daqui sai da tabela `congress_document_types`, que a
     * diretoria edita sozinha (antes, acrescentar um relatório era deploy).
     *
     * @return array<string, string>
     */
    public static function tipos(): array
    {
        return static::todosOsTipos()['ativos'];
    }

    /**
     * O rótulo de um tipo, **ativo ou não**, com volta para a própria chave
     * quando ela não está cadastrada.
     *
     * Tipo desativado continua precisando de rótulo: o documento enviado antes
     * da desativação está no banco e aparece na tela da secretaria. E um tipo
     * apagado deixa a chave órfã — sem o fallback seria `match` sem `default`,
     * que derruba a tela inteira no primeiro registro antigo, e quem leva o
     * erro é quem não cadastrou nada.
     */
    public static function tipoLabel(?string $tipo): string
    {
        return static::todosOsTipos()['todos'][$tipo] ?? ($tipo ?? '-');
    }

    /**
     * Uma consulta por requisição.
     *
     * `tipoLabel()` é chamado por linha de documento no painel, e `tipos()` a
     * cada render do repeater: sem memória viraria N+1 numa tabela de meia
     * dúzia de linhas.
     *
     * A memória fica no **container**, não numa propriedade estática. Estática
     * sobrevive ao fim do teste, e o banco não: o teste seguinte leria uma
     * lista que já foi revertida. O container nasce limpo a cada requisição e
     * a cada teste. Dentro do mesmo, quem derruba é
     * `CongressDocumentType::booted()`.
     *
     * @return array{ativos: array<string, string>, todos: array<string, string>}
     */
    private static function todosOsTipos(): array
    {
        if (app()->bound(self::CHAVE_DO_CACHE)) {
            return app()->make(self::CHAVE_DO_CACHE);
        }

        $tipos = CongressDocumentType::emOrdem()->get(['key', 'label', 'is_active']);

        $dados = [
            'ativos' => $tipos->where('is_active', true)->pluck('label', 'key')->all(),
            'todos' => $tipos->pluck('label', 'key')->all(),
        ];

        app()->instance(self::CHAVE_DO_CACHE, $dados);

        return $dados;
    }

    public static function esquecerTipos(): void
    {
        app()->forgetInstance(self::CHAVE_DO_CACHE);
    }

    private const CHAVE_DO_CACHE = 'femopror.tipos-de-documento-do-congresso';

    public function tipoFormatado(): string
    {
        return static::tipoLabel($this->document_type);
    }

    public function subscription()
    {
        return $this->belongsTo(CongressSubscription::class, 'congress_subscription_id');
    }
}