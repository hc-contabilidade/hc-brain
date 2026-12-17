<?php

namespace App\Notifications;

use App\Models\RegistroAuditoria;
use App\Support\GoogleAgenda;
use App\Support\Navegador;
use App\Support\Telas;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail para quem cuida da auditoria quando um acesso foge do esperado:
 * IP fora das redes confiáveis, dispositivo novo ou senha errada repetida.
 */
class AlertaDeAuditoria extends Notification
{
    public function __construct(public RegistroAuditoria $registro) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $registro = $this->registro;
        $quando = $registro->created_at->setTimezone(GoogleAgenda::FUSO)->format('d/m/Y H:i:s');

        return (new MailMessage)
            ->subject('Alerta de acesso no HC Brain: '.$registro->autor)
            ->greeting('Alerta de auditoria')
            ->line('**'.$registro->alerta.'**')
            ->line('Quem: '.$registro->autor.($registro->autor_area ? ' ('.$registro->autor_area.')' : ''))
            ->line('Quando: '.$quando.' (horário de Brasília)')
            ->line('IP: '.($registro->ip ?? 'não informado'))
            ->line('Navegador: '.Navegador::descrever($registro->navegador))
            ->action('Abrir a Auditoria', url(Telas::caminho('auditoria')))
            ->line('Se foi a própria pessoa (em casa, no celular, viajando), marque o alerta como conferido na tela de Auditoria.')
            ->salutation('Equipe Health Care');
    }
}
