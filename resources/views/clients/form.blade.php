@extends('layouts.app')
@section('title', $client->exists ? 'Editar cliente' : 'Nuevo cliente')
@section('back', $client->exists ? route('clients.show', $client) : route('clients.index'))
@section('back_label', $client->exists ? 'Cliente' : 'Clientes')
@section('content')
<div class="head"><h1>{{ $client->exists ? 'Editar cliente' : 'Nuevo cliente' }}</h1></div>
<form class="card" method="post" action="{{ $client->exists ? route('clients.update', $client) : route('clients.store') }}" style="max-width:760px">
    @csrf @if ($client->exists) @method('put') @endif
    <div class="field">
        <label>Tipo *</label>
        <div class="actions">
            @foreach (\App\Models\Client::TYPES as $value => $label)
                <label class="check"><input type="radio" name="type" value="{{ $value }}" @checked(old('type', $client->type) === $value)> {{ $label }}</label>
            @endforeach
        </div>
        @error('type')<div class="err">{{ $message }}</div>@enderror
    </div>
    <div class="field" id="profession-field" style="max-width:360px" @if (old('type', $client->type) !== 'company') hidden @endif>
        <label for="f-profession">Actividad profesional</label>
        <select id="f-profession" name="profession">
            <option value="">Sin indicar</option>
            @foreach (\App\Models\Client::PROFESSIONS as $proKey => $proLabel)
                <option value="{{ $proKey }}" @selected(old('profession', $client->profession) === $proKey)>{{ $proLabel }}</option>
            @endforeach
        </select>
        @error('profession')<div class="err">{{ $message }}</div>@enderror
    </div>
    <script>
        document.querySelectorAll('input[name=type]').forEach(r => r.addEventListener('change', () => {
            document.getElementById('profession-field').hidden = document.querySelector('input[name=type]:checked').value !== 'company';
        }));
    </script>
    <div class="grid g2">
        <div class="field">
            <label for="f-client_category_id">Tipo de cliente (descuento / comisión)</label>
            <select id="f-client_category_id" name="client_category_id">
                <option value="">Sin tipo (precio base)</option>
                @foreach ($categories as $cat)
                    <option value="{{ $cat->id }}" @selected(old('client_category_id', $client->client_category_id) == $cat->id)>{{ $cat->name }} · {{ rtrim(rtrim(number_format($cat->discount_percent, 2, ',', ''), '0'), ',') }} %</option>
                @endforeach
            </select>
        </div>
        @include('partials.field', ['name' => 'discount_percent', 'label' => 'Descuento / comisión propio (%)', 'value' => $client->discount_percent !== null ? (float) $client->discount_percent : null,
            'type' => 'number', 'step' => '0.01', 'min' => 0, 'attrs' => 'max=100',
            'hint' => 'Vacío: se aplica el de su tipo. Si lo rellenas, manda este (también puede ser 0).'])
    </div>
    <div class="grid g2">
        @include('partials.field', ['name' => 'name', 'label' => 'Nombre / razón social', 'value' => $client->name, 'required' => true])
        @include('partials.field', ['name' => 'trade_name', 'label' => 'Nombre comercial', 'value' => $client->trade_name, 'hint' => 'Si es distinto de la razón social.'])
        @include('partials.field', ['name' => 'tax_id', 'label' => 'NIF / CIF', 'value' => $client->tax_id])
        @include('partials.field', ['name' => 'contact_name', 'label' => 'Persona de contacto', 'value' => $client->contact_name])
        @include('partials.field', ['name' => 'phone', 'label' => 'Teléfono', 'value' => $client->phone, 'type' => 'text', 'attrs' => 'inputmode=tel'])
        @include('partials.field', ['name' => 'email', 'label' => 'Email', 'value' => $client->email, 'type' => 'email'])
        @include('partials.field', ['name' => 'address', 'label' => 'Dirección', 'value' => $client->address])
        @include('partials.field', ['name' => 'postal_code', 'label' => 'Código postal', 'value' => $client->postal_code, 'attrs' => 'inputmode=numeric maxlength=5 autocomplete=off data-cp-city=f-city'])
        @include('partials.field', ['name' => 'city', 'label' => 'Población', 'value' => $client->city])
        @include('partials.field', ['name' => 'province', 'label' => 'Provincia', 'value' => $client->province])
    </div>
    @include('partials.field', ['name' => 'notes', 'label' => 'Notas', 'value' => $client->notes, 'type' => 'textarea'])
    <div class="actions">
        <button class="btn">Guardar</button>
        <a class="btn sec" href="{{ $client->exists ? route('clients.show', $client) : route('clients.index') }}">Cancelar</a>
    </div>
</form>
@if ($client->exists)
    <form method="post" action="{{ route('clients.destroy', $client) }}" onsubmit="return confirm('¿Eliminar este cliente?')">
        @csrf @method('delete')<button class="btn danger sm">Eliminar cliente</button>
    </form>
@endif
@endsection
