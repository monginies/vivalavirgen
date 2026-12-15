<!doctype html>
<html lang="es">
<head>
    <meta name="robots" content="noindex, nofollow">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Inicio') · {{ config('app.name') }}</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=56">
    <link rel="icon" type="image/png" href="{{ asset('img/favicon-32.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('img/apple-touch-icon.png') }}">
    <meta name="theme-color" content="#9a9b88">
    <link rel="manifest" href="{{ route('pwa.app-manifest') }}">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="VLV Gestión">

</head>
<body>
@auth
<header class="topbar">
    <a class="brand" href="{{ route('dashboard') }}" title="{{ config('app.name') }} · Inicio"><img src="{{ asset('img/logo-96.png') }}" alt="{{ config('app.name') }}"></a>
    @php
        $menu = [
            ['Inicio', 'home', 'dashboard', ['dashboard']],
            ['Pedidos', 'orders', null, ['orders.*', 'calendar', 'expeditions.*', 'scan.*'], [
                ['Pedidos', 'orders', 'orders.index', ['orders.*']],
                ['Expediciones', 'truck', 'expeditions.index', ['expeditions.*', 'scan.*']],
                ['Calendario', 'calendar', 'calendar', ['calendar']],
            ]],
            ['Artículos', 'articles', null, ['articles.*', 'units.*', 'categories.*', 'availability', 'repairs.*'], [
                ['Artículos', 'articles', 'articles.index', ['articles.*', 'units.*']],
                ['Reparaciones', 'repair', 'repairs.index', ['repairs.*']],
                ['Categorías', 'categories', 'categories.index', ['categories.*']],
                ['Disponibilidad', 'availability', 'availability', ['availability']],
            ]],
            ['Clientes', 'clients', null, ['clients.*', 'venues.*'], [
                ['Clientes', 'clients', 'clients.index', ['clients.*']],
                ['Fincas', 'venues', 'venues.index', ['venues.*']],
            ]],
        ];
        if (auth()->user()->is_superadmin) {
            $menu[] = ['Administración', 'settings', null, ['users.*', 'settings.*', 'client-categories.*', 'stats'], [
                ['Estadísticas', 'stats', 'stats', ['stats']],
                ['Usuarios', 'users', 'users.index', ['users.*']],
                ['Tipos de cliente', 'clients', 'client-categories.index', ['client-categories.*']],
                ['Ajustes', 'settings', 'settings.edit', ['settings.*']],
            ]];
        }
    @endphp
    @php
        if (auth()->user()->isLogistics()) {
            $menu = [['Expediciones', 'truck', 'expeditions.index', ['expeditions.index', 'expeditions.show', 'scan.*']], ['Ayuda', 'help', 'expeditions.help', ['expeditions.help']]];
        }
        $live = fn ($statuses) => auth()->user()->isLogistics() ? 0 : \App\Models\Order::whereIn('status', $statuses)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();
        $toApproveCount = $live([\App\Enums\OrderStatus::Requested]);
        $toSendCount = $live([\App\Enums\OrderStatus::Accepted]);
        $toPayCount = $live([\App\Enums\OrderStatus::ProformaSent]) + (auth()->user()->isLogistics() ? 0 : \App\Models\Order::latePayment()->count());
    @endphp
    <nav id="mainnav">
        @foreach ($menu as $item)
            @php([$label, $icon, $route, $active] = $item)
            @if (empty($item[4]))
                <a class="top @if (request()->routeIs(...$active)) on @endif" href="{{ route($route) }}" title="{{ $label }}">@include('partials.icon', ['i' => $icon])<span>{{ $label }}</span></a>
            @else
                <details class="menu @if (request()->routeIs(...$active)) on @endif">
                    <summary class="top" title="{{ $label }}">@include('partials.icon', ['i' => $icon])<span>{{ $label }}</span>@if ($label === 'Pedidos' && $toApproveCount)<span class="badge green" style="margin-left:4px;padding:0 7px" title="Pedidos pendientes de aprobar">{{ $toApproveCount }}</span>@endif @if ($label === 'Pedidos' && $toSendCount)<span class="badge amber" style="margin-left:4px;padding:0 7px" title="Pedidos aceptados con la proforma sin enviar">{{ $toSendCount }}</span>@endif @if ($label === 'Pedidos' && $toPayCount)<span class="badge red" style="margin-left:4px;padding:0 7px" title="Pedidos pendientes de pago (proforma enviada sin reserva, o reservados fuera de plazo)">{{ $toPayCount }}</span>@endif<svg class="chev" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                    <div class="sub">
                        @foreach ($item[4] as [$subLabel, $subIcon, $subRoute, $subActive])
                            <a href="{{ route($subRoute) }}" @class(['on' => request()->routeIs(...$subActive)])>@include('partials.icon', ['i' => $subIcon]){{ $subLabel }}</a>
                        @endforeach
                    </div>
                </details>
            @endif
        @endforeach
    </nav>
    <div class="who">
        <span class="who-name" onclick="this.parentNode.classList.toggle('open')" title="En la app instalada, pulsa tu nombre para ver «Salir»">{{ auth()->user()->name }}</span>
        <form method="post" action="{{ route('logout') }}">@csrf<button title="Cerrar sesión">@include('partials.icon', ['i' => 'logout'])<span>Salir</span></button></form>
    </div>
</header>
@endauth
<main>
    @hasSection('back')
        {{-- «Atrás»: a la pantalla de la que depende; si venimos justo de ella, vuelve con su filtro y su scroll --}}
        <a class="back-link" href="@yield('back')" onclick="try { const r = document.referrer && new URL(document.referrer); if (r && r.origin === location.origin && r.pathname === new URL(this.href).pathname && history.length > 1) { history.back(); return false; } } catch (e) {}">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>@yield('back_label', 'Atrás')</a>
    @endif
    @if (session('status'))<div class="flash ok">{{ session('status') }}</div>@endif
    @if (session('error'))<div class="flash ko">{{ session('error') }}</div>@endif
    @yield('content')
</main>
<script>
// Código postal → población (campos con data-cp-city="id-del-campo-población")
document.querySelectorAll('input[data-cp-city]').forEach(cp => {
    const city = document.getElementById(cp.dataset.cpCity);
    if (!city) return;
    const list = document.createElement('datalist');
    list.id = city.id + '-places';
    city.setAttribute('list', list.id);
    city.after(list);
    const hint = document.createElement('div');
    hint.className = 'hint';
    cp.parentNode.appendChild(hint);
    let auto = '';
    cp.addEventListener('input', async () => {
        const code = cp.value.replace(/\D/g, '');
        if (code.length !== 5) { hint.textContent = ''; return; }
        try {
            const data = await (await fetch(@json(url('app/postal-codes')) + '/' + code, {headers: {Accept: 'application/json'}})).json();
            if (!data.found) { hint.className = 'err'; hint.textContent = 'CP no encontrado'; return; }
            hint.className = 'hint';
            hint.textContent = data.province || '';
            list.innerHTML = data.places.map(p => '<option value="' + p.replace(/"/g, '&quot;') + '">').join('');
            if (!city.value.trim() || city.value === auto) {
                city.value = auto = data.places.length === 1 ? data.places[0] : (data.municipality || data.places[0]);
            }
        } catch (e) {}
    });
});

// Menú desplegable: se abre al pulsar (y al pasar el ratón en escritorio); solo uno abierto a la vez
(() => {
    const menus = [...document.querySelectorAll('#mainnav details.menu')];
    const closeAll = except => menus.forEach(m => { if (m !== except) m.open = false; });
    menus.forEach(m => {
        m.addEventListener('toggle', () => { if (m.open) closeAll(m); });
        if (matchMedia('(hover: hover) and (min-width: 641px)').matches) {
            let t;
            m.addEventListener('mouseenter', () => { clearTimeout(t); m.open = true; });
            m.addEventListener('mouseleave', () => { t = setTimeout(() => { m.open = false; }, 180); });
        }
    });
    document.addEventListener('click', e => { if (!e.target.closest('#mainnav details.menu')) closeAll(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeAll(); });
})();
</script>
<script>if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js', {scope: '/'}).catch(() => {});</script>
</body>
</html>
