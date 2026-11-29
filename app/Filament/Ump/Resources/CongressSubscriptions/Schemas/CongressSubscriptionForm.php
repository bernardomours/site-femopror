<?php

namespace App\Filament\Ump\Resources\CongressSubscriptions\Schemas;

use App\Models\CongressDocument;
use App\Models\Event;
use App\Models\User;
use App\Support\InscricaoDuplicada;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class CongressSubscriptionForm
{
    /**
     * `church_id` e `status` NÃO estão neste schema, e é de propósito.
     *
     * Eram dois `Hidden` com `default()`. Campo Hidden do Filament vive no
     * estado Livewire, que é adulterável por request forjada: dava para mandar
     * `status: aprovado` e se autoaprovar, ou gravar a inscrição no `church_id`
     * de outra igreja. Os dois passaram a ser definidos no servidor, em
     * CreateCongressSubscription::mutateFormDataBeforeCreate().
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dados da Inscrição')
                    ->description('Selecione o congresso e anexe o comprovante de pagamento total.')
                    ->schema([
                        Select::make('event_id')
                            ->label('Selecione o Evento/Congresso')
                            // Só congresso publicado e com inscrição aberta. A
                            // relationship() crua listava qualquer evento, até
                            // rascunho e encerrado.
                            ->options(fn () => Event::query()
                                ->where('is_congress', true)
                                ->published()
                                ->orderByDesc('event_date')
                                ->pluck('title', 'id'))
                            ->native(false)
                            ->required()
                            // `live()` porque a lista de delegados marca quem
                            // já se inscreveu sozinho **neste** congresso: sem
                            // isto a marcação não acompanharia a troca de
                            // evento.
                            ->live()
                            ->exists('events', 'id'),

                        FileUpload::make('receipt_path')
                            ->label('Comprovante de Pagamento (PIX)')
                            // Aceita PDF: é como boa parte dos bancos compartilha.
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'application/pdf'])
                            // Disco privado: comprovante bancário não pode ficar
                            // acessível por URL direta sem autenticação.
                            ->disk(config('femopror.uploads.disk'))
                            ->visibility('private')
                            ->directory('congress-receipts')
                            ->maxSize(4096)
                            ->required(),
                    ])->columns(2),

                Section::make('Envio de Documentos')
                    ->description('Anexe os relatórios oficiais da sua UMP em formato PDF.')
                    // Largura cheia: em meia tela a seção fica com ~430px, o
                    // repeater divide por 3, e sobram ~115px para o select —
                    // "Credencial dos Delegados" quebrava em três linhas e
                    // "Selecione uma opção" em duas.
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('documents')
                            ->relationship()
                            ->label('Documentos enviados')
                            ->hiddenLabel()
                            ->addActionLabel('Adicionar Documento')
                            ->schema([
                                Select::make('document_type')
                                    ->label('Tipo de Documento')
                                    // Lista em `CongressDocument::tipos()`: o
                                    // painel da federação lê a mesma.
                                    ->options(CongressDocument::tipos())
                                    ->native(false)
                                    // Tipo fora da lista é recusado pelo
                                    // próprio Select, que valida contra as
                                    // opções. Um `->in()` aqui seria linha
                                    // morta — verificado por mutação. Quem
                                    // guarda isso é
                                    // `DocumentosDoCongressoTest`, e é ele que
                                    // avisa se um dia deixar de valer.
                                    ->required(),

                                FileUpload::make('file_path')
                                    ->label('Arquivo (PDF)')
                                    ->acceptedFileTypes(['application/pdf'])
                                    ->disk(config('femopror.uploads.disk'))
                                    ->visibility('private')
                                    ->directory('congress-documents')
                                    ->maxSize(8192)
                                    ->required()
                                    ->columnSpan(2),
                            ])
                            ->columns(3)
                            ->defaultItems(1),
                    ]),

                Section::make('Delegação')
                    ->description('Seu nome já consta na lista. Remova a linha ou altere a categoria, caso não participe do congresso, e acrescente os demais participantes da sua UMP.')
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('delegates')
                            ->relationship()
                            ->label('Participantes')
                            ->hiddenLabel()
                            ->addActionLabel('Adicionar Participante')
                            ->schema([
                                /*
                                 * Atalho para quem já tem conta no portal.
                                 *
                                 * A UMP digitava nome e e-mail de cada jovem, e
                                 * errar uma letra no e-mail é o erro caro aqui:
                                 * `Delegate::booted()` casa delegado com conta
                                 * **pelo e-mail**, então o vínculo não fecha e a
                                 * pessoa não vê a própria inscrição no portal.
                                 * Escolhendo da lista, o e-mail vem da conta.
                                 *
                                 * **Só preenche.** Quem fecha o vínculo continua
                                 * sendo o e-mail, no model, então este atalho
                                 * não vira um segundo caminho para gravar
                                 * `user_id` — que é o que de fato dá acesso à
                                 * inscrição no portal.
                                 *
                                 * `dehydrated(false)` declara isso: o campo não
                                 * é coluna. Hoje ele não é a trava — o Eloquent
                                 * já descartaria a chave, que está fora do
                                 * `$fillable` de `Delegate` (verificado por
                                 * mutação). Quem guarda o comportamento é
                                 * `DelegadoComContaTest`.
                                 */
                                Select::make('conta_do_portal')
                                    ->label('Membro cadastrado no site')
                                    ->placeholder('Buscar por nome ou e-mail')
                                    ->helperText('Selecione para preencher os dados automaticamente. Se o participante ainda não tiver cadastro, preencha os campos abaixo.')
                                    // A igreja sai de `auth()`, nunca do
                                    // formulário: é o mesmo cuidado que tirou
                                    // `church_id` daqui.
                                    ->options(fn (Get $get) => static::membrosDaMinhaUmp($get('../../event_id')))
                                    ->searchable()
                                    ->native(false)
                                    ->dehydrated(false)
                                    ->live()
                                    ->afterStateUpdated(function ($state, Set $set) {
                                        $membro = static::membroDaMinhaUmp($state);

                                        if (! $membro) {
                                            return;
                                        }

                                        $set('name', $membro->name);
                                        $set('email', $membro->email);
                                    })
                                    // Sem igreja (o admin da federação entra
                                    // neste painel) não há lista de quem
                                    // escolher, e um select vazio só atrapalha.
                                    ->hidden(fn () => auth()->user()?->church_id === null)
                                    ->columnSpanFull(),

                                TextInput::make('name')
                                    ->label('Nome Completo')
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpan(2),

                                TextInput::make('email')
                                    ->label('E-mail')
                                    ->email()
                                    ->helperText('Para o delegado ter acesso ao portal e acompanhar sua inscrição')
                                    ->required()
                                    ->maxLength(255)
                                    /*
                                     * Ninguém entra na delegação tendo já se
                                     * inscrito sozinho pela página do evento: a
                                     * pessoa contaria duas vezes no painel e
                                     * **pagaria duas vezes** — a UMP paga o
                                     * lote com ela dentro, e ela já mandou o
                                     * PIX da inscrição individual.
                                     *
                                     * A regra fica **nesta linha**, e não no
                                     * repeater inteiro: erro de repeater não
                                     * tem onde ser desenhado, e o save era
                                     * recusado sem nada aparecer na tela (visto
                                     * no navegador). Aqui a mensagem cai no
                                     * campo da pessoa certa.
                                     *
                                     * E não em `mutateFormDataBeforeCreate()`:
                                     * repeater com `->relationship()` é salvo
                                     * depois do registro, pela relação, e seus
                                     * dados **não chegam** àquele hook — lá só
                                     * chegam `event_id` e `receipt_path`. Uma
                                     * trava escrita ali não roda.
                                     */
                                    ->rules([
                                        fn (Get $get): \Closure => function (string $attribute, $value, \Closure $fail) use ($get) {
                                            if (InscricaoDuplicada::individualDe($get('../../event_id'), $value)) {
                                                $fail('Este membro já realizou sua inscrição. Para evitar duplicidade, não será necessário inscrevê-lo nesta etapa.');
                                            }
                                        },
                                    ]),

                                Select::make('type')
                                    ->label('Categoria')
                                    ->options([
                                        'delegado' => 'Delegado',
                                        'visitante' => 'Visitante',
                                    ])
                                    ->default('delegado')
                                    ->native(false)
                                    ->required(),
                            ])
                            ->columns(3)
                            // Quem põe o presidente na lista é
                            // `CreateCongressSubscription::fillForm()`:
                            // repeater com `relationship()` ignora `default()`.
                            ->defaultItems(1),
                    ]),

                Section::make('⚠️ Feedback da Secretaria')
                    ->description('Leia o motivo da pendência antes de reenviar seus dados.')
                    ->schema([
                        Textarea::make('notes')
                            ->hiddenLabel()
                            ->disabled()
                            ->dehydrated(false)
                            ->columnSpanFull(),
                    ])
                    ->hidden(fn ($record) => blank($record?->notes)),
            ]);
    }

    /**
     * Quem já tem conta no portal e escolheu esta UMP no perfil.
     *
     * A igreja vem de `auth()`, não do formulário — listar por um id que
     * chegasse da tela deixaria o presidente enxergar (e preencher com) os
     * membros de outra UMP. `church_id` nulo, que é o caso do admin da
     * federação, devolve lista vazia em vez de todo mundo.
     *
     * Com um congresso escolhido, o rótulo **avisa quem já se inscreveu
     * sozinho** pela página do evento: incluir essa pessoa na delegação a faz
     * pagar duas vezes, e o envio é recusado depois. Melhor ela ver antes de
     * preencher o resto.
     *
     * @return array<int, string>
     */
    protected static function membrosDaMinhaUmp(mixed $eventId = null): array
    {
        $churchId = auth()->user()?->church_id;

        if ($churchId === null) {
            return [];
        }

        $eventId = filled($eventId) ? (int) $eventId : null;

        return User::where('church_id', $churchId)
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(function (User $u) use ($eventId) {
                // O e-mail no rótulo não é enfeite: numa UMP é comum ter dois
                // "João", e a lista sem ele obrigaria a escolher no chute.
                $rotulo = "{$u->name} ({$u->email})";

                if (InscricaoDuplicada::individualDe($eventId, $u->email)) {
                    $rotulo .= ' (já inscrito pelo site)';
                }

                return [$u->id => $rotulo];
            })
            ->all();
    }

    /** O membro escolhido, reconferido contra a própria UMP. */
    protected static function membroDaMinhaUmp(mixed $id): ?User
    {
        $churchId = auth()->user()?->church_id;

        if ($churchId === null || blank($id)) {
            return null;
        }

        return User::where('church_id', $churchId)->find($id);
    }
}
