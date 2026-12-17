@extends('layouts.app')
@section('title', $article->exists ? 'Editar artículo' : 'Nuevo artículo')
@section('back', $article->exists ? route('articles.show', $article) : route('articles.index'))
@section('back_label', $article->exists ? 'Artículo' : 'Artículos')
@section('content')
<div class="head">
    <div><h1>{{ $article->exists ? 'Editar artículo' : 'Nuevo artículo' }}</h1>
        @if ($article->exists)<div class="sub mono">{{ $article->reference }}</div>@endif</div>
</div>
<form class="card" method="post" enctype="multipart/form-data" action="{{ $article->exists ? route('articles.update', $article) : route('articles.store') }}" style="max-width:760px">
    @csrf @if ($article->exists) @method('put') @endif
    <div class="field">
        <label for="f-category_id">Categoría *</label>
        <select id="f-category_id" name="category_id" required>
            <option value="">— Elige —</option>
            @foreach ($categories as $c)
                <option value="{{ $c->id }}" @selected(old('category_id', $article->category_id) == $c->id)>{{ $c->name }} ({{ $c->code }})</option>
            @endforeach
        </select>
        @unless ($article->exists)<div class="hint">La referencia se genera automáticamente con el código de la categoría.</div>@endunless
        @error('category_id')<div class="err">{{ $message }}</div>@enderror
    </div>
    @include('partials.field', ['name' => 'name', 'label' => 'Nombre', 'value' => $article->name, 'required' => true])
    @include('partials.field', ['name' => 'description', 'label' => 'Descripción', 'value' => $article->description, 'type' => 'textarea'])
    <div class="grid g2">
        @include('partials.field', ['name' => 'dimensions', 'label' => 'Medidas', 'value' => $article->dimensions, 'hint' => 'Ej.: 45 × 50 × 80 cm'])
        @include('partials.field', ['name' => 'location', 'label' => 'Localizador', 'value' => $article->location, 'hint' => 'Letra de la estantería, hueco y balda desde el suelo: H3-2 (T = encima; suelo: S1…). Dos baldas: H3-2, H3-3'])
    </div>
    <div class="grid g2">
        @include('partials.field', ['name' => 'rental_price', 'label' => 'Precio de alquiler (€, sin IVA)', 'value' => $article->rental_price ?? 0, 'type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true])
        @include('partials.field', ['name' => 'replacement_price', 'label' => 'Coste de reposición por unidad (€)', 'value' => $article->replacement_price ?? 0, 'type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true])
    </div>
    @if (! empty($copyFrom))
        <input type="hidden" name="copy_from" value="{{ $copyFrom->id }}">
        <div class="flash ok">Duplicando <b>{{ $copyFrom->reference }} · {{ $copyFrom->name }}</b>: revisa el nombre y lo que cambie. Las unidades y la referencia son nuevas.
            @if ($copyFrom->photos->isNotEmpty())<label class="check" style="margin-top:8px"><input type="checkbox" name="copy_photos" value="1" @checked(old('copy_photos', true))> Copiar también sus {{ $copyFrom->photos->count() }} {{ $copyFrom->photos->count() === 1 ? 'foto' : 'fotos' }}</label>@endif
        </div>
    @endif
    @include('articles._photos', ['embedded' => true])
    @include('articles._units-field')
    @include('partials.field', ['name' => 'notes', 'label' => 'Notas internas', 'value' => $article->notes, 'type' => 'textarea'])
    @php
        $isBundle = (bool) old('is_bundle', $article->is_bundle);
        $rows = old('components', $article->components->map(fn ($c) => ['article_id' => $c->id, 'quantity' => $c->pivot->quantity])->all());
        if (! $rows) { $rows = [['article_id' => '', 'quantity' => 1]]; }
    @endphp
    <div class="field">
        <label class="check"><input type="hidden" name="is_bundle" value="0"><input type="checkbox" name="is_bundle" value="1" id="f-is_bundle" @checked($isBundle)> Producto combinado (formado por varios artículos)</label>
        <div class="hint">No tiene unidades propias. Al alquilarlo se reservan sus piezas, que dejan de estar disponibles sueltas en esas fechas. Su precio es el de esta ficha, no la suma de las piezas.</div>
        @error('is_bundle')<div class="err">{{ $message }}</div>@enderror
    </div>
    <div class="field">
        <label class="check"><input type="hidden" name="customizable" value="0"><input type="checkbox" name="customizable" value="1" id="f-customizable" @checked(old('customizable', $article->customizable))> Personalizable: el cliente indica un texto</label>
        <div class="hint">Para carteles pintados a mano, caligrafía… En «Mi pedido» y en el pedido aparece un cuadro para escribir el texto; sale en la proforma y en la hoja de expedición. Es opcional: se puede concretar después.</div>
        <div id="custom-prompt" style="margin-top:8px;max-width:460px" @unless (old('customizable', $article->customizable)) hidden @endunless>
            @include('partials.field', ['name' => 'custom_prompt', 'label' => 'Pregunta para el cliente', 'value' => $article->custom_prompt, 'attrs' => 'maxlength=150 placeholder="Texto que quieres que pintemos"',
                'hint' => 'Vacía: «Texto que quieres que pintemos». Ej.: «Nombres de las mesas (uno por línea)».'])
        </div>
        <script>document.getElementById('f-customizable').addEventListener('change', e => document.getElementById('custom-prompt').hidden = !e.target.checked);</script>
    </div>
    <div class="field" id="sold-field">
        <label class="check"><input type="hidden" name="sold" value="0"><input type="checkbox" name="sold" value="1" @checked(old('sold', $article->sold))> Se vende (no vuelve)</label>
        <div class="hint">Para velas, caligrafía… Lo que sale con un pedido pasa a «Vendida» y deja de contar en el stock. Un pedido pendiente lo compromete para siempre, no solo en sus fechas. En la entrada solo se indica si vuelve alguna sin usar.</div>
    </div>
    <div class="field" id="shared-qr-field">
        <label class="check"><input type="hidden" name="shared_qr" value="0"><input type="checkbox" name="shared_qr" value="1" @checked(old('shared_qr', $article->shared_qr))> Un solo QR para todas las unidades</label>
        <div class="hint">Para artículos pequeños con muchas unidades (velas, cristalería): una sola etiqueta para la caja o la balda en lugar de una por unidad.
            Al dar salida y entrada se indica cuántas salen y cuántas vuelven bien, rotas o perdidas; las rotas y perdidas pasan a «De baja».
            @if ($article->exists && ! $article->shared_qr && $article->units()->exists()) Si lo marcas, las etiquetas que ya tengan sus unidades dejan de hacer falta.@endif</div>
    </div>
    <div class="field" id="bundle-parts" @if (! $isBundle) hidden @endif>
        <label for="part-search">Piezas del combinado</label>
        <div style="position:relative;max-width:520px;margin-bottom:10px">
            <input type="search" id="part-search" placeholder="Buscar artículo para añadir (nombre o referencia)…" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="part-results">
            <ul id="part-results" role="listbox" hidden style="position:absolute;left:0;right:0;top:100%;z-index:20;margin:4px 0 0;padding:4px;list-style:none;background:var(--card);border:1px solid var(--line);border-radius:8px;box-shadow:0 8px 24px #0002;max-height:320px;overflow:auto"></ul>
        </div>
        @error('components')<div class="err">{{ $message }}</div>@enderror
        @foreach (collect($errors->get('components.*'))->flatten() as $m)<div class="err">{{ $m }}</div>@endforeach
        <table id="parts">
            <thead><tr><th>Artículo</th><th class="num" style="width:110px">Cantidad</th><th style="width:40px"></th></tr></thead>
            <tbody>
            @foreach ($rows as $i => $row)
                <tr class="part">
                    <td>
                        <select name="components[{{ $i }}][article_id]">
                            <option value="">—</option>
                            @foreach ($componentOptions->groupBy(fn ($a) => $a->category->name) as $cat => $group)
                                <optgroup label="{{ $cat }}">
                                @foreach ($group as $a)
                                    <option value="{{ $a->id }}" @selected($row['article_id'] == $a->id)>{{ $a->reference }} · {{ $a->name }}@unless ($a->active) (inactivo)@endunless</option>
                                @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </td>
                    <td><input type="number" name="components[{{ $i }}][quantity]" min="1" max="1000" step="1" value="{{ $row['quantity'] }}"></td>
                    <td><button type="button" class="btn sec sm p-del" title="Quitar">×</button></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <div class="actions" style="margin-top:8px"><button type="button" class="btn sec sm" id="add-part">+ Añadir pieza</button></div>
    </div>
    @php
        $isExclusive = (bool) old('exclusive', $article->exclusive);
        $chosen = collect(old('clients', $article->exists || $article->relationLoaded('clients') ? $article->clients->pluck('id')->all() : []))->map(fn ($v) => (int) $v)->all();
    @endphp
    <div class="field">
        <label class="check"><input type="hidden" name="exclusive" value="0"><input type="checkbox" name="exclusive" value="1" id="f-exclusive" @checked($isExclusive)> Alquiler exclusivo</label>
        <div class="hint">Solo lo pueden alquilar los clientes que elijas. Los demás lo ven en la web, pero sin disponibilidad, como si ya estuviera alquilado.</div>
    </div>
    <div class="field" id="exclusive-clients" @if (! $isExclusive) hidden @endif>
        <label for="f-clients">Clientes autorizados</label>
        <select id="f-clients" name="clients[]" multiple size="{{ min(10, max(4, $clientOptions->count())) }}">
            @foreach ($clientOptions as $c)
                <option value="{{ $c->id }}" @selected(in_array($c->id, $chosen, true))>{{ $c->name }}@if ($c->trade_name) ({{ $c->trade_name }})@endif</option>
            @endforeach
        </select>
        <div class="hint">Mantén pulsada Cmd (Mac) o Ctrl (Windows) para elegir varios. Si no eliges ninguno, nadie lo puede alquilar.</div>
        @error('clients')<div class="err">{{ $message }}</div>@enderror
        @error('clients.*')<div class="err">{{ $message }}</div>@enderror
    </div>
    <div class="field"><label class="check"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" @checked(old('active', $article->active))> Activo (disponible para alquilar)</label>
        <div class="hint">
            <b>Marcado:</b> sale en la web (catálogo, buscador y Google), los clientes lo pueden añadir a su pedido y se puede elegir en los pedidos del backoffice.<br>
            <b>Desmarcado:</b> desaparece de la web y no se puede pedir suelto, ni desde la web ni desde el backoffice. Sigue en la app con sus unidades, fotos y QR,
            y <b>sí puede formar parte de un combinado</b>: úsalo para lo que solo se alquila dentro de un conjunto o lo que retiras temporalmente.
            Los pedidos que ya lo llevan no cambian.
        </div>
    </div>
    <div class="actions">
        <button class="btn">Guardar</button>
        <a class="btn sec" href="{{ $article->exists ? route('articles.show', $article) : route('articles.index') }}">Cancelar</a>
    </div>
</form>
<script>
(() => {
    const ex = document.getElementById('f-exclusive'), exBox = document.getElementById('exclusive-clients');
    ex.addEventListener('change', () => exBox.hidden = !ex.checked);
    const box = document.getElementById('f-is_bundle'), parts = document.getElementById('bundle-parts');
    const units = document.getElementById('units-field'), shared = document.getElementById('shared-qr-field');
    const sync = () => { parts.hidden = !box.checked; if (units) units.hidden = box.checked; shared.hidden = box.checked; document.getElementById('sold-field').hidden = box.checked; };
    box.addEventListener('change', sync); sync();
    const tbody = document.querySelector('#parts tbody');
    let next = tbody.rows.length;
    document.getElementById('add-part').addEventListener('click', () => {
        const tr = tbody.rows[0].cloneNode(true);
        tr.querySelectorAll('select,input').forEach(el => {
            el.name = el.name.replace(/components\[\d+\]/, 'components[' + next + ']');
            el.value = el.tagName === 'INPUT' ? 1 : '';
        });
        next++;
        tbody.appendChild(tr);
    });
    // Buscador: escribe parte del nombre o la referencia y elige; se añade como pieza (o suma 1 si ya estaba)
    const search = document.getElementById('part-search'), results = document.getElementById('part-results');
    const norm = t => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const options = [...tbody.rows[0].querySelector('select').options].filter(o => o.value)
        .map(o => ({id: o.value, text: o.textContent.trim(), cat: o.parentElement.label || '', name: norm(o.textContent), key: norm(o.textContent + ' ' + (o.parentElement.label || ''))}));
    let found = [], active = -1;
    const esc = t => t.replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
    const paint = () => {
        results.innerHTML = found.length
            ? found.map((o, i) => '<li role="option" data-i="' + i + '" style="padding:8px 10px;border-radius:6px;cursor:pointer;' + (i === active ? 'background:var(--bg)' : '') + '">' + esc(o.text) + ' <span class="muted" style="font-size:12px">· ' + esc(o.cat) + '</span></li>').join('')
            : '<li class="muted" style="padding:8px 10px">No hay ningún artículo con ese nombre.</li>';
        results.hidden = false; search.setAttribute('aria-expanded', 'true');
    };
    const close = () => { results.hidden = true; search.setAttribute('aria-expanded', 'false'); active = -1; };
    search.addEventListener('input', () => {
        const words = norm(search.value).split(/\s+/).filter(Boolean);
        if (!words.length) return close();
        // Primero los que empiezan por lo escrito, luego los que lo contienen en el nombre o la referencia y al final los que solo coinciden por la categoría
        const score = o => !words.every(w => o.name.includes(w)) ? 2 : (o.name.split(' · ').pop().startsWith(words[0]) || o.name.startsWith(words[0]) ? 0 : 1);
        found = options.filter(o => words.every(w => o.key.includes(w))).sort((a, b) => score(a) - score(b)).slice(0, 15);
        active = found.length ? 0 : -1;
        paint();
    });
    const pick = o => {
        const rows = [...tbody.rows];
        const same = rows.find(tr => tr.querySelector('select').value === o.id);
        if (same) {
            const q = same.querySelector('input'); q.value = (parseInt(q.value, 10) || 0) + 1;
        } else {
            let tr = rows.find(tr => !tr.querySelector('select').value);
            if (!tr) { document.getElementById('add-part').click(); tr = tbody.rows[tbody.rows.length - 1]; }
            tr.querySelector('select').value = o.id; tr.querySelector('input').value = 1;
        }
        const row = same || [...tbody.rows].find(tr => tr.querySelector('select').value === o.id);
        row.style.transition = 'background .8s'; row.style.background = '#e9ecd9'; setTimeout(() => row.style.background = '', 900);
        search.value = ''; close(); search.focus();
    };
    results.addEventListener('mousedown', e => { const li = e.target.closest('li[data-i]'); if (li) { e.preventDefault(); pick(found[li.dataset.i]); } });
    search.addEventListener('keydown', e => {
        if (e.key === 'Enter') e.preventDefault(); // Enter en el buscador nunca envía el formulario
        if (results.hidden || !found.length) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); active = (active + (e.key === 'ArrowDown' ? 1 : found.length - 1)) % found.length; paint(); }
        else if (e.key === 'Enter') { if (active >= 0) pick(found[active]); }
        else if (e.key === 'Escape') close();
    });
    search.addEventListener('blur', () => setTimeout(close, 150));
    tbody.addEventListener('click', e => {
        if (!e.target.classList.contains('p-del')) return;
        if (tbody.rows.length > 1) e.target.closest('tr').remove();
        else e.target.closest('tr').querySelectorAll('select,input').forEach(el => el.value = el.tagName === 'INPUT' ? 1 : '');
    });
})();
</script>
@if ($article->exists)
    <form method="post" action="{{ route('articles.destroy', $article) }}" onsubmit="return confirm('¿Eliminar el artículo y todas sus unidades?')">
        @csrf @method('delete')<button class="btn danger sm">Eliminar artículo</button>
    </form>
@endif
@endsection
