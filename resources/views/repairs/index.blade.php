@extends('layouts.app')
@section('title', 'Reparaciones')
@section('content')
<div class="head"><div><h1>Reparaciones</h1>
    <div class="sub">Unidades «En reparación». Apunta el coste del arreglo cuando lo sepas: se cobra al cliente en la liquidación de su pedido.</div></div></div>
<div class="card table-wrap">
    <table>
        <thead><tr><th></th><th>Unidad</th><th class="hide-sm">Volvió rota de</th><th style="min-width:330px">Coste del arreglo y estado</th></tr></thead>
        <tbody>
        @forelse ($units as $u)
            @php($o = $origins[$u->id] ?? null)
            <tr>
                <td style="width:56px">@if ($p = $u->article->backofficePhotoUrl())<img class="thumb" src="{{ $p }}" alt="">@else<div class="thumb"></div>@endif</td>
                <td>@if ($u->article->location)<span class="badge" style="background:#000;color:#fff">{{ $u->article->location }}</span> @endif
                    <a class="mono" href="{{ route('units.show', $u) }}">{{ $u->code }}</a><br>{{ $u->article->name }}
                    <div class="muted" style="font-size:13px">Reposición: {{ \App\Support\Money::eur($u->article->replacement_price) }}@if ($u->notes) · {{ \Illuminate\Support\Str::limit($u->notes, 60) }}@endif</div></td>
                <td class="hide-sm">@if ($o)<a href="{{ route('orders.show', $o->order) }}">{{ $o->order->number }}</a> · {{ $o->order->client->name }}<br><span class="muted" style="font-size:13px">desde el {{ $o->in_at?->format('d/m/Y') }}</span>@else<span class="muted">Sin pedido (marcada a mano)</span>@endif</td>
                <td>
                    <form method="post" action="{{ route('repairs.update', $u) }}" class="actions" style="gap:6px;align-items:center;flex-wrap:wrap">
                        @csrf
                        @if ($o)
                            <input type="number" name="charge" step="0.01" min="0" value="{{ $o->charge !== null ? (float) $o->charge : '' }}" placeholder="€" style="width:96px" aria-label="Coste del arreglo">
                            <button class="btn sec sm" name="action" value="cost">Guardar</button>
                        @endif
                        <button class="btn sm" name="action" value="repaired">Reparada</button>
                        <button class="btn danger sm" name="action" value="scrap" onclick="return confirm(@js('¿'.$u->code.' no tiene arreglo? Pasa a «De baja»'.($o ? ' y se cobra la reposición.' : '.')))">Sin arreglo</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="4" class="empty">No hay nada en reparación.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
