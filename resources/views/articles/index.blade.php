@extends('layouts.app')
@section('title', 'Artículos')
@section('content')
<div class="head"><h1>Artículos</h1><a class="btn" href="{{ route('articles.create', ['category' => request('category')]) }}">+ Nuevo artículo</a></div>
<form class="filters" method="get">
    <input type="search" name="q" value="{{ request('q') }}" placeholder="Buscar por nombre, referencia o localizador…">
    <select name="category" onchange="this.form.submit()">
        <option value="">Todas las categorías</option>
        @foreach ($categories as $c)
            <option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>
        @endforeach
    </select>
    <input type="search" name="loc" value="{{ request('loc') }}" placeholder="Localizador (H, H3, H3-2)" list="loc-options" style="max-width:220px">
    <datalist id="loc-options">@foreach ($locationOptions as $o)<option value="{{ $o }}">@endforeach</datalist>
    <label class="check" style="align-self:center"><input type="checkbox" name="no_location" value="1" @checked(request()->boolean('no_location')) onchange="this.form.submit()"> Sin localizador</label>
    <button class="btn sec">Filtrar</button>
</form>
@if (filled(request('loc')) && ! request()->boolean('no_location'))
    <div class="card" style="display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin-bottom:14px">
        <span>Localizador <span class="badge mono" style="background:#000;color:#fff">{{ strtoupper(request('loc')) }}</span>: {{ $articles->total() === 1 ? '1 artículo' : $articles->total().' artículos' }}, en el orden del almacén.</span>
        @if ($articles->total())<a class="btn" href="{{ route('articles.location-labels', ['loc' => request('loc')]) }}" target="_blank">Imprimir todas sus etiquetas QR (Brother 62 mm)</a>@endif
    </div>
@endif
@if (request()->boolean('no_location'))<p class="muted" style="margin:-6px 0 12px">{{ $articles->total() === 1 ? 'Queda 1 artículo' : 'Quedan '.$articles->total().' artículos' }} sin localizador{{ request('category') || request('q') ? ' con este filtro' : '' }}.</p>@endif
<div class="card table-wrap">
    <table>
        <thead><tr><th></th><th class="hide-sm">Referencia</th><th>Nombre</th><th class="hide-sm">Categoría</th><th class="num">Precio alquiler</th><th class="num">Disponibles / total</th><th></th></tr></thead>
        <tbody>
        @forelse ($articles as $a)
            <tr id="art-{{ $a->id }}" style="scroll-margin-top:8px">
                <td>@if ($p = $a->backofficePhotoUrl())<img class="thumb" src="{{ $p }}" alt="">@else<div class="thumb"></div>@endif</td>
                <td class="mono hide-sm">{{ $a->reference }}</td>
                <td class="grow">@if ($a->location)<span class="badge mono" style="background:#000;color:#fff;margin-right:6px" title="Localizador">{{ $a->location }}</span>@endif<a href="{{ route('articles.show', $a) }}">{{ $a->name }}</a>@if ($a->sold) <span class="badge grey">Venta</span>@endif @if ($a->exclusive) <span class="badge grey">Exclusivo</span>@endif @unless ($a->active) <span class="badge grey">Inactivo</span>@endunless</td>
                <td class="muted hide-sm">{{ $a->category->name }}</td>
                <td class="num">{{ number_format($a->rental_price, 2, ',', '.') }} €</td>
                <td class="num" data-label="Disp.">@if ($a->is_bundle)<span class="badge grey">Combinado</span> {{ $bundleCapacity[$a->id]['capacity'] ?? 0 }} montables @else {{ $a->available_count }} / {{ $a->units_count }} @endif</td>
                <td class="actions" style="justify-content:flex-end"><a class="btn sec sm" href="{{ route('articles.edit', $a) }}">Editar</a></td>
            </tr>
        @empty
            <tr><td colspan="7" class="empty">No hay artículos que coincidan.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $articles->links('partials.pagination') }}
@endsection
