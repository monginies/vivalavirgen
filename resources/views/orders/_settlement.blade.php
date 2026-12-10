{{-- Liquidación de la fianza: daños y pérdidas a la vuelta, descontados de la fianza --}}
@php($s = \App\Support\Settlement::for($order))
@php($eur = fn ($v) => \App\Support\Money::eur($v))
<div class="card" id="liquidacion">
    <div class="head" style="margin-bottom:10px"><h2 style="margin:0">Liquidación de la fianza</h2>
        <a class="btn sec sm web-only" href="{{ route('orders.settlement.pdf', $order) }}" target="_blank">Ver PDF</a></div>
    @if ($order->settlement_sent_at)<p class="muted" style="margin-top:0">Enviada el {{ $order->settlement_sent_at->format('d/m/Y H:i') }} a {{ $order->settlement_sent_to }}.</p>@endif
    <form method="post" action="{{ route('orders.settlement.update', $order) }}">
        @csrf
        @if ($s['groups'])
            <div class="table-wrap"><table>
                <thead><tr><th>Artículo</th><th>Motivo</th><th class="num">Cant.</th><th class="num" style="width:130px">Precio ud. (€)</th><th class="num">Importe</th></tr></thead>
                <tbody>
                @foreach ($s['groups'] as $g)
                    <tr>
                        <td>@if ($g['code'])<span class="mono">{{ $g['code'] }}</span> · @endif{{ $g['article']->name }}
                            <div class="muted" style="font-size:13px">Reposición: {{ $eur($g['article']->replacement_price) }}</div></td>
                        <td>{{ \App\Support\Settlement::REASONS[$g['status']] }}</td>
                        <td class="num">{{ $g['qty'] }}</td>
                        <td class="num">
                            @if ($g['uniform'])
                                <input type="number" name="charges[{{ $g['key'] }}]" step="0.01" min="0" value="{{ $g['unit_price'] !== null ? $g['unit_price'] : '' }}"
                                    placeholder="{{ $g['status'] === 'damaged' ? 'arreglo' : '' }}" style="width:110px;text-align:right">
                            @else<span class="muted">varios</span>@endif
                        </td>
                        <td class="num">@if ($g['pending'])<span class="badge amber">{{ $g['pending'] }} sin valorar</span>@else{{ $eur($g['amount']) }}@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            @if ($s['pending'])<p class="hint" style="color:var(--amber)">Hay {{ $s['pending'] }} {{ $s['pending'] === 1 ? 'pieza' : 'piezas' }} para reparar sin coste: apúntalo aquí o en <a href="{{ route('repairs.index') }}">Reparaciones</a> cuando lo sepas.</p>@endif
            <label class="check" style="margin:8px 0"><input type="hidden" name="settlement_vat" value="0"><input type="checkbox" name="settlement_vat" value="1" @checked($order->settlement_vat)> Aplicar IVA ({{ rtrim(rtrim(number_format((float) $order->vat_rate, 2, ',', ''), '0'), ',') }} %) a los daños</label>
        @else
            <p style="margin-top:0">No hay nada roto ni perdido: se devuelve la fianza entera.</p>
        @endif
        <table class="totals-tbl" style="max-width:420px;margin-left:auto">
            @if ($s['groups'])
                <tr><td>Daños y pérdidas</td><td class="num">{{ $eur($s['subtotal']) }}</td></tr>
                @if ($s['vat'] > 0)<tr><td>IVA</td><td class="num">+ {{ $eur($s['vat']) }}</td></tr>@endif
                <tr class="sub"><td>Total a descontar</td><td class="num">{{ $eur($s['total']) }}</td></tr>
            @endif
            <tr><td>Fianza</td><td class="num">{{ $eur($s['deposit']) }}</td></tr>
            <tr class="grand"><td>{{ $s['due'] > 0 ? 'A cobrar al cliente' : 'A devolver al cliente' }}</td><td class="num">{{ $eur($s['due'] > 0 ? $s['due'] : $s['refund']) }}</td></tr>
        </table>
        @if ($s['groups'])<div class="actions" style="margin-top:10px"><button class="btn sec">Guardar</button></div>@endif
    </form>
    <form method="post" action="{{ route('orders.settlement.send', $order) }}" class="grid" style="grid-template-columns:minmax(0,320px) 1fr auto;gap:10px;align-items:end;margin-top:14px">
        @csrf
        <div class="field" style="margin:0"><label for="f-st-email">Enviar a</label><input id="f-st-email" type="email" name="email" value="{{ old('email', $order->client->email) }}" required></div>
        <div class="field" style="margin:0"><label for="f-st-note">Mensaje (opcional)</label><input id="f-st-note" type="text" name="note" placeholder="Ej.: Te devolvemos la fianza esta semana."></div>
        <button class="btn" @disabled($s['pending'])>{{ $order->settlement_sent_at ? 'Reenviar liquidación' : 'Enviar liquidación' }}</button>
    </form>
    <p class="hint">La factura de los daños se hace aparte, en Holded, con estos importes.</p>
</div>
