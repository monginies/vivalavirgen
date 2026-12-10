{{--
    Fotos del artículo: miniaturas, principal, quitar y añadir (desde el ordenador, la galería o la cámara del móvil).
    Las fotos se reducen en el navegador (1600 px, JPEG; también convierte HEIC) antes de subirlas.
    - Artículo guardado: todo va por fetch, sin recargar ni anidar formularios, así que sirve
      dentro del formulario de edición sin perder lo que se esté escribiendo.
    - Artículo nuevo: las fotos elegidas se acumulan en el campo photos[] y se suben al guardar.
    Parámetro: $embedded (true dentro de un formulario: sin tarjeta propia).
--}}
@php($embedded ??= false)
@php($saved = $article->exists)
@php($storeUrl = $saved ? route('article-photos.store', $article) : null)
<div @class(['card' => ! $embedded, 'field' => $embedded]) id="photos-card">
    @if ($embedded)
        <label>Fotos</label>
    @else
        <div class="head" style="margin-bottom:12px"><h2 style="margin:0">Fotos</h2></div>
    @endif
    <p class="hint" style="margin:0 0 10px">
        <span id="photo-count">{{ $saved ? ($article->photos->count() ? $article->photos->count().' '.($article->photos->count() === 1 ? 'foto' : 'fotos').'. ' : 'Este artículo aún no tiene fotos. ') : '' }}</span>
        La primera es la <b>destacada de la web</b> (★).@if ($saved) Con ★ eliges otra para la web; con el maletín, la que se ve en el <b>backoffice</b> (si no eliges ninguna, se usa la de la web); × la quita.@endif
    </p>
    <div class="gallery" id="gallery">
        @if ($saved)
            @foreach ($article->photos as $p)
                <figure @class(['ph', 'is-office' => (int) $article->office_photo_id === $p->id]) data-id="{{ $p->id }}">
                    <a href="{{ $p->url() }}" target="_blank"><img src="{{ $p->thumbUrl() }}" alt="" loading="lazy"></a>
                    <span class="badge green ph-main">★ Web</span>
                    <span class="badge blue ph-office-badge">@include('partials.icon', ['i' => 'office']) Backoffice</span>
                    <figcaption>
                        <button type="button" class="btn sec sm ph-star" data-url="{{ route('article-photos.main', $p) }}" title="Destacada de la web">★</button>
                        <button type="button" class="btn sec sm ph-office" data-url="{{ route('article-photos.office', $p) }}" title="Destacada del backoffice (pulsa otra vez para quitarla)">@include('partials.icon', ['i' => 'office'])</button>
                        <button type="button" class="btn danger sm ph-del" data-url="{{ route('article-photos.destroy', $p) }}" title="Quitar esta foto">×</button>
                    </figcaption>
                </figure>
            @endforeach
        @endif
    </div>
    <div class="photo-add">
        <label class="drop" id="drop">
            <input type="file" id="photo-input" accept="image/*" multiple @unless ($saved) name="photos[]" @endunless>
            <b>Añadir fotos</b>
            <span class="muted pick-desktop">Pulsa para elegirlas (varias a la vez) o arrástralas aquí</span>
            <span class="muted pick-mobile">Elegir de la galería</span>
        </label>
        <label class="drop camera">
            <input type="file" id="photo-camera" accept="image/*" capture="environment">
            <b>Hacer foto</b>
            <span class="muted">Abre la cámara</span>
        </label>
    </div>
    <div class="hint" id="photo-status"></div>
    @error('photos')<div class="err">{{ $message }}</div>@enderror
    @error('photos.*')<div class="err">{{ $message }}</div>@enderror
</div>
<style>
    .photo-add{display:grid;grid-template-columns:1fr;gap:10px}
    .photo-add .camera,.photo-add .pick-mobile{display:none}
    @media (pointer:coarse){
        .photo-add{grid-template-columns:1fr 1fr}
        .photo-add .camera{display:flex}
        .photo-add .pick-mobile{display:inline}
        .photo-add .pick-desktop{display:none}
    }
    .gallery .ph .ph-main,.gallery .ph:first-child .ph-star{display:none}
    .gallery .ph:first-child .ph-main{display:inline-block}
    .ph.new figcaption{left:6px;right:auto}
    .ph .ph-office-badge{position:absolute;top:36px;left:8px;display:none;align-items:center;gap:3px}
    .ph .ph-office-badge .ico{width:13px;height:13px}
    .ph.is-office .ph-office-badge{display:inline-flex}
    .ph .ph-office .ico{width:15px;height:15px;vertical-align:-3px}
    .ph.is-office .ph-office{background:var(--sage-deep);color:#fff;border-color:var(--sage-deep)}
</style>
<script>
(() => {
    const saved = @json($saved);
    const officeIcon = @json(view('partials.icon', ['i' => 'office'])->render());
    const gallery = document.getElementById('gallery'), status = document.getElementById('photo-status');
    const input = document.getElementById('photo-input'), camera = document.getElementById('photo-camera'), drop = document.getElementById('drop');
    const count = document.getElementById('photo-count');
    const token = @json(csrf_token()), storeUrl = @json($storeUrl);
    const MAX = 1600;

    // Reduce la foto a 1600 px en JPEG (más rápido desde el móvil y convierte HEIC en Safari)
    async function shrink(file) {
        try {
            const bmp = await createImageBitmap(file);
            const s = Math.min(1, MAX / Math.max(bmp.width, bmp.height));
            const c = document.createElement('canvas');
            c.width = Math.round(bmp.width * s); c.height = Math.round(bmp.height * s);
            const ctx = c.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
            ctx.drawImage(bmp, 0, 0, c.width, c.height);
            const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', 0.86));
            return blob ? new File([blob], (file.name || 'foto').replace(/\.\w+$/, '') + '.jpg', {type: 'image/jpeg'}) : file;
        } catch (e) { return file; }
    }
    const images = files => [...files].filter(f => f.type.startsWith('image/') || /\.(heic|heif)$/i.test(f.name));
    const n = () => gallery.querySelectorAll('.ph').length;
    function recount() {
        const k = n();
        if (saved) count.textContent = k ? `${k} ${k === 1 ? 'foto' : 'fotos'}. ` : 'Este artículo aún no tiene fotos. ';
        else count.textContent = k ? `${k} ${k === 1 ? 'foto elegida' : 'fotos elegidas'}: se subirán al guardar. ` : '';
    }

    function figure(thumb, href, buttons) {
        const f = document.createElement('figure');
        f.className = 'ph';
        f.innerHTML = `<a target="_blank"><img alt=""></a><span class="badge green ph-main">★ Web</span><span class="badge blue ph-office-badge">${officeIcon} Backoffice</span><figcaption>${buttons}</figcaption>`;
        f.querySelector('img').src = thumb;
        if (href) f.querySelector('a').href = href; else f.querySelector('a').removeAttribute('target');
        gallery.append(f);
        return f;
    }

    if (saved) {
        const send = (url, method) => fetch(url, {method, headers: {'X-CSRF-TOKEN': token, Accept: 'application/json'}})
            .then(r => { if (!r.ok) throw new Error('No se ha podido guardar el cambio.'); });

        async function upload(files) {
            files = images(files);
            if (!files.length) return;
            const errors = [];
            for (const [i, f] of files.entries()) {
                status.className = 'hint';
                status.textContent = `Subiendo ${i + 1} de ${files.length}…`;
                const fd = new FormData();
                fd.append('photos[]', await shrink(f));
                try {
                    const res = await fetch(storeUrl, {method: 'POST', body: fd, headers: {'X-CSRF-TOKEN': token, Accept: 'application/json'}});
                    const data = await res.json();
                    if (!res.ok) throw new Error(data.message || 'Error al subir');
                    for (const p of data.photos) {
                        const fig = figure(p.thumb, p.url, `<button type="button" class="btn sec sm ph-star" title="Destacada de la web">★</button><button type="button" class="btn sec sm ph-office" title="Destacada del backoffice">${officeIcon}</button><button type="button" class="btn danger sm ph-del" title="Quitar esta foto">×</button>`);
                        fig.dataset.id = p.id;
                        fig.querySelector('.ph-star').dataset.url = p.main;
                        fig.querySelector('.ph-office').dataset.url = p.office;
                        fig.querySelector('.ph-del').dataset.url = p.delete;
                    }
                } catch (e) { errors.push((f.name || 'Foto') + ': ' + e.message); }
            }
            recount();
            status.className = errors.length ? 'err' : 'hint';
            status.textContent = errors.length ? errors.join(' · ') : 'Fotos añadidas.';
        }

        gallery.addEventListener('click', async e => {
            const b = e.target.closest('button');
            if (!b) return;
            const fig = b.closest('.ph');
            try {
                if (b.classList.contains('ph-del')) {
                    if (!confirm('¿Quitar esta foto?')) return;
                    await send(b.dataset.url, 'DELETE');
                    fig.remove();
                } else if (b.classList.contains('ph-office')) {
                    const r = await fetch(b.dataset.url, {method: 'POST', headers: {'X-CSRF-TOKEN': token, Accept: 'application/json'}});
                    if (!r.ok) throw new Error('No se ha podido guardar el cambio.');
                    const on = (await r.json()).office;
                    gallery.querySelectorAll('.ph').forEach(x => x.classList.remove('is-office'));
                    fig.classList.toggle('is-office', on);
                } else if (b.classList.contains('ph-star')) {
                    await send(b.dataset.url, 'POST');
                    gallery.prepend(fig);
                }
                recount();
                status.className = 'hint'; status.textContent = '';
            } catch (err) { status.className = 'err'; status.textContent = err.message; }
        });

        input.addEventListener('change', () => { upload(input.files); input.value = ''; });
        camera.addEventListener('change', () => { upload(camera.files); camera.value = ''; });
        ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('over'); }));
        ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('over'); }));
        drop.addEventListener('drop', e => upload(e.dataTransfer.files));
    } else {
        // Artículo nuevo: se van juntando (galería, cámara una a una o arrastradas) en el campo photos[]
        let chosen = [];
        const sync = () => { const dt = new DataTransfer(); chosen.forEach(f => dt.items.add(f)); input.files = dt.files; };
        async function add(files) {
            files = images(files);
            if (!files.length) return;
            status.className = 'hint'; status.textContent = 'Preparando fotos…';
            for (const f of files) {
                if (chosen.length >= 20) { status.className = 'err'; status.textContent = 'Como máximo 20 fotos al crear el artículo; luego puedes añadir más.'; break; }
                const small = await shrink(f);
                chosen.push(small);
                const fig = figure(URL.createObjectURL(small), null, `<button type="button" class="btn danger sm ph-del" title="Quitar esta foto">×</button>`);
                fig.classList.add('new');
                fig.querySelector('.ph-del').onclick = () => { const i = [...gallery.children].indexOf(fig); chosen.splice(i, 1); fig.remove(); sync(); recount(); };
            }
            sync(); recount();
            if (status.textContent === 'Preparando fotos…') status.textContent = '';
        }
        input.addEventListener('change', () => { const f = [...input.files]; sync(); add(f); });
        camera.addEventListener('change', () => { add(camera.files); camera.value = ''; });
        ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('over'); }));
        ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('over'); }));
        drop.addEventListener('drop', e => add(e.dataTransfer.files));
    }
})();
</script>
