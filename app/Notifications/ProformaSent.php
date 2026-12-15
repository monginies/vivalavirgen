<?php

namespace App\Notifications;

use App\Models\Order;
use App\Support\Proforma;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ProformaSent extends Notification
{
    public function __construct(public Order $order, public ?string $note = null) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $o = $this->order;
        $mail = (new MailMessage)
            ->subject("Proforma {$o->number} · Viva la Virgen")
            ->greeting('¡Hola!')
            ->line("Te enviamos la proforma de tu pedido **{$o->number}** para el ".($o->event_date ?? $o->start_date)->format('d/m/Y').'.');
        if ($this->note) {
            $mail->line($this->note);
        }
        $mail->line($o->paymentPlanText());
        if ($o->expires_at && $o->status->isExpirable()) {
            $mail->line("El material queda reservado hasta el {$o->expires_at->format('d/m/Y')}. Para confirmarlo, paga antes de esa fecha la reserva/fianza (o el pago único) indicando **{$o->number}** en el concepto.");
        }
        if ($o->source === 'web') {
            $mail->action('Ver mi pedido', route('portal.orders.show', $o->number));
        }

        return $mail
            ->line('Si tienes cualquier duda, responde a este email.')
            ->attachData(Proforma::pdf($o)->output(), Proforma::filename($o), ['mime' => 'application/pdf']);
    }
}
