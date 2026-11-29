<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Os tipos de documento que a UMP envia com a inscrição do congresso.
 *
 * Eram um array em `CongressDocument::tipos()`: acrescentar um relatório
 * exigia deploy. Mesma história dos modelos de formulário, que eram uma classe
 * PHP e viraram linha no banco pelo mesmo motivo.
 *
 * A tabela nasce semeada com os tipos que já existiam, **com as mesmas
 * chaves**: `congress_documents.document_type` guarda a chave, e qualquer
 * divergência deixaria os documentos já enviados sem rótulo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('congress_document_types', function (Blueprint $table) {
            $table->id();
            // A chave vai para `congress_documents.document_type` e não muda
            // depois: renomear órfã o que já foi enviado.
            $table->string('key')->unique();
            $table->string('label');
            $table->unsignedInteger('sort_order')->default(0);
            // Desativar esconde do formulário sem apagar: documento antigo
            // continua com rótulo na tela da secretaria.
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $agora = now();
        $ordem = 0;
        $linhas = [];

        $padrao = [
            'delegados' => 'Credencial dos Delegados',
            'ata' => 'Relatório de Atas',
            'presidente' => 'Relatório do Presidente',
            'tesouraria' => 'Relatório de Tesouraria',
            'financeiro' => 'Relatório Financeiro',
            'estatistico' => 'Relatório Estatístico',
            'cadastro_nova_diretoria' => 'Cadastro da Nova Diretoria',
        ];

        foreach ($padrao as $key => $label) {
            // De 10 em 10: deixa espaço para encaixar um tipo no meio sem
            // renumerar os outros.
            $ordem += 10;

            $linhas[] = [
                'key' => $key,
                'label' => $label,
                'sort_order' => $ordem,
                'is_active' => true,
                'created_at' => $agora,
                'updated_at' => $agora,
            ];
        }

        DB::table('congress_document_types')->insert($linhas);
    }

    public function down(): void
    {
        Schema::dropIfExists('congress_document_types');
    }
};
