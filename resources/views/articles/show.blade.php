@extends('layouts.app')
@section('title', $article->name)
@section('back', session('articles.list', route('articles.index')).'#art-'.$article->id)
@section('back_label', 'Artículos')
@section('content')
<div class="head">
    <div><h1>{{ $article->name }}</h1><div class="sub"><span class="mono">{{ $article->reference }}</span> · {{ $article->category->name }}
        @if ($article->is_bundle) · <span class="badge grey">Combinado</span>@endif
        @if ($article->shared_qr) · <span class="badge grey" title="Una sola etiqueta para todas las unidades; salida y entrada por cantidad">Un solo QR</span>@endif
        @if ($article->sold) · <span class="badge grey" title="Al salir pasa a «Vendida» y no vuelve">Venta</span>@endif
        @if ($article->exclusive) · <span class="badge grey">Exclusivo</span>@endif
        @unless ($article->active) · <span class="badge grey">Inactivo</span>@endunless</div></div>
    <div class="actions">
        @unless ($article->is_bundle)<a class="btn sec" href="{{ route('articles.labels', $article) }}">{{ $article->shared_qr ? 'Imprimir etiqueta QR' : 'Imprimir etiquetas QR' }}</a>@endunless
        <a class="btn sec" href="{{ route('articles.create', ['from' => $article->id]) }}" title="Crear un artículo nuevo con estos datos">Duplicar</a>
        <a class="btn" href="{{ route('articles.edit', $article) }}">Editar</a>
    </div>
</div>
<div class="grid g2">
    <div class="card">
        @if ($main = $article->backofficePhoto())<a href="{{ $main->url() }}" target="_blank"><img class="photo" src="{{ $main->url() }}" alt="" style="margin-bottom:14px;max-height:260px"></a>@endif
        <dl class="props">
            <dt>Precio alquiler</dt><dd>{{ number_format($article->rental_price, 2, ',', '.') }} € <span class="muted">sin IVA</span></dd>
            <dt>Reposición</dt><dd>{{ number_format($article->replacement_price, 2, ',', '.') }} € / ud.</dd>
            @if ($article->dimensions)<dt>Medidas</dt><dd>{{ $article->dimensions }}</dd>@endif
            @unless ($article->is_bundle)<dt>Localizador</dt><dd>{{ $article->location ?: '—' }}</dd>@endunless
            @if ($article->description)<dt>Descripción</dt><dd>{!! nl2br(e($article->description)) !!}</dd>@endif
            @if ($article->notes)<dt>Notas</dt><dd>{!! nl2br(e($article->notes)) !!}</dd>@endif
            @if ($article->exclusive)
                <dt>Exclusivo para</dt><dd>@forelse ($article->clients as $c)<a href="{{ route('clients.show', $c) }}">{{ $c->name }}</a>@unless ($loop->last), @endunless @empty<span class="muted">ningún cliente (nadie lo puede alquilar)</span>@endforelse</dd>
            @endif
            @if ($article->bundles->isNotEmpty())
                <dt>Forma parte de</dt><dd>@foreach ($article->bundles as $b)<a href="{{ route('articles.show', $b) }}">{{ $b->name }}</a> ({{ $b->pivot->quantity }})@unless ($loop->last), @endunless @endforeach</dd>
            @endif
        </dl>
    </div>
    @if ($article->is_bundle)
    <div class="card">
        <h2>Piezas</h2>
        @php($sum = $article->components->sum(fn ($c) => $c->rental_price * $c->pivot->quantity))
        <table>
            <thead><tr><th>Artículo</th><th class="num">Por combinado</th><th class="num">Precio ud.</th><th class="num">Subtotal</th><th class="num">Libres hoy</th></tr></thead>
            <tbody>
            @forelse ($article->components as $c)
                <tr>
                    <td><span class="mono">{{ $c->reference }}</span> <a href="{{ route('articles.show', $c) }}">{{ $c->name }}</a>@if ($c->trashed()) <span class="badge grey">Eliminado</span>@elseif (! $c->active) <span class="badge grey">Inactivo</span>@endif</td>
                    <td class="num">{{ $c->pivot->quantity }}</td>
                    <td class="num" data-label="Precio ud.">{{ number_format($c->rental_price, 2, ',', '.') }} €</td>
                    <td class="num" data-label="Subtotal">{{ number_format($c->rental_price * $c->pivot->quantity, 2, ',', '.') }} €</td>
                    <td class="num">{{ max(0, $today[$c->id]['available'] ?? 0) }} / {{ $today[$c->id]['capacity'] ?? 0 }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">Aún no tiene piezas. <a href="{{ route('articles.edit', $article) }}">Añádelas</a> para poder alquilarlo.</td></tr>
            @endforelse
            </tbody>
            @if ($article->components->isNotEmpty())
            <tfoot><tr><th colspan="3">Suma orientativa de las piezas sueltas</th><th class="num">{{ number_format($sum, 2, ',', '.') }} €</th><th></th></tr></tfoot>
            @endif
        </table>
        @if ($article->components->isNotEmpty())
            @php($diff = $article->rental_price - $sum)
            <p style="margin-top:12px">Precio del combinado: <b>{{ number_format($article->rental_price, 2, ',', '.') }} €</b>
                @if ($sum > 0 && abs($diff) >= 0.01)
                    · <span class="muted">{{ $diff < 0 ? 'Sale' : 'Cuesta' }} {{ number_format(abs($diff), 2, ',', '.') }} € ({{ number_format(abs($diff) / $sum * 100, 0, ',', '.') }} %) {{ $diff < 0 ? 'más barato' : 'más' }} que las piezas por separado</span>
                @elseif ($sum > 0)
                    · <span class="muted">igual que las piezas por separado</span>
                @endif
            </p>
            <p class="muted" style="font-size:13px">Solo informativo, para el equipo: no se muestra en la web ni a los clientes.</p>
        @endif
        <p class="muted" style="margin-top:8px">Se pueden montar hoy: <b>{{ max(0, $today[$article->id]['available'] ?? 0) }}</b></p>
    </div>
    @else
    <div class="card">
        <h2>Stock</h2>
        <table>
            @foreach (\App\Enums\UnitStatus::cases() as $s)
                <tr><td><span class="badge {{ $s->color() }}">{{ $s->label() }}</span></td><td class="num">{{ $statusCounts[$s->value] ?? 0 }}</td></tr>
            @endforeach
            <tr><td><b>Total</b></td><td class="num"><b>{{ $article->units->count() }}</b></td></tr>
        </table>
        <form method="post" action="{{ route('articles.units.store', $article) }}" class="actions" style="margin-top:16px;align-items:flex-end">
            @csrf
            <div style="flex:1;min-width:100px"><label for="f-count">Añadir unidades</label><input id="f-count" type="number" name="count" min="1" max="500" value="1" required></div>
            <div style="flex:1;min-width:140px"><label for="f-acq">Fecha de alta</label><input id="f-acq" type="date" name="acquired_at"></div>
            <button class="btn">Añadir</button>
        </form>
        @error('count')<div class="err">{{ $message }}</div>@enderror
        @php($removable = $article->units->count() - ($statusCounts[\App\Enums\UnitStatus::Rented->value] ?? 0))
        @if ($removable > 0)
            <form method="post" action="{{ route('articles.units.remove', $article) }}" class="actions" style="margin-top:12px;align-items:flex-end"
                  onsubmit="return confirm('¿Quitar ' + this.remove.value + ' unidades? Se quitan primero las de baja, luego las de reparación y por último las disponibles.')">
                @csrf
                <div style="flex:1;min-width:100px"><label for="f-remove">Quitar unidades</label><input id="f-remove" type="number" name="remove" min="1" max="{{ $removable }}" value="{{ old('remove', 1) }}" required></div>
                <button class="btn danger">Quitar</button>
            </form>
            <div class="hint">Primero las de baja, luego las de reparación y por último las disponibles. Nunca las alquiladas (se pueden quitar hasta {{ $removable }}).</div>
        @endif
        @error('remove')<div class="err">{{ $message }}</div>@enderror
    </div>
    @endif
</div>
@include('articles._photos')
@unless ($article->is_bundle)
<div class="card table-wrap">
    <h2>Unidades</h2>
    @if ($article->shared_qr)
        {{-- Un solo QR: las unidades no llevan etiqueta propia --}}
        <div style="display:flex;gap:14px;align-items:center;margin-bottom:12px">
            <div class="qr" style="width:96px;height:96px;flex:none">{!! $article->qrSvg() !!}</div>
            <div class="hint" style="margin:0">Este artículo usa <b>un solo QR para todas sus unidades</b>: las unidades no llevan etiqueta propia.
                <br><a href="{{ route('articles.labels', $article) }}">Imprimir la etiqueta del artículo</a>
                <br>El recuento por estado está en «Stock»; para añadir o quitar, usa «Editar».</div>
        </div>
    @endif
    {{-- Con un solo QR las unidades no se distinguen: la lista va plegada --}}
    @if ($article->shared_qr && $article->units->isNotEmpty())<details><summary style="cursor:pointer;margin-bottom:8px">Ver las {{ $article->units->count() }} unidades una a una</summary>@endif
    <table>
        <thead><tr><th>Código</th><th>Estado</th><th class="hide-sm">Alta</th><th class="hide-sm">Notas</th><th></th></tr></thead>
        <tbody>
        @forelse ($article->units as $u)
            <tr>
                <td class="mono"><a href="{{ route('units.show', $u) }}">{{ $u->code }}</a></td>
                <td><span class="badge {{ $u->status->color() }}">{{ $u->status->label() }}</span></td>
                <td class="muted hide-sm">{{ $u->acquired_at?->format('d/m/Y') }}</td>
                <td class="muted hide-sm">{{ Str::limit($u->notes, 60) }}</td>
                <td class="actions" style="justify-content:flex-end">@unless ($article->shared_qr)<a class="btn sec sm" href="{{ route('units.qr', $u) }}" target="_blank">QR</a>@endunless
                    @unless ($u->status === \App\Enums\UnitStatus::Rented)
                        <form method="post" action="{{ route('units.destroy', $u) }}" onsubmit="return confirm(@js('¿Eliminar la unidad '.$u->code.'?'.($article->shared_qr ? '' : ' Su QR dejará de funcionar.')))">@csrf @method('delete')<button class="btn danger sm" title="Eliminar esta unidad" aria-label="Eliminar {{ $u->code }}">×</button></form>
                    @endunless</td>
            </tr>
        @empty
            <tr><td colspan="5" class="empty">Este artículo aún no tiene unidades.</td></tr>
        @endforelse
        </tbody>
    </table>
    @if ($article->shared_qr && $article->units->isNotEmpty())</details>@endif
</div>
@endunless
@endsection
