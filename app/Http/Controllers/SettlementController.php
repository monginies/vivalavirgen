<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Notifications\SettlementSent;
use App\Support\Settlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

/** Liquidación de la fianza de un pedido devuelto: precios de daños, PDF y envío al cliente. */
class SettlementController extends Controller
{
    public const STATUSES = [OrderStatus::Delivered, OrderStatus::Returned, OrderStatus::Closed];

    public function update(Request $request, Order $order)
    {
        abort_unless(in_array($order->status, self::STATUSES, true), 403);
        $data = $request->validate([
            'charges' => ['nullable', 'array'],
            'charges.*' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ]);
        Settlement::saveCharges($order, $data['charges'] ?? []);
        $order->update(['settlement_vat' => $request->boolean('settlement_vat')]);

        return redirect(route('orders.show', $order).'#liquidacion')->with('status', 'Liquidación guardada.');
    }

    public function pdf(Order $order)
    {
        abort_unless(in_array($order->status, self::STATUSES, true), 404);

        return Settlement::pdf($order)->stream(Settlement::filename($order));
    }

    public function send(Request $request, Order $order)
    {
        abort_unless(in_array($order->status, self::STATUSES, true), 403);
        $data = $request->validate(['email' => ['required', 'email'], 'note' => ['nullable', 'string', 'max:2000']]);
        if (Settlement::for($order)['pending']) {
            return redirect(route('orders.show', $order).'#liquidacion')->with('error', 'Hay arreglos sin valorar: apunta su coste antes de enviar la liquidación.');
        }
        try {
            Notification::route('mail', $data['email'])->notify(new SettlementSent($order, $data['note'] ?? null));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se ha podido enviar el email: '.$e->getMessage());
        }
        $order->update(['settlement_sent_at' => now(), 'settlement_sent_to' => $data['email']]);

        return redirect(route('orders.show', $order).'#liquidacion')->with('status', "Liquidación enviada a {$data['email']}.");
    }
}
