<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Proforma {{ $order->number }}</title>
<style>
    @page { margin: 26mm 18mm 22mm 18mm; }
    * { font-family: "DejaVu Sans", sans-serif; }
    body { font-size: 9.5pt; color: #2e3028; line-height: 1.45; }
    .serif { font-family: "DejaVu Serif", serif; }
    .muted { color: #6c6d61; }
    .head { width: 100%; border-bottom: 2px solid #9a9b88; padding-bottom: 10px; margin-bottom: 18px; }
    .head td { vertical-align: top; }
    .logo { width: 70px; height: 70px; }
    h1 { font-family: "DejaVu Serif", serif; font-weight: normal; font-size: 22pt; margin: 0; letter-spacing: 1px; }
    .tag { font-size: 7.5pt; letter-spacing: 1.5px; text-transform: uppercase; color: #6c6d61; }
    .boxes { width: 100%; margin-bottom: 18px; border-collapse: separate; border-spacing: 0; }
    .boxes td { width: 50%; vertical-align: top; padding: 10px 12px; background: #f5f3ec; }
    .boxes td + td { border-left: 8px solid #fff; }
    .label { font-size: 7pt; letter-spacing: 1.2px; text-transform: uppercase; color: #6c6d61; margin-bottom: 3px; }
    table.lines { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
    table.lines th { font-size: 7pt; letter-spacing: 1px; text-transform: uppercase; color: #6c6d61; text-align: left; border-bottom: 1px solid #9a9b88; padding: 6px 5px; font-weight: normal; }
    table.lines td { padding: 6px 5px; border-bottom: 1px solid #e7e4d8; }
    .num, table.lines th.num { text-align: right; white-space: nowrap; }
    .totals { width: 52%; margin-left: 48%; border-collapse: collapse; }
    .totals td { padding: 4px 5px; }
    .totals .sub td { border-top: 1px solid #9a9b88; }
    .totals .grand td { border-top: 2px solid #2e3028; font-size: 12pt; font-weight: bold; padding-top: 7px; }
    .commission { padding: 12px 14px; background: #5d604e; color: #fff; border-left: 5px solid #9a9b88; }
    .deposit { margin-top: 8px; padding: 8px 12px; border: 1px solid #d3d0c2; }
    .pay { margin-top: 18px; padding: 10px 12px; background: #5d604e; color: #fff; }
    .pay .label { color: #e7e4d8; }
    .pay .muted { color: #e7e4d8; }
    .terms { margin-top: 16px; font-size: 8.5pt; color: #4a4c3d; }
    .conditions { font-size: 8.6pt; line-height: 1.5; color: #2e3028; }
    .accept { margin-top: 8mm; padding: 4mm 5mm; border: 1px solid #d3d0c2; }
    .sign-line { border-bottom: 1px solid #2e3028; height: 9mm; }
    .foot { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 7pt; color: #8a8b7c; text-align: center; }
</style>
</head>
<body>
@php($eur = fn ($v) => number_format((float) $v, 2, ',', '.').' €')
@php($pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ','))
<div class="foot">Viva la Virgen · {{ collect([$company['name'], $company['tax_id'] ? 'NIF '.$company['tax_id'] : null, $company['address']])->filter()->join(' · ') }} — Documento proforma sin validez fiscal</div>

<table class="head"><tr>
    <td style="width:80px"><img class="logo" src="{{ public_path('img/logo-320.png') }}" alt=""></td>
    <td>
        <div class="serif" style="font-size:15pt">Viva la Virgen</div>
        <div class="muted">{{ $company['name'] }}@if ($company['tax_id']) · NIF {{ $company['tax_id'] }}@endif<br>{{ $company['address'] }}<br>
            {{ collect([$company['phone'], $company['email']])->filter()->join(' · ') }}</div>
    </td>
    <td style="text-align:right">
        <h1>PROFORMA</h1>
        <div style="margin-top:8px"><b>{{ $order->number }}</b><br>
            <span class="muted">Fecha:</span> {{ now()->format('d/m/Y') }}<br>
            @if ($order->expires_at && $order->status->isExpirable())<span class="muted">Válida hasta:</span> {{ $order->expires_at->format('d/m/Y') }}@endif
        </div>
    </td>
</tr></table>

<table class="boxes"><tr>
    <td>
        <div class="label">Cliente</div>
        @php($c = $order->client)
        @if (! empty($endClient))
            {{-- Proforma para el cliente final de un profesional --}}
            <b>{{ $endClient['name'] }}</b><br>
            @if (! empty($endClient['tax_id'])){{ $endClient['tax_id'] }}<br>@endif
            @if (! empty($endClient['address'])){{ $endClient['address'] }}<br>@endif
            @if (! empty($endClient['email']))<span class="muted">{{ $endClient['email'] }}</span><br>@endif
            <div style="margin-top:6px">Pedido gestionado por: <b>{{ $c->trade_name ?: $c->name }}</b></div>
        @else
            <b>{{ $c->name }}</b><br>
            @if ($c->trade_name)<span class="muted">{{ $c->trade_name }}</span><br>@endif
            @if ($c->tax_id){{ $c->tax_id }}<br>@endif
            @if ($addr = collect([$c->address, trim($c->postal_code.' '.$c->city), $c->province])->filter()->join(', ')){{ $addr }}<br>@endif
            <span class="muted">{{ collect([$c->contact_name, $c->phone, $c->email])->filter()->join(' · ') }}</span>
        @endif
    </td>
    <td>
        <div class="label">Evento</div>
        @if ($order->event_date)<b>{{ $order->event_date->isoFormat('dddd D [de] MMMM [de] YYYY') }}</b><br>@endif
        Entrega {{ $order->start_date->format('d/m/Y') }} · Recogida {{ $order->end_date->format('d/m/Y') }}<br>
        {{ $order->destination() ?: 'Lugar por confirmar' }}
    </td>
</tr></table>

<table class="lines">
    <thead><tr><th style="width:15mm"></th><th style="width:70px">Ref.</th><th>Artículo</th><th class="num">Cant.</th><th class="num">Precio ud.</th><th class="num">Importe</th></tr></thead>
    <tbody>
    @foreach ($order->lines as $l)
        <tr>
            <td>@if ($img = \App\Support\Expedition::photo($l->article))<img src="{{ $img }}" alt="" style="width:13mm;height:13mm;object-fit:cover;border-radius:1mm">@endif</td>
            <td class="muted">{{ $l->article->reference }}</td>
            <td>{{ $l->article->name }}@if ($l->article->dimensions)<br><span class="muted" style="font-size:8pt">{{ $l->article->dimensions }}</span>@endif
                @if ($inc = $l->article->componentsSummary())<br><span class="muted" style="font-size:8pt">Incluye: {{ $inc }}</span>@endif
                @if ($l->article->sold)<div class="muted" style="font-size:8pt">Venta: no se devuelve</div>@endif
                @if ($l->article->customizable || $l->custom_texts)<div style="margin-top:2px;font-size:8.5pt"><span class="muted">Textos:</span> {{ collect($l->texts())->map(fn ($t, $i) => ($i + 1).'. '.($t ? '«'.$t.'»' : 'pendiente'))->join(' · ') }}</div>@endif</td>
            <td class="num">{{ $l->quantity }}</td>
            <td class="num">{{ $eur($l->unit_price) }}</td>
            <td class="num">{{ $eur($l->total()) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

{{-- Con descuento / comisión: va en un recuadro destacado a la izquierda y el material ya sale con ella aplicada --}}
@php($disc = $order->discount_percent > 0)
<table style="width:100%;border-collapse:collapse"><tr>
<td style="width:44%;vertical-align:top;padding-right:4%">
    @if ($disc)
        <div class="commission">
            <div class="label" style="color:#e7e4d8">{{ $order->discountLabel() }}</div>
            <div style="font-size:20pt;line-height:1.15"><b>{{ $pct($order->discount_percent) }} %</b> <span style="font-size:13pt">· {{ $eur($order->discountAmount()) }}</span></div>
            <div style="font-size:8pt;color:#e7e4d8;margin-top:3px">Aplicado al material (tarifa {{ $eur($order->subtotal()) }}).</div>
        </div>
    @endif
</td>
<td style="vertical-align:top">
<table class="totals" style="width:100%;margin-left:0">
    @if ($disc)
        <tr><td>Material <span class="muted">(con {{ mb_strtolower($order->discountLabel()) }})</span></td><td class="num">{{ $eur($order->subtotal() - $order->discountAmount()) }}</td></tr>
    @else
        <tr><td>Material</td><td class="num">{{ $eur($order->subtotal()) }}</td></tr>
    @endif
    <tr><td>Transporte @if ($order->distance_km)<span class="muted">({{ $order->distance_km }} km, {{ $order->trucks }} {{ $order->trucks > 1 ? 'camiones' : 'camión' }})</span>@endif</td><td class="num">{{ $eur($order->transport_amount) }}</td></tr>
    @if ($order->assembly_amount > 0)<tr><td>Montaje</td><td class="num">{{ $eur($order->assembly_amount) }}</td></tr>@endif
    <tr class="sub"><td>Base imponible</td><td class="num">{{ $eur($order->taxableBase()) }}</td></tr>
    <tr><td>IVA {{ $pct($order->vat_rate) }} %</td><td class="num">+ {{ $eur($order->vatAmount()) }}</td></tr>
    @if ($order->withholding_rate > 0)
        <tr><td>Retención IRPF {{ $pct($order->withholding_rate) }} %</td><td class="num">− {{ $eur($order->withholdingAmount()) }}</td></tr>
    @endif
    <tr class="sub"><td><b>Total proforma</b></td><td class="num"><b>{{ $eur($order->total()) }}</b></td></tr>
    @if ($order->deposit_amount > 0)
        <tr><td>Reserva/fianza <span class="muted">(sin IVA, se devuelve)</span></td><td class="num">+ {{ $eur($order->deposit_amount) }}</td></tr>
    @endif
    <tr class="grand"><td>Total a pagar</td><td class="num">{{ $eur($order->amountDue()) }}</td></tr>
</table>
</td>
</tr></table>

@php($paidAll = in_array($order->status, [\App\Enums\OrderStatus::Paid, \App\Enums\OrderStatus::Delivered, \App\Enums\OrderStatus::Returned, \App\Enums\OrderStatus::Closed], true))
@if ($order->deposit_amount > 0 || $company['iban'] || $company['bizum'])
<div class="pay">
    <div class="label">Forma de pago</div>
    @if ($order->deposit_amount > 0 && ! $paidAll)
        @if ($order->singlePayment())
            <b>Pago único al confirmar: {{ $eur($order->amountDue()) }}</b> (proforma {{ $eur($order->total()) }} + reserva/fianza {{ $eur($order->deposit_amount) }}), porque el evento es en menos de {{ (int) \App\Models\Setting::number('single_payment_days') }} días.<br>
        @else
            1. Al confirmar, <b>reserva/fianza: {{ $eur($order->deposit_amount) }}</b>@if ($order->deposit_paid_at) (cobrada el {{ $order->deposit_paid_at->format('d/m/Y') }})@endif.<br>
            2. Antes del <b>{{ $order->paymentDeadline()->format('d/m/Y') }}</b>, <b>total de la proforma: {{ $eur($order->total()) }}</b>.<br>
        @endif
        <span class="muted">La reserva/fianza no lleva IVA; se devuelve después del evento, una vez revisado el material, descontando roturas o pérdidas. Si se cancela el pedido, no se devuelve.</span><br>
    @endif
    @if ($company['iban'])Transferencia: IBAN <b>{{ $company['iban'] }}</b>@if ($company['bank']) · {{ $company['bank'] }}@endif · Titular {{ $company['name'] }}<br>@endif
    @if ($company['bizum'])Bizum: <b>{{ $company['bizum'] }}</b><br>@endif
    Concepto: <b>{{ $order->number }}</b>@if ($order->deposit_amount <= 0 || $paidAll) · Importe: <b>{{ $eur($order->amountDue()) }}</b>@endif
</div>
@endif

@if ($terms)
{{-- Condiciones generales y aceptación del cliente --}}
<div style="page-break-before: always"></div>
<table class="head"><tr>
    <td style="width:80px"><img class="logo" src="{{ public_path('img/logo-320.png') }}" alt=""></td>
    <td><div class="serif" style="font-size:15pt">Viva la Virgen</div><div class="muted">Proforma {{ $order->number }}</div></td>
    <td style="text-align:right"><h1 style="font-size:15pt">CONDICIONES GENERALES<br>DEL ALQUILER</h1></td>
</tr></table>
<div class="conditions">{!! nl2br(e($terms)) !!}</div>
<div class="accept">
    <div class="label">Aceptación del cliente</div>
    Mediante firma o confirmación escrita, el cliente declara haber leído y aceptado todas las condiciones.
    <table style="width:100%;margin-top:9mm"><tr>
        <td style="width:45%">Firma del cliente:<div class="sign-line"></div></td>
        <td style="width:35%;padding-left:6mm">Nombre completo:<div class="sign-line"></div></td>
        <td style="padding-left:6mm">Fecha:<div class="sign-line"></div></td>
    </tr></table>
</div>
@endif

{{-- Página 2: precios de reposición del material alquilado --}}
<div style="page-break-before: always"></div>
<table class="head"><tr>
    <td style="width:80px"><img class="logo" src="{{ public_path('img/logo-320.png') }}" alt=""></td>
    <td><div class="serif" style="font-size:15pt">Viva la Virgen</div><div class="muted">Anexo a la proforma {{ $order->number }}</div></td>
    <td style="text-align:right"><h1 style="font-size:16pt">PRECIOS DE REPOSICIÓN</h1><div class="tag">Material alquilado</div></td>
</tr></table>
<p>Si alguna pieza se devuelve rota, deteriorada o no se devuelve, se facturará a su precio de reposición por unidad, descontándolo de la fianza. Estos son los precios por unidad del material de este pedido:</p>
<table class="lines">
    <thead><tr><th style="width:70px">Ref.</th><th>Artículo</th><th class="num">Precio de reposición por unidad</th></tr></thead>
    <tbody>
    @foreach ($order->lines as $l)
        <tr>
            <td class="muted">{{ $l->article->reference }}</td>
            <td>{{ $l->article->name }}@if ($l->article->dimensions)<br><span class="muted" style="font-size:8pt">{{ $l->article->dimensions }}</span>@endif</td>
            <td class="num">{{ $eur($l->article->replacement_price) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
<p class="terms">Precios por unidad, sin IVA. Solo se factura la reposición de las piezas dañadas o no devueltas, tras revisar el material a su regreso.</p>
</body>
</html>
