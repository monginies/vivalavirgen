{{-- Plan de pago: reserva/fianza al confirmar y proforma antes del plazo (o todo junto si el evento está cerca). Parámetros: $order --}}
@php
    $eur = fn ($v) => \App\Support\Money::eur($v);
    $S = \App\Enums\OrderStatus::class;
    $paid = in_array($order->status, [$S::Paid, $S::Delivered, $S::Returned, $S::Closed], true);
@endphp
@if ($order->deposit_amount > 0 && ! in_array($order->status, [$S::Cancelled, $S::Expired], true))
<div class="pay-plan" style="margin-top:14px;padding:12px 14px;border:1px solid var(--line, #d3d0c2);border-radius:10px;font-size:14px">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--muted, #777);margin-bottom:6px">Cómo se paga</div>
    @if ($paid)
        <div>✓ Reserva/fianza {{ $eur($order->deposit_amount) }} y proforma {{ $eur($order->total()) }} pagadas.</div>
        <div class="muted" style="margin-top:4px">La reserva/fianza se devuelve después del evento, una vez revisado el material.</div>
    @elseif ($order->singlePayment())
        <div><b>Pago único al confirmar: {{ $eur($order->amountDue()) }}</b> (proforma {{ $eur($order->total()) }} + reserva/fianza {{ $eur($order->deposit_amount) }}).</div>
        <div class="muted" style="margin-top:4px">El evento es en menos de {{ (int) \App\Models\Setting::number('single_payment_days') }} días. La reserva/fianza se devuelve después del evento, una vez revisado el material.</div>
    @else
        <ol style="margin:0;padding-left:20px">
            <li style="margin-bottom:4px">@if ($order->deposit_paid_at)✓ @endif<b>Reserva/fianza: {{ $eur($order->deposit_amount) }}</b> al confirmar
                @if ($order->deposit_paid_at)<span class="muted">(cobrada el {{ $order->deposit_paid_at->format('d/m/Y') }})</span>@endif
                <div class="muted">Sin IVA. Se devuelve después del evento, una vez revisado el material; se pierde si se cancela.</div></li>
            <li><b>Proforma: {{ $eur($order->total()) }}</b> antes del <b @class(['err' => $order->paymentOverdue()])>{{ $order->paymentDeadline()->format('d/m/Y') }}</b>
                @if ($order->paymentOverdue())<span class="badge red">Plazo vencido</span>@endif</li>
        </ol>
    @endif
</div>
@endif
