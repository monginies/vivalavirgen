<?php

namespace App\Notifications;

use App\Models\Order;
use App\Support\Money;
use App\Support\Settlement;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SettlementSent extends Notification
{
    public function __construct(public Order $order, public ?string $note = null) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $o = $this->order;
        $s = Settlement::for($o);
        $mail = (new MailMessage)
            ->subject("Liquidación de la fianza · pedido {$o->number} · Viva la Virgen")
            ->greeting('¡Hola!')
            ->line("Te enviamos la liquidación de la fianza de tu pedido **{$o->number}**, una vez revisado el material a su vuelta.");
        if ($this->note) {
            $mail->line($this->note);
        }
        $mail->line($s['groups']
            ? 'Daños y pérdidas: '.Money::eur($s['total']).'. Fianza: '.Money::eur($s['deposit']).'.'
            : 'Todo el material ha vuelto bien.');
        $mail->line($s['due'] > 0
            ? '**Importe a pagar: '.Money::eur($s['due']).'**. Puedes hacer la transferencia indicando **'.$o->number.'** en el concepto.'
            : '**Te devolvemos '.Money::eur($s['refund']).'** de la fianza.');
        if ($o->source === 'web') {
            $mail->action('Ver mi pedido', route('portal.orders.show', $o->number));
        }

        return $mail
            ->line('Si tienes cualquier duda, responde a este email.')
            ->attachData(Settlement::pdf($o)->output(), Settlement::filename($o), ['mime' => 'application/pdf']);
    }
}
