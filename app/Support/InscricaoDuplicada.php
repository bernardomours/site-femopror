<?php

namespace App\Support;

use App\Models\Delegate;
use App\Models\Registration;
use App\Models\User;

/**
 * A mesma pessoa inscrita duas vezes no mesmo congresso.
 *
 * Um congresso recebe gente por dois caminhos que não se falam: a **delegação**
 * que a UMP envia pelo `/ump` e a **inscrição individual** que o jovem faz na
 * página do evento. Nada impedia os dois ao mesmo tempo — e aí:
 *
 * - o painel conta a pessoa **duas vezes** (`CongressStatsWidget` soma
 *   delegados + visitantes da UMP + inscritos pelo site);
 * - ela **paga duas vezes**: a UMP paga o lote com ela dentro, e ela já tinha
 *   mandado o PIX da inscrição individual.
 *
 * A checagem mora aqui, e não em cada tela, porque as duas pontas precisam da
 * mesma resposta e com a mesma regra de casamento. Duas implementações
 * divergiriam no primeiro ajuste, e o sintoma seria uma ponta barrar e a outra
 * deixar passar — que é exatamente o furo de hoje.
 */
class InscricaoDuplicada
{
    /**
     * A inscrição individual que esta pessoa já fez neste evento, se houver.
     *
     * Casa por **conta** e por **e-mail**. A conta é o vínculo firme, mas no
     * `/ump` o delegado é só um nome e um e-mail digitados — a conta só é
     * resolvida depois, em `Delegate::booted()`. E a inscrição guarda a própria
     * cópia do e-mail, que pode divergir do e-mail atual da conta se a pessoa
     * trocou no perfil: por isso os dois caminhos, e não um.
     */
    public static function individualDe(?int $eventId, ?string $email): ?Registration
    {
        if (! $eventId || blank($email)) {
            return null;
        }

        $email = mb_strtolower(trim($email));
        $userId = User::whereRaw('LOWER(email) = ?', [$email])->value('id');

        return Registration::where('event_id', $eventId)
            ->where(function ($q) use ($userId, $email) {
                $q->whereRaw('LOWER(email) = ?', [$email]);

                if ($userId) {
                    $q->orWhere('user_id', $userId);
                }
            })
            ->first();
    }

    /**
     * A delegação em que esta conta já foi inscrita por alguma UMP, se houver.
     *
     * O caminho inverso: quem a UMP já credenciou não pode se inscrever de novo
     * pela página do evento. Vale **qualquer** UMP, não só a do perfil da
     * pessoa — a igreja do perfil ela mesma escolhe, e trocá-la não desfaz a
     * delegação que já foi enviada.
     */
    public static function delegacaoDe(?int $eventId, ?User $usuario): ?Delegate
    {
        if (! $eventId || ! $usuario) {
            return null;
        }

        $email = mb_strtolower((string) $usuario->email);

        return Delegate::query()
            ->whereHas('congressSubscription', fn ($q) => $q->where('event_id', $eventId))
            ->where(function ($q) use ($usuario, $email) {
                $q->where('user_id', $usuario->id);

                if ($email !== '') {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            })
            ->with('congressSubscription.church')
            ->first();
    }

}
