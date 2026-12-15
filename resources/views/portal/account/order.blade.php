@extends('layouts.portal')
@section('title', 'Pedido '.$order->number)
@section('content')
@php($money = fn ($v) => \App\Support\Money::eur($v))
<p style="margin:0 0 14px"><a href="{{ route('portal.account') }}">← Mis pedidos</a></p>
<div class="head"><div><h1>Pedido <span class="mono">{{ $order->number }}</span> <span class="badge {{ $order->status->color() }}" style="vertical-align:middle">{{ $order->status->label() }}</span></h1>
    <div class="sub">Solicitado el {{ $order->created_at->format('d/m/Y') }}</div></div>
    <div class="actions">@if ($order->proforma_sent_at)<a class="btn" href="{{ route('portal.orders.proforma', $order->number) }}">Descargar proforma (PDF)</a>@endif
        @if ($order->settlement_sent_at)<a class="btn sec" href="{{ route('portal.orders.settlement', $order->number) }}">Liquidación de la fianza (PDF)</a>@endif</div>
</div>
@if ($order->proforma_sent_at && auth('client')->user()->professionLabel())
    @php($ec = ['name' => $order->end_client_name, 'email' => $order->end_client_email, 'tax_id' => $order->end_client_tax_id, 'address' => $order->end_client_address])
    <div class="card">
        <h2>Proforma para tu cliente</h2>
        <p class="muted" style="margin-top:0">Con los precios de tarifa, sin tu comisión. Aparece «Pedido gestionado por {{ auth('client')->user()->trade_name ?: auth('client')->user()->name }}» y tu cliente paga a Viva la Virgen con los datos de pago de la proforma.</p>
        <form method="post" action="{{ route('portal.orders.end-client', $order->number) }}">
            @csrf
            <div class="grid g2">
                @include('partials.field', ['name' => 'name', 'label' => 'Nombre de tu cliente', 'value' => $ec['name'] ?? null, 'required' => true, 'attrs' => 'maxlength=150'])
                @include('partials.field', ['name' => 'email', 'label' => 'Email de tu cliente', 'value' => $ec['email'] ?? null, 'type' => 'email', 'hint' => 'Solo hace falta para enviársela.'])
                @include('partials.field', ['name' => 'tax_id', 'label' => 'NIF (opcional)', 'value' => $ec['tax_id'] ?? null, 'attrs' => 'maxlength=20'])
                @include('partials.field', ['name' => 'address', 'label' => 'Dirección (opcional)', 'value' => $ec['address'] ?? null, 'attrs' => 'maxlength=255'])
            </div>
            <div class="actions">
                <button class="btn sec" name="action" value="download">Descargar PDF</button>
                <button class="btn" name="action" value="send">Enviar a mi cliente</button>
            </div>
            <p class="hint">Al enviarla, te ponemos en copia y, si tu cliente responde, la respuesta te llega a ti.</p>
        </form>
    </div>
@endif
@if ($order->status->isExpirable() && $order->expires_at)
    <div class="flash ok">Material pre-reservado hasta el {{ $order->expires_at->format('d/m/Y H:i') }}. En breve recibirás una proforma con los datos para realizar el pago.</div>
@endif
<div class="grid g2">
    <div class="card">
        <h2>Evento</h2>
        <dl class="props">
            @if ($order->event_date)<dt>Fecha</dt><dd>{{ $order->event_date->isoFormat('dddd D [de] MMMM [de] YYYY') }}</dd>@endif
            @if ($order->eventHours())<dt>Horario</dt><dd>{{ $order->eventHours() }}</dd>@endif
            @foreach (\App\Models\Order::EVENT_PEOPLE as $field => [$label])
                @if ($order->{$field})<dt>{{ $label }}</dt><dd>{{ $order->{$field} }}</dd>@endif
            @endforeach
            <dt>Entrega</dt><dd>{{ $order->start_date->format('d/m/Y') }}</dd>
            <dt>Recogida</dt><dd>{{ $order->end_date->format('d/m/Y') }}</dd>
            <dt>Lugar</dt><dd>{{ $order->destination() ?: '—' }}</dd>
        </dl>
    </div>
    <div class="card">
        <h2>Importe</h2>
        @include('partials.order-totals', ['order' => $order])
        @include('partials.payment-plan', ['order' => $order])
    </div>
</div>
<div class="card table-wrap">
    <h2>Material</h2>
    <table>
        <thead><tr><th colspan="2">Artículo</th><th class="num">Cantidad</th><th class="num">Precio ud.</th><th class="num">Importe</th></tr></thead>
        <tbody>
        @foreach ($order->lines as $l)
            <tr>
                <td style="width:56px">@if ($p = $l->article->backofficePhotoUrl())<img class="thumb" src="{{ $p }}" alt="">@endif</td>
                <td>{{ $l->article->name }}@if ($inc = $l->article->componentsSummary())<br><span class="muted" style="font-size:13px">Incluye: {{ $inc }}</span>@endif
                    @include('partials.unit-texts', ['line' => $l, 'missing' => 'Escríbenos para concretarlos.'])</td>
                <td class="num">{{ $l->quantity }}</td>
                <td class="num">{{ $money($l->unit_price) }}</td>
                <td class="num">{{ $money($l->total()) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endsection
