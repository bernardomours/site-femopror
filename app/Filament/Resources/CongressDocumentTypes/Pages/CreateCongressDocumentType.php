<?php

namespace App\Filament\Resources\CongressDocumentTypes\Pages;

use App\Filament\Resources\CongressDocumentTypes\CongressDocumentTypeResource;
use App\Models\CongressDocumentType;
use Filament\Resources\Pages\CreateRecord;

class CreateCongressDocumentType extends CreateRecord
{
    protected static string $resource = CongressDocumentTypeResource::class;

    protected static ?string $title = 'Novo tipo de documento';

    /**
     * A chave é gerada aqui, no servidor, a partir do nome.
     *
     * Não é campo de formulário: é ela que vai para
     * `congress_documents.document_type`, e quem a digitasse poderia repetir
     * uma existente — os dois tipos passariam a dividir os mesmos documentos.
     * `chaveParaRotulo()` resolve a colisão com sufixo numérico.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['key'] = CongressDocumentType::chaveParaRotulo((string) ($data['label'] ?? ''));

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
