{{-- Unidades en el formulario del artículo: cuántas hay, cuántas añadir (se crean al guardar, con su código y QR) y cuántas quitar --}}
@php
    $field = $article->exists ? 'add_units' : 'initial_units';
    $have = $article->exists ? $article->units()->count() : 0;
    $byStatus = $article->exists
        ? $article->units()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')
        : collect();
    // Se pueden quitar todas menos las que están fuera con un pedido
    $removable = $have - (int) ($byStatus[\App\Enums\UnitStatus::Rented->value] ?? 0);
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
        <span class="muted units-lbl">Añadir</span>
        <div class="stepper" data-max="500">
            <button type="button" class="btn sec" data-step="-1" aria-label="Una menos">−</button>
            <input id="f-{{ $field }}" type="number" name="{{ $field }}" value="{{ old($field, 0) }}" min="0" max="500" step="1" inputmode="numeric" data-kind="add">
            <button type="button" class="btn sec" data-step="1" aria-label="Una más">+</button>
        </div>
        @foreach ([5, 10, 25] as $q)<button type="button" class="btn sec sm" data-step="{{ $q }}">+{{ $q }}</button>@endforeach
    </div>
    @if ($removable > 0)
        <div class="units-add" style="margin-top:8px">
            <span class="muted units-lbl">Quitar</span>
            <div class="stepper" data-max="{{ $removable }}">
                <button type="button" class="btn sec" data-step="-1" aria-label="Una menos">−</button>
                <input id="f-remove_units" type="number" name="remove_units" value="{{ old('remove_units', 0) }}" min="0" max="{{ $removable }}" step="1" inputmode="numeric" data-kind="remove">
                <button type="button" class="btn sec" data-step="1" aria-label="Una más">+</button>
            </div>
        </div>
    @endif
    <div class="hint" id="units-total" style="margin:6px 0 0" data-have="{{ $have }}"></div>
    <div style="margin-top:10px;max-width:220px">
        <label for="f-acquired_at" style="font-weight:400" class="muted">Fecha de alta (opcional)</label>
        <input id="f-acquired_at" type="date" name="acquired_at" value="{{ old('acquired_at') }}">
    </div>
    @error($field)<div class="err">{{ $message }}</div>@enderror
    @error('remove_units')<div class="err">{{ $message }}</div>@enderror
    @error('acquired_at')<div class="err">{{ $message }}</div>@enderror
</div>
<style>
    .units-add{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .units-lbl{min-width:52px}
    .stepper{display:flex;align-items:stretch}
    .stepper input{width:76px;text-align:center;border-radius:0;font-size:17px;font-weight:600}
    .stepper .btn{border-radius:10px 0 0 10px;min-width:44px;justify-content:center;font-size:18px}
    .stepper .btn:last-child{border-radius:0 10px 10px 0}
</style>
<script>
(() => {
    const box = document.getElementById('units-field');
    const add = box.querySelector('[data-kind=add]'), remove = box.querySelector('[data-kind=remove]');
    const total = document.getElementById('units-total'), have = parseInt(total.dataset.have) || 0;
    const val = el => el ? Math.max(0, parseInt(el.value) || 0) : 0;
    const show = () => {
        const a = val(add), r = val(remove);
        if (a && r) {
            total.innerHTML = '<span class="err" style="margin:0">Añade o quita, pero no las dos cosas a la vez.</span>';
        } else if (a) {
            total.innerHTML = `Al guardar se crearán <b>${a}</b> ${a === 1 ? 'unidad' : 'unidades'} con su QR` + (have ? ` (en total, ${have + a}).` : '.');
        } else if (r) {
            total.innerHTML = `Al guardar se quitarán <b>${r}</b> (primero las de baja, luego las de reparación y por último las disponibles; nunca las alquiladas). Quedarán ${have - r}.`;
        } else {
            total.textContent = 'No se añade ni se quita ninguna.';
        }
    };
    box.querySelectorAll('[data-step]').forEach(b => b.addEventListener('click', () => {
        const row = b.closest('.units-add'), input = row.querySelector('input[type=number]');
        const max = parseInt(row.querySelector('.stepper').dataset.max) || 500;
        input.value = Math.min(max, Math.max(0, val(input) + parseInt(b.dataset.step)));
        show();
    }));
    box.querySelectorAll('input[type=number]').forEach(i => i.addEventListener('input', show));
    show();
})();
</script>
