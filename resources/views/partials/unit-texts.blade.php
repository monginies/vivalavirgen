{{-- Textos por unidad de un artículo personalizable (carteles…). Parámetros: $line (OrderLine), $missing (aviso si faltan) --}}
@if ($line->article->customizable || $line->custom_texts)
    <ol style="margin:6px 0 0;padding:4px 8px 4px 28px;border-left:3px solid var(--sage);background:var(--sage-soft);font-size:14px">
        @foreach ($line->texts() as $t)
            <li>@if ($t)«{{ $t }}»@else<span class="muted">sin indicar</span>@endif</li>
        @endforeach
    </ol>
    @if (($n = $line->missingTexts()) && ! empty($missing))<div class="hint" style="margin-top:4px">{{ $n === 1 ? 'Falta 1 texto por indicar' : "Faltan {$n} textos por indicar" }}. {{ $missing }}</div>@endif
@endif
