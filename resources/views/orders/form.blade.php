@extends('layouts.app')
@section('title', $order->exists ? 'Editar pedido' : 'Nuevo pedido')
@section('back', $order->exists ? route('orders.show', $order) : route('orders.index'))
@section('back_label', $order->exists ? 'Pedido' : 'Pedidos')
@section('content')
@php
    $oldLines = old('lines', $order->lines->map(fn ($l) => ['article_id' => $l->article_id, 'quantity' => $l->quantity, 'unit_price' => $l->unit_price, 'custom_texts' => $l->custom_texts])->all());
    $oldLines = array_values($oldLines ?: [['article_id' => null, 'quantity' => 1, 'unit_price' => null]]);
@endphp
<div class="head">
    <div>
        <h1>{{ $order->exists ? 'Editar pedido '.$order->number : 'Nuevo pedido' }}</h1>
        @unless ($order->exists)<div class="sub">Al guardar, el material queda pre-reservado para esas fechas.</div>@endunless
    </div>
</div>
@if ($clients->isEmpty())
    <div class="flash ko">Antes de crear un pedido hay que dar de alta al cliente. <a href="{{ route('clients.create') }}">Nuevo cliente</a></div>
@endif
<form method="post" action="{{ $order->exists ? route('orders.update', $order) : route('orders.store') }}" id="order-form">
    @csrf @if ($order->exists) @method('put') @endif
    <div class="card">
        <h2>Cliente y fechas</h2>
        <div class="grid g2">
            <div class="field">
                <label for="f-client_id">Cliente *</label>
                <select id="f-client_id" name="client_id" required>
                    <option value="">Elige un cliente…</option>
                    @foreach ($clients as $c)
                        <option value="{{ $c->id }}" data-discount="{{ $c->discountPercent() }}" @selected(old('client_id', $order->client_id) == $c->id)>{{ $c->name }}{{ $c->trade_name ? ' ('.$c->trade_name.')' : '' }}</option>
                    @endforeach
                </select>
                @error('client_id')<div class="err">{{ $message }}</div>@enderror
            </div>
            @include('partials.field', ['name' => 'event_date', 'label' => 'Fecha del evento', 'value' => $order->event_date?->toDateString(), 'type' => 'date',
                'hint' => 'Si es viernes, sábado o domingo, el material se reserva de viernes a domingo.'])
            @include('partials.field', ['name' => 'start_date', 'label' => 'Entrega (desde)', 'value' => $order->start_date?->toDateString(), 'type' => 'date',
                'hint' => 'Desde este día el material queda reservado.'])
            @include('partials.field', ['name' => 'end_date', 'label' => 'Recogida (hasta)', 'value' => $order->end_date?->toDateString(), 'type' => 'date',
                'hint' => 'Último día reservado. Si el material vuelve tarde, sigue bloqueado hasta que se da entrada.'])
        </div>
    </div>

    <div class="card">
        <h2>Datos del evento</h2>
        <div class="grid g2">
            @include('partials.field', ['name' => 'event_start_time', 'label' => 'Hora de inicio del evento', 'value' => $order->event_start_time, 'type' => 'time'])
            @include('partials.field', ['name' => 'event_end_time', 'label' => 'Hora de fin del evento', 'value' => $order->event_end_time, 'type' => 'time'])
            @foreach (\App\Models\Order::EVENT_PEOPLE as $field => [$label])
                @include('partials.field', ['name' => $field, 'label' => $label, 'value' => $order->{$field}, 'attrs' => 'maxlength=150', 'hint' => $loop->first ? 'Si no hay, escribe «No hay».' : null])
            @endforeach
        </div>
    </div>

    <div class="card">
        <h2>Material</h2>
        @foreach (array_merge($errors->get('lines'), collect($errors->get('lines.*'))->flatten()->all()) as $m)
            <div class="flash ko">{{ $m }}</div>
        @endforeach
        <div class="table-wrap">
        <table id="lines">
            <thead><tr><th>Artículo</th><th class="num" style="width:110px">Cantidad</th><th class="num" style="width:140px">Precio ud. (sin IVA)</th><th class="num" style="width:120px">Importe</th><th style="width:40px"></th></tr></thead>
            <tbody>
            @foreach ($oldLines as $i => $line)
                <tr class="line">
                    <td>
                        <select name="lines[{{ $i }}][article_id]" class="l-article">
                            <option value="">—</option>
                            @foreach ($articles->groupBy(fn ($a) => $a->category->name) as $cat => $group)
                                <optgroup label="{{ $cat }}">
                                @foreach ($group as $a)
                                    <option value="{{ $a->id }}" data-price="{{ $a->rental_price }}" @if ($a->customizable) data-prompt="{{ $a->customPrompt() }}" @endif @selected($line['article_id'] == $a->id)>{{ $a->reference }} · {{ $a->name }}@if ($a->exclusive) (exclusivo)@endif</option>
                                @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @php($sel = $articles->firstWhere('id', $line['article_id']))
                        {{-- Artículo personalizable: un texto por unidad (cada cartel su frase) --}}
                        @php($vals = array_values((array) ($line['custom_texts'] ?? [])))
                        <div class="l-texts" data-name="lines[{{ $i }}][custom_texts][]" style="margin-top:6px" @unless ($sel?->customizable || array_filter($vals)) hidden @endunless>
                            <div class="hint l-texts-label" style="margin:0 0 4px">{{ $sel?->customizable ? $sel->customPrompt() : 'Texto a pintar' }} (uno por unidad)</div>
                            @if ($sel?->customizable || array_filter($vals))
                                @for ($n = 0; $n < max(1, (int) $line['quantity']); $n++)
                                    <input type="text" name="lines[{{ $i }}][custom_texts][]" value="{{ $vals[$n] ?? '' }}" maxlength="300" placeholder="{{ $n + 1 }}.º" style="margin-bottom:4px">
                                @endfor
                            @endif
                        </div>
                    </td>
                    <td><input type="number" name="lines[{{ $i }}][quantity]" class="l-qty" min="1" step="1" value="{{ $line['quantity'] }}"></td>
                    <td><input type="number" name="lines[{{ $i }}][unit_price]" class="l-price" min="0" step="0.01" value="{{ $line['unit_price'] }}"></td>
                    <td class="num l-total">—</td>
                    <td><button type="button" class="btn sec sm l-del" title="Quitar">×</button></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <div class="actions" style="margin-top:12px">
            <button type="button" class="btn sec sm" id="add-line">+ Añadir artículo</button>
            <a class="btn sec sm" href="{{ route('availability') }}" target="_blank">Ver disponibilidad</a>
        </div>
    </div>

    <div class="card">
        <h2>Destino y transporte</h2>
        <div class="field">
            <label for="f-venue_id">Finca / lugar habitual</label>
            <select id="f-venue_id" name="venue_id">
                <option value="">— Otra dirección (escribirla abajo) —</option>
                @foreach ($venues as $v)
                    <option value="{{ $v->id }}" data-address="{{ $v->address }}" data-city="{{ $v->city }}" data-cp="{{ $v->postal_code }}" data-km="{{ $v->distance_km }}"
                        @selected(old('venue_id', $order->venue_id) == $v->id)>{{ $v->name }}{{ $v->place() ? ' · '.$v->place() : '' }}</option>
                @endforeach
            </select>
            <div class="hint">Al elegir una finca se rellenan la dirección y los km. <a href="{{ route('venues.index') }}" target="_blank">Gestionar fincas</a></div>
            @error('venue_id')<div class="err">{{ $message }}</div>@enderror
        </div>
        <div class="grid g2">
            @include('partials.field', ['name' => 'destination_address', 'label' => 'Dirección / finca', 'value' => $order->destination_address])
            <div class="grid" style="grid-template-columns:120px 1fr;gap:10px">
                @include('partials.field', ['name' => 'destination_postal_code', 'label' => 'C. postal', 'value' => $order->destination_postal_code, 'attrs' => 'inputmode=numeric maxlength=5 pattern=[0-9]{5} autocomplete=off'])
                <div class="field">
                    <label for="f-destination_city">Población</label>
                    <input id="f-destination_city" type="text" name="destination_city" list="cp-places" value="{{ old('destination_city', $order->destination_city) }}">
                    <datalist id="cp-places"></datalist>
                    <div class="hint" id="cp-hint">Con el código postal se sitúa el destino en cualquier provincia.</div>
                    @error('destination_city')<div class="err">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="field">
                <label for="f-distance_km">Distancia desde la base (km, solo ida)</label>
                <div style="display:flex;gap:8px">
                    <input id="f-distance_km" type="number" name="distance_km" step="1" min="0" value="{{ old('distance_km', $order->distance_km) }}">
                    @if ($mapsEnabled)
                        <button type="button" class="btn sec" id="calc-km" style="white-space:nowrap">Calcular km</button>
                    @endif
                </div>
                <div class="hint" id="km-hint">{{ $mapsEnabled ? 'Por carretera, con OpenRouteService. Puedes corregirlo a mano.' : 'Escríbelo a mano (el cálculo automático no está activado).' }}</div>
                @error('distance_km')<div class="err">{{ $message }}</div>@enderror
            </div>
            @include('partials.field', ['name' => 'trucks', 'label' => 'Camiones', 'value' => $order->trucks ?? 1, 'type' => 'number', 'step' => 1, 'min' => 1, 'required' => true])
        </div>
        <div class="field">
            <label class="check"><input type="checkbox" name="transport_manual" value="1" id="f-transport_manual" @checked(old('transport_manual', $order->transport_manual))> Fijar el importe del transporte a mano</label>
        </div>
        <div class="grid g2">
            @include('partials.field', ['name' => 'transport_amount', 'label' => 'Importe del transporte (sin IVA)', 'value' => $order->transport_amount, 'type' => 'number', 'step' => '0.01', 'min' => 0,
                'hint' => '2 trayectos × km × '.number_format($settings['per_km'], 2, ',', '.').' €/km × camiones, mínimo '.number_format($settings['minimum'], 2, ',', '.').' €.'])
        </div>
    </div>

    <div class="card">
        <h2>Condiciones</h2>
        <div class="grid g2">
            @include('partials.field', ['name' => 'discount_percent', 'label' => 'Descuento / comisión sobre el material (%)', 'value' => $order->discount_percent, 'type' => 'number', 'step' => '0.01', 'min' => 0])
            @include('partials.field', ['name' => 'assembly_amount', 'label' => 'Montaje (€, sin IVA)', 'value' => $order->assembly_amount ?? 0, 'type' => 'number', 'step' => '0.01', 'min' => 0,
                'hint' => 'Lleva IVA y no se le aplica el descuento.'])
            <div>
                @include('partials.field', ['name' => 'deposit_amount', 'label' => 'Reserva/fianza (€, sin IVA)', 'value' => $order->deposit_amount, 'type' => 'number', 'step' => '0.01', 'min' => 0,
                    'hint' => $order->deposit_paid_at ? 'Ya cobrada: no cambia aunque cambies el material.' : rtrim(rtrim(number_format($settings['deposit_pct'], 2, ',', ''), '0'), ',').' % del material a precio de tarifa (antes de la comisión).'])
                <label class="check" style="margin-top:-6px"><input type="checkbox" name="deposit_manual" value="1" id="f-deposit_manual" @checked(old('deposit_manual', $order->deposit_manual))> Fijar la fianza a mano</label>
            </div>
        </div>
        <div class="field">
            <label class="check"><input type="checkbox" name="end_client_pays" value="1" id="f-end_client_pays" @checked(old('end_client_pays', $order->end_client_pays))>
                Paga el cliente final (los novios): proforma y factura a su nombre, a precio de tarifa y sin retención</label>
            <div class="hint">Para pedidos de profesionales. La comisión no se descuenta del pedido: se liquida aparte al profesional.</div>
        </div>
        <div class="grid g2" id="end-client-fields" @unless (old('end_client_pays', $order->end_client_pays)) hidden @endunless>
            @include('partials.field', ['name' => 'end_client_name', 'label' => 'Nombre del cliente final', 'value' => $order->end_client_name, 'attrs' => 'maxlength=150'])
            @include('partials.field', ['name' => 'end_client_email', 'label' => 'Email', 'value' => $order->end_client_email, 'type' => 'email'])
            @include('partials.field', ['name' => 'end_client_tax_id', 'label' => 'NIF / DNI', 'value' => $order->end_client_tax_id, 'attrs' => 'maxlength=20'])
            @include('partials.field', ['name' => 'end_client_address', 'label' => 'Dirección', 'value' => $order->end_client_address, 'attrs' => 'maxlength=255'])
        </div>
        <script>document.getElementById('f-end_client_pays').addEventListener('change', e => document.getElementById('end-client-fields').hidden = !e.target.checked);</script>
        @include('partials.field', ['name' => 'notes', 'label' => 'Notas', 'value' => $order->notes, 'type' => 'textarea'])
        <dl class="props" id="summary">
            <dt>Material</dt><dd id="s-sub">—</dd>
            <dt>Transporte</dt><dd id="s-tr">—</dd>
            <dt>Montaje</dt><dd id="s-as">—</dd>
            <dt>Base imponible aprox.</dt><dd id="s-base">—</dd>
        </dl>
        <p class="err" id="s-min" hidden>El material no llega al pedido mínimo de {{ \App\Support\Money::eur($settings['minimum_material']) }} (a tarifa). Se puede guardar igualmente.</p>
    </div>

    <div class="actions">
        <button class="btn">{{ $order->exists ? 'Guardar cambios' : 'Crear pedido y pre-reservar' }}</button>
        <a class="btn sec" href="{{ $order->exists ? route('orders.show', $order) : route('orders.index') }}">Cancelar</a>
    </div>
</form>

<script>
(() => {
    const perKm = {{ $settings['per_km'] }}, minimum = {{ $settings['minimum'] }}, depositPct = {{ $settings['deposit_pct'] }}, minMaterial = {{ $settings['minimum_material'] }};
    const depositPaid = @json((bool) $order->deposit_paid_at);
    const tbody = document.querySelector('#lines tbody');
    const eur = n => n.toLocaleString('es-ES', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' €';
    const num = el => parseFloat(el?.value) || 0;
    let next = tbody.rows.length;

    function recalc() {
        let sub = 0;
        tbody.querySelectorAll('tr.line').forEach(tr => {
            const t = num(tr.querySelector('.l-qty')) * num(tr.querySelector('.l-price'));
            tr.querySelector('.l-total').textContent = t ? eur(t) : '—';
            sub += t;
        });
        const manual = document.getElementById('f-transport_manual').checked;
        const trInput = document.getElementById('f-transport_amount');
        trInput.readOnly = !manual;
        if (!manual) {
            const km = num(document.getElementById('f-distance_km'));
            const trucks = Math.max(1, num(document.getElementById('f-trucks')));
            trInput.value = km ? Math.max(2 * km * perKm * trucks, minimum).toFixed(2) : '0.00';
        }
        const depManual = document.getElementById('f-deposit_manual').checked, depInput = document.getElementById('f-deposit_amount');
        depInput.readOnly = !depManual;
        if (!depManual && !depositPaid) depInput.value = (Math.round(sub * depositPct) / 100).toFixed(2);
        document.getElementById('s-min').hidden = !(minMaterial > 0 && sub > 0 && sub < minMaterial);
        const disc = document.getElementById('f-end_client_pays').checked ? 0 : sub * num(document.getElementById('f-discount_percent')) / 100;
        document.getElementById('s-sub').textContent = eur(sub - disc) + (disc ? ' (con ' + eur(disc) + ' de descuento)' : '');
        const assembly = num(document.getElementById('f-assembly_amount'));
        document.getElementById('s-tr').textContent = eur(num(trInput));
        document.getElementById('s-as').textContent = eur(assembly);
        document.getElementById('s-base').textContent = eur(sub - disc + num(trInput) + assembly) + ' + IVA';
    }

    tbody.addEventListener('change', e => {
        if (e.target.classList.contains('l-article')) {
            const price = e.target.selectedOptions[0]?.dataset.price;
            const p = e.target.closest('tr').querySelector('.l-price');
            if (price !== undefined) p.value = price;
            syncTexts(e.target.closest('tr'));
        }
        recalc();
    });
    // Artículo personalizable: tantos recuadros de texto como unidades
    function syncTexts(tr) {
        const box = tr.querySelector('.l-texts'), prompt = tr.querySelector('.l-article').selectedOptions[0]?.dataset.prompt;
        const inputs = box.querySelectorAll('input'), filled = [...inputs].some(i => i.value.trim());
        box.hidden = !prompt && !filled;
        if (box.hidden) return;
        if (prompt) box.querySelector('.l-texts-label').textContent = prompt + ' (uno por unidad)';
        const n = Math.min(200, Math.max(1, parseInt(tr.querySelector('.l-qty').value) || 1));
        for (let i = inputs.length; i < n; i++) {
            const el = document.createElement('input');
            el.type = 'text'; el.name = box.dataset.name; el.maxLength = 300; el.placeholder = (i + 1) + '.º'; el.style.marginBottom = '4px';
            box.appendChild(el);
        }
        [...inputs].slice(n).forEach(el => el.remove());
    }
    tbody.addEventListener('input', e => { if (e.target.classList.contains('l-qty')) syncTexts(e.target.closest('tr')); });
    tbody.addEventListener('click', e => {
        if (!e.target.classList.contains('l-del')) return;
        if (tbody.rows.length > 1) e.target.closest('tr').remove();
        else e.target.closest('tr').querySelectorAll('select,input,textarea').forEach(el => el.value = '');
        recalc();
    });
    document.getElementById('add-line').addEventListener('click', () => {
        const tr = tbody.rows[0].cloneNode(true);
        tr.querySelectorAll('select,input,textarea').forEach(el => {
            el.name = el.name.replace(/lines\[\d+\]/, 'lines[' + next + ']');
            el.value = el.classList.contains('l-qty') ? 1 : '';
        });
        const box = tr.querySelector('.l-texts');
        box.dataset.name = box.dataset.name.replace(/lines\[\d+\]/, 'lines[' + next + ']');
        box.querySelectorAll('input').forEach(el => el.remove());
        box.hidden = true;
        next++;
        tbody.appendChild(tr);
        recalc();
    });
    document.getElementById('order-form').addEventListener('input', recalc);

    document.getElementById('f-venue_id').addEventListener('change', e => {
        const o = e.target.selectedOptions[0];
        if (!o || !o.value) return;
        document.getElementById('f-destination_address').value = o.dataset.address || '';
        document.getElementById('f-destination_city').value = o.dataset.city || '';
        document.getElementById('f-destination_postal_code').value = o.dataset.cp || '';
        document.getElementById('f-distance_km').value = o.dataset.km || '';
        const hint = document.getElementById('km-hint');
        hint.className = 'hint';
        hint.textContent = o.dataset.km ? 'Km guardados en la ficha de la finca.' : 'Esta finca no tiene km guardados: pulsa «Calcular km» o escríbelos.';
        recalc();
    });

    // Fecha del evento → entrega y recogida (fin de semana: de viernes a domingo)
    (() => {
        const ev = document.getElementById('f-event_date'), st = document.getElementById('f-start_date'), en = document.getElementById('f-end_date');
        let auto = {start: '', end: ''};
        const ymd = d => d.toISOString().slice(0, 10);
        ev.addEventListener('change', () => {
            if (!ev.value) return;
            const d = new Date(ev.value + 'T12:00:00Z'), dow = d.getUTCDay(); // 0 domingo, 5 viernes, 6 sábado
            let s = new Date(d), e = new Date(d);
            if ([5, 6, 0].includes(dow)) {
                s.setUTCDate(d.getUTCDate() - (dow === 0 ? 2 : dow - 5));
                e = new Date(s); e.setUTCDate(s.getUTCDate() + 2);
            }
            if (!st.value || st.value === auto.start || st.value > ymd(s)) st.value = auto.start = ymd(s);
            if (!en.value || en.value === auto.end || en.value < ymd(e)) en.value = auto.end = ymd(e);
        });
    })();

    // Al elegir cliente se propone su descuento (el propio o el de su tipo)
    document.getElementById('f-client_id').addEventListener('change', e => {
        const d = e.target.selectedOptions[0]?.dataset.discount;
        if (d !== undefined) { document.getElementById('f-discount_percent').value = parseFloat(d); recalc(); }
    });

    const cpInput = document.getElementById('f-destination_postal_code');
    cpInput.addEventListener('input', async () => {
        const cp = cpInput.value.replace(/\D/g, '');
        const hint = document.getElementById('cp-hint');
        if (cp.length !== 5) return;
        try {
            const data = await (await fetch(@json(url('app/postal-codes')) + '/' + cp, {headers: {Accept: 'application/json'}})).json();
            if (!data.found) { hint.className = 'err'; hint.textContent = 'Código postal no encontrado.'; return; }
            hint.className = 'hint';
            hint.textContent = data.municipality + (data.province ? ' (' + data.province + ')' : '')
                + (data.places.length > 1 ? ' · ' + data.places.length + ' localidades con este CP' : '');
            document.getElementById('cp-places').innerHTML = data.places.map(p => '<option value="' + p.replace(/"/g, '&quot;') + '">').join('');
            const city = document.getElementById('f-destination_city');
            if (!city.value.trim()) city.value = data.places.length === 1 ? data.places[0] : data.municipality;
        } catch (e) {}
    });

    const calcBtn = document.getElementById('calc-km');
    if (calcBtn) calcBtn.addEventListener('click', async () => {
        const hint = document.getElementById('km-hint');
        const params = new URLSearchParams({
            address: document.getElementById('f-destination_address').value,
            city: document.getElementById('f-destination_city').value,
            postal_code: document.getElementById('f-destination_postal_code').value,
        });
        calcBtn.disabled = true; hint.className = 'hint'; hint.textContent = 'Calculando…';
        try {
            const res = await fetch(@json(route('orders.distance')) + '?' + params, {headers: {Accept: 'application/json'}});
            const data = await res.json();
            if (!res.ok) throw new Error(data.error || 'No se ha podido calcular.');
            document.getElementById('f-distance_km').value = data.km;
            hint.textContent = 'Ruta hasta: ' + data.label + '. Comprueba que es el sitio correcto.';
            recalc();
        } catch (e) {
            hint.className = 'err'; hint.textContent = e.message;
        } finally {
            calcBtn.disabled = false;
        }
    });
    recalc();
})();
</script>
@endsection
