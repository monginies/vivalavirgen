<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Liquidación {{ $order->number }}</title>
<style>
    @page { margin: 26mm 18mm 22mm 18mm; }
    * { font-family: "DejaVu Sans", sans-serif; }
    body { font-size: 9.5pt; color: #2e3028; line-height: 1.45; }
    .muted { color: #6c6d61; }
    .head { width: 100%; border-bottom: 2px solid #9a9b88; padding-bottom: 10px; margin-bottom: 18px; }
    .head td { vertical-align: top; }
    .logo { width: 70px; height: 70px; }
    h1 { font-family: "DejaVu Serif", serif; font-weight: normal; font-size: 18pt; margin: 0; letter-spacing: 1px; }
    .boxes { width: 100%; margin-bottom: 18px; border-collapse: separate; }
    .boxes td { width: 50%; vertical-align: top; padding: 10px 12px; background: #f5f3ec; }
    .boxes td + td { border-left: 8px solid #fff; }
    .label { font-size: 7pt; letter-spacing: 1.2px; text-transform: uppercase; color: #6c6d61; margin-bottom: 3px; }
    table.lines { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
    table.lines th { font-size: 7pt; letter-spacing: 1px; text-transform: uppercase; color: #6c6d61; text-align: left; border-bottom: 1px solid #9a9b88; padding: 6px 5px; font-weight: normal; }
    table.lines td { padding: 6px 5px; border-bottom: 1px solid #e7e4d8; }
    .num { text-align: right; white-space: nowrap; }
    .totals { width: 55%; margin-left: 45%; border-collapse: collapse; }
    .totals td { padding: 4px 5px; }
    .totals .sub td { border-top: 1px solid #9a9b88; }
    .totals .grand td { border-top: 2px solid #2e3028; font-size: 12pt; font-weight: bold; padding-top: 7px; }
    .pay { margin-top: 18px; padding: 10px 12px; background: #5d604e; color: #fff; }
    .foot { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 7pt; color: #8a8b7c; text-align: center; }
</style>
</head>
<body>
@php($eur = fn ($v) => number_format((float) $v, 2, ',', '.').' €')
<div class="foot">Viva la Virgen · {{ collect([$company['name'], $company['tax_id'] ? 'NIF '.$company['tax_id'] : null, $company['address']])->filter()->join(' · ') }} — Documento sin validez fiscal; la factura se emite aparte</div>
<table class="head"><tr>
    <td style="width:80px"><img class="logo" src="{{ public_path('img/logo-320.png') }}" alt=""></td>
    <td><div style="font-family:'DejaVu Serif',serif;font-size:15pt">Viva la Virgen</div>
        <div class="muted">{{ $company['name'] }}@if ($company['tax_id']) · NIF {{ $company['tax_id'] }}@endif<br>{{ $company['address'] }}<br>{{ collect([$company['phone'], $company['email']])->filter()->join(' · ') }}</div></td>
    <td style="text-align:right"><h1>LIQUIDACIÓN<br>DE FIANZA</h1>
        <div style="margin-top:8px"><b>Pedido {{ $order->number }}</b><br><span class="muted">Fecha:</span> {{ now()->format('d/m/Y') }}</div></td>
</tr></table>

<table class="boxes"><tr>
    <td><div class="label">Cliente</div>@php($c = $order->client)<b>{{ $c->name }}</b><br>@if ($c->tax_id){{ $c->tax_id }}<br>@endif
        <span class="muted">{{ collect([$c->contact_name, $c->phone, $c->email])->filter()->join(' · ') }}</span></td>
    <td><div class="label">Evento</div>@if ($order->event_date)<b>{{ $order->event_date->isoFormat('dddd D [de] MMMM [de] YYYY') }}</b><br>@endif
        Entrega {{ $order->start_date->format('d/m/Y') }} · Recogida {{ $order->end_date->format('d/m/Y') }}<br>{{ $order->destination() ?: '' }}</td>
</tr></table>

@if ($s['groups'])
<p style="margin:0 0 8px">Al revisar el material a su vuelta se han encontrado estos daños y pérdidas:</p>
<table class="lines">
    <thead><tr><th>Artículo</th><th>Motivo</th><th class="num">Cant.</th><th class="num">Precio ud.</th><th class="num">Importe</th></tr></thead>
    <tbody>
    @foreach ($s['groups'] as $g)
        <tr>
            <td>@if ($g['code'])<span class="muted">{{ $g['code'] }}</span> · @endif{{ $g['article']->name }}</td>
            <td>{{ \App\Support\Settlement::REASONS[$g['status']] }}</td>
            <td class="num">{{ $g['qty'] }}</td>
            <td class="num">{{ $g['uniform'] && $g['unit_price'] !== null ? $eur($g['unit_price']) : '—' }}</td>
            <td class="num">{{ $g['pending'] ? 'pendiente' : $eur($g['amount']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@else
<p>Todo el material ha vuelto en buen estado.</p>
@endif

<table class="totals">
    @if ($s['groups'])
        <tr><td>Daños y pérdidas</td><td class="num">{{ $eur($s['subtotal']) }}</td></tr>
        @if ($s['vat'] > 0)<tr><td>IVA {{ rtrim(rtrim(number_format($s['vat_rate'], 2, ',', ''), '0'), ',') }} %</td><td class="num">+ {{ $eur($s['vat']) }}</td></tr>@endif
        <tr class="sub"><td>Total a descontar</td><td class="num">{{ $eur($s['total']) }}</td></tr>
    @endif
    <tr><td>Fianza depositada</td><td class="num">{{ $eur($s['deposit']) }}</td></tr>
    <tr class="grand"><td>{{ $s['due'] > 0 ? 'Importe a pagar' : 'Te devolvemos' }}</td><td class="num">{{ $eur($s['due'] > 0 ? $s['due'] : $s['refund']) }}</td></tr>
</table>

@if ($s['due'] > 0 && ($company['iban'] || $company['bizum']))
<div class="pay"><div class="label" style="color:#e7e4d8">Forma de pago</div>
    @if ($company['iban'])Transferencia: IBAN <b>{{ $company['iban'] }}</b>@if ($company['bank']) · {{ $company['bank'] }}@endif · Titular {{ $company['name'] }}<br>@endif
    @if ($company['bizum'])Bizum: <b>{{ $company['bizum'] }}</b><br>@endif
    Concepto: <b>{{ $order->number }} liquidación</b> · Importe: <b>{{ $eur($s['due']) }}</b></div>
@endif
@if ($s['pending'])<p class="muted" style="margin-top:14px">Hay arreglos pendientes de valorar; te enviaremos la liquidación definitiva cuando estén.</p>@endif
</body>
</html>
