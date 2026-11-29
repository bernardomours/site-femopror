<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Um tipo de relatório que a UMP envia com a inscrição do congresso.
 *
 * Era um array em `CongressDocument::tipos()`, então acrescentar um relatório
 * exigia deploy. Agora a diretoria cadastra sozinha, pelo painel.
 *
 * **A chave não muda depois de criada.** É ela que vai para
 * `congress_documents.document_type`; renomeá-la deixaria os documentos já
 * enviados sem rótulo, aparecendo como chave crua na tela da secretaria. Por
 * isso ela é gerada do nome na criação e some do formulário na edição.
 */
class CongressDocumentType extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'label',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeAtivos(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeEmOrdem(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('label');
    }

    /** Quantos documentos já foram enviados com este tipo. */
    public function documentosEnviados(): int
    {
        return CongressDocument::where('document_type', $this->key)->count();
    }

    public function emUso(): bool
    {
        return $this->documentosEnviados() > 0;
    }

    /**
     * Uma chave estável a partir do nome: minúsculas, sem acento, com `_`.
     *
     * Gerada uma vez, na criação. Se colidir com uma existente, ganha sufixo
     * numérico: dois tipos com o mesmo nome são erro de cadastro, mas a chave
     * repetida seria erro de dado, e os dois passariam a dividir os mesmos
     * documentos.
     */
    public static function chaveParaRotulo(string $label): string
    {
        $base = Str::slug($label, '_');

        if ($base === '') {
            $base = 'documento';
        }

        $chave = $base;
        $n = 2;

        while (static::where('key', $chave)->exists()) {
            $chave = $base.'_'.$n++;
        }

        return $chave;
    }

    protected static function booted(): void
    {
        // A lista é lida a cada render do formulário; `CongressDocument`
        // memoriza por requisição e precisa saber quando ela mudou.
        static::saved(fn () => CongressDocument::esquecerTipos());
        static::deleted(fn () => CongressDocument::esquecerTipos());
    }
}
