@extends('layouts.app')
@section('title', 'Etiquetas · '.$article->name)
@section('back', route('articles.show', $article))
@section('back_label', 'Artículo')
@section('content')
<div class="head no-print">
    <div><h1>Etiquetas QR</h1><div class="sub">{{ $article->name }} · {{ $units->count() }} etiquetas</div></div>
    <div class="actions">
        <form method="get" class="actions">
            <select name="status" onchange="this.form.submit()" style="width:auto">
                <option value="">Todas las unidades</option>
                @foreach (\App\Enums\UnitStatus::cases() as $s)
                    <option value="{{ $s->value }}" @selected(request('status') === $s->value)>{{ $s->label() }}</option>
                @endforeach
            </select>
        </form>
        <a class="btn sec" href="{{ route('articles.show', $article) }}">Volver</a>
        <button class="btn sec" onclick="window.print()">Imprimir en A4</button>
        @if ($units->isNotEmpty() || $article->shared_qr)
            <a class="btn" href="{{ route('articles.labels.pdf', [$article, 'status' => request('status')]) }}" target="_blank">PDF para la Brother (62 mm)</a>
        @endif
    </div>
</div>
<div class="card no-print hint" style="margin-bottom:14px">
    <b>Brother QL-700 con cinta continua de 62 mm (DK-22205):</b> pulsa «PDF para la Brother». Sale una etiqueta de 62 × 29 mm por página.
    Al imprimir el PDF elige la impresora <b>QL-700</b>, papel <b>62mm x 29mm</b>, escala <b>100 %</b> / «Tamaño real» y sin márgenes.
    En las opciones de la Brother deja activado el <b>corte automático</b> (cortar cada 1 etiqueta): así sale cada etiqueta ya cortada.
    Antes de imprimir muchas, prueba con una y comprueba que el QR se lee con el móvil.
</div>
@if ($article->shared_qr)
<div class="card no-print" style="margin-bottom:14px">Este artículo usa <b>un solo QR para todas sus unidades</b> ({{ $units->count() }}): basta con una etiqueta para la caja o la balda.</div>
<div class="labels">
    @php($it = \App\Support\Labels::item($article))
    <div class="label">
        <div class="q">{!! $it['svg'] !!}</div>
        <div class="t"><b>{{ $it['code'] }}</b>{{ Str::limit($article->name, 40) }}<br>@if ($article->location)<span class="badge" style="background:#000;color:#fff">{{ $article->location }}</span> @endif<span class="muted">{{ $it['note'] ?? config('app.name') }}</span></div>
    </div>
</div>
@else
<div class="labels">
    @forelse ($units as $u)
        <div class="label">
            <div class="q">{!! $u->qrSvg() !!}</div>
            <div class="t"><b>{{ $u->code }}</b>{{ Str::limit($article->name, 40) }}<br>@if ($article->location)<span class="badge" style="background:#000;color:#fff">{{ $article->location }}</span>@else<span class="muted">{{ config('app.name') }}</span>@endif</div>
        </div>
    @empty
        <p class="empty">No hay unidades.</p>
    @endforelse
</div>
@endif
@endsection
