{{-- Precio por unidad: los visitantes ven el precio base; el cliente identificado y aprobado ve su precio con descuento --}}
@php($me = auth('client')->user())
<span class="pt-price-wrap">
@if ($me?->isApproved())
    @php($d = $me->discountPercent())
    <span class="pt-price-label">Alquiler</span>
    <span class="pt-price">{{ \App\Support\Money::eur($article->rental_price * (1 - $d / 100)) }}</span>
    @if ($d > 0)<s class="pt-price-old">{{ \App\Support\Money::eur($article->rental_price) }}</s>@endif
@else
    <span class="pt-price-label">Alquiler</span>
    <span class="pt-price">{{ \App\Support\Money::eur($article->rental_price) }}</span>
    @if (! $me)<a class="pt-price-label" href="{{ route('portal.login') }}">Ingresa para ver tu precio</a>@endif
@endif
</span>
