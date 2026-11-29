<?php

namespace App\Filament\Resources\CongressDocumentTypes\Pages;

use App\Filament\Resources\CongressDocumentTypes\CongressDocumentTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCongressDocumentTypes extends ListRecords
{
    protected static string $resource = CongressDocumentTypeResource::class;

    // O Filament capitaliza cada palavra do rótulo plural ("Tipos De
    // Documento"), o que em português fica errado.
    protected static ?string $title = 'Tipos de Documento';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Novo tipo de documento')];
    }
}
