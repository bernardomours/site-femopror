<?php

namespace App\Filament\Resources\CongressSubscriptions\Pages;

use App\Filament\Resources\CongressSubscriptions\CongressSubscriptionResource;
use App\Models\Event;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\CongressSubscriptions\Widgets\CongressStatsWidget;

class ListCongressSubscriptions extends ListRecords
{
    protected static string $resource = CongressSubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            //CreateAction::make(),
            $this->emitirListaDeInscritos(),
        ];
    }

    /**
     * O documento de assinaturas que a secretaria leva ao congresso.
     *
     * Pergunta o evento antes de gerar: existe um congresso por ano, e o
     * painel também guarda os anteriores. Sem a pergunta, emitir a lista do
     * congresso errado seria questão de tempo, e o erro só apareceria com a
     * folha impressa na mão.
     */
    private function emitirListaDeInscritos(): Action
    {
        return Action::make('emitirListaDeInscritos')
            ->label('Emitir documento com inscritos')
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            ->modalHeading('Lista de inscritos para assinatura')
            ->modalDescription('Gera um PDF com todos os inscritos separados por igreja, com espaço para assinatura.')
            ->modalSubmitActionLabel('Gerar PDF')
            ->schema([
                Select::make('event_id')
                    ->label('Congresso')
                    ->options(fn () => Event::query()
                        ->where('is_congress', true)
                        ->orderByDesc('event_date')
                        ->pluck('title', 'id'))
                    ->default(fn () => Event::query()
                        ->where('is_congress', true)
                        ->orderByDesc('event_date')
                        ->value('id'))
                    ->native(false)
                    ->required()
                    ->exists('events', 'id'),
            ])
            /*
             * Aba nova: a listagem continua aberta atrás, e o PDF some sem
             * desfazer o caminho da secretaria. Um `redirect()` trocaria o
             * painel pelo visualizador de PDF, e a volta seria pelo botão do
             * navegador.
             *
             * A URL sai de `urlDaLista()`, que é método e não string montada
             * aqui, para o teste poder conferir sem depender do JS.
             */
            ->action(fn (array $data) => $this->js(
                'window.open('.json_encode($this->urlDaLista((int) $data['event_id'])).", '_blank')"
            ));
    }

    public function urlDaLista(int $eventId): string
    {
        return route('eventos.inscritos.pdf', ['event' => $eventId]);
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CongressStatsWidget::class,
        ];
    }
}
