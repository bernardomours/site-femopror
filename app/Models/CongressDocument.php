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
     * Os documentos que a UMP envia junto com a inscrição do congresso.
     *
     * **Fonte única.** A lista estava escrita só no Select do painel `/ump`, e
     * o painel da federação imprimia a chave crua em caixa alta — a secretaria
     * via `TESOURARIA` no meio de um formulário em português. Com a lista em
     * dois lugares, acrescentar um tipo exigia lembrar dos dois, e esquecer o
     * segundo não quebra nada: só mostra errado.
     *
     * A chave é o que vai para o banco e não muda; o rótulo é o que aparece na
     * tela e pode ser reescrito à vontade.
     *
     * @return array<string, string>
     */
    public static function tipos(): array
    {
        return [
            'delegados' => 'Credencial dos Delegados',
            'ata' => 'Relatório de Atas',
            'presidente' => 'Relatório do Presidente',
            'tesouraria' => 'Relatório de Tesouraria',
            'financeiro' => 'Relatório Financeiro',
            'estatistico' => 'Relatório Estatístico',
        ];
    }

    /**
     * O rótulo de um tipo, com volta para a própria chave quando ela não está
     * na lista.
     *
     * Documento gravado antes de um tipo ser renomeado (ou removido) continua
     * no banco. Sem o fallback seria `match` sem `default`, que derruba a tela
     * inteira com `UnhandledMatchError` no primeiro registro antigo — e quem
     * leva o erro é a secretaria, abrindo uma inscrição que ela não cadastrou.
     */
    public static function tipoLabel(?string $tipo): string
    {
        return static::tipos()[$tipo] ?? ($tipo ?? '-');
    }

    public function tipoFormatado(): string
    {
        return static::tipoLabel($this->document_type);
    }

    public function subscription()
    {
        return $this->belongsTo(CongressSubscription::class, 'congress_subscription_id');
    }
}