<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Support\ListaDeInscritos;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A lista de inscritos do congresso, em PDF, para assinatura no dia.
 *
 * É rota própria, e não um download devolvido pela action do Filament, porque
 * o documento precisa abrir em aba nova (a secretaria confere antes de
 * imprimir) e ser recarregável sem refazer o caminho pelo painel.
 */
class InscritosPdfController extends Controller
{
    public function __invoke(Event $event): Response
    {
        /*
         * A rota é endereçável por quem souber a URL. A lista traz o nome de
         * todo inscrito do congresso, de todas as igrejas — é dado da
         * federação inteira, então só a diretoria vê. O `auth` do grupo
         * garante que há usuário; aqui se confere que ele é admin.
         */
        abort_unless(Auth::user()?->is_admin, 403);

        $dados = ListaDeInscritos::paraEvento($event);

        $pdf = Pdf::loadView('pdf.inscritos-congresso', [
            'evento' => $event,
            'igrejas' => $dados['igrejas'],
            'total' => $dados['total'],
        ])->setPaper('a4');

        $nome = 'inscritos-'.Str::slug($event->title).'.pdf';

        // `stream` abre no visualizador do navegador: a secretaria confere
        // antes de mandar para a impressora.
        return $pdf->stream($nome);
    }
}
