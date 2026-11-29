<?php

namespace App\Filament\Resources\CongressDocumentTypes;

use App\Filament\Resources\CongressDocumentTypes\Pages\CreateCongressDocumentType;
use App\Filament\Resources\CongressDocumentTypes\Pages\EditCongressDocumentType;
use App\Filament\Resources\CongressDocumentTypes\Pages\ListCongressDocumentTypes;
use App\Models\CongressDocumentType;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Os relatórios que a UMP anexa à inscrição do congresso.
 *
 * A lista era um array em `CongressDocument::tipos()`, então acrescentar um
 * relatório exigia deploy. Mesma história dos modelos de formulário, que eram
 * uma classe PHP e viraram linha no banco pelo mesmo motivo: é a diretoria
 * que decide o que a UMP precisa enviar, e isso muda de ano para ano.
 */
class CongressDocumentTypeResource extends Resource
{
    protected static ?string $model = CongressDocumentType::class;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string | UnitEnum | null $navigationGroup = 'Inscrições';

    protected static ?string $modelLabel = 'Tipo de Documento';

    protected static ?string $pluralModelLabel = 'Tipos de Documento';

    protected static ?string $navigationLabel = 'Tipos de Documento';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Tipo de documento')
                ->description('O nome aparece na lista que a UMP escolhe ao anexar os relatórios da inscrição do congresso.')
                ->columns(2)
                ->schema([
                    TextInput::make('label')
                        ->label('Nome do documento')
                        ->placeholder('Ex: Cadastro da Nova Diretoria')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),

                    TextInput::make('sort_order')
                        ->label('Ordem na lista')
                        ->helperText('Menor aparece primeiro. Use intervalos de 10 para encaixar novos tipos no meio.')
                        ->numeric()
                        ->default(fn () => ((int) CongressDocumentType::max('sort_order')) + 10)
                        ->required(),

                    Toggle::make('is_active')
                        ->label('Disponível para as UMPs')
                        ->helperText('Desligue para tirar da lista sem apagar. Os documentos já enviados continuam com o nome certo.')
                        ->default(true),

                    /*
                     * A chave só aparece na edição, e desabilitada. É ela que
                     * vai para `congress_documents.document_type`: trocá-la
                     * deixaria os documentos já enviados órfãos, aparecendo
                     * como chave crua na tela da secretaria. Na criação ela é
                     * gerada do nome, em `CreateCongressDocumentType`.
                     */
                    TextInput::make('key')
                        ->label('Identificador interno')
                        ->helperText('Gerado do nome e fixo: é por ele que os documentos já enviados são reconhecidos.')
                        ->disabled()
                        ->dehydrated(false)
                        ->visibleOn('edit')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('label')
                    ->label('Documento')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('key')
                    ->label('Identificador')
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_active')
                    ->label('Disponível')
                    ->boolean(),

                TextColumn::make('enviados')
                    ->label('Já enviados')
                    ->state(fn (CongressDocumentType $t) => $t->documentosEnviados())
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'success' : 'gray'),
            ])
            ->recordActions([
                EditAction::make(),

                /*
                 * Apagar um tipo em uso deixaria os documentos daquelas UMPs
                 * sem rótulo. O caminho certo é desativar, que tira da lista
                 * sem mexer no que já foi enviado.
                 */
                DeleteAction::make()
                    ->action(function (CongressDocumentType $record, DeleteAction $action) {
                        if ($record->emUso()) {
                            Notification::make()
                                ->title('Este tipo já tem documentos enviados')
                                ->body('Desligue "Disponível para as UMPs" para tirá-lo da lista sem perder o nome dos documentos já enviados.')
                                ->danger()
                                ->send();

                            $action->cancel();
                        }

                        $record->delete();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCongressDocumentTypes::route('/'),
            'create' => CreateCongressDocumentType::route('/create'),
            'edit' => EditCongressDocumentType::route('/{record}/edit'),
        ];
    }
}
