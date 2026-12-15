@extends('layouts.app')
@section('title', 'Pedido '.$order->number)
@section('back', session('orders.list', route('orders.index')).'#ord-'.$order->id)
@section('back_label', 'Pedidos')
@section('content')
@php($money = fn ($v) => \App\Support\Money::eur($v))
<div class="head">
    <div>
        <h1>Pedido <span class="mono">{{ $order->number }}</span> <span class="badge {{ $order->status->color() }}">{{ $order->status->label() }}</span>@if ($order->source === 'web') <span class="badge blue">Web</span>@endif</h1>
        <div class="sub"><a href="{{ route('clients.show', $order->client) }}">{{ $order->client->name }}</a> · creado el {{ $order->created_at->format('d/m/Y') }}@if ($order->creator) por {{ $order->creator->name }}@endif</div>
    </div>
    @if ($order->status->isEditable())
        <a class="btn sec" href="{{ route('orders.edit', $order) }}">Editar</a>
    @endif
</div>

@if ($order->status->isExpirable() && $order->expires_at)
    <div class="flash {{ $order->expires_at->diffInHours(now(), true) < 24 ? 'ko' : 'ok' }}">
        Pre-reserva hasta el <b>{{ $order->expires_at->format('d/m/Y H:i') }}</b>. Si no se paga antes, caduca y el material se libera.
        <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap;justify-content:center;align-items:center">
            @foreach ([1, 2, 3] as $d)
                <form method="post" action="{{ route('orders.extend', $order) }}">@csrf<input type="hidden" name="days" value="{{ $d }}"><button class="btn sec sm">+{{ $d }} {{ $d > 1 ? 'días' : 'día' }}</button></form>
            @endforeach
            @if ($order->status === \App\Enums\OrderStatus::Requested)
                {{-- En la web, «Aceptar pedido» junto a las ampliaciones; en la app instalada va en su tarjeta --}}
                <form method="post" action="{{ route('orders.transition', $order) }}" class="cancel-web">@csrf
                    <input type="hidden" name="status" value="accepted"><button class="btn sm">Aceptar pedido</button>
                </form>
            @endif
            @if ($order->status->canCancel())
                {{-- En la web, aquí; en la app instalada va junto a «Aceptar pedido» o bajo «Enviar proforma» --}}
                <form method="post" action="{{ route('orders.transition', $order) }}" class="cancel-web" onsubmit="return confirm('¿Cancelar este pedido? El material quedará libre.{{ $order->deposit_paid_at ? " La reserva/fianza cobrada no se devuelve." : "" }}')">@csrf
                    <input type="hidden" name="status" value="cancelled"><button class="btn danger sm">Cancelar pedido</button>
                </form>
            @endif
        </div>
        @if ($order->extensions->isNotEmpty())
            <ul style="margin:10px 0 0;padding-left:18px;font-size:13px">
                @foreach ($order->extensions as $x)
                    <li>Ampliada <b>+{{ $x->days }} {{ $x->days > 1 ? 'días' : 'día' }}</b> el {{ $x->created_at->format('d/m H:i') }} @if ($x->user) por {{ $x->user->name }} @endif
                        <span class="muted">({{ $x->previous_expires_at?->format('d/m H:i') ?? '—' }} → {{ $x->new_expires_at->format('d/m H:i') }})</span></li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
@if ($order->status === \App\Enums\OrderStatus::Reserved)
    <div class="flash {{ $order->paymentOverdue() ? 'ko' : 'ok' }}">Reserva/fianza cobrada el <b>{{ $order->deposit_paid_at?->format('d/m/Y') }}</b>.
        Falta la proforma ({{ \App\Support\Money::eur($order->total()) }}): {{ $order->paymentOverdue() ? 'el plazo venció el' : 'plazo hasta el' }} <b>{{ $order->paymentDeadline()->format('d/m/Y') }}</b>.</div>
@endif
@if ($order->paid_at)
    <div class="flash ok">Marcado como pagado el <b>{{ $order->paid_at->format('d/m/Y') }}</b> a las <b>{{ $order->paid_at->format('H:i') }}</b>@if ($order->payer) por {{ $order->payer->name }}@endif.</div>
@endif
@if ($order->status === \App\Enums\OrderStatus::Expired)
    <div class="flash ko">La pre-reserva caducó y el material quedó libre. Puedes reactivarla si sigue habiendo disponibilidad.</div>
@endif

@if ($order->end_client_pays)
<div class="card">
    <h2>Paga el cliente final</h2>
    <p style="margin-top:0"><b>{{ $order->end_client_name }}</b>@if ($order->end_client_tax_id) · {{ $order->end_client_tax_id }}@endif @if ($order->end_client_address) · {{ $order->end_client_address }}@endif @if ($order->end_client_email) · {{ $order->end_client_email }}@endif<br>
        <span class="muted">Proforma y factura a su nombre, a precio de tarifa y sin retención. Pedido gestionado por {{ $order->client->trade_name ?: $order->client->name }}.</span></p>
    @if ($order->discount_percent > 0)
        <div class="head" style="margin:12px 0 6px"><h3 style="margin:0">Comisión del profesional: {{ rtrim(rtrim(number_format((float) $order->discount_percent, 2, ',', ''), '0'), ',') }} % · {{ $money($order->commissionAmount()) }}</h3></div>
        @if ($order->commission_settled_at)
            <form method="post" action="{{ route('orders.commission', $order) }}" class="actions" style="align-items:center">@csrf
                <span class="badge green">Liquidada el {{ $order->commission_settled_at->format('d/m/Y') }} · {{ \App\Models\Order::COMMISSION_METHODS[$order->commission_method] ?? '' }}</span>
                <input type="hidden" name="undo" value="1"><button class="btn sec sm">Deshacer</button>
            </form>
        @else
            <form method="post" action="{{ route('orders.commission', $order) }}" class="actions" style="align-items:center">@csrf
                <select name="method" required style="max-width:240px">
                    @foreach (\App\Models\Order::COMMISSION_METHODS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
                <button class="btn sm">Marcar comisión liquidada</button>
            </form>
        @endif
    @endif
</div>
@endif

{{-- «Proforma enviada» se marca sola al enviarla desde la tarjeta Proforma: sin botón aparte --}}
@php($S = \App\Enums\OrderStatus::class)
@php($next = $order->status->next())
@php($showNext = $next && $next[0] !== $S::ProformaSent)
@if ($order->status === $S::ProformaSent && $order->singlePayment())
    @php($next = [$S::Paid, 'Marcar pagado todo (proforma + fianza)'])
@endif
@if ($showNext || $order->status === $S::Expired || (! $next && ! $order->status->canCancel()))
<div @class(['card', 'app-only' => $order->status === $S::Requested && $order->expires_at])>
    <div class="actions">
        @if ($showNext)
            <form method="post" action="{{ route('orders.transition', $order) }}">@csrf
                <input type="hidden" name="status" value="{{ $next[0]->value }}"><button class="btn">{{ $next[1] }}</button>
            </form>
            @if ($order->status === $S::ProformaSent)
                {{-- La otra forma de pago: todo junto, o solo la fianza aunque el evento esté cerca --}}
                @php($alt = $next[0] === $S::Paid ? [$S::Reserved, 'Solo reserva/fianza cobrada'] : [$S::Paid, 'Pagado todo de una vez'])
                <form method="post" action="{{ route('orders.transition', $order) }}">@csrf
                    <input type="hidden" name="status" value="{{ $alt[0]->value }}"><button class="btn sec">{{ $alt[1] }}</button>
                </form>
            @endif
        @endif
        @if ($order->status === $S::Requested)
            {{-- App instalada: cancelar a la derecha de «Aceptar pedido» --}}
            <form method="post" action="{{ route('orders.transition', $order) }}" class="app-inline" onsubmit="return confirm('¿Cancelar este pedido? El material quedará libre.{{ $order->deposit_paid_at ? " La reserva/fianza cobrada no se devuelve." : "" }}')">@csrf
                <input type="hidden" name="status" value="cancelled"><button class="btn danger">Cancelar pedido</button>
            </form>
        @endif
        @if ($order->status === $S::Expired)
            <form method="post" action="{{ route('orders.transition', $order) }}">@csrf
                <input type="hidden" name="status" value="requested"><button class="btn">Reactivar pre-reserva</button>
            </form>
        @endif
        @unless ($next || $order->status === $S::Expired || $order->status->canCancel())
            <span class="muted">Pedido finalizado.</span>
        @endunless
    </div>
</div>
@endif

@if (! in_array($order->status, [\App\Enums\OrderStatus::Cancelled, \App\Enums\OrderStatus::Expired], true))
<div class="card" id="proforma">
    @php($pfEmail = old('email', $order->end_client_pays ? ($order->end_client_email ?: $order->client->email) : $order->client->email))
    <div class="head" style="margin-bottom:10px">@php($showAppEmail = $pfEmail && $order->status->canSendProforma())
        <h2 @class(['has-app-email' => $showAppEmail]) style="margin:0"><span class="web-text">Proforma</span> @if ($showAppEmail)<span class="app-email">{{ $pfEmail }}</span>@endif</h2>
        @if ($order->client->phone)<a class="app-tel" href="tel:{{ preg_replace('/[^0-9+]/', '', $order->client->phone) }}">@include('partials.icon', ['i' => 'phone']){{ $order->client->phone }}</a>@endif
        <a class="btn sec sm web-only" href="{{ route('orders.proforma', $order) }}" target="_blank">Ver PDF</a></div>
    @if ($order->proforma_sent_at)
        <p class="muted" style="margin-top:0">Enviada el {{ $order->proforma_sent_at->format('d/m/Y H:i') }} a {{ $order->proforma_sent_to }}.</p>
    @endif
    @if ($order->status === \App\Enums\OrderStatus::Requested)
        <p class="muted" style="margin:0">Podrás enviar la proforma cuando apruebes el pedido.</p>
    @endif
    @if ($order->status->canSendProforma())
        <form method="post" action="{{ route('orders.proforma.send', $order) }}" class="grid pf-form" style="grid-template-columns:minmax(0,320px) 1fr auto;gap:10px;align-items:end"
              onsubmit="const a = this.elements.assembly_amount; return !a || parseFloat(a.value) > 0 || confirm('El montaje está a 0 €. ¿Seguro que este pedido no lleva montaje?')">
            @csrf
            @if ($order->status !== \App\Enums\OrderStatus::Paid)
                <div class="field pf-assembly" style="margin:0;grid-column:1/-1;max-width:220px"><label for="f-pf-assembly">Montaje (€, sin IVA)</label>
                    <input id="f-pf-assembly" type="number" name="assembly_amount" step="0.01" min="0" value="{{ old('assembly_amount', (float) $order->assembly_amount) }}">
                    @error('assembly_amount')<div class="err">{{ $message }}</div>@enderror</div>
            @endif
            <div @class(['field pf-email', 'has-email' => $pfEmail]) style="margin:0"><label for="f-pf-email">Enviar a</label><input id="f-pf-email" type="email" name="email" value="{{ $pfEmail }}" required></div>
            <div class="field pf-note" style="margin:0"><label for="f-pf-note">Mensaje (opcional)</label><input id="f-pf-note" type="text" name="note" value="{{ old('note') }}" placeholder="Ej.: Hemos incluido el montaje del viernes por la tarde."></div>
            <button class="btn">{{ $order->proforma_sent_at ? 'Reenviar proforma' : 'Enviar proforma' }}</button>
        </form>
        @error('email')<div class="err">{{ $message }}</div>@enderror
        <script>if (matchMedia('(display-mode: standalone)').matches || navigator.standalone) { const e = document.getElementById('f-pf-email'); if (e && e.value) { e.readOnly = true; e.tabIndex = -1; } }</script>
        @if ($order->status === \App\Enums\OrderStatus::Accepted)
            <p class="hint">Al enviarla, el pedido pasa a «Proforma enviada».</p>
        @endif
    @endif
    @if ($order->status->canCancel() && $order->status !== \App\Enums\OrderStatus::Requested)
        <form method="post" action="{{ route('orders.transition', $order) }}" @class(['pf-cancel', 'app-only' => $order->status->isExpirable() && $order->expires_at]) style="margin-top:14px" onsubmit="return confirm('¿Cancelar este pedido? El material quedará libre.{{ $order->deposit_paid_at ? " La reserva/fianza cobrada no se devuelve." : "" }}')">@csrf
            <input type="hidden" name="status" value="cancelled"><button class="btn danger">Cancelar pedido</button>
        </form>
    @endif
</div>
@endif

@unless (in_array($order->status, [\App\Enums\OrderStatus::Cancelled, \App\Enums\OrderStatus::Expired], true))
@php($shippable = in_array($order->status, [\App\Enums\OrderStatus::Paid, \App\Enums\OrderStatus::Delivered, \App\Enums\OrderStatus::Returned, \App\Enums\OrderStatus::Closed], true))
<div class="card" id="expedicion">
    <div class="head" style="margin-bottom:10px"><h2 style="margin:0">Expedición</h2>
        @if ($shippable)<a class="btn sec sm" href="{{ route('expeditions.show', $order) }}">Ir a la expedición</a>
        @else<span class="muted">Pasará a Expediciones cuando el pedido esté pagado.</span>@endif</div>
    @if ($shippable)
        @php($outUnits = $order->units)
        @php($back = $outUnits->whereNotNull('return_status'))
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:14px;padding-bottom:14px;border-bottom:1px solid var(--line)">
            <span><b>Salida:</b> {{ $outUnits->count() }} unidades
                @if ($outUnits->isNotEmpty()) · <b>Entrada:</b> {{ $back->where('return_status', 'ok')->count() }} devueltas
                    @if ($n = $back->where('return_status', 'damaged')->count()), <span class="badge amber">{{ $n }} a reparar</span>@endif
                    @if ($n = $back->where('return_status', 'broken')->count()), <span class="badge red">{{ $n }} sin arreglo</span>@endif
                    @if ($n = $back->where('return_status', 'lost')->count()), <span class="badge red">{{ $n }} perdidas</span>@endif
                    @if ($n = $outUnits->whereNull('return_status')->count()) · {{ $n }} fuera @endif
                @endif
            </span>
        </div>
        @if ($bad = $back->whereIn('return_status', ['damaged', 'broken', 'lost']))
            @if ($bad->isNotEmpty())
                <p style="margin-top:0"><b>Incidencias a la vuelta:</b>
                    @foreach ($bad as $b){{ $b->unit->code }} {{ $b->unit->article->name }} ({{ mb_strtolower(\App\Models\OrderUnit::RETURN_LABELS[$b->return_status]) }})@unless ($loop->last), @endunless
@if (in_array($order->status, \App\Http\Controllers\SettlementController::STATUSES, true) && ($order->status !== \App\Enums\OrderStatus::Delivered || $order->units->whereIn('return_status', ['damaged', 'broken', 'lost'])->isNotEmpty()))
    @include('orders._settlement')
@endif @endforeach.
                    @if ($lostValue = $back->where('return_status', 'lost')->sum(fn ($b) => $b->unit->article->replacement_price))
                        Reposición de lo perdido: <b>{{ \App\Support\Money::eur($lostValue) }}</b>.
                    @endif
                </p>
            @endif
        @endif
    @endif
    @if ($order->status === \App\Enums\OrderStatus::Closed)
        <dl class="props">
            <dt>Entrega</dt><dd>{{ $order->delivery_time ?: '—' }}</dd><dt>Recogida</dt><dd>{{ $order->pickup_time ?: '—' }}</dd>
            <dt>Contacto en el lugar</dt><dd>{{ collect([$order->site_contact_name, $order->site_contact_phone])->filter()->join(' · ') ?: '—' }}</dd>
            @if ($order->logistics_notes)<dt>Notas</dt><dd>{!! nl2br(e($order->logistics_notes)) !!}</dd>@endif
        </dl>
    @else
    <form method="post" action="{{ route('orders.logistics', $order) }}">
        @csrf @method('patch')
        <div class="grid g2">
            @include('partials.field', ['name' => 'delivery_time', 'label' => 'Hora de entrega / montaje', 'value' => $order->delivery_time, 'hint' => 'Ej.: 10:00 o 9:00–11:00'])
            @include('partials.field', ['name' => 'pickup_time', 'label' => 'Hora de recogida / desmontaje', 'value' => $order->pickup_time])
            @include('partials.field', ['name' => 'site_contact_name', 'label' => 'Contacto en el lugar', 'value' => $order->site_contact_name, 'hint' => 'Planner, encargado de la finca…'])
            @include('partials.field', ['name' => 'site_contact_phone', 'label' => 'Teléfono del contacto', 'value' => $order->site_contact_phone, 'type' => 'tel'])
        </div>
        @include('partials.field', ['name' => 'logistics_notes', 'label' => 'Notas para logística', 'value' => $order->logistics_notes, 'type' => 'textarea',
            'hint' => 'Accesos, aparcamiento, planta, horarios de la finca, montaje especial… Sale en la hoja de expedición (las notas del pedido no).'])
        <button class="btn sec">Guardar datos de logística</button>
    </form>
    @endif
</div>
@endunless

<div class="grid g2">
    <div class="card">
        <h2>Fechas y destino</h2>
        <dl class="props">
            <dt>Evento</dt><dd>{{ $order->event_date?->format('d/m/Y') ?? '—' }}@if ($order->eventHours()) · {{ $order->eventHours() }}@endif</dd>
            @foreach (\App\Models\Order::EVENT_PEOPLE as $field => [$label])
                <dt>{{ $label }}</dt><dd>{{ $order->{$field} ?: '—' }}</dd>
            @endforeach
            <dt>Entrega</dt><dd>{{ $order->start_date->format('d/m/Y') }}</dd>
            <dt>Recogida</dt><dd>{{ $order->end_date->format('d/m/Y') }}</dd>
            @if ($order->venue)<dt>Finca</dt><dd><a href="{{ route('venues.edit', $order->venue) }}">{{ $order->venue->name }}</a></dd>@endif
            <dt>Destino</dt><dd>{{ collect([$order->destination_address, trim($order->destination_postal_code.' '.$order->destination_city)])->filter()->join(', ') ?: '—' }}</dd>
            <dt>Distancia</dt><dd>{{ $order->distance_km ? number_format($order->distance_km, 0, ',', '.').' km (ida)' : '—' }}</dd>
            <dt>Camiones</dt><dd>{{ $order->trucks }}</dd>
        </dl>
    </div>
    <div class="card">
        <h2>Importes</h2>
        @include('partials.order-totals', ['order' => $order, 'staff' => true])
        @include('partials.payment-plan', ['order' => $order])
    </div>
</div>

<div class="card table-wrap">
    <h2>Material</h2>
    <table>
        <thead><tr><th></th><th>Artículo</th><th class="num">Cantidad</th><th class="num hide-sm">Precio ud.</th><th class="num">Importe</th><th class="num">Libres en esas fechas</th></tr></thead>
        <tbody>
        @foreach ($order->lines as $l)
            @php($av = $availability[$l->article_id])
            <tr>
                <td style="width:44px">@if ($p = $l->article->backofficePhotoUrl())<img class="thumb" src="{{ $p }}" alt="">@else<div class="thumb"></div>@endif</td>
                <td><span class="mono">{{ $l->article->reference }}</span> · <a href="{{ route('articles.show', $l->article) }}">{{ $l->article->name }}</a>
                    @if ($inc = $l->article->componentsSummary())<br><span class="muted" style="font-size:13px">Incluye: {{ $inc }}</span>@endif
                    @include('partials.unit-texts', ['line' => $l, 'missing' => 'Escríbelos en «Editar».'])</td>
                <td class="num" data-label="Cant.">{{ $l->quantity }}</td>
                <td class="num hide-sm">{{ $money($l->unit_price) }}</td>
                <td class="num" data-label="Importe">{{ $money($l->total()) }}</td>
                <td class="num end" data-label="Libres">
                    @if ($order->status->isBlocking() && $l->quantity > $av['available'])
                        <span class="badge red">Faltan {{ $l->quantity - max(0, $av['available']) }}</span>
                    @else
                        <span class="muted">{{ $av['available'] - ($order->status->isBlocking() ? $l->quantity : 0) }} de {{ $av['capacity'] }}</span>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

@if ($order->notes)
    <div class="card"><h2>Notas</h2><p>{!! nl2br(e($order->notes)) !!}</p></div>
@endif
<script>
// En la app instalada en el móvil, la tarjeta Expedición va al final del pedido
if (matchMedia('(display-mode: standalone)').matches || navigator.standalone) {
    const exp = document.getElementById('expedicion');
    if (exp) exp.parentNode.appendChild(exp);
}
</script>
@endsection
