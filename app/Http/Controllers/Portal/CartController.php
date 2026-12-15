<?php

namespace App\Http\Controllers\Portal;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Models\Venue;
use App\Notifications\NewWebOrder;
use App\Notifications\OrderReceived;
use App\Services\Availability;
use App\Services\Distance;
use App\Support\Cart;
use App\Support\Money;
use App\Support\Push;
use App\Support\Tracker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CartController extends Controller
{
    public function show()
    {
        $cart = Cart::get();
        $lines = Cart::lines();
        $period = Cart::period();
        $client = auth('client')->user();

        $availability = $period && $lines->isNotEmpty()
            ? Availability::forArticles($lines->pluck('article.id')->all(), ...$period)->map(fn ($a) => max(0, $a['available']))
            : collect();
        foreach (Availability::blockedFor($client?->id, $lines->pluck('article.id')->all()) as $id) {
            $availability[$id] = 0;
        }

        return view('portal.cart', [
            'cart' => $cart,
            'lines' => $lines,
            'period' => $period,
            'availability' => $availability,
            'venues' => Venue::where('active', true)->orderBy('name')->get(),
            'client' => $client,
            'prefill' => self::prefill($client),
            'discount' => $client?->isApproved() ? $client->discountPercent() : 0,
            'settings' => [
                'per_km' => Setting::number('transport_price_per_km'),
                'minimum' => Setting::number('transport_minimum'),
                'vat' => Setting::number('vat_rate'),
                'withholding' => Setting::number('withholding_rate'),
                'deposit_pct' => Setting::number('deposit_percent'),
                'minimum_material' => Setting::number('minimum_material'),
                'final_days' => (int) Setting::number('final_payment_days'),
                'single_days' => (int) Setting::number('single_payment_days'),
            ],
        ]);
    }

    public function add(Request $request, Article $article)
    {
        abort_unless($article->active, 404);
        if (Availability::blockedFor(auth('client')->id(), [$article->id])) {
            return back()->with('error', "{$article->name} no está disponible.");
        }
        $qty = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:10000']])['quantity'];

        // Sin fecha, el tope es el stock total; con fecha, lo libre ese fin de semana.
        // La comprobación completa (piezas compartidas entre líneas) se hace al enviar.
        $period = Cart::period();
        $free = $period
            ? max(0, Availability::forArticles([$article->id], ...$period)[$article->id]['available'])
            : (int) (Availability::capacity([$article->id])[$article->id] ?? 0);
        $inCart = (int) (Cart::get()['items'][$article->id] ?? 0);
        if ($inCart + $qty > $free) {
            $left = max(0, $free - $inCart);
            $msg = $period
                ? ($left ? "solo quedan {$left} libres para la fecha de tu evento." : 'no quedan unidades libres para la fecha de tu evento.')
                : ($left ? "solo tenemos {$left} disponibles." : 'ahora mismo no tenemos unidades disponibles.');

            return back()->with('error', "{$article->name}: {$msg}".($inCart ? " Ya tienes {$inCart} en tu pedido." : ''));
        }

        Cart::add($article->id, $qty);
        Tracker::record('cart_add', ['article_id' => $article->id, 'value' => $qty]);

        return back()->with('status', "Añadido al pedido: {$qty} × {$article->name}.");
    }

    /** Guarda cantidades, fecha y destino del carrito (también se llama antes de solicitar). */
    public function update(Request $request)
    {
        $this->saveForm($request);

        return redirect()->route('portal.cart')->with('status', 'Pedido actualizado.');
    }

    /** Fecha del evento desde la barra «Planifica tu evento». */
    public function date(Request $request)
    {
        $v = $request->validate(['event_date' => ['nullable', 'date', 'after_or_equal:today']], [
            'event_date.after_or_equal' => 'La fecha del evento no puede ser anterior a hoy.',
        ]);
        Cart::put(['event_date' => $v['event_date'] ?? null]);

        return back()->with('status', $v['event_date'] ?? null ? 'Fecha guardada: ya ves las unidades libres para tu evento.' : 'Fecha quitada.');
    }

    public function remove(Article $article)
    {
        Cart::setQuantity($article->id, 0);

        return back()->with('status', 'Artículo quitado del pedido.');
    }

    /** Km y transporte estimados para el destino (JSON). */
    public function transport(Request $request)
    {
        $venue = Venue::where('active', true)->find($request->venue_id);
        try {
            $km = $venue?->distance_km ?? (int) Distance::fromBase($request->address, $request->city, $request->postal_code)['km'];
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        $trucks = 1;

        return response()->json(['km' => $km, 'amount' => Order::calculateTransport($km, $trucks)]);
    }

    public function checkout(Request $request)
    {
        $client = auth('client')->user();
        if (! $client?->isApproved()) {
            return redirect()->route('portal.cart')->with('error', 'Tu cuenta aún no está aprobada. Te avisaremos por email en cuanto lo esté.');
        }

        $this->saveForm($request);
        $cart = Cart::get();
        $lines = Cart::lines();
        $period = Cart::period();

        $errors = [];
        $material = $lines->sum(fn ($l) => $l['quantity'] * $l['article']->rental_price);
        if ($lines->isEmpty()) {
            $errors['items'] = 'Tu pedido está vacío.';
        } elseif (($min = Setting::number('minimum_material')) > 0 && $material < $min) {
            $errors['items'] = 'El pedido mínimo es de '.Money::eur($min).' en material (sin IVA). Ahora llevas '.Money::eur($material).'.';
        }
        if (! $period) {
            $errors['event_date'] = 'Indica la fecha del evento.';
        } elseif ($period[0] < today()->toDateString()) {
            $errors['event_date'] = 'La fecha del evento ya ha pasado.';
        }
        $venue = $cart['venue_id'] ? Venue::where('active', true)->find($cart['venue_id']) : null;
        if (! $venue && ! $cart['postal_code'] && ! $cart['city']) {
            $errors['destination'] = 'Elige una finca o indica la dirección del evento (al menos población o código postal).';
        }
        if (! $cart['event_start_time']) {
            $errors['event_start_time'] = 'Indica la hora de inicio del evento.';
        }
        if (! $cart['event_end_time']) {
            $errors['event_end_time'] = 'Indica la hora de fin del evento.';
        }
        foreach (Order::EVENT_PEOPLE as $field => [, , $missing]) {
            // El referido solo se exige a particulares
            if (blank($cart[$field]) && ($field !== 'referral' || $client->type === 'individual')) {
                $errors[$field] = $missing;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // Km: los de la finca o calculados; si falla, el equipo lo revisará
        $km = $venue?->distance_km;
        if ($km === null) {
            try {
                $km = (int) Distance::fromBase($venue?->address ?? $cart['address'], $venue?->city ?? $cart['city'], $venue?->postal_code ?? $cart['postal_code'])['km'];
            } catch (RuntimeException) {
                $km = null;
            }
        }

        $order = DB::transaction(function () use ($client, $cart, $lines, $period, $venue, $km, $material) {
            $items = $lines->map(fn ($l) => ['article_id' => $l['article']->id, 'quantity' => $l['quantity']]);
            if ($blocked = Availability::blockedFor($client->id, $items->pluck('article_id')->all())) {
                throw ValidationException::withMessages(['items' => $lines->filter(fn ($l) => in_array($l['article']->id, $blocked, true))
                    ->map(fn ($l) => "{$l['article']->name}: no está disponible.")->values()->all()]);
            }
            $short = Availability::shortages($items, ...$period);
            if ($short) {
                // Sin referencias internas para el cliente
                throw ValidationException::withMessages(['items' => array_map(
                    fn ($m) => preg_replace('/^\S+-\d{4} /', '', str_replace(' (contando las piezas de los combinados)', ' (contando las piezas de los conjuntos)', $m)), $short
                )]);
            }

            $order = Order::create([
                'number' => Order::nextNumber(),
                'client_id' => $client->id,
                'status' => OrderStatus::Requested,
                'source' => 'web',
                'event_date' => $cart['event_date'],
                'event_start_time' => $cart['event_start_time'],
                'event_end_time' => $cart['event_end_time'],
                'event_wedding' => $cart['event_wedding'],
                'event_catering' => $cart['event_catering'],
                'event_florist' => $cart['event_florist'],
                'referral' => $cart['referral'],
                'start_date' => $period[0],
                'end_date' => $period[1],
                'venue_id' => $venue?->id,
                'destination_address' => $venue?->address ?? $cart['address'],
                'destination_city' => $venue?->city ?? $cart['city'],
                'destination_postal_code' => $venue?->postal_code ?? $cart['postal_code'],
                'distance_km' => $km,
                'trucks' => 1,
                'transport_amount' => Order::calculateTransport($km, 1),
                'discount_percent' => $client->discountPercent(),
                'deposit_amount' => Order::depositFor($material),
                'vat_rate' => Setting::number('vat_rate'),
                'withholding_rate' => Setting::number('withholding_rate'),
                'expires_at' => now()->addDays((int) Setting::number('prereservation_days')),
                'notes' => $cart['notes'] ? "Nota del cliente:\n".$cart['notes'] : null,
            ]);
            $order->lines()->createMany($lines->map(fn ($l) => [
                'article_id' => $l['article']->id, 'quantity' => $l['quantity'], 'unit_price' => $l['article']->rental_price,
                'custom_texts' => $l['article']->customizable ? OrderLine::normalizeTexts($cart['texts'][$l['article']->id] ?? null, $l['quantity']) : null,
            ])->all());

            return $order;
        });

        Cart::clear();
        Tracker::record('checkout', ['value' => $order->id]);
        rescue(fn () => $client->notify(new OrderReceived($order)), report: true);
        rescue(fn () => Notification::route('mail', Setting::get('notify_email'))->notify(new NewWebOrder($order)), report: true);
        rescue(fn () => Push::toOffice("Pedido nuevo: {$order->number}",
            "{$client->name} · ".Money::eur($order->amountDue()).($order->event_date ? ' · evento '.$order->event_date->format('d/m/Y') : '').' · pendiente de aprobar',
            route('orders.show', $order), 'order-'.$order->id), report: true);

        return redirect()->route('portal.orders.show', $order->number)
            ->with('status', "¡Pedido {$order->number} recibido! El material queda pre-reservado. Te hemos enviado un email con el resumen.");
    }

    private function saveForm(Request $request): void
    {
        $v = $request->validate([
            'quantities' => ['nullable', 'array'],
            'quantities.*' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'event_date' => ['nullable', 'date', 'after_or_equal:today'],
            'venue_id' => ['nullable', Rule::exists('venues', 'id')->where('active', true)],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'regex:/^\d{5}$/'],
            'city' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'event_start_time' => ['nullable', 'date_format:H:i'],
            'event_end_time' => ['nullable', 'date_format:H:i'],
            'texts' => ['nullable', 'array'],
            'texts.*' => ['nullable', 'array'],
            'texts.*.*' => ['nullable', 'string', 'max:300'],
            ...collect(Order::EVENT_PEOPLE)->mapWithKeys(fn ($x, $field) => [
                $field => ['nullable', 'string', 'max:150'], $field.'_none' => ['nullable', 'boolean'],
            ])->all(),
        ], [
            'event_date.after_or_equal' => 'La fecha del evento no puede ser anterior a hoy.',
            'postal_code.regex' => 'El código postal tiene 5 cifras.',
            'event_start_time.date_format' => 'La hora de inicio no es válida.',
            'event_end_time.date_format' => 'La hora de fin no es válida.',
        ]);

        foreach ($v['quantities'] ?? [] as $id => $qty) {
            Cart::setQuantity((int) $id, (int) $qty);
        }
        // Textos de los artículos personalizables (carteles…)
        if (isset($v['texts'])) {
            $texts = Cart::get()['texts'];
            foreach ($v['texts'] as $id => $list) {
                $texts[(int) $id] = array_map(fn ($t) => trim((string) $t) ?: null, array_values((array) $list));
            }
            Cart::put(['texts' => array_filter($texts, fn ($list) => array_filter($list))]);
        }
        Cart::put(collect($v)->only(['event_date', 'venue_id', 'address', 'postal_code', 'city', 'notes', 'event_start_time', 'event_end_time'])->all());
        // Solo si el formulario los trae (añadir artículos o cambiar la fecha no los toca)
        if ($request->has('event_start_time')) {
            Cart::put(collect(Order::EVENT_PEOPLE)->mapWithKeys(fn ($x, $field) => [
                $field => $request->boolean($field.'_none') ? Order::NONE : (trim((string) ($v[$field] ?? '')) ?: null),
            ])->all());
        }
    }

    /**
     * Un profesional del evento suele ser el propio cliente: su campo sale relleno
     * con su nombre (florista → Florista, etc.).
     *
     * @return array<string, string>
     */
    private static function prefill($client): array
    {
        $field = ['wedding' => 'event_wedding', 'catering' => 'event_catering', 'florista' => 'event_florist'][$client?->profession] ?? null;

        return $field && $client->type === 'company' ? [$field => $client->trade_name ?: $client->name] : [];
    }
}
