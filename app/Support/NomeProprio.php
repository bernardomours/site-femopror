<?php

namespace App\Support;

/**
 * Nome de pessoa com a caixa arrumada, para documento impresso.
 *
 * O nome chega do jeito que foi digitado, e numa folha de assinaturas isso
 * aparece: **ERICK PATRICK BORGES DE FREITAS** no meio de uma lista em caixa
 * normal, porque a pessoa preencheu o formulário com o caps lock ligado. Em
 * documento que a secretaria entrega na mesa, caixa alta parece grito e
 * desalinha a leitura da coluna inteira.
 *
 * As partículas (`de`, `da`, `dos`, `e`) ficam em minúscula, que é como nome
 * português se escreve: *Erick Patrick Borges de Freitas*, não *De Freitas*. A
 * primeira palavra sempre sobe, mesmo sendo partícula.
 */
class NomeProprio
{
    /**
     * Partículas que não sobem no meio do nome.
     *
     * Só as portuguesas e as que aparecem em sobrenome de família por aqui.
     * Não é lista de exceções geral: nome é dado da pessoa, e quanto menos o
     * sistema reescrever, melhor.
     */
    private const PARTICULAS = [
        'de', 'da', 'do', 'das', 'dos', 'e',
        'di', 'du', 'del', 'della', 'dalla', 'van', 'von', 'y',
    ];

    public static function formatar(?string $nome): string
    {
        $limpo = trim(preg_replace('/\s+/u', ' ', (string) $nome) ?? '');

        if ($limpo === '') {
            return '';
        }

        $palavras = explode(' ', mb_convert_case($limpo, MB_CASE_TITLE, 'UTF-8'));

        foreach ($palavras as $i => $palavra) {
            if ($i > 0 && in_array(mb_strtolower($palavra), self::PARTICULAS, true)) {
                $palavras[$i] = mb_strtolower($palavra);
            }
        }

        return implode(' ', $palavras);
    }
}
