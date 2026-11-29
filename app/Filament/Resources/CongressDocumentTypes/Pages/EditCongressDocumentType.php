<?php

namespace App\Filament\Resources\CongressDocumentTypes\Pages;

use App\Filament\Resources\CongressDocumentTypes\CongressDocumentTypeResource;
use Filament\Resources\Pages\EditRecord;

class EditCongressDocumentType extends EditRecord
{
    protected static string $resource = CongressDocumentTypeResource::class;

    protected static ?string $title = 'Editar tipo de documento';

    /**
     * Sem excluir daqui de propósito: a exclusão fica na listagem, onde ela
     * confere antes se o tipo já tem documentos enviados. Dois caminhos para
     * apagar seriam dois lugares para esquecer a conferência.
     */
    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
