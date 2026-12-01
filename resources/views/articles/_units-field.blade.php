{{-- Unidades en el formulario del artículo: cuántas hay y cuántas añadir (se crean al guardar, con su código y QR) --}}
@php
    $field = $article->exists ? 'add_units' : 'initial_units';
    $have = $article->exists ? $article->units()->count() : 0;
    $byStatus = $article->exists
        ? $article->units()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')
        : collect();
@endphp
<div class="field" id="units-field">
    <label for="f-{{ $field }}">Unidades</label>
    <p class="hint" style="margin:0 0 8px">
        @if ($have)
            Tiene <b>{{ $have }}</b> {{ $have === 1 ? 'unidad' : 'unidades' }}:
            {{ collect(\App\Enums\UnitStatus::cases())->filter(fn ($s) => ($byStatus[$s->value] ?? 0) > 0)->map(fn ($s) => $s->label().': '.$byStatus[$s->value])->join(' · ') }}.
            <a href="{{ route('articles.labels', $article) }}">Etiquetas QR</a>
        @elseif ($article->exists)
            Aún no tiene unidades.
        @else
            Cada unidad es una pieza física con su código y su etiqueta QR.
        @endif
    </p>
    <div class="units-add">
        <span class="muted">Añadir</span>
        <div class="stepper">
            <button type="button" class="btn sec" data-step="-1" aria-label="Una menos">−</button>
            <input id="f-{{ $field }}" type="number" name="{{ $field }}" value="{{ old($field, 0) }}" min="0" max="500" step="1" inputmode="numeric">
            <button type="button" class="btn sec" data-step="1" aria-label="Una más">+</button>
        </div>
        @foreach ([5, 10, 25] as $q)<button type="button" class="btn sec sm" data-step="{{ $q }}">+{{ $q }}</button>@endforeach
    </div>
    <div class="hint" id="units-total" style="margin:6px 0 0" data-have="{{ $have }}"></div>
    <div style="margin-top:10px;max-width:220px">
        <label for="f-acquired_at" style="font-weight:400" class="muted">Fecha de alta (opcional)</label>
        <input id="f-acquired_at" type="date" name="acquired_at" value="{{ old('acquired_at') }}">
    </div>
    @error($field)<div class="err">{{ $message }}</div>@enderror
    @error('acquired_at')<div class="err">{{ $message }}</div>@enderror
</div>
<style>
    .units-add{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .stepper{display:flex;align-items:stretch}
    .stepper input{width:76px;text-align:center;border-radius:0;font-size:17px;font-weight:600}
    .stepper .btn{border-radius:10px 0 0 10px;min-width:44px;justify-content:center;font-size:18px}
    .stepper .btn:last-child{border-radius:0 10px 10px 0}
</style>
<script>
(() => {
    const box = document.getElementById('units-field'), input = box.querySelector('input[type=number]');
    const total = document.getElementById('units-total'), have = parseInt(total.dataset.have) || 0;
    const show = () => {
        const add = Math.max(0, parseInt(input.value) || 0);
        total.innerHTML = add ? `Al guardar se crearán <b>${add}</b> ${add === 1 ? 'unidad' : 'unidades'} con su QR` + (have ? ` (en total, ${have + add}).` : '.') : 'No se añade ninguna.';
    };
    box.querySelectorAll('[data-step]').forEach(b => b.addEventListener('click', () => {
        input.value = Math.min(500, Math.max(0, (parseInt(input.value) || 0) + parseInt(b.dataset.step)));
        show();
    }));
    input.addEventListener('input', show);
    show();
})();
</script>
