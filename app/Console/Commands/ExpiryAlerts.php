<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Money;
use App\Support\Push;
use Illuminate\Console\Command;

/**
 * Avisa al equipo (push) de las pre-reservas que caducan en las próximas 24 horas
 * y de los pedidos reservados cuya proforma no se ha pagado en plazo. Una vez por pedido.
 */
class ExpiryAlerts extends Command
{
    protected $signature = 'orders:expiry-alerts';

    protected $description = 'Avisa por notificación de las pre-reservas que caducan en menos de 24 horas';

    public function handle(): int
    {
        $orders = Order::with('client')
            ->whereIn('status', OrderStatus::expirable())
            ->whereNull('expiry_alerted_at')
            ->whereBetween('expires_at', [now(), now()->addDay()])
            ->get();

        foreach ($orders as $o) {
            $what = match (true) {
                $o->status === OrderStatus::Requested => 'sin aprobar',
                $o->status === OrderStatus::Accepted => 'proforma sin enviar',
                (bool) $o->proforma_sent_at => "proforma enviada el {$o->proforma_sent_at->format('d/m')}, sin pagar",
                default => 'proforma enviada, sin pagar',
            };
            Push::toOffice(
                "Caduca pronto: {$o->number}",
                "{$o->client->name} · {$what} · ".Money::eur($o->amountDue())." · caduca el {$o->expires_at->format('d/m H:i')}",
                route('orders.show', $o),
                'expiry-'.$o->id,
            );
            $o->forceFill(['expiry_alerted_at' => now()])->saveQuietly();
        }
        $late = Order::with('client', 'lines')->latePayment()->whereNull('payment_alerted_at')->get();
        foreach ($late as $o) {
            Push::toOffice(
                "Proforma sin pagar: {$o->number}",
                "{$o->client->name} · ".Money::eur($o->total())." · plazo hasta el {$o->paymentDeadline()->format('d/m')} · evento el {$o->eventDay()->format('d/m')}",
                route('orders.show', $o),
                'payment-'.$o->id,
            );
            $o->forceFill(['payment_alerted_at' => now()])->saveQuietly();
        }
        $this->info("Avisos enviados: {$orders->count()} de caducidad, {$late->count()} de pago");

        return self::SUCCESS;
    }
}
