{{--
    Lista de inscritos por igreja, com linha de assinatura.

    O dompdf não tem flexbox nem grid: o layout é tabela e estilo inline, como
    nos e-mails. A linha de assinatura é uma célula com borda inferior, e não
    uma fileira de "_", porque sublinhado quebra em larguras diferentes e não
    acompanha a coluna.
--}}
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Inscritos {{ $evento->title }}</title>
    <style>
        @page { margin: 26mm 16mm 20mm 16mm; }

        /*
            Helvetica é fonte nativa do PDF: não é embutida no arquivo.
            Com DejaVu Sans o dompdf embute a fonte inteira e estoura 128 MB
            de memória (o teste derrubou o processo do PHPUnit), o que em
            hospedagem compartilhada aconteceria com um congresso grande.
            Helvetica cobre todo o português, acentos e "º" inclusive.
        */
        body {
            font-family: helvetica, sans-serif;
            font-size: 10pt;
            color: #111827;
            margin: 0;
        }

        .cabecalho { border-bottom: 1.5pt solid #14532d; padding-bottom: 8pt; margin-bottom: 14pt; }
        .federacao { font-size: 8pt; letter-spacing: 1pt; text-transform: uppercase; color: #15803d; margin: 0 0 3pt; }
        .titulo { font-size: 14pt; font-weight: bold; margin: 0 0 3pt; }
        .subtitulo { font-size: 9pt; color: #4b5563; margin: 0; }

        /* A igreja não pode ficar sozinha no pé da página, sem os nomes. */
        .bloco { page-break-inside: avoid; margin-bottom: 14pt; }

        .igreja {
            background: #f3f4f6;
            border-left: 3pt solid #14532d;
            padding: 5pt 7pt;
            font-size: 10.5pt;
            font-weight: bold;
            margin-bottom: 0;
        }
        .igreja .contagem { font-weight: normal; font-size: 8.5pt; color: #4b5563; }

        table { width: 100%; border-collapse: collapse; }
        th {
            font-size: 7.5pt;
            text-transform: uppercase;
            letter-spacing: 0.3pt;
            color: #6b7280;
            text-align: left;
            padding: 5pt 4pt 3pt;
            border-bottom: 0.5pt solid #d1d5db;
        }
        /* 14pt de respiro: assinatura à mão não cabe em linha de tabela comum. */
        td { padding: 14pt 4pt 5pt; vertical-align: bottom; }
        .num { width: 20pt; color: #9ca3af; font-size: 8.5pt; }
        .categoria { width: 112pt; font-size: 8.5pt; color: #4b5563; }

        /*
            A linha de assinatura precisa ser mais forte que o separador de
            linha, senão some no meio das réguas da tabela e a coluna parece
            só espaço vazio. É este traço que faz as vezes do "__________".
        */
        .assinatura { width: 215pt; border-bottom: 0.75pt solid #6b7280; }
        .dado { border-bottom: 0.5pt solid #f3f4f6; }

        .rodape-total { margin-top: 16pt; padding-top: 7pt; border-top: 1pt solid #d1d5db; font-size: 9pt; }
        .vazio { padding: 20pt 0; color: #6b7280; font-size: 10pt; }
    </style>
</head>
<body>

<div class="cabecalho">
    <p class="federacao">Federação de Mocidades do Presbitério Oeste Rio-Grandense</p>
    <p class="titulo">Lista de inscritos</p>
    <p class="subtitulo">
        {{ $evento->title }}
        @if($evento->event_date)
            · {{ $evento->event_date->format('d/m/Y') }}
        @endif
        @if($evento->location)
            · {{ $evento->location }}
        @endif
    </p>
</div>

@forelse($igrejas as $grupo)
    <div class="bloco">
        <p class="igreja">
            {{ $grupo['nome'] }}
            <span class="contagem">
                ({{ count($grupo['participantes']) }}
                {{ count($grupo['participantes']) === 1 ? 'participante' : 'participantes' }})
            </span>
        </p>

        <table>
            <thead>
                <tr>
                    <th class="num">Nº</th>
                    <th>Nome</th>
                    <th class="categoria">Categoria</th>
                    <th class="assinatura">Assinatura</th>
                </tr>
            </thead>
            <tbody>
                @foreach($grupo['participantes'] as $i => $p)
                    <tr>
                        <td class="num dado">{{ $i + 1 }}</td>
                        <td class="dado">{{ $p['nome'] }}</td>
                        <td class="categoria dado">{{ $p['categoria'] }}</td>
                        {{-- A linha de assinatura: célula vazia com borda inferior. --}}
                        <td class="assinatura">&nbsp;</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@empty
    <p class="vazio">Nenhum inscrito registrado para este evento.</p>
@endforelse

@if($total > 0)
    <p class="rodape-total">
        <strong>Total de inscritos: {{ $total }}</strong>
    </p>
@endif

</body>
</html>
