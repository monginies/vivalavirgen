@extends('layouts.portal')
@section('title', 'Mi pedido')
@section('content')
@php
    $money = fn ($v) => \App\Support\Money::eur($v);
    $approved = $client?->isApproved();
    $totals = (bool) $approved; // sin cuenta aprobada solo se ve el PVP de cada artículo
    $short = $lines->filter(fn ($l) => isset($availability[$l['article']->id]) && $l['quantity'] > $availability[$l['article']->id]);
@endphp
<div class="head"><h1>Mi pedido</h1>@if ($lines->isNotEmpty())<a class="btn sec" href="{{ route('portal.home') }}">+ Seguir añadiendo</a>@endif</div>

@if ($lines->isEmpty())
    <div class="card empty">Tu pedido está vacío. <a href="{{ route('portal.home') }}">Ver el catálogo</a></div>
@else
@foreach ($errors->all() as $e)<div class="flash ko">{{ $e }}</div>@endforeach
<form method="post" action="{{ route('portal.cart.update') }}" id="cart-form" class="pt-cartgrid">
    @csrf
    <div>
        <div class="card">
            <h2>1. Fecha del evento</h2>
            <div class="grid" style="grid-template-columns:minmax(0,220px) 1fr;gap:14px;align-items:end">
                <div class="field" style="margin:0">
                    <label for="f-event_date">Fecha</label>
                    <input id="f-event_date" type="date" name="event_date" min="{{ today()->toDateString() }}" value="{{ old('event_date', $cart['event_date']) }}">
                </div>
                <div class="hint" id="period-hint" style="margin:0 0 10px">
                    @if ($period)
                        Reservamos el material del <b>{{ \Carbon\Carbon::parse($period[0])->isoFormat('dddd D [de] MMMM') }}</b> al <b>{{ \Carbon\Carbon::parse($period[1])->isoFormat('dddd D [de] MMMM') }}</b>.
                    @else
                        Si el evento es en fin de semana, reservamos el material de viernes a domingo.
                    @endif
                </div>
            </div>
        </div>

        <div class="card table-wrap">
            <h2>2. Material</h2>
            <table class="pt-lines">
                <thead><tr><th colspan="2">Artículo</th><th class="num" style="width:110px">Cantidad</th><th class="num">{{ $totals ? 'Importe' : 'PVP / ud.' }}</th><th></th></tr></thead>
                <tbody>
                @foreach ($lines as $l)
                    @php($a = $l['article'])
                    @php($free = $availability[$a->id] ?? null)
                    <tr data-price="{{ $a->rental_price }}">
                        <td style="width:64px">@if ($a->mainPhoto)<img class="thumb" src="{{ $a->mainPhoto->thumbUrl() }}" alt="">@else<div class="thumb"></div>@endif</td>
                        <td>
                            <a href="{{ route('portal.article', $a->reference) }}">{{ $a->name }}</a>
                            @if ($a->sold)<div class="hint" style="margin:2px 0 0">Venta: no se devuelve</div>@endif
                            @if ($a->customizable)
                                {{-- Un recuadro por unidad: cada cartel lleva su frase --}}
                                @php($vals = array_values((array) ($cart['texts'][$a->id] ?? [])))
                                <div class="unit-texts" data-name="texts[{{ $a->id }}][]">
                                    <div class="hint" style="margin:8px 0 4px">{{ $a->customPrompt() }}: <span class="muted">uno por unidad (opcional, puedes concretarlo después)</span></div>
                                    @for ($n = 0; $n < $l['quantity']; $n++)
                                        <input type="text" name="texts[{{ $a->id }}][]" value="{{ $vals[$n] ?? '' }}" maxlength="300" placeholder="{{ $n + 1 }}.º" style="margin-bottom:4px">
                                    @endfor
                                </div>
                            @endif
                            @if ($free !== null)
                                <div class="hint">@if ($l['quantity'] > $free)<span class="err" style="margin:0">Solo quedan {{ $free }} libres para tu fecha</span>@else{{ $free }} libres para tu fecha @endif</div>
                            @endif
                        </td>
                        <td class="num"><input type="number" name="quantities[{{ $a->id }}]" value="{{ $l['quantity'] }}" min="0" max="10000" class="q" style="max-width:96px;text-align:right"></td>
                        <td class="num l-total">@unless ($totals){{ $money($a->rental_price) }}@endunless</td>
                        <td class="num"><button class="btn danger sm" form="rm-{{ $a->id }}" title="Quitar">×</button></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <div class="actions" style="margin-top:10px"><button class="btn sec sm">Actualizar cantidades</button></div>
        </div>

        <div class="card">
            <h2>3. Lugar del evento</h2>
            @if ($venues->isNotEmpty())
                <div class="field">
                    <label for="f-venue_id">Finca o lugar</label>
                    <select id="f-venue_id" name="venue_id">
                        <option value="">— Otro lugar (escribe la dirección) —</option>
                        @foreach ($venues as $v)
                            <option value="{{ $v->id }}" @selected(old('venue_id', $cart['venue_id']) == $v->id)>{{ $v->name }}{{ $v->city ? ' · '.$v->city : '' }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div id="own-address">
                @include('partials.field', ['name' => 'address', 'label' => 'Dirección', 'value' => $cart['address']])
                <div class="grid" style="grid-template-columns:130px 1fr;gap:10px">
                    @include('partials.field', ['name' => 'postal_code', 'label' => 'C. postal', 'value' => $cart['postal_code'], 'attrs' => 'inputmode=numeric maxlength=5 autocomplete=postal-code data-cp-city=f-city'])
                    @include('partials.field', ['name' => 'city', 'label' => 'Población', 'value' => $cart['city']])
                </div>
            </div>
            <div class="hint" id="transport-hint"></div>
        </div>

        <div class="card">
            <h2>4. Datos del evento</h2>
            <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
                @include('partials.field', ['name' => 'event_start_time', 'label' => 'Hora de inicio', 'value' => $cart['event_start_time'], 'type' => 'time'])
                @include('partials.field', ['name' => 'event_end_time', 'label' => 'Hora de fin', 'value' => $cart['event_end_time'], 'type' => 'time'])
            </div>
            @foreach (\App\Models\Order::EVENT_PEOPLE as $field => [$label, $noneLabel])
                @php($value = $cart[$field] ?? $prefill[$field] ?? null)
                @php($none = $value === \App\Models\Order::NONE)
                <div class="field">
                    <label for="f-{{ $field }}">{{ $field === 'referral' ? '¿Te ha recomendado alguien?' : $label }}@if ($field === 'referral' && $client?->type === 'company') <span class="muted">(opcional)</span>@endif</label>
                    <input id="f-{{ $field }}" name="{{ $field }}" value="{{ $none ? '' : $value }}" maxlength="150" placeholder="{{ $field === 'referral' ? 'Nombre de quien te ha recomendado' : 'Nombre' }}" @disabled($none)>
                    <label class="check" style="margin-top:6px"><input type="checkbox" name="{{ $field }}_none" value="1" data-none="f-{{ $field }}" @checked($none)> {{ $noneLabel }}</label>
                    @error($field)<div class="err">{{ $message }}</div>@enderror
                </div>
            @endforeach
        </div>

        <div class="card">
            <h2>5. Comentarios</h2>
            @include('partials.field', ['name' => 'notes', 'label' => 'Algo que debamos saber (horarios, accesos…)', 'value' => $cart['notes'], 'type' => 'textarea'])
        </div>
    </div>

    <aside class="card pt-summary">
        <h2>Resumen</h2>
        {{-- Sin cuenta aprobada, solo el PVP de cada artículo; importes y envío, con cuenta aprobada --}}
        @if ($totals)
            <dl class="props">
                <dt>Material</dt><dd id="s-sub">—</dd>
                @if ($discount > 0)<dt>Tu descuento {{ rtrim(rtrim(number_format($discount, 2, ',', ''), '0'), ',') }} %</dt><dd id="s-disc">—</dd>@endif
                <dt>Transporte</dt><dd id="s-tr">Indica el lugar</dd>
                <dt>Montaje</dt><dd class="muted">Si lo necesita, te lo indicamos en la proforma</dd>
                <dt>IVA {{ rtrim(rtrim(number_format($settings['vat'], 2, ',', ''), '0'), ',') }} %</dt><dd id="s-vat">—</dd>
                @if ($settings['withholding'] > 0)<dt>Retención IRPF {{ rtrim(rtrim(number_format($settings['withholding'], 2, ',', ''), '0'), ',') }} %</dt><dd id="s-wh">—</dd>@endif
                <dt>Total</dt><dd id="s-total">—</dd>
                <dt>Reserva/fianza <span class="muted">({{ rtrim(rtrim(number_format($settings['deposit_pct'], 2, ',', ''), '0'), ',') }} % del material, sin IVA)</span></dt><dd id="s-dep">—</dd>
                <dt><b>Total a pagar</b></dt><dd><b id="s-due">—</b></dd>
            </dl>
            <p class="hint" style="margin-top:8px">Al confirmar pagas la <b>reserva/fianza</b>, y como muy tarde {{ $settings['final_days'] }} días antes del evento, el <b>total de la proforma</b>. Si el evento es en menos de {{ $settings['single_days'] }} días, se paga todo junto. La reserva/fianza se devuelve después del evento, una vez revisado el material.</p>
            @if ($settings['minimum_material'] > 0)<p class="err" id="s-min" hidden>El pedido mínimo es de {{ $money($settings['minimum_material']) }} en material (sin IVA).</p>@endif
        @endif
        @if ($approved)
            @if ($short->isNotEmpty())<p class="err">Algún artículo no tiene unidades suficientes para tu fecha: ajusta las cantidades y pulsa «Actualizar cantidades».</p>@endif
            @if (! $period)<p class="hint">Indica la fecha del evento para poder enviarlo.</p>@endif
            <button class="btn" style="width:100%;justify-content:center" formaction="{{ route('portal.checkout') }}" @disabled($short->isNotEmpty() || ! $period) id="checkout-btn">Solicitar pedido</button>
        @elseif ($client)
            <p>Tu cuenta está pendiente de aprobación. Puedes dejar el pedido preparado; cuando la activemos verás el importe con tu precio de cliente y podrás enviarlo.</p>
            <button class="btn sec" style="width:100%;justify-content:center">Guardar pedido</button>
        @else
            <p>Para ver el importe de tu pedido (transporte, IVA y reserva/fianza) y enviarlo, entra con tu cuenta o crea una. Lo que has elegido se mantiene.</p>
            <a class="btn" style="width:100%;justify-content:center" href="{{ route('portal.login') }}">Entrar</a>
            <a class="btn sec" style="width:100%;justify-content:center;margin-top:8px" href="{{ route('portal.register') }}">Crear cuenta</a>
        @endif
    </aside>
</form>
@foreach ($lines as $l)
    <form id="rm-{{ $l['article']->id }}" method="post" action="{{ route('portal.cart.remove', $l['article']) }}">@csrf @method('delete')</form>
@endforeach
@endif
@push('scripts')
<script>
(() => {
    const form = document.getElementById('cart-form');
    if (!form) return;
    // Textos por unidad: tantos recuadros como cantidad
    form.querySelectorAll('tbody tr').forEach(tr => {
        const q = tr.querySelector('.q'), box = tr.querySelector('.unit-texts');
        if (!q || !box) return;
        q.addEventListener('input', () => {
            const n = Math.min(200, Math.max(0, parseInt(q.value) || 0)), inputs = box.querySelectorAll('input');
            for (let i = inputs.length; i < n; i++) {
                const el = document.createElement('input');
                el.type = 'text'; el.name = box.dataset.name; el.maxLength = 300; el.placeholder = (i + 1) + '.º'; el.style.marginBottom = '4px';
                box.appendChild(el);
            }
            [...inputs].slice(n).forEach(el => el.remove());
        });
    });
    // «No hay …»: vacía y bloquea el nombre; al desmarcar, se puede escribir
    form.querySelectorAll('[data-none]').forEach(cb => cb.addEventListener('change', () => {
        const input = document.getElementById(cb.dataset.none);
        input.disabled = cb.checked;
        if (cb.checked) input.value = ''; else input.focus();
    }));
    const discount = @json((float) $discount), vat = @json((float) $settings['vat']), wh = @json((float) $settings['withholding']), depositPct = @json((float) $settings['deposit_pct']), minMaterial = @json((float) $settings['minimum_material']);
    const btn = document.getElementById('checkout-btn'), btnLocked = btn?.disabled;
    const eur = n => n.toLocaleString('es-ES', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' €';
    let transport = null;

    function recalc() {
        if (!@json($totals)) return;
        let sub = 0;
        form.querySelectorAll('tbody tr').forEach(tr => {
            const t = (parseFloat(tr.dataset.price) || 0) * (parseInt(tr.querySelector('.q').value) || 0);
            tr.querySelector('.l-total').textContent = eur(t);
            sub += t;
        });
        const disc = sub * discount / 100, tr = transport || 0, base = sub - disc + tr;
        document.getElementById('s-sub').textContent = eur(sub);
        if (document.getElementById('s-disc')) document.getElementById('s-disc').textContent = '− ' + eur(disc);
        document.getElementById('s-tr').textContent = transport === null ? 'Indica el lugar' : eur(tr);
        document.getElementById('s-vat').textContent = eur(base * vat / 100);
        if (document.getElementById('s-wh')) document.getElementById('s-wh').textContent = '− ' + eur(base * wh / 100);
        document.getElementById('s-total').textContent = eur(base * (1 + vat / 100 - wh / 100));
        const deposit = Math.round(sub * depositPct) / 100, low = minMaterial > 0 && sub < minMaterial;
        document.getElementById('s-dep').textContent = eur(deposit);
        document.getElementById('s-due').textContent = eur(base * (1 + vat / 100 - wh / 100) + deposit);
        if (document.getElementById('s-min')) document.getElementById('s-min').hidden = !low;
        if (btn) btn.disabled = btnLocked || low;
    }

    // Transporte estimado según finca o dirección
    const venue = document.getElementById('f-venue_id'), own = document.getElementById('own-address'), hint = document.getElementById('transport-hint');
    let timer;
    async function estimate() {
        const params = new URLSearchParams({
            venue_id: venue ? venue.value : '',
            address: document.getElementById('f-address').value,
            postal_code: document.getElementById('f-postal_code').value,
            city: document.getElementById('f-city').value,
        });
        if (!params.get('venue_id') && !params.get('postal_code') && !params.get('city')) { transport = null; hint.textContent = ''; recalc(); return; }
        hint.className = 'hint'; hint.textContent = 'Calculando transporte…';
        try {
            const res = await fetch(@json(route('portal.cart.transport')) + '?' + params, {headers: {Accept: 'application/json'}});
            const data = await res.json();
            if (!res.ok) throw new Error(data.error);
            transport = data.amount;
            hint.textContent = 'Transporte estimado: ' + data.km + ' km desde nuestro almacén.';
        } catch (e) {
            transport = null; hint.className = 'hint';
            hint.textContent = (e instanceof TypeError || !e.message ? 'No hemos podido calcular el transporte ahora.' : e.message) + ' Lo calcularemos nosotros al revisar el pedido.';
        }
        recalc();
    }
    const toggleOwn = () => { if (venue) own.style.display = venue.value ? 'none' : ''; };
    if (venue) venue.addEventListener('change', () => { toggleOwn(); estimate(); });
    ['f-address', 'f-postal_code', 'f-city'].forEach(id => document.getElementById(id).addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(estimate, 700); }));
    toggleOwn(); estimate();

    form.addEventListener('input', e => { if (e.target.classList.contains('q')) recalc(); });
    // Al cambiar la fecha se guarda para ver la disponibilidad de ese fin de semana
    document.getElementById('f-event_date').addEventListener('change', () => form.requestSubmit());
    recalc();
})();
</script>
@endpush
@endsection
