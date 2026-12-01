# Site FEMOPROR

Portal da **Federação de Mocidades do Presbitério Oeste Rio-Grandense** (Mossoró/RN).
Um site público com a história, a diretoria, as UMPs locais e os materiais para download —
e, por trás dele, o sistema que recebe as **inscrições em eventos**: tanto a do jovem que se
inscreve sozinho quanto a **delegação oficial que cada UMP envia para o congresso**.

> **Este arquivo é o mapa do projeto.** Sempre que o código mudar de forma relevante
> (schema, regra de negócio, decisão de arquitetura), atualize-o na mesma tarefa — é ele que
> mantém o contexto entre sessões.

## Stack

PHP 8.4 · Laravel 13 · **Livewire 4** (componentes de arquivo único, com o prefixo `⚡`) ·
Filament 5 (dois painéis) · Tailwind 3 + Alpine · SQLite em dev · Hostinger em produção ·
**dompdf** (`barryvdh/laravel-dompdf`) para a lista de inscritos do congresso.

---

## Os três públicos

| Quem | Onde entra | O que faz |
|---|---|---|
| **Visitante / jovem** | Site público + `/dashboard` | Se inscreve em evento, acompanha o pagamento |
| **Presidente de UMP local** | Painel `/ump` | Envia a inscrição do congresso: comprovante, relatórios e delegação |
| **Diretoria da federação** | Painel `/area-da-diretoria` | Cadastra eventos, confere comprovantes, aprova inscrições |

Quem é quem sai de duas colunas em `users`: **`is_admin`** (diretoria) e
**`is_church_president`** (presidente local). `User::canAccessPanel()` responde **por
painel** — `admin` exige `is_admin`; `ump` exige admin ou `isChurchPresident()`.

> Isso já foi um bug grave: o método devolvia `is_admin` para os dois painéis, então o `/ump`
> ficava inacessível justamente para quem ele foi feito. O único contorno era promover o
> presidente local a admin da federação — que enxerga todas as igrejas, todos os comprovantes
> e a delegação de todo mundo. Coberto por `SegurancaTest`.

### `church_id` não é cargo — e por isso existe `is_church_president`

As duas coisas já foram a mesma coluna. **`users.church_id` é a igreja de que a pessoa faz
parte**, ela mesma escolhe em `/profile`, e serve para preencher as inscrições.
**`is_church_president` é o cargo**, marcado pela diretoria no `UserResource`, e é a única
coisa que abre o painel `/ump`.

Enquanto ter igreja bastava para entrar no `/ump`, expor esse campo no perfil daria a
qualquer jovem o poder de enviar a inscrição do congresso em nome daquela igreja. A migration
que separou as duas marcou como presidente quem já tinha igreja e não era admin, preservando
o acesso das contas existentes.

`is_admin` e `is_church_president` **não são mass assignable** de propósito (ver `#[Fillable]`
em `User`): são as duas colunas que decidem acesso a painel, e só o `UserResource` as grava.
`church_id` e `phone` são fillable porque pertencem ao usuário.

---

## Limites de requisição (rate limit)

O público se inscreve **em grupo, do wi-fi da igreja** — várias pessoas saem do mesmo IP ao
mesmo tempo. Os tetos são folgados para não barrar a galera no dia do evento, e ainda assim
pequenos demais para um script, que faz milhares de tentativas.

| Onde | Teto | Por quê |
|---|---|---|
| `POST /register` | 20/min por IP | Não havia nenhum: cada requisição virava uma conta, e o cadastro não exige verificação de e-mail |
| `POST /login` | 20/min por IP | O `LoginRequest` já conta 5 por e-mail+IP; este teto pega quem troca de e-mail a cada tentativa |
| `POST /forgot-password` | 5/min por IP | Cada pedido dispara um e-mail: sem teto dá para queimar a cota diária do SMTP |
| `POST /reset-password`, `PUT /password` | 10/min | Força bruta de token e de senha |
| `POST /confirm-password` | 6/min | Força bruta contra uma sessão já aberta |
| `POST /livewire/update` | 240/min por IP | Só vinha com `web`. É por ele que passam mount, mudança de campo e chamada de método (`AppServiceProvider::throttleLivewireRequests()`) |
| `salvarDados` / `enviarComprovante` | 10 / 5 min por usuário | Limite de gravação, dentro do componente |
| Upload temporário do Livewire | 60/min | Padrão do próprio Livewire |

Coberto por `AuditoriaSegurancaTest`, que também falha se alguma dessas rotas perder o
`throttle`.

## Padrão de segurança (seguir em todo formulário novo)

1. **Nada que decide permissão vem do cliente.** `church_id` e `status` da inscrição de
   congresso são definidos em `mutateFormDataBeforeCreate()`, a partir de `auth()->user()`.
   Campo `Hidden` do Filament **não protege nada**: o estado dele vive no Livewire e é
   adulterável por request forjada — dava para mandar `status: aprovado` e se autoaprovar.
2. **Método de componente Livewire é endereçável mesmo sem estar em tela.** Esconder o botão
   com `@auth` na view não protege; a trava tem que ser `abort_unless()` dentro do método.
3. **Todo escopo por igreja passa pelo `getEloquentQuery()`** do Resource — é por ali que o
   Filament também resolve o `{record}` do Edit, então a URL direta de outra UMP dá 404.
4. **Dinheiro é calculado no servidor.** Ver "O preço não vem do navegador".
5. **Comprovante e relatório não moram em disco público.** Ver "Arquivos privados".

---

## Modelo de dados

```
Church ──< Board            (a diretoria da UMP local; uma ativa por vez)
       ──< User             (presidente local: users.church_id)
       ──< Registration
       ──< CongressSubscription ──< Delegate ──o User
                                ──< CongressDocument

Event ──< Registration      (inscrição individual, pelo site)
      ──< CongressSubscription  (delegação, pelo painel /ump)

Download                    (materiais públicos; sem vínculo)
```

### Decisões que não são óbvias no schema

- **`events.is_congress`** decide se a página do evento oferece "Sou Visitante / Sou
  Delegado" e se ele entra na contagem do painel. Isso já foi
  `str_contains($title, 'congresso')`: renomear o evento desligava o fluxo inteiro em
  silêncio.
- **`registrations (event_id, user_id)` é unique.** A checagem de duplicidade só existia na
  view; duplo clique ou request forjada criavam linhas repetidas.
- **`registrations.amount_paid`** congela quanto o sistema cobrou naquela inscrição. É contra
  esse número que a tesouraria confere o comprovante — reajustar o preço do evento depois não
  pode mudar o que foi cobrado de quem já se inscreveu.
- **`delegates.user_id`** é o vínculo real com a conta; `delegates.email` continua existindo
  porque a UMP cadastra a delegação **antes** de o jovem criar o acesso. O e-mail funciona
  como vale: `User::booted()` fecha o vínculo quando a conta nasce, e `Delegate::booted()`
  fecha quando o delegado é cadastrado depois. Só com e-mail, trocar o endereço no perfil
  fazia a pessoa perder a própria inscrição de vista.
- **Uma inscrição de congresso por UMP por evento** — a trava é de aplicação
  (`CreateCongressSubscription`), não índice único: apagar uma inscrição levaria delegados e
  documentos junto em cascata, então não dá para deduplicar o histórico sem perder dado.
- **Uma diretoria ativa por igreja** — garantido por `Board::booted()`, que desativa as
  outras ao salvar. A home mostra `$church->boards->first()` e antes dependia da sorte.

---

## O preço não vem do navegador

Cada evento pode ter **perguntas personalizadas** (`events.custom_fields`), e uma opção pode
cobrar a mais: `Camisa M (+30,00)`.

`Event::customFieldDefinitions()` normaliza esse JSON e é a **única** fonte do que existe:
para cada campo devolve uma `key` estável, o texto da pergunta e as opções já separadas em
`label` + `surcharge`. O total sai de casar o rótulo escolhido com o acréscimo cadastrado.

Duas armadilhas que isso resolve:

- **O acréscimo era extraído por regex da resposta que o cliente devolvia.** Como
  `custom_answers` é propriedade pública do componente, dava para mandar qualquer texto,
  forjar um valor menor, gerar o PIX com esse valor e pagar a menos. Hoje a resposta é
  validada com `Rule::in()` contra as opções do evento.
- **A separação das opções não é `explode(',')`.** A vírgula decimal mora dentro dos
  parênteses: `M (+30,00)` virava duas opções, "M (+30" e "00)", e os 30 reais sumiam sem
  aviso. `Event::parseOptions()` divide só nas vírgulas fora de parênteses.

**As respostas são indexadas pela `key` no formulário e pelo texto da pergunta no banco.** No
`wire:model`, pergunta com ponto virava aninhamento de array e pergunta com aspas quebrava o
HTML; no banco, o texto é o que o painel e o dashboard exibem.

### O construtor de formulário

`App\Filament\Schemas\ConstrutorDePerguntas` é o repeater de perguntas, em **um lugar só**,
usado pelo cadastro de evento (`events.custom_fields`) e pelos modelos
(`form_templates.fields`). As duas telas guardam a mesma estrutura, e é isso que permite
carregar um modelo copiando o JSON. Duas cópias divergiriam no primeiro campo novo, e aí o
modelo geraria pergunta que o evento não sabe ler.

Cada pergunta tem: texto, **tipo** (`Event::tiposDePergunta()` — texto curto, texto longo,
lista suspensa, escolha única, múltipla escolha, envio de arquivo), **ajuda**, **obrigatória**,
**imagem** e, nos tipos com lista, as **opções**.

#### Rótulo e valor são campos separados

As opções eram **uma string** com o preço dentro de parênteses: `Futsal(R$5,00)`. Três
problemas, todos reais:

1. **O preço virava parte do nome.** Ficava `"Futsal(R$5,00)"` gravado na resposta e assim na
   coluna do gráfico do painel.
2. **Quebrava na vírgula do decimal** — `M (+30,00)` virava duas opções e os 30 reais sumiam.
3. **Reajustar o preço renomeava a opção**, e como os gráficos agrupam pelo texto, o
   histórico se partia em duas colunas.

Hoje é `[{label, surcharge}]`. **`Event::normalizeOptions()` lê os dois formatos**, e não por
indecisão: o conversor roda à mão, com backup, então entre o deploy e a conversão o banco tem
os dois convivendo. Ler só o novo deixaria todo evento existente sem opção nenhuma — sem
validação e sem preço — até alguém lembrar de rodar o comando.

```bash
php artisan femopror:migrar-perguntas --dry-run
```

Converte perguntas **e respostas já gravadas**: `"Futsal(R$5,00)"` vira rótulo `Futsal` +
valor 5,00, e a resposta de quem já se inscreveu é reescrita junto. Sem isso a resposta antiga
deixaria de casar com a opção nova e o gráfico racharia em duas colunas para a mesma coisa.
Pede backup, é idempotente, e lista os rótulos **suspeitos** — parêntese com número mas sem
`R$` nem `+` pode não ser preço (`Camiseta (tamanho 2)` já era lido como R$ 2,00 antes disto;
o conversor só torna isso visível).

> `EditEvent::mutateFormDataBeforeFill()` converte o **formato** ao abrir a tela, porque
> repeater ligado a uma string quebra o Edit de todo evento anterior ao conversor. Ali o
> rótulo vem **intacto**: limpar sem mexer nas respostas é exatamente o que racha o gráfico.

#### Modelos de formulário

`form_templates` + `FormTemplateResource`. O conjunto do congresso era uma classe PHP — mudar
uma palavra exigia deploy. Agora é linha no banco, semeada por migration, que a diretoria
edita sozinha.

No cadastro de evento: **"Carregar modelo"** e **"Salvar como modelo"**. Carregar **copia** o
JSON; a partir dali os dois são independentes. É o que se quer: evento que já recebeu
inscrição não pode mudar de pergunta porque alguém editou um modelo.

#### Pergunta do tipo arquivo

A resposta é o **caminho**, em disco privado (`respostas/`) — é documento da pessoa
(autorização de menor, ficha médica), da mesma natureza do comprovante bancário, e sai só por
URL assinada.

- Usa o `<x-campo-comprovante>` (agora com a prop `campo`), não um `<input>` solto: é ele que
  tem os guardas contra falha silenciosa de upload.
- A validação muda conforme o estado: arquivo recém-escolhido é validado como arquivo; depois
  de gravado o que resta é o caminho, e aplicar `file` nele reprovaria quem só voltou para
  corrigir o telefone. Voltar para alterar dados **não apaga** o anexo.
- **Fica fora dos gráficos** do Acompanhamento: seria uma coluna de altura 1 por inscrito,
  com o caminho de um documento pessoal numa tela que é só de números.
- **Na exibição vira link, nunca caminho.** `Registration::respostasParaExibicao()` é a única
  implementação disso, usada por "Minhas inscrições", pela página do evento e pelo painel da
  diretoria. Sem ela, as três telas imprimiam `respostas/xY3k….pdf` — inútil para quem quer
  abrir o documento e expondo o nome interno do arquivo. O rótulo acompanha o tipo: *Ver PDF
  enviado*, *Baixar foto enviada (HEIC)* (o navegador não abre HEIC, e sem o aviso a
  tesouraria clica e acha que corrompeu) ou *Ver arquivo enviado*.

  > O tipo vem das definições do evento, casadas pelo **texto da pergunta** — que é como
  > `custom_answers` é indexado. Pergunta renomeada depois não tem definição para consultar,
  > então há o reforço pelo prefixo `respostas/`; sem ele a resposta órfã voltaria a aparecer
  > como caminho.

  > No painel, isso **não** cabe num `KeyValue`, que só imprime texto. É um `Placeholder` com
  > `HtmlString`, e por isso pergunta e resposta passam por `e()`: as duas são texto digitado
  > pelo público.

#### Páginas do formulário

`events.form_pages` (`[{title, description}]`) + `custom_fields[].page` apontando para um
índice. **A primeira página é sempre "Seus dados"** e não vem do cadastro: nome, e-mail,
WhatsApp e igreja existem em todo evento, e sem eles a inscrição não identifica ninguém. O
que a diretoria cadastra são as páginas seguintes.

Sem páginas cadastradas, é tela única — o formulário de antes, sem conversão nenhuma. É por
isso que a coluna é separada em vez de `custom_fields` virar `[{página, perguntas[]}]`: essa
forma é lida pelo formulário público, pelos gráficos, pelos modelos e pelo conversor, e mudar
os cinco obrigaria a migrar o que já está gravado.

- **Pergunta apontando para página inexistente cai na primeira.** A diretoria apaga a página
  e esquece a pergunta; ela fica no lugar errado, mas aparece. Pergunta invisível é resposta
  que nunca chega, e ninguém descobre até o dia do evento.
- **A validação ao avançar é só da página atual.** Validar tudo a cada passo mostraria erro de
  campo que a pessoa ainda não viu; validar nada furaria o obrigatório. `salvarDados()`
  revalida o formulário **inteiro** no fim, que é onde a gravação acontece — por isso forjar
  `pagina` não contorna nada (coberto por `AuditoriaSegurancaTest`).
- **Clicar num passo só volta.** Pular adiante pelo indicador contornaria a validação.
- **"Alterar dados" é tela única**, sem paginação: `salvarDados()` regrava `custom_answers`
  inteiro, então o que não estivesse em tela seria gravado em branco — quem voltasse só para
  corrigir o telefone perderia as outras respostas.

> **A página corrente é propriedade, não derivada do banco** — e é a única exceção à regra.
> Até salvar não existe inscrição de onde derivar; se a aba morrer aqui, a pessoa recomeça o
> formulário, que é o que já acontecia quando ele era uma tela só. O que não pode morrer é o
> que já foi gravado, e a etapa macro (preenchimento × pagamento) continua saindo da inscrição.

#### O indicador de etapas

`<x-etapas-inscricao>` recebe as páginas e mostra o caminho inteiro, com ✓ no concluído. Duas
apresentações, e não é enfeite: **no celular a lista não cabe** — quatro passos dão ~580px numa
tela de 375px, e rolagem lateral é um padrão que quase ninguém percebe (a pessoa veria
"1 Seus dados 2 Inform…" e concluiria que são dois). Abaixo de `lg` vira
**"Passo 2 de 4 · Informações adicionais"** com barra de progresso, em 34px de altura.

Não aparece quando há um passo só: evento gratuito de página única não tem o que indicar.

#### Duas perguntas com o mesmo texto se sobrescrevem

A resposta é gravada com o texto da pergunta como chave (`$saida[$campo['question']]`), então
a segunda apaga a primeira **em silêncio**. Era improvável enquanto o cadastro era manual e
penoso; com o construtor, vira questão de tempo — por isso o `->distinct()` no campo.

### Pergunta obrigatória

`custom_fields[].required` (toggle no cadastro do evento). **Ausente significa opcional**, para
evento já cadastrado não mudar de comportamento por causa de uma chave nova no JSON.

Toda pergunta personalizada era `nullable`, sem como mudar. Serve para "qual o tamanho da sua
camisa?", mas não para "possui alguma restrição alimentar?" — essa a cozinha precisa saber
antes, e em branco só se descobre no dia.

- **Checkbox vazio chega como array vazio, não como `null`:** `required` não pega isso,
  `min:1` pega.
- A mensagem cita o texto da pergunta. Sem isso sairia *"O campo respostas.0-voce-vai-como é
  obrigatório"*, que não diz nada para quem está se inscrevendo.

### Formulário padrão do congresso

`App\Support\PerguntasPadraoDoCongresso` guarda as perguntas que todo congresso faz, e o
cadastro de evento tem o botão **"Usar perguntas padrão do congresso"** que as despeja no
repeater. Elas viram `custom_fields` comuns — **não existe caminho paralelo de renderização**,
então validação, cálculo de acréscimo e os gráficos do painel continuam valendo de graça.

O atalho existe porque, redigitadas a cada ano, as perguntas saíam com o texto um pouco
diferente — e os gráficos agrupam **pelo texto da pergunta**, então comparar um congresso com
o do ano anterior deixava de funcionar.

**O que deliberadamente NÃO está no padrão:** nome, e-mail, WhatsApp e igreja. Os quatro já
são campos fixos e vêm pré-preenchidos do cadastro da pessoa. Repeti-los faria o participante
responder duas vezes e gravaria a igreja em dois lugares — e é `registrations.church_id` que
alimenta o gráfico "inscritos por igreja".

> "Diretoria ou secretário (FEMOPROR)" tem parênteses, que é como o sistema marca acréscimo
> (`Camisa M (+30,00)`). É seguro: `parseOptions()` só lê acréscimo de parênteses **com
> dígitos**.

### A categoria do congresso é pergunta, não bifurcação

Existia uma tela "Escolha sua categoria" antes do formulário, com "Sou Visitante" e "Sou
Delegado" — e o segundo botão mandava para o `/ump`, que é painel de **presidente de UMP**. O
jovem delegado comum tomava 403 e simplesmente não se inscrevia.

Agora todo mundo preenche o mesmo formulário e declara a categoria numa pergunta. O `/ump`
segue para o que é da UMP: comprovante, relatórios, delegação oficial e diretoria.

> A propriedade pública `$isVisitor` saiu junto. Virar resposta foi ganho de segurança: como
> resposta ela é validada com `Rule::in()` contra as opções do evento, coisa que um booleano
> público nunca esteve. O inventário de propriedades públicas em `AuditoriaSegurancaTest`
> acompanha.

---

## Arquivos privados

| Vai para o disco `local` (privado) | Vai para o disco `public` |
|---|---|
| Comprovante de PIX da inscrição (`receipts/`) | Imagem de capa do evento |
| Comprovante da UMP (`congress-receipts/`) | Foto da diretoria |
| Relatórios da UMP (`congress-documents/`) | Materiais de download |

Tudo isso morava no disco público, acessível por URL direta sem autenticação: comprovante
bancário, relatório de tesouraria e lista de delegados.

O disco `local` só é servido com **URL assinada** (`ServeFile` do Laravel). O driver local não
sabe gerar essa URL sozinho — quem ensina é `AppServiceProvider::enableTemporaryUrlsForPrivateFiles()`,
que aponta `temporaryUrl()` para a rota `storage.local`. Sem esse callback, `temporaryUrl()`
lança exceção e o Filament cai de volta no `url()` público.

Links gerados valem **30 minutos**. É um link não adivinhável e que expira, não uma
autorização por usuário — quem receber o link dentro da janela abre o arquivo. Se um dia isso
não bastar, o passo seguinte é uma rota própria que confira o dono do registro.

---

## Módulos

### Site público — `/`
`⚡home-page.blade.php`. Três consultas, uma por bloco: eventos publicados, downloads ativos
e igrejas da federação com a diretoria ativa.

A ordenação das igrejas ignora o prefixo ("Igreja Presbiteriana do Planalto" ordena por
"planalto") e vive em `Church::sortableName()`, em PHP. Era um `orderByRaw` com cinco
`REPLACE` aninhados escrito dentro do Blade.

**A diretoria da federação vem de `config/femopror.php`**, não do banco: a tabela `boards`
pertence a uma `Church`, e não existe um registro de igreja para a federação em si. Os sete
nomes estavam em HTML no meio da página. A virada de ano é editar uma lista.

Menu: os links somem abaixo de `lg` e viram sanfona. Antes eram quatro links e um botão num
`flex gap-8` sem nenhum breakpoint — no celular a barra estourava.

### Página do evento — `/eventos/{id}`
`⚡event-show.blade.php`. Faz o trabalho pesado do site.

#### A inscrição acontece em duas etapas

```
① Seus dados   salvarDados()        valida e SALVA, com o valor congelado
② Pagamento    enviarComprovante()  mostra o PIX desse valor e recebe o comprovante
```

**A inscrição é salva ANTES do pagamento.** É a decisão central da tela. Pagar pelo celular
é sair do navegador e abrir o app do banco — e o navegador muitas vezes descarta a aba que
ficou para trás. Se nada estivesse salvo, a pessoa pagava, voltava para um formulário
vazio, e a tesouraria recebia um PIX sem inscrição nenhuma.

Por isso **a tela não guarda "em que etapa estou" numa propriedade: ela pergunta ao banco.**
Tem inscrição esperando comprovante? Etapa 2. Reabrir a página, trocar de aparelho ou voltar
por "Minhas inscrições" (que tem o botão "Pagar e enviar comprovante") cai no lugar certo
sem código extra. A única propriedade de etapa é `$editando`, para quando a pessoa volta do
pagamento para alterar os dados.

- **O QR sai do valor SALVO** (`amount_paid`), nunca do total da tela. Na versão anterior o
  QR ficava ao lado do formulário e podia ser gerado antes de escolher as modalidades — e
  continuar cobrando o valor antigo depois. Agora mudar a escolha exige "Alterar dados" e
  salvar de novo, e o QR acompanha.
- **"Alterar dados" só existe enquanto não há comprovante** (`Registration::isAwaitingReceipt()`).
  Depois dele, mudar a modalidade mudaria o valor de um PIX já pago. A trava está nos
  métodos, não só no botão.
- **O comprovante pode ser TROCADO enquanto a tesouraria não confirma**
  (`Registration::canReplaceReceipt()`, ou seja, `pending` + já tem arquivo). Quem mandou o
  print errado precisava falar com a diretoria. Trocar apaga o arquivo antigo do
  armazenamento e **não reenvia o e-mail** — seria ruído, não é inscrição nova. Depois de
  confirmado não dá mais: o valor já foi conferido contra aquele arquivo.
- **A gravação do comprovante confirma o estado que a tela viu** (`pending` + mesmo arquivo de
  antes). Duas abas enviando juntas, ou uma troca disparada depois de a tesouraria já ter
  confirmado, param aí e o arquivo recém-enviado é descartado.
- **Comprovante aceita PNG, JPG e PDF.** A regra era `image`, e vários bancos compartilham o
  comprovante em PDF — quem só tinha o PDF não conseguia concluir a inscrição. Vale nos três
  lugares: página do evento, painel da diretoria e painel da UMP.
- **O participante vê o próprio comprovante** por `Registration::receiptUrl()`, um link
  assinado de 30 minutos, na página do evento e em "Minhas inscrições". Como o arquivo mora em
  disco privado, antes só a tesouraria enxergava — a pessoa não tinha como nem conferir qual
  arquivo tinha mandado.
- **Enviar o comprovante NÃO exige inscrições abertas.** Quem salvou antes de fecharem ainda
  precisa conseguir pagar.
- **Nada a pagar, uma etapa só:** com total zero, `salvarDados()` já conclui e manda o e-mail.
- O comprovante só grava se a inscrição ainda estiver sem ele (`whereNull('receipt_path')`):
  duas abas enviando juntas não sobrescrevem uma à outra.
- A inscrição é sempre buscada pelo **usuário autenticado** (`inscricao()`): nenhum id vem do
  navegador, então não há como anexar comprovante na inscrição de outra pessoa.
- `mount()` recusa evento em **rascunho** com 404. Encerrado e "ainda vai abrir" mostram o
  painel de aviso — a não ser que a pessoa já tenha inscrição salva.
- Rate limit de 10 gravações / 5 min por usuário, e o índice único como última linha contra
  corrida.
- Telefone entra com máscara e é normalizado para dígitos antes de gravar.

#### O status da inscrição é derivado

`payment_status` sozinho deixou de dizer muito: "pendente" pode ser "ainda nem pagou" ou
"pagou e mandou o comprovante". `Registration::statusKey()` combina a coluna com a presença
do comprovante e o valor — **sem coluna nova**:

| `statusKey()` | Quando | Rótulo |
|---|---|---|
| `aguardando_comprovante` | pendente, sem comprovante, evento exige | Aguardando comprovante |
| `aguardando_pagamento` | pendente, sem comprovante, evento não exige | Aguardando pagamento |
| `em_analise` | pendente, com comprovante | Comprovante em análise |
| `gratuita` | valor zero | Inscrição confirmada |
| `pago` / `cancelada` | `paid` / `failed` | Pagamento confirmado / Cancelada |

Painel do participante, página do evento e a tabela da tesouraria usam os mesmos
`statusLabel()` e `statusColor()`. A tabela ganhou o filtro **Com / Sem comprovante** — é o
"o que tem para conferir?" do dia a dia — e o "Confirmar Pagamento" avisa quando a inscrição
ainda não tem comprovante anexado.

`Event::requiresReceiptFor($valor)` pergunta sobre o **valor da inscrição**, não o preço
base: um evento de base gratuita pode cobrar pelas modalidades escolhidas.

**PIX:** `App\Support\PixPayload` monta o BR Code (EMV®QRCPS + CRC-16/CCITT-FALSE) a partir de
`config/femopror.php`. Chave, tesoureiro e cidade estavam escritos na view.

> O **QR Code ainda é gerado por `api.qrserver.com`**, um serviço externo. O payload não
> carrega segredo (a chave PIX é mostrada na própria página), então o problema é só de
> dependência: se o serviço cair, o QR não aparece — por isso o `onerror` deixa o copia-e-cola
> visível. Gerar local exigiria uma lib de QR; não foi feito para não entrar uma dependência
> que não dá para validar de ponta a ponta aqui, e um QR de pagamento errado é caro.

### O funil de quem chega pela página do evento

A pessoa cai na Copa pelo Instagram, decide se inscrever e **não tem conta**. Esse é o
caminho principal do site, e ele estava quebrado: a página do evento tinha um botão só,
apontando para `/login` sem levar nada, e o `intended()` do Laravel não tinha o que ler na
sessão — a pessoa entrava e caía no `/dashboard`, tendo que achar o evento de novo.

Agora a página do evento mostra **dois caminhos** ("Criar minha conta" e "Já tenho conta"),
os dois com `?redirect=/eventos/{id}`. `App\Support\IntendedUrl` grava isso na sessão no
`create()` dos dois controllers, e o `store()` de ambos volta por `intended()` — o cadastro
tinha um `redirect(dashboard)` fixo que ignorava tudo.

**Só caminho relativo é aceito** (`IntendedUrl::sanitize()`). `?redirect=https://evil.com` num
link que sai do nosso domínio é open redirect clássico: parece confiável, e joga a pessoa
numa cópia da tela de login em outro servidor. `//evil.com` e `/\evil.com` também são
recusados — os dois viram domínio externo no navegador.

Trocar entre "entrar" e "criar conta" preserva o destino, e o subtítulo muda para avisar que
ela volta para a inscrição.

### Arquivos enviados: Cloudflare R2 em produção

`config('femopror.uploads.disk')` é o **único** lugar que decide onde o comprovante cai:
`local` em desenvolvimento, `r2` em produção. Nenhum código sabe qual é — todos os
`FileUpload` do Filament e o `store()` da inscrição leem dali.

R2 é S3-compatível, então usa o driver `s3` com `region: auto`, `use_path_style_endpoint` e o
endpoint da conta. O bucket é **privado**: o acesso sai por URL assinada de 30 minutos, que o
R2 suporta nativamente (no disco `local` quem gera é o callback do `AppServiceProvider`).

> **Trocar o disco não move o que já foi enviado.** Os arquivos antigos ficam no disco
> anterior e o painel passa a procurá-los no lugar errado — comprovante sumido, sem erro na
> tela. Rode `php artisan femopror:migrar-arquivos local r2` (tem `--dry-run`) **antes** de
> virar a chave. O comando copia, não move: o original fica até você conferir.

`php artisan femopror:testar-r2` valida a conexão do jeito que o sistema usa: grava, lê,
**gera o link assinado e baixa por ele**, e confere que o bucket não responde sem assinatura.
Testar só a escrita não serve — se o upload funciona mas a URL assinada não, o botão "Ver
PIX" aparece no painel e quebra na hora de usar. O comando traduz os erros mais comuns do R2
(chave errada, bucket inexistente, endpoint com o bucket no fim, token sem permissão).

**O disco desliga o checksum automático do SDK** (`request_checksum_calculation` e
`response_checksum_validation` em `when_required`). Desde a versão 3.3xx o SDK da AWS manda
`x-amz-checksum-crc32` em todo upload, e o R2 devolve um "NotImplemented" genérico que não dá
nenhuma pista da causa. A integridade continua garantida pela assinatura SigV4.

### E-mails de inscrição

Dois, e são momentos diferentes:

| Quando | Classe | O que diz |
|---|---|---|
| A pessoa envia a inscrição | `InscricaoRecebida` | "chegou aqui, a tesouraria vai conferir o PIX" |
| A tesouraria clica em "Confirmar Pagamento" | `InscricaoConfirmada` | "sua vaga está garantida" |

Os dois saem por **`App\Support\SafeMail`**, que engole a falha e manda para o log. A razão é
específica: quando o e-mail sai, **a inscrição já está gravada**. Deixar a exceção subir
transformaria "não avisamos por e-mail" em "a pessoa levou erro na tela e achou que não se
inscreveu" — e ela tentaria de novo, agora esbarrando no índice único. No painel, a
notificação avisa a tesouraria quando o envio falhou, para não achar que a pessoa foi
notificada.

Envio é **síncrono** (sem fila): é um e-mail por inscrição, e uma fila em hospedagem
compartilhada precisaria de worker por cron. Por isso `MAIL_TIMEOUT=10` — um SMTP travado
sem timeout segura a tela de inscrição até o PHP morrer.

Layout em `resources/views/emails/`: tabela e estilo inline de propósito. Gmail e Outlook
descartam `<style>` no head e ignoram flexbox.

### Perfil — `/profile`

Além de nome, e-mail e senha, guarda **igreja** e **WhatsApp**. Os dois são opcionais e
existem por um motivo prático: eram pedidos de novo a cada inscrição, sempre iguais.

O cadastro segue curto de propósito (nome, e-mail, senha) — pedir tudo na porta de entrada
espanta gente. O perfil é onde a pessoa completa depois, e o dashboard mostra um aviso
discreto enquanto faltar algo.

O fluxo fecha nos dois sentidos:

- `⚡event-show` **preenche** o formulário com o que está na conta (`mount()`);
- quem se inscreve com o perfil ainda em branco tem o perfil **completado** ao final
  (`guardarNoPerfil()`), mas só o que estava vazio — sobrescrever a igreja que a pessoa
  escolheu seria mexer no cadastro dela sem pedir. Coberto por `PerfilTest`.

A inscrição continua guardando a própria cópia de igreja e telefone: é o dado daquele evento,
naquele dia, e não muda se a pessoa editar o perfil depois.

### Painel do participante — `/dashboard`
`DashboardController`. Mostra as inscrições individuais e as delegações.

> Isto era uma closure na rota que carregava `with('congressSubscription.church')` sobre uma
> relação que o model **não definia**: todo delegado de verdade tomava 500 ao abrir o painel.
> Só não aparecia porque quem não é delegado nunca disparava o eager load. Regressão coberta
> por `PainelParticipanteTest`.

`verified` saiu do middleware: `User` não implementa `MustVerifyEmail`, então o middleware
passava direto — parecia uma proteção que não existia. **Ninguém verifica e-mail neste site**,
e `MAIL_MAILER=log` significa que nem recuperação de senha sai.

### Painel `/ump` (Filament)

Duas telas, as duas escopadas na igreja do usuário.

**Inscrição - Congresso.** Evento, comprovante, documentos e delegação da própria UMP. Escopo
por `getEloquentQuery()`. Depois de **aprovada**, fica somente leitura
(`CongressSubscription::isEditableByChurch()`) — mexer no comprovante ou na delegação
reescreveria o que a secretaria já conferiu. Sem exclusão, nem individual nem em massa:
apagar leva delegados e documentos em cascata.

#### Os tipos de relatório são tabela, não código

`congress_document_types` + `CongressDocumentTypeResource` (painel da diretoria, grupo
"Inscrições"). Semeada pela migration com os sete tipos atuais: Credencial dos Delegados,
Relatório de Atas, do Presidente, de Tesouraria, Financeiro, Estatístico e **Cadastro da
Nova Diretoria**.

Era um array em `CongressDocument::tipos()`, então acrescentar um relatório exigia deploy —
mesma história dos modelos de formulário, que eram uma classe PHP e viraram linha no banco
pelo mesmo motivo: é a diretoria que decide o que a UMP precisa enviar, e isso muda de ano
para ano.

- **A chave não muda depois de criada.** É ela que vai para
  `congress_documents.document_type`. É gerada do nome na criação
  (`chaveParaRotulo()`, com sufixo numérico em caso de colisão), não é campo do formulário, e
  na edição aparece desabilitada. Renomeá-la deixaria os documentos já enviados órfãos.
- **Desativar é o caminho para tirar da lista**, não apagar: o documento enviado antes
  continua no banco e precisa de rótulo. Por isso `tipos()` devolve só os ativos e
  `tipoLabel()` consulta todos. Apagar um tipo **em uso** é recusado na listagem.
- **A lista é memorizada no container**, uma consulta por requisição, e derrubada por
  `CongressDocumentType::booted()` ao salvar. Em propriedade estática ela sobreviveria ao fim
  do teste enquanto o banco é revertido, e o teste seguinte leria uma lista que já não
  existe.

**A lista estava em dois lugares e só um deles era uma lista.** O `/ump` tinha as opções
escritas no `Select`; o painel da federação imprimia a chave crua em caixa alta
(`strtoupper()`), então a secretaria lia **`TESOURARIA`** no meio de um formulário em
português — e leria `ESTATISTICO`, sem acento, no primeiro tipo novo. Acrescentar um tipo e
esquecer o outro lado não quebra nada: só mostra errado, e para quem não cadastrou.

- **`tipoLabel()` devolve a própria chave quando ela não está na lista.** Documento gravado
  antes de um tipo ser renomeado continua no banco; sem o fallback seria `match` sem
  `default`, que derruba a tela inteira no primeiro registro antigo.
- **Tipo fora da lista é recusado pelo próprio `Select`**, que valida contra as opções — um
  `->in()` explícito ali é linha morta (verificado por mutação: removê-lo não quebra teste
  nenhum). Quem guarda o comportamento é `DocumentosDoCongressoTest`.
- A seção é **`columnSpanFull()`**: em meia tela ela fica com ~430px, o repeater divide por 3,
  e sobram ~115px para o select — "Credencial dos Delegados" quebrava em três linhas.

> O repeater de documentos **abre sem nenhuma linha** no Create, e não é escolha: repeater com
> `->relationship()` é hidratado pela relação e ignora `defaultItems()`/`default()`, a mesma
> armadilha que obrigou o presidente a entrar na delegação pelo `fillForm()`. Ou seja, a UMP
> clica "Adicionar Documento" uma vez por relatório.

**A delegação já abre com o próprio presidente na lista.** Ele vai ao congresso como qualquer
outro, mas precisava se digitar — e, esquecendo, ficava de fora da delegação que ele mesmo
enviou: sumia da contagem da secretaria e do painel. O e-mail preenchido é o da conta, e isso
basta para o vínculo, porque `Delegate::booted()` casa delegado com usuário por e-mail.

#### "Já tem conta no site?" — o atalho que preenche nome e e-mail

Cada linha da delegação tem um select com **quem já tem conta e escolheu esta UMP no perfil**
(`users.church_id`). Escolhendo, nome e e-mail vêm da conta; quem ainda não tem conta
continua sendo digitado à mão — que é o caso normal, a UMP manda a delegação antes de os
jovens criarem acesso.

O ganho não é digitar menos. **Errar uma letra no e-mail é o erro caro aqui:** o vínculo é
fechado por e-mail, então ele não fecha, e a pessoa não vê a própria inscrição no portal —
nem ela nem a UMP descobrem até alguém reclamar.

- **A igreja sai de `auth()`, nunca do formulário** (`membrosDaMinhaUmp()`). Listar por um id
  vindo da tela deixaria o presidente enxergar os membros de outra UMP, e a lista de quem é
  de cada igreja não é dele. `church_id` nulo — o admin da federação, que também alcança este
  painel — devolve lista vazia em vez de todo mundo, e o select some da tela.
- **O id escolhido é reconferido contra a própria UMP** antes de preencher
  (`membroDaMinhaUmp()`): ele viaja no estado do Livewire como `status` e `church_id` já
  viajaram.
- **O e-mail entra no rótulo** (`Bernardo (b@b)`). Não é enfeite: no banco de desenvolvimento
  já há três "Bernardo" na mesma igreja, e sem o e-mail a escolha é no chute.
- **O atalho só preenche.** Quem define `user_id` continua sendo o e-mail gravado, no model —
  assim ele não vira um segundo caminho para gravar a coluna que dá acesso à inscrição. O
  `dehydrated(false)` declara isso, mas **não é a trava**: a chave já seria descartada por
  estar fora do `$fillable` de `Delegate` (verificado por mutação). Quem guarda o
  comportamento é `DelegadoComContaTest`, que troca o e-mail depois de escolher da lista e
  confere que o vínculo seguiu o e-mail.

> A seção da Delegação é `columnSpanFull()` pelo mesmo motivo da de documentos: em meia tela
> os três campos ficam estreitos demais.

#### A mesma pessoa pelos dois caminhos — `App\Support\InscricaoDuplicada`

O congresso recebe gente por dois caminhos que não se falavam: a **delegação** pelo `/ump` e
a **inscrição individual** pela página do evento. Dava para entrar pelos dois, e aí:

- o painel conta a pessoa **duas vezes** — `CongressStatsWidget` soma
  `delegados + visitantes da UMP + inscritos pelo site`;
- ela **paga duas vezes**: a UMP paga o lote com ela dentro, e ela já mandou o PIX da
  inscrição individual.

As duas pontas perguntam ao mesmo lugar, com a mesma regra de casamento (**conta ou
e-mail** — a UMP cadastra a delegação antes de o jovem criar o acesso, então nem todo
delegado tem `user_id`). Duas implementações divergiriam, e o sintoma seria uma ponta barrar
e a outra deixar passar, que é o furo de hoje.

| Onde | O que acontece |
|---|---|
| Lista "Já tem conta no site?" | o rótulo vira *"Fulano (email) — já se inscreveu pelo site"* |
| Envio da delegação (Criar e Editar) | recusado, com a mensagem **no campo de e-mail daquela linha** |
| Página do evento | painel *"Sua UMP já te inscreveu"* no lugar do formulário, e `salvarDados()` recusa |

Três coisas que custaram para descobrir:

- **A trava do `/ump` não pode morar em `mutateFormDataBeforeCreate()`.** Repeater com
  `->relationship()` é salvo **depois** do registro, pela relação, e seus dados são retirados
  do `$data` que chega ao hook — lá chegam só `event_id` e `receipt_path` (instrumentei o
  hook para imprimir as chaves). Uma trava escrita ali não roda, e nenhum teste de "não
  gravou" acusa, porque o save falha por outro motivo.
- **Erro de repeater não tem onde ser desenhado.** Com a regra no repeater inteiro, o save
  era recusado e **nada aparecia na tela** — recusa silenciosa, que é o pior resultado. A
  regra vive no `TextInput` do **e-mail**, e a mensagem cai na linha da pessoa certa.
- **O recorte é por evento.** Inscrição numa Copa não diz nada sobre o congresso, e delegado
  do congresso passado não é delegado deste.

> **Duplicidade que já está no banco não é desfeita pela tela.** Quem já tem inscrição
> individual continua vendo a dela na página do evento: o dinheiro já se moveu, e sumir com
> ela seria pior. Desfazer é caso para a secretaria.

É **preenchimento, não imposição**: dá para apagar a linha, porque há presidente que organiza
sem ir. Forçar no save desfaria a escolha sem avisar.

> Fica em `CreateCongressSubscription::fillForm()`, e não num `->default()` no repeater:
> **repeater com `->relationship()` é hidratado pela relação e ignora o `default()`** — a
> lista nascia com uma linha em branco. Na edição o `fillForm` do `EditRecord` é outro, então
> abrir a inscrição não acrescenta o presidente de novo.

**`congress_subscriptions.submitted_by`** guarda **quem enviou**. A tabela tinha só a igreja:
a secretaria sabia de qual UMP veio, mas não com quem falar sobre uma pendência. Deduzir pelo
presidente atual não serve — a presidência troca, e o histórico passaria a atribuir inscrição
antiga a quem nem era presidente na época. Por isso inscrição anterior à coluna aparece como
*"Não registrado"* no painel, em vez de um chute.

É fillable como `church_id` e `status`, e a proteção é a mesma dos três:
`mutateFormDataBeforeCreate()` **sobrescreve** com `auth()->id()` antes de gravar. A trava
testável é a **ausência dos três no schema do formulário**
(`assertFormFieldDoesNotExist`) — ver a nota sobre `->set('data.…')` não simular adulteração.

**Minha Diretoria** (`App\Filament\Ump\Pages\MinhaDiretoria`). Os nomes da diretoria local,
que aparecem na página pública da igreja. Antes existia só no painel da federação: a UMP
mandava os nomes por fora e alguém da diretoria digitava.

- **É uma página, não um Resource com listagem.** Uma UMP tem uma diretoria atual. Uma
  listagem convidaria a criar várias e exporia o `is_active`, que é justamente o que a home
  usa para escolher qual mostrar (`$church->boards->active()`). Salvar de novo **atualiza** a
  existente; não cria uma segunda.
- **`church_id` e `is_active` não são campos do formulário** e são definidos no `save()` a
  partir de `auth()`. Vale o padrão de segurança do projeto — foi com dois `Hidden` que a
  inscrição de congresso deixou forjar `status` e `church_id`.
- A busca da diretoria já filtra por `church_id`: é isso que impede carregar (e depois
  sobrescrever) a diretoria de outra UMP. **Tirar esse filtro é a falha que o teste pega.**
- A foto vai para o **disco público**, ao contrário de comprovante e relatório: ela é feita
  para ser vista por qualquer visitante do site.
- **Admin não vê a tela** (`canAccess()` exige `church_id`): ele não tem igreja, e o caminho
  dele é o painel da federação, que edita a diretoria de qualquer uma.

> O `FilamentInfoWidget` saiu do dashboard do `/ump`. É o cartão de propaganda do Filament,
> com a versão instalada e links para documentação e GitHub — quem usa este painel é
> presidente de UMP, não desenvolvedor.

> Em teste de Filament, `->set('data.campo_que_nao_existe', …)` **não** simula adulteração:
> `getState()` devolve só o que está no schema, então o valor nunca chega ao `save()`. Um
> teste escrito assim passa com ou sem a trava — verificado por mutação. O que vale guardar é
> a **ausência do campo no schema** (`assertFormFieldDoesNotExist`), que é o erro de verdade
> possível: alguém adicionar o campo um dia.

### Painel `/area-da-diretoria` (Filament)
Eventos, inscrições, igrejas, diretorias, downloads, usuários e a análise das inscrições de
congresso.

- **Confirmar Pagamento** mostra quanto o sistema cobrou daquela pessoa, para conferir contra
  o comprovante.
- `UserResource` não deixa ninguém se excluir nem remover o **último administrador** — sem
  isso dava para trancar todo mundo fora do painel, e o caminho de volta seria o SSH.
  `User::booted()` repete a trava no model, para pegar o que não passa pelo Resource.
- O widget de estatísticas recorta pelo **congresso mais recente**. Somava todos os
  congressos de todos os anos, então o número só crescia e nunca respondia "quantos vêm
  neste?".

#### "Emitir documento com inscritos" — a lista de assinaturas

Botão no topo de **Inscrição - Congresso**. Pergunta o congresso (o painel guarda os de anos
anteriores, e emitir o errado só apareceria com a folha impressa na mão) e abre em aba nova
um PDF com os inscritos **separados por igreja** e uma linha para cada assinatura.

`App\Support\ListaDeInscritos` monta os dados, `InscritosPdfController` renderiza
`resources/views/pdf/inscritos-congresso.blade.php`.

- **Junta as duas origens**: a delegação enviada pelo `/ump` e a inscrição individual feita
  na página do evento. Com uma só, metade das pessoas ficaria sem linha para assinar. Quem
  faz essa junção é `ListaDeInscritos::participantes()`, e o painel de Acompanhamento conta
  pela mesma lista: é a mesma gente, e duas contas divergiriam.
- **Duplicidade já gravada vira uma linha só.** As duas pontas hoje barram o caso novo (ver
  `InscricaoDuplicada`), mas o que já está no banco continua lá, e a pessoa teria duas
  linhas. Fica a da delegação, que é o documento oficial que a UMP enviou.
- **A categoria de quem veio pelo site sai da resposta** ("Você vai como delegado ou
  visitante?"), porque no congresso ela é pergunta, não coluna. **A procura não pode depender
  da redação**: exigir que a pergunta citasse delegado *e* visitante deixou uma folha inteira
  saindo com "Não informado", porque aquele congresso tinha perguntado de outro jeito — e
  quem monta o formulário é a diretoria, que escreve diferente a cada ano. São três
  tentativas, da mais específica para a mais frouxa: a pergunta cita os dois termos; cita um
  deles ou fala em "categoria"; ou, sem pergunta que sirva, alguma **resposta** é "Delegado",
  "Visitante" ou "Diretoria…". Só então sai "Não informado", que aí é verdade (inscrição
  anterior à pergunta existir) — coluna em branco na folha impressa parece erro de geração.
- **O nome vem da conta, não da cópia gravada.** `registrations.name` e `delegates.name` são
  do dia da inscrição: quem completou o nome no perfil depois (*Bernardo Moura* → *Bernardo
  Moura Bandeira Araújo*) continuava saindo com o antigo. No delegado é pior, porque o nome
  nem foi ele quem digitou: foi o presidente da UMP, de cabeça. A conta é a fonte viva e é o
  nome que a pessoa reconhece ao assinar; sem conta vinculada vale a cópia, que é o caso
  normal da delegação cadastrada antes de o jovem criar o acesso.
- **A caixa do nome é arrumada por `App\Support\NomeProprio`.** Quem preenche com o caps lock
  ligado aparecia gritando no meio da lista (**ERICK PATRICK BORGES DE FREITAS**). As
  partículas ficam em minúscula — *Borges de Freitas*, não *De Freitas* —, menos a primeira
  palavra.
- Igrejas ordenadas ignorando o prefixo "Igreja Presbiteriana", igual à home; quem não
  informou igreja cai num grupo próprio, **no fim**.
- A rota confere `is_admin` no controller: a folha traz o nome de todo inscrito de todas as
  igrejas, e é endereçável por quem souber a URL. Presidente de UMP não baixa.

Duas coisas do dompdf que custaram caro:

- **Fonte nativa, não embutida.** Com `DejaVu Sans` o dompdf embute a fonte inteira e o teste
  derrubou o processo do PHPUnit estourando 128 MB. `helvetica` é fonte nativa do PDF, cobre
  todo o português (acentos e `º`) e não é embutida. Com 500 pessoas em 20 igrejas, o pico
  ficou em 82 MB e o arquivo em 55 KB.
- **Sem flexbox e sem grid.** O layout é tabela e estilo inline, como nos e-mails. A linha de
  assinatura é uma célula com `border-bottom` mais forte que o separador de linha; uma
  fileira de `_` não acompanha a largura da coluna. E `page-break-inside: avoid` no bloco da
  igreja, senão o nome dela fica sozinho no pé da página.

> **`EloquentCollection::map()` numa coleção VAZIA continua sendo `EloquentCollection`** (com
> itens, ela vira coleção base). O `merge()` dessa classe chama `getKey()` em cada item, e
> com arrays isso é fatal — só no caso sem nenhum delegado, que é justamente o congresso que
> ainda não recebeu delegação. Daí o `->toBase()` nas duas consultas.

#### Acompanhamento — a home do painel

`App\Filament\Pages\Dashboard` (substitui a `Dashboard` padrão do Filament). Um seletor de
evento no topo e, abaixo, os números daquele evento: totais no topo e **gráficos de colunas**.

**Os gráficos não são escritos por evento — são derivados dele.** Cada pergunta de
`custom_fields` vira um gráfico automaticamente, então modalidade, restrição alimentar,
tamanho de camisa ou o que a diretoria cadastrar amanhã aparecem sem deploy. Fixos, só o que
existe em qualquer evento: inscritos por igreja, e a delegação (delegados oficiais ×
visitantes) quando `is_congress`. A conta mora em **`App\Support\PanoramaDoEvento`**, fora do
widget, pelo mesmo motivo das outras contas do projeto.

**Inscrito é quem vem pelos dois caminhos.** "Inscritos" e o gráfico por igreja contavam só
`registrations`, então a delegação enviada pelo `/ump` ficava inteira de fora: o painel
mostrava 8 onde a tela de Inscrição - Congresso mostrava 13, e uma UMP que mandou a delegação
completa — a que fez o trabalho direito — não aparecia no gráfico. A lista vem de
**`ListaDeInscritos::participantes()`**, a mesma da folha de assinaturas, com a mesma regra de
duplicidade: duas implementações divergiriam, e o sintoma seria o painel e o documento oficial
discordando sobre quantos vêm. O cartão mostra a divisão (*"5 pela delegação · 8 pelo site"*).

- **Dinheiro continua sendo só o da inscrição individual.** A UMP paga o lote dela com um
  comprovante só, e `congress_subscriptions` guarda comprovante e situação, **não valor**:
  rateá-lo aqui seria inventar número. Por isso, havendo delegação, os três cartões de
  pagamento dizem "pelo site" na descrição — sem isso a tesouraria leria "A receber" como se
  fosse o congresso inteiro.
- **Gráfico de pergunta ganha o aviso "apenas inscrições pelo site"** quando há delegação:
  quem vem pela UMP não preenche o formulário, então a soma das colunas fica abaixo do cartão
  "Inscritos" logo acima e pareceria resposta faltando.

Decisões que não são óbvias:

- **É um widget desenhando N gráficos, não N widgets.** A quantidade depende do evento
  selecionado, e registrar widgets dinamicamente a cada troca de filtro faria o Livewire
  montar e desmontar componentes no meio de um re-render.
- **A contagem parte do que está gravado, não da lista de opções atual.** `custom_answers` é
  gravado com o **texto da pergunta e da opção** como chave. Renomear uma opção depois de
  alguém responder zeraria a coluna em silêncio, e o painel mostraria menos gente do que
  existe.
- **Checkbox conta marcação, não inscrição** — quem joga dois esportes conta nos dois.
- **Campo `text` mostra só as 10 respostas mais frequentes**: resposta livre é única por
  pessoa, e o gráfico inteiro viraria uma coluna de altura 1 por inscrito.
- **Quem não respondeu vai na descrição, não como coluna** ("3 sem resposta").
- A `wire:key` de cada gráfico inclui um **resumo dos dados**: iguais, o Livewire preserva o
  elemento e o gráfico não pisca; diferentes, troca o elemento e o Alpine monta um Chart.js
  novo. Com `wire:ignore` o gráfico congelaria no primeiro evento aberto.
- A classe **`fi-wi-chart` no wrapper do widget não é decorativa**: o CSS que dá cor às barras
  é escopado nela (`.fi-wi-chart .fi-color .fi-wi-chart-bg-color`). Sem a classe nenhuma regra
  casa, os spans de referência herdam a cor de texto da página e o Chart.js desenha tudo
  **preto**.
- **O painel não carrega o Tailwind do app** — ele serve o próprio bundle, e não há `@vite` no
  layout do Filament. Dentro de view de painel, classe como `grid-cols-2`, `divide-y` ou
  `mt-4` **não existe**: fica sem efeito e a tela desmonta. Só valem classes `fi-*` e `style`
  inline. Foi assim que esta tela nasceu torta.

> Widget do Filament carrega sob demanda (`x-intersect` → `$wire.__lazyLoad`). Em teste,
> `Livewire::test(Dashboard::class)` renderiza só o esqueleto: para verificar conteúdo, teste
> o widget direto, passando `pageFilters`.

---

## Testes

`php artisan test` — SQLite em memória.

| Arquivo | Cobre |
|---|---|
| `SegurancaTest` | acesso a cada painel por papel, `church_id`/`status` forjados na inscrição da UMP, escopo entre igrejas, inscrição aprovada travada, duplicidade, último admin, `is_admin` fora do mass assignment, seeder recusado em produção |
| `InscricaoEventoTest` | as duas etapas: inscrição salva antes do comprovante, retomada depois de fechar a aba, alterar dados atualizando a mesma inscrição, alteração barrada depois do comprovante, comprovante aceito mesmo com inscrições fechadas, comprovante na inscrição de outra pessoa recusado, evento gratuito concluindo em uma etapa; mais deslogado, rascunho/encerrado/ainda-não-aberto, preço no servidor, resposta forjada, valor congelado, telefone normalizado, disco privado |
| `PainelParticipanteTest` | dashboard de delegado (regressão do 500), vínculo sobrevivendo à troca de e-mail, delegação amarrada no cadastro, isolamento entre participantes |
| `PaginaInicialTest` | home responde, rascunho escondido, ícone inválido não derruba a página, diretoria ativa, ordenação das igrejas, meta de compartilhamento |
| `PerfilTest` | igreja e telefone gravados e normalizados, opcionais, validação, prefill da inscrição, perfil completado sem sobrescrever |
| `UploadDeComprovanteTest` | as causas do "escolhi o arquivo e não aconteceu nada": arquivo em trânsito nunca indo direto para o bucket (mesmo com `filesystems.default` em `s3`), upload funcionando nessa configuração de produção, HEIC do iPhone aceito, arquivo acima do limite do servidor recusado com mensagem, a tela escutando o erro de upload; mais a mensagem de inscrição duplicada com status e link, os dois botões de envio dentro de um `<form>` e o código do Alpine não vazando como texto na tela (varredura do HTML com `DOMXPath`) |
| `TrocaDeComprovanteTest` | PDF aceito e tipo proibido recusado, participante abrindo o próprio comprovante, troca substituindo e apagando o arquivo antigo, sem reenviar e-mail e sem mexer no valor, troca barrada depois da confirmação (inclusive quando a confirmação acontece no meio) e na inscrição de outra pessoa |
| `AuditoriaSegurancaTest` | as quatro frentes: tetos de requisição (e a checagem de que as rotas sensíveis declaram `throttle`), payload de SQL sobrevivendo como texto, cada área restrita recusando usuário comum e visitante, arquivo privado só com assinatura válida, HTML sem dados de outro participante, e o inventário de propriedades públicas do componente de inscrição |
| `FluxoInscricaoCopaTest` | o caminho inteiro de um evento avulso: os dois botões para quem está deslogado, criar conta e voltar para o evento, entrar e voltar, alternar sem perder o destino, open redirect recusado, esportes somando no valor, QR cobrando o valor salvo e acompanhando a alteração, comprovante no disco privado, e-mail só depois do comprovante, falha de SMTP não derrubando a inscrição |
| `PanoramaDoEventoTest` | o painel de acompanhamento: cada pergunta do evento virando gráfico sozinha, pergunta nova aparecendo sem deploy, checkbox contando marcação e não inscrição, opção renomeada sem zerar o histórico, texto livre limitado às mais frequentes, sem-resposta fora do gráfico, inscrito sem igreja, caixa confirmado × a receber, recorte de um evento só, seletor preenchido e usuário comum barrado; mais a delegação do `/ump` entrando na contagem e no gráfico por igreja, duplicidade já gravada contando uma vez, dinheiro seguindo só a inscrição individual, o aviso nos gráficos de pergunta e a divisão nos cartões |
| `DiretoriaDaUmpTest` | a diretoria preenchida pelo presidente: grava na própria igreja e nasce ativa, abre já preenchida, salvar de novo atualiza em vez de duplicar, presidente obrigatório, `church_id`/`is_active` fora do formulário, diretoria de outra igreja intocada, admin sem igreja e membro comum barrados |
| `CriarPresidenteTest` | o comando que dá acesso ao `/ump`: cria com igreja e cargo e a conta abre o painel, e-mail normalizado, senha com hash, senhas diferentes não criam conta, conta existente é promovida sem duplicar, recusar a confirmação não mexe em nada, admin da federação recusado, e sem igreja cadastrada explica em vez de quebrar |
| `FormularioDeCongressoTest` | o formulário padrão: as perguntas aparecem, o padrão não repete nome/e-mail/WhatsApp/igreja, parênteses sem número não viram acréscimo, categoria gravada e valor fora da lista recusado, pergunta obrigatória barrando com mensagem legível, checkbox obrigatório exigindo marcação, opcional seguindo opcional, asterisco só na obrigatória, as telas de criar e editar evento abrindo (regressão do 500), e o congresso indo direto ao formulário |
| `ConstrutorDeFormularioTest` | o construtor: os dois formatos de opção lidos e cobrando o mesmo preço, o conversor limpando rótulo **e** resposta gravada, dry-run sem gravar, backup recusado abortando, parêntese sem número intacto, conversor idempotente; tipos novos (escolha única validada, texto longo, arquivo em disco privado, obrigatório barrando, voltar sem apagar o anexo) e pergunta de arquivo fora dos gráficos |
| `FormularioEmPaginasTest` | o formulário em páginas: "Seus dados" sempre primeiro, evento sem páginas em tela única, cada página mostrando só as próprias perguntas, avanço validando só a página atual, voltar preservando o digitado, clique no passo só voltando, percurso inteiro gravando todas as respostas, alterar dados em tela única, indicador listando páginas + pagamento (e compacto no celular), pergunta órfã não sumindo |
| `ExibicaoDeRespostasTest` | resposta de arquivo virando link assinado e não caminho cru, rótulo por tipo (PDF/HEIC/outro), pergunta renomeada sem regredir, checkbox como lista, e o caminho fora do texto visível nas três telas: Minhas inscrições, página do evento e painel da diretoria |
| `DelegacaoDoPresidenteTest` | o presidente na própria delegação (formulário já abrindo com ele, gravado junto, amarrado à conta por e-mail, podendo se tirar, edição não duplicando) e o registro de quem enviou (gravado do servidor, fora do schema do formulário, exibido no painel, e inscrição antiga dizendo "não registrado" em vez de chutar) |
| `DocumentosDoCongressoTest` | os relatórios da UMP: financeiro e estatístico na lista sem derrubar os antigos, tipo fora da lista não quebrando a tela, o presidente enviando os dois, as opções aparecendo no formulário, tipo forjado recusado, e a secretaria lendo o nome do relatório em vez da chave crua |
| `DelegadoComContaTest` | o atalho "Já tem conta no site?": a lista só com membros da própria UMP (fora quem é de outra e quem não escolheu igreja), escolher preenchendo nome e e-mail, id de outra UMP não preenchendo nada, o caminho inteiro gravando o delegado vinculado, o vínculo seguindo o e-mail e não a escolha, quem não tem conta digitado à mão e amarrado quando a conta nasce, e admin sem igreja não vendo o atalho |
| `InscricaoDuplicadaTest` | a mesma pessoa pelos dois caminhos: a lista do `/ump` marcando quem já se inscreveu sozinho (e só neste congresso), envio recusado no Criar e no Editar com o erro na linha da pessoa, delegação limpa passando; e do lado do site, o painel "Sua UMP já te inscreveu" no lugar do formulário, `salvarDados()` recusando mesmo forçado, casamento por e-mail para delegado sem conta, quem está fora se inscrevendo normalmente, duplicidade já gravada não escondendo a inscrição da pessoa, e delegação de outro congresso não bloqueando |
| `ListaDeInscritosTest` | o documento de assinaturas: delegação e inscrição pelo site na mesma lista, um grupo por igreja na ordem da home, participantes em ordem alfabética, categoria do delegado vinda da UMP e a de quem veio pelo site vinda da resposta (com "Não informado" quando falta), duplicidade já gravada virando uma linha só, sem-igreja num grupo no fim, recorte de um congresso só, evento vazio não quebrando, o PDF saindo para a diretoria e barrado para usuário comum, presidente de UMP e deslogado, e o botão na listagem apontando para o congresso escolhido; mais o nome saindo da conta quando ela existe (inclusive no delegado) e a caixa arrumada com as partículas em minúscula, e a categoria achada pelos três caminhos |
| `TiposDeDocumentoTest` | os tipos de documento como tabela: a migration semeando as chaves antigas e o "Cadastro da Nova Diretoria", tipo novo aparecendo para a UMP sem deploy, desativado saindo da lista mas mantendo o rótulo, ordem respeitada, chave apagada não derrubando a tela, a lista relida quando a diretoria muda, cadastro pelo painel gerando a chave no servidor, chave fora do formulário e sem colisão, chave imutável na edição, exclusão barrada em tipo já usado e liberada em tipo sem uso, as três telas abrindo e usuário comum barrado |
| `EdicaoDeUsuarioTest` | os cargos gravados pelo painel: marcar e desmarcar presidente persistindo, promover a admin, criar já com cargo, o cargo liberando mesmo o painel da UMP, voltar para a listagem ao salvar, e as travas que continuam (cargo fora do mass assignment, último admin não rebaixado) |
| `PixPayloadTest` | estrutura do BR Code, valor, normalização de acento/tamanho, CRC |

Factories: `UserFactory` (`admin()`, `ofChurch()` = presidente, `memberOfChurch()` = só
membro), `EventFactory` (`draft()`, `closed()`,
`congress()`, `free()`, `openingLater()`), `ChurchFactory`, `BoardFactory`,
`RegistrationFactory`.

> As factories geradas pelo Blueprint listavam colunas que não existem (`registrations` e
> `boards` como se fossem campos, `year_start`/`secretary_name` em `Board`): qualquer
> `create()` morria no SQL. Foram reescritas.

---

## Convenções de UI

O site público tem a linguagem dele (verde chapado, caixa alta espaçada, cartões grandes). As
telas de **conta** — login, cadastro, recuperação, perfil, painel do participante — seguem um
sistema próprio, mais sóbrio, porque são formulário e não vitrine:

- **Sem gradiente e sem sombra pesada.** O que separa um bloco do outro é um fio de 1px
  (`border-gray-200`), não elevação.
- **Raio contido:** `rounded-lg` em campo e botão, `rounded-xl` no cartão. Nada de
  `rounded-full` ou `rounded-3xl` — arredondamento demais é o que dá cara de template.
- **Cor só onde significa:** verde no botão de ação e no estado ativo; o resto é cinza.
- **Foco é anel fino** (`ring-1`), não halo.
- Página de ajustes em **duas colunas**: título e explicação à esquerda, campos à direita,
  blocos separados por `divide-y`.

Os componentes do Breeze foram reescritos nesse sistema (`text-input`, `select-input`,
`input-label`, `primary/secondary/danger-button`, `input-error`, `nav-link`,
`responsive-nav-link`, `dropdown-link`) — vinham com indigo, que não é cor do projeto.

**`x-text-input` e `x-select-input` pintam o próprio estado de erro** quando recebem `name`:
não repita a lógica de borda vermelha em cada formulário.

## Armadilhas já encontradas (não repetir)

- **`unique()` do Filament dentro de um Resource ignora o registro do formulário — mesmo em
  outra tabela.** Uma ação no cadastro de evento salvava um modelo com
  `TextInput::make('nome')->unique('form_templates', 'name')`, e a consulta saía
  `select count(*) from form_templates where name = ? and "events"."id" <> 7`:
  *no such column: events.id*. O "ignore" vem do registro em edição (o evento), não da tabela
  checada. Em campo que valida contra **outra** tabela, use a regra crua
  (`->rule(Rule::unique(...))`).

  > O teste disso passava com o bug no lugar, porque usava a tela de **criar** — sem registro
  > não há o que ignorar, e a cláusula não aparece. Ação de Resource que valida contra outra
  > tabela precisa de teste na tela de **editar**.

- **A suíte não cobria as telas do painel, e um 500 passou batido.** A ação do formulário de
  evento foi escrita como `Repeater::headerActions()`, que **não existe no Filament 5**:
  `BadMethodCallException` ao abrir "Criar Evento", e os 198 testes continuaram verdes porque
  nenhum deles renderizava um formulário do Filament. Um `get()` na tela com
  `assertSuccessful()` custa nada e vale por qualquer asserção fina — está em
  `FormularioDeCongressoTest`. Ao mexer em schema de Resource, acrescente esse teste.

  > Sintoma enganoso: a página de erro do Laravel mostra o **código-fonte destacado**, então
  > procurar o rótulo do botão com `innerText` o encontra — dentro da stack trace. Confira
  > sempre se a página é mesmo a tela, e não o erro.

- **`->label('')` não esconde rótulo no Filament: ele cai no nome da coluna.** Era assim que
  o painel mostrava **"Delegates"** e **"Documents"** em inglês no meio de um formulário em
  português (e "Image path" na diretoria). O certo é `->hiddenLabel()` — que tira da tela mas
  **mantém o texto para leitor de tela**, então vale dar um `->label()` em português junto,
  senão a acessibilidade continua lendo o nome da coluna.

- **Coluna fora do `fillable` + Filament = gravação que falha em silêncio.** O `EditRecord`
  grava por `$record->update($data)` e o `CreateRecord` por `Model::create($data)` — os dois
  são **mass assignment**, e o Eloquent descarta atributo não fillable sem reclamar. Como
  `is_admin` e `is_church_president` ficam fora do `#[Fillable]` de propósito, marcar
  "presidente" no painel mostrava a notificação de sucesso e **não gravava nada**.

  `CreateUser` e `EditUser` passaram a sobrescrever `handleRecordCreation()` /
  `handleRecordUpdate()`, separando essas duas colunas e atribuindo direto. A correção é no
  Resource, **não** no `#[Fillable]`: abrir o fillable deixaria qualquer `update()` do
  sistema promover alguém a admin. Coberto por `EdicaoDeUsuarioTest`, que também guarda a
  exclusão do mass assignment.

  > Em teste, um `Livewire::test()` de página do Filament deixa aquele painel como
  > **corrente**: um `get('/ump')` depois, no mesmo teste, resolve rota no painel errado e
  > estoura "Route [filament.ump.resources.users.index] not defined". Não é bug da aplicação
  > — verifique autorização por `canAccessPanel()`, ou separe em outro teste.

- **Campo `Hidden` do Filament não é campo do servidor.** Ver o padrão de segurança.
- **Método de componente Livewire é público de verdade**, mesmo sem estar em tela nenhuma.
- **Relação inexistente no `with()` só explode quando há resultado.** `Builder::get()` só
  chama o eager load se a consulta devolveu linhas — foi o que escondeu o 500 do dashboard de
  delegado por tanto tempo.
- **`match` sem `default` derruba a tela inteira** com `UnhandledMatchError` no primeiro
  valor fora da lista. Vale para `badge()->color()` e `formatStateUsing()` no Filament.
- **`@svg()` com nome de ícone vindo do banco** derruba a página se o nome não existir.
  `Download::iconName()` faz o fallback.
- **Timezone.** É `America/Fortaleza`, não UTC: em UTC, `now()` fica 3h à frente e um evento
  marcado para abrir às 08:00 abria às 05:00 de Mossoró.
- **`explode(',')` em lista com valor monetário** quebra no separador decimal.
- **Migration com `down()` vazio** não dá rollback e quebra o re-run. Uma já foi corrigida
  por migration nova (editar a original não teria efeito: ela já rodou em produção).
- **Upload do Livewire falha em silêncio se ninguém escutar `livewire-upload-error`.** Todo
  problema de envio (rede, CORS, 413, sessão expirada) vira "escolhi o arquivo e não aconteceu
  nada" — o pior relato possível, porque não dá pista nenhuma. O `<x-campo-comprovante>`
  escuta os eventos `livewire-upload-error/start/finish/progress` e mostra mensagem e barra de
  progresso. Campo de arquivo novo precisa usar esse componente, não um `<input>` solto.

- **…e escutar `livewire-upload-error` ainda não basta.** Quando o endpoint de upload responde
  **HTML em vez de JSON** — arquivo acima do `post_max_size`, sessão expirada (419), redirect
  de login, CORS, 500 — o Livewire quebra no `JSON.parse` *dentro da própria promise*:
  `SyntaxError: Unexpected token '<'`. Nenhum callback de erro roda e **nenhum evento é
  disparado**. Reproduzido com `$wire.upload()` chamado na mão: três tentativas seguidas,
  todas sem retorno. Por isso o `<x-campo-comprovante>` tem um **vigia de travamento** —
  se o progresso parar de andar por 20s, ele assume travado e mostra mensagem. A conta é
  sobre a última notícia recebida, não sobre o tempo total: num 4G ruim, envio demorado é
  normal e não pode virar erro.

- **`database is locked` no SQLite não é corrupção: é concorrência.** O SQLite aceita um
  escritor por vez, e `busy_timeout`, `journal_mode` e `synchronous` vinham `null` no
  `config/database.php` — journal clássico, sem espera, falha na hora. Basta o navegador
  disparar duas requisições ao mesmo tempo, o que é o normal: o painel carrega os widgets em
  paralelo e, com `CACHE_STORE=database`, cada requisição ainda escreve na tabela `cache`.
  Agora são **WAL + `busy_timeout` de 5s**, e o modo WAL fica gravado no próprio arquivo do
  banco. Verificado com 50 requisições simultâneas: nenhum erro. Produção é MySQL, então isto
  só vale para o ambiente de desenvolvimento.

  > **E WAL + `busy_timeout` ainda não bastam** — o erro voltou enquanto a diretoria montava
  > um formulário. Faltava `transaction_mode`, que vinha `DEFERRED`: a transação começa como
  > **leitora** e só pede o lock de escrita no primeiro UPDATE; se outra conexão gravou nesse
  > meio-tempo, o SQLite devolve `database is locked` **na hora** e o `busy_timeout` nem é
  > consultado — esperar não adiantaria, porque o snapshot lido já está velho.
  >
  > Era o caso do `increment()` do cache em banco, que o rate limiter usa: lê o contador,
  > depois grava (daí o `update "cache" set "value" = i:4` do erro). Com o construtor de
  > formulário, cada tecla dispara uma requisição Livewire e as colisões viraram rotina.
  > Hoje é `IMMEDIATE`, que pega o lock na abertura e faz quem chega depois **esperar a vez**.
  >
  > Reproduzido com dois processos — um lendo-e-escrevendo devagar, outro gravando no meio:
  > com `DEFERRED` o erro é instantâneo; com `IMMEDIATE`, nenhum em 12 processos simultâneos.
  > **`Cache::increment()` em paralelo sozinho não reproduz** (10 processos × 60 incrementos
  > passam limpo): é preciso a leitura-depois-escrita com atraso no meio.

  > Erro de `rename(...tmp, ...)` em `storage/framework/views` na mesma situação é outra
  > coisa, e é transitório: logo depois de um `view:clear`, várias requisições paralelas
  > tentam compilar a mesma view e correm pelo rename atômico. Passa sozinho na segunda
  > rodada — não confundir com o lock do banco.

- **Uma aspa dupla dentro de `x-data="{ … }"` derruba a tela.** O bloco inteiro é o *valor* de
  um atributo delimitado por aspas duplas: a primeira aspa dupla lá dentro encerra o atributo,
  e todo o resto do JavaScript é renderizado **como texto**, por cima do QR Code do PIX. Vale
  inclusive para comentário — foi num `/* … */` que aconteceu. Use aspas simples ou crase,
  sempre. A suíte passava inteira com a tela nesse estado, porque os testes conferiam que
  certos trechos existem no HTML e eles continuavam existindo, só que como texto em vez de
  comportamento. `UploadDeComprovanteTest` agora compara o **texto visível** (DOM sem
  `<script>`) contra fragmentos de JS.

  > Ao inspecionar HTML com `DOMDocument` em teste, troque `@click=` por outro nome antes: `@`
  > não é começo válido de nome de atributo para o libxml, que erra a leitura da tag e deixa o
  > `>` de uma arrow function (`() =>`) fechá-la no meio. O parser então acusa vazamento numa
  > página correta. `UploadDeComprovanteTest::documento()` faz essa normalização.

- **Botão de envio fora do `<form>` não faz nada.** `<button type="submit">` só dispara
  `wire:submit` de dentro do formulário que tem a diretiva; solto, o clique não gera request,
  não valida, não mostra mensagem — o mesmo sintoma de silêncio, agora no botão. Nenhum teste
  pegava, porque `Livewire::test()` chama os métodos direto e nunca passa pelo DOM: o
  componente respondia certo enquanto a tela estava quebrada. `UploadDeComprovanteTest` agora
  varre o HTML renderizado com `DOMXPath` e falha se algum botão de envio estiver sem
  `ancestor::form`. **Nunca edite Blade por faixa de linha (`sed -i '679s|...'`)** — foi assim
  que a tag sumiu.

- **Alpine rodando duas vezes.** O Livewire 4 (que entra pelo Filament) traz e inicia o
  próprio Alpine. O `resources/js/app.js` também importava e dava `Alpine.start()`: duas
  instâncias sobre o mesmo DOM, com o aviso "Detected multiple instances of Alpine running" no
  console e cada `x-data` sujeito a inicializar duas vezes, com dois estados independentes. O
  Alpine agora vem **só do Livewire**, e por isso **todo layout carrega `@livewireScripts`** —
  inclusive `app` e `guest`, que não têm componente Livewire nenhum mas usam `x-data` no menu
  e nos modais (sem o script ficariam sem Alpine algum). De quebra, o bundle do `app.js` caiu
  para 0 kB. Para registrar plugin Alpine, use `document.addEventListener('livewire:init', …)`.

- **`php artisan serve` no Windows quebra upload — e não é bug do app.** O processo filho
  recebe um ambiente filtrado, sem `TMP`/`TEMP`; o PHP então não acha onde criar o arquivo
  temporário e descarta o upload **no startup da request**, antes do Laravel bootar
  (`PHP Warning: File upload error - unable to create a temporary file`). `$_FILES` chega
  vazio e o endpoint devolve HTML → cai na armadilha do `JSON.parse` acima. Use o Herd
  (`site-femopror.test`) ou suba o servidor embutido direto, herdando o ambiente:
  `cd public && php -S 127.0.0.1:8130 vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`.
- **Disco temporário do Livewire NÃO pode ser o bucket.** Ele decide a estratégia por
  `filesystems.default`: sendo `s3`, o navegador envia direto para o bucket por URL
  pré-assinada — e aí o upload exige CORS no R2, que não vem configurado. Fixado em `local`
  por `AppServiceProvider::pinLivewireTemporaryUploadDisk()`, para a decisão não depender do
  `.env` de produção. Coberto por `UploadDeComprovanteTest`.
- **Foto de iPhone é HEIC.** Com `accept` e `mimes` só de jpg/png/pdf, boa parte do público
  não conseguia mandar a própria foto. `heic`/`heif` entram nos dois lugares.
- **Arquivo maior que `upload_max_filesize` some sem erro.** O PHP descarta a requisição
  antes de o Laravel existir: não há validação que pegue, e a pessoa fica olhando o spinner.
  Foto de celular passa de 2 MB com frequência. Por isso `App\Support\UploadLimit` calcula o
  teto real (o menor entre `upload_max_filesize`, `post_max_size` e os 3 MB do projeto), e a
  tela anuncia, valida e confere no navegador **esse** número — nunca um que o servidor
  recusa. Se o limite anunciado estiver baixo, o ajuste é no `php.ini` do servidor.
- **Sem região, o SDK da AWS nem constrói o cliente.** Falta `AWS_DEFAULT_REGION` e vem
  "Missing required client configuration options: region" — e com `throw => false` isso
  desaparecia: o upload simplesmente não acontecia, sem erro em tela. O disco já assume
  `auto` (o valor do R2) por padrão; apontando para a AWS de verdade, defina a região.
- **Endpoint do R2 com o bucket no fim quebra só a LISTAGEM.** O painel da Cloudflare mostra
  o campo "S3 API" já com `/femopror-comprovantes` no final. Copiar assim parece funcionar —
  gravar, ler e assinar link resolvem certo — mas `ListObjectsV2` concatena o bucket de novo
  (`.../femopror-comprovantes/femopror-comprovantes/?list-type=2`) e devolve `NoSuchKey`.
  Como listar só acontece em manutenção, apareceria no pior momento. `App\Support\R2Endpoint`
  normaliza, então o `.env` tolera as duas formas.
- **`exists()` no R2 lança exceção em arquivo ausente.** O `exists()` do Laravel também sonda
  se o caminho é diretório, e essa sondagem levanta `UnableToCheckDirectoryExistence` no R2 —
  justo no caso normal de conferir se o destino ainda não existe. Use **`fileExists()`**.
- **Teste sem `Storage::fake` do disco CERTO grava no bucket de produção.** Com
  `UPLOADS_DISK=r2` no `.env`, um `Storage::fake('local')` não protege nada: o componente usa
  `config('femopror.uploads.disk')` e escreve no R2 de verdade. Já aconteceu — sobraram 7
  arquivos lá. Por isso o `phpunit.xml` fixa `UPLOADS_DISK=local`, e os testes usam
  `Storage::fake(config('femopror.uploads.disk'))`, nunca um nome de disco na mão.
- **Valor congelado na tela envelhece.** O QR do PIX era gerado uma vez e ficava lá: marcar
  mais um esporte subia o preço exibido e o QR continuava cobrando o valor antigo. A primeira
  correção foi invalidar o QR a cada mudança; a definitiva foi o QR passar a sair do valor
  **salvo** na inscrição, que só muda passando de novo pela etapa 1.
- **Estado de etapa em propriedade Livewire não sobrevive à aba morta.** Um `$etapa = 2` some
  quando o navegador descarta a aba — e no celular isso acontece justo na ida ao app do banco.
  Etapa que importa tem que ser derivada do que está gravado.
- **`@php use ... @endphp` numa view Blade quebra com "unexpected token use"**: o `use` não
  fica no topo do arquivo compilado. Referencie pelo nome completo (`\App\Support\X::`).
- **`tinker --execute` com `\$` quebra no PowerShell.** O shell deste projeto no Windows é o
  PowerShell, que **não** usa barra invertida como escape: `\$u` chega literal ao PHP, que lê
  a barra como separador de namespace e devolve
  `PHP Parse error: syntax error, unexpected T_NS_SEPARATOR` — um erro que não aponta para a
  causa. No PowerShell a variável se escreve `$u` dentro de aspas simples, ou `` `$u ``
  (crase) dentro de aspas duplas. Melhor que acertar o escape: quando a operação vai ser
  repetida, **faça um comando artisan** — é o que existe para `criar-admin` e
  `criar-presidente`.

- **Heredoc do bash come barra invertida.** `'/\\'` num `cat <<'PHP'` chegou no arquivo como
  `'/\'` e deixou a string aberta. Para código com escape, use a ferramenta de edição.
- **Input com `wire:model` não renderiza `value` sozinho.** O estado viaja no snapshot e o
  Livewire aplica no init, então funciona — mas o campo pisca vazio no primeiro paint. Onde o
  valor vem preenchido (nome, e-mail, telefone, igreja na inscrição), o `value`/`@selected`
  também é escrito no HTML.
- **`php artisan test` precisa de `public/build`.** Sem os assets do Vite compilados, todo
  teste que renderiza view morre com `ViteManifestNotFoundException` — e o erro não deixa
  óbvio que o problema é só `npm run build`.

---

## Antes de subir para produção

`AppServiceProvider::hardenProduction()` já força duas coisas quando `APP_ENV=production`:

- **quebra o boot se `APP_DEBUG=true`** — em produção isso transforma qualquer exceção numa
  página com stack trace e o conteúdo do `.env`, credenciais do banco inclusive;
- **`URL::forceScheme('https')`** — sem isso um link `http://` gerado em qualquer canto faz o
  navegador mandar o cookie de sessão em texto claro.

O que ainda depende de configuração no servidor:

- `SESSION_ENCRYPT=true` e `SESSION_SECURE_COOKIE=true`
- `APP_URL` com o domínio real em https
- **SMTP de verdade em `MAIL_*`** — com `log`, nem a confirmação de inscrição nem a
  recuperação de senha chegam a ninguém. Ver os dois caminhos comentados no `.env.example`
- **`UPLOADS_DISK=r2` + as quatro chaves `R2_*`**, e `femopror:migrar-arquivos` antes de virar
  a chave se já houver comprovante gravado
- backup do banco antes de rodar migrations
- `public/` como docroot (nunca a raiz do projeto, que exporia o `.env`)

### Primeiro acesso

```bash
php artisan femopror:criar-admin
```

Pede a senha interativamente (nunca como argumento, que ficaria no `~/.bash_history` e
apareceria no `ps`), exige 12 caracteres e confirmação.

Para o acesso de uma UMP local ao `/ump`:

```bash
php artisan femopror:criar-presidente
```

Mesmo formato, mais a escolha da igreja. Existe pela mesma razão: `is_church_president` e
`church_id` **não são mass assignable** e não têm caminho pelo cadastro público nem pelo
perfil — sem comando, só sobrava um one-liner de `tinker`, que é fácil de errar e deixa a
senha no histórico do shell. Ele recusa promover um **admin da federação**: `church_id` nulo
é o que faz o admin enxergar todas as igrejas, e amarrá-lo a uma UMP reduziria o escopo dele
em silêncio.

**Nunca `db:seed` em produção.** O `DatabaseSeeder` é ferramenta de desenvolvimento e agora
lança exceção se `APP_ENV=production` — ele criava um admin com e-mail `a@a` e senha `123`.

### Deploy

`git pull` sozinho **não basta**: `vendor/`, `public/build/` e as migrations ficam fora do
git. A ordem é backup do banco → `composer install --no-dev` → `npm ci && npm run build` →
`php artisan migrate --force` → `optimize:clear` e recache.

> **Esta leva tem migration**: `create_congress_document_types_table`, que cria a tabela e
> já a semeia com os tipos de documento existentes. O `migrate --force` não é opcional aqui.

> O `composer install` passou a ser obrigatório também por causa do **dompdf**, que entrou
> para a lista de inscritos do congresso. Sem ele, o botão "Emitir documento com inscritos"
> devolve erro de classe não encontrada.

> **`storage/fonts/` existe no repositório só por um `.gitignore`.** É onde o dompdf grava
> cache de fonte. Hoje a lista usa `helvetica`, que é nativa do PDF e não precisa de
> gravação — mas se um dia alguém trocar a fonte, a pasta ausente viraria erro só em
> produção. Diretório versionado custa um arquivo e evita isso.

> A migration `add_unique_registration_per_user_and_event` **apaga duplicatas** de inscrição
> antes de criar o índice (preserva sempre a de pagamento confirmado; no empate, a mais
> antiga). Faça o backup antes.

## Comandos

```bash
php artisan migrate
php artisan test
npm run build
```
