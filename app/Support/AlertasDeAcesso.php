<?php

namespace App\Support;

use App\Models\RedeConfiavel;
use App\Models\RegistroAuditoria;
use App\Models\User;
use App\Notifications\AlertaDeAuditoria;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Acessos que fogem do esperado viram alerta: a linha da trilha ganha o
 * motivo, aparece em destaque na Auditoria e quem cuida dela recebe um
 * e-mail. Os motivos:
 *
 * - entrar de um IP fora das redes confiáveis (só se houver alguma cadastrada);
 * - entrar por um dispositivo que a pessoa nunca usou (a partir do 2º acesso);
 * - errar a senha várias vezes seguidas na mesma conta.
 */
final class AlertasDeAcesso
{
    /** Senhas erradas na mesma conta, dentro da janela, para gerar alerta. */
    public const TENTATIVAS_PARA_ALERTA = 3;

    public const JANELA_DE_TENTATIVAS_MINUTOS = 15;

    /** Confere a entrada que acabou de ser registrada. */
    public static function aoEntrar(?RegistroAuditoria $entrada): void
    {
        if ($entrada === null) {
            return;
        }

        $motivos = [];

        if (RedeConfiavel::existeAlguma() && ! RedeConfiavel::contem($entrada->ip)) {
            $motivos[] = 'Entrada de um IP fora das redes confiáveis ('.($entrada->ip ?? 'IP desconhecido').')';
        }

        if (self::dispositivoNovo($entrada)) {
            $motivos[] = 'Primeira entrada por este dispositivo';
        }

        self::alertar($entrada, $motivos);
    }

    /** Confere a senha errada que acabou de ser registrada. */
    public static function aoFalharLogin(?RegistroAuditoria $falha): void
    {
        if ($falha === null) {
            return;
        }

        $tentativas = RegistroAuditoria::query()
            ->where('acao', 'falhou')
            ->where('registro', $falha->registro)
            ->where('created_at', '>=', now()->subMinutes(self::JANELA_DE_TENTATIVAS_MINUTOS))
            ->count();

        // Só na tentativa que cruza o limite: as seguintes não repetem o e-mail.
        if ($tentativas !== self::TENTATIVAS_PARA_ALERTA) {
            return;
        }

        self::alertar($falha, [
            $tentativas.' senhas erradas em '.self::JANELA_DE_TENTATIVAS_MINUTOS.' minutos para '.$falha->registro,
        ]);
    }

    /**
     * Dispositivo nunca visto para a pessoa. Na primeira entrada de todas
     * não há com o que comparar, então não é alerta.
     */
    private static function dispositivoNovo(RegistroAuditoria $entrada): bool
    {
        if ($entrada->dispositivo === null || $entrada->user_id === null) {
            return false;
        }

        $anteriores = RegistroAuditoria::query()
            ->where('user_id', $entrada->user_id)
            ->where('acao', 'entrou')
            ->whereKeyNot($entrada->id);

        if (! (clone $anteriores)->exists()) {
            return false;
        }

        return ! RegistroAuditoria::query()
            ->where('user_id', $entrada->user_id)
            ->where('dispositivo', $entrada->dispositivo)
            ->whereKeyNot($entrada->id)
            ->exists();
    }

    /**
     * @param  list<string>  $motivos
     */
    private static function alertar(RegistroAuditoria $registro, array $motivos): void
    {
        if ($motivos === []) {
            return;
        }

        $registro->forceFill(['alerta' => mb_substr(implode('; ', $motivos), 0, 250)])->save();

        // Sem e-mail configurado o alerta continua na tela; o login não pode cair por isso.
        try {
            Notification::send(self::destinatarios(), new AlertaDeAuditoria($registro));
        } catch (Throwable $excecao) {
            report($excecao);
        }
    }

    /**
     * Quem lê a trilha inteira: Desenvolvedores e a administração da Gestão.
     *
     * @return Collection<int, User>
     */
    public static function destinatarios(): Collection
    {
        return User::query()
            ->where('status', 'Ativo')
            ->where(function ($consulta): void {
                $consulta->where('perfil', User::DESENVOLVEDOR)
                    ->orWhere(fn ($gestao) => $gestao
                        ->where('perfil', User::ADMINISTRADOR)
                        ->where('area', User::AREA_GESTAO));
            })
            ->get();
    }
}
