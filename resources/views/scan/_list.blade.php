{{-- Lista que se refresca tras cada escaneo --}}
<style>.scan-ph{width:64px;height:64px}.scan-loc{display:inline-block;background:#000;color:#fff;font-weight:700;font-family:ui-monospace,Menlo,monospace;padding:1px 7px;border-radius:5px;margin:0 6px 2px 0;font-size:14px}</style>
@php($out = $mode === 'salida')
<div class="card table-wrap" style="padding:14px">
    <h2 style="margin-bottom:6px">{{ $out ? 'Material del pedido' : 'Material fuera' }}</h2>
    <table class="no-stack">
        <thead><tr><th></th><th>Artículo</th><th class="num">Lleva</th><th class="num">{{ $out ? 'Escaneadas' : 'Vueltas' }}</th></tr></thead>
        <tbody>
        @foreach ($expected as $e)
            @php($done = $out ? $e['scanned'] : $e['returned'])
            @php($goal = $out ? $e['needed'] : $e['scanned'])
            @continue(! $out && ! $e['scanned'])
            <tr>
                <td style="width:72px">@if ($p = $e['article']->backofficePhotoUrl())<a href="{{ $e['article']->backofficePhoto()->url() }}" target="_blank"><img class="thumb scan-ph" src="{{ $p }}" alt=""></a>@else<div class="thumb scan-ph"></div>@endif</td>
                <td>@include('scan._loc', ['a' => $e['article']])<span class="mono muted" style="font-size:12px">{{ $e['article']->reference }}</span><br>{{ $e['article']->name }}</td>
                <td class="num">{{ $goal }}</td>
                <td class="num">
                    @if (! $out && $e['article']->sold)<span class="badge grey">Venta · no vuelve</span>
                    @elseif ($out && ! $e['needed'])<span class="badge amber">{{ $done }} · no está en el pedido</span>
                    @elseif ($done > $goal)<span class="badge amber">{{ $done }} · sobra {{ $done - $goal }}</span>
                    @elseif ($done === $goal)<span class="badge green">{{ $done }} ✓</span>
                    @else<span class="badge red">{{ $done }} · faltan {{ $goal - $done }}</span>@endif
                </td>
            </tr>
        @endforeach
        @if (! $out && $units->isEmpty())
            <tr><td colspan="4" class="empty">No salió ninguna unidad escaneada con este pedido.</td></tr>
        @endif
        </tbody>
    </table>
</div>

{{-- Artículos con un solo QR: una fila por artículo con las cantidades --}}
@php($single = $units->reject(fn ($u) => $u->unit->article->shared_qr))
@php($sharedGroups = $units->filter(fn ($u) => $u->unit->article->shared_qr)->groupBy(fn ($u) => $u->unit->article_id))
<div class="card table-wrap" style="padding:14px">
    <h2 style="margin-bottom:6px">Unidades {{ $out ? 'escaneadas' : 'del pedido' }} ({{ $units->count() }})</h2>
    <table class="no-stack">
        <tbody>
        @foreach ($sharedGroups as $rows)
            @php($a = $rows->first()->unit->article)
            @php($c = ['out' => $rows->filter->isOut()->count(), 'ok' => $rows->where('return_status', 'ok')->count(), 'damaged' => $rows->where('return_status', 'damaged')->count(), 'broken' => $rows->where('return_status', 'broken')->count(), 'lost' => $rows->where('return_status', 'lost')->count()])
            <tr>
                <td>@include('scan._loc', ['a' => $a])<span class="mono">{{ $a->reference }}</span> <span class="badge grey">un solo QR</span>@if ($a->sold) <span class="badge grey">venta</span>@endif<br><span class="muted" style="font-size:13px">{{ $a->name }}</span></td>
                <td style="text-align:right">
                    @if ($out)
                        <b>{{ $rows->count() }}</b> salen
                    @elseif ($a->sold)
                        <span style="font-size:13px">{{ $rows->where('return_status', 'sold')->count() }} vendidas · {{ $rows->where('return_status', 'unused')->count() }} vuelven sin usar</span>
                    @else
                        <span style="font-size:13px">{{ $c['ok'] }} bien · {{ $c['damaged'] }} a reparar · {{ $c['broken'] }} sin arreglo · {{ $c['lost'] }} perdidas @if ($c['out'])· <b>{{ $c['out'] }} sin contar</b>@endif</span>
                    @endif
                    <br><button type="button" class="btn sec sm" style="margin-top:4px" data-article="{{ $a->reference }}">{{ $out ? 'Cambiar' : 'Contar' }}</button>
                </td>
            </tr>
        @endforeach
        @forelse ($single->sortByDesc($out ? 'out_at' : 'in_at') as $u)
            <tr>
                <td><div style="display:flex;gap:8px;align-items:center">@if ($p = $u->unit->article->backofficePhotoUrl())<img class="thumb" src="{{ $p }}" alt="">@endif
                    <div>@include('scan._loc', ['a' => $u->unit->article])<span class="mono">{{ $u->unit->code }}</span><br><span class="muted" style="font-size:13px">{{ $u->unit->article->name }}</span></div></div></td>
                <td style="text-align:right">
                    @if ($out)
                        @if ($u->isRemovable())
                            @if ($u->isSold())<span class="badge grey">venta</span> @endif<button type="button" class="btn sec sm" data-unit="{{ $u->unit_id }}">Quitar</button>
                        @else
                            <span class="badge {{ $u->return_status === 'ok' ? 'green' : 'amber' }}">{{ \App\Models\OrderUnit::RETURN_LABELS[$u->return_status] }}</span>
                        @endif
                    @elseif ($u->unit->article->sold)
                        {{-- Venta: no vuelve, salvo lo que no se haya usado --}}
                        <div class="actions" style="justify-content:flex-end;gap:6px">
                            @foreach (['sold' => 'Vendida', 'unused' => 'Vuelve sin usar'] as $st => $txt)
                                <button type="button" @class(['btn sm', 'sec' => $u->return_status !== $st]) data-unit="{{ $u->unit_id }}" data-status="{{ $st }}">{{ $txt }}</button>
                            @endforeach
                        </div>
                    @else
                        <div class="actions" style="justify-content:flex-end;gap:6px">
                            @foreach (['ok' => 'Devuelta', 'damaged' => 'Se repara', 'broken' => 'Sin arreglo', 'lost' => 'Perdida'] as $st => $txt)
                                <button type="button" @class(['btn sm', 'sec' => $u->return_status !== $st, 'danger' => $st !== 'ok' && $u->return_status !== $st]) data-unit="{{ $u->unit_id }}" data-status="{{ $u->return_status === $st ? 'pending' : $st }}"
                                    title="{{ $u->return_status === $st ? 'Volver a pendiente' : '' }}">{{ $txt }}</button>
                            @endforeach
                        </div>
                    @endif
                </td>
            </tr>
        @empty
            @if ($sharedGroups->isEmpty())<tr><td colspan="2" class="empty">{{ $out ? 'Aún no has escaneado ninguna unidad.' : '—' }}</td></tr>@endif
        @endforelse
        </tbody>
    </table>
</div>
