<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\UnitStatus;
use App\Models\Article;
use App\Models\Client;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Models\Venue;
use App\Notifications\ProformaSent;
use App\Services\Availability;
use App\Services\Distance;
use App\Support\Expedition;
use App\Support\Money;
use App\Support\Proforma;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        session(['orders.list' => $request->fullUrl()]); // para volver a la misma página y filtros
        Order::expireOverdue();

        $orders = Order::query()
            ->with(['client', 'lines', 'venue'])
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->when($request->q, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('number', 'like', "%{$term}%")
                ->orWhereHas('client', fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('trade_name', 'like', "%{$term}%"))))
            ->when(! $request->status && ! $request->boolean('all'), fn ($q) => $q->whereIn('status', OrderStatus::blocking()))
            ->orderBy('start_date')
            ->paginate(25)
            ->withQueryString();

        return view('orders.index', compact('orders'));
    }

    public function create(Request $request)
    {
        $order = new Order([
            'client_id' => $request->client,
            'start_date' => $request->start,
            'end_date' => $request->end,
            'trucks' => 1,
            'discount_percent' => 0,
            'deposit_amount' => 0,
        ]);
        if ($client = Client::with('category')->find($request->client)) {
            $order->discount_percent = $client->discountPercent();
        }
        if ($venue = Venue::find($request->venue)) {
            $order->fill([
                'venue_id' => $venue->id, 'destination_address' => $venue->address, 'destination_city' => $venue->city,
                'destination_postal_code' => $venue->postal_code, 'distance_km' => $venue->distance_km,
            ]);
        }

        return view('orders.form', $this->formData($order));
    }

    public function store(Request $request)
    {
        [$data, $lines] = $this->validated($request);

        $order = DB::transaction(function () use ($data, $lines) {
            $this->assertAvailable($lines, $data['start_date'], $data['end_date'], null, (int) $data['client_id']);

            $order = Order::create($data + [
                'number' => Order::nextNumber(),
                'status' => OrderStatus::Requested,
                'vat_rate' => Setting::number('vat_rate'),
                'withholding_rate' => $data['end_client_pays'] ? 0 : Client::findOrFail($data['client_id'])->withholdingRate(),
                'expires_at' => now()->addDays((int) Setting::number('prereservation_days')),
                'created_by' => auth()->id(),
            ]);
            $order->lines()->createMany($lines);

            return $order;
        });

        return redirect()->route('orders.show', $order)
            ->with('status', "Pedido {$order->number} creado. El material queda pre-reservado hasta el {$order->expires_at->format('d/m/Y H:i')}.")
            ->with('error', $this->minimumWarning($order));
    }

    public function show(Order $order)
    {
        if ($order->isOverdue()) {
            Order::expireOverdue();
            $order->refresh();
        }
        $order->load(['client', 'lines.article.mainPhoto', 'lines.article.officePhoto', 'creator', 'payer', 'venue', 'units.unit.article', 'extensions.user']);

        $availability = Availability::forArticles(
            $order->lines->pluck('article_id')->all(), $order->start_date, $order->end_date, $order->id
        );

        return view('orders.show', compact('order', 'availability'));
    }

    public function edit(Order $order)
    {
        abort_unless($order->status->isEditable(), 403, 'Este pedido ya no se puede modificar.');

        return view('orders.form', $this->formData($order->load('lines')));
    }

    public function update(Request $request, Order $order)
    {
        abort_unless($order->status->isEditable(), 403, 'Este pedido ya no se puede modificar.');
        [$data, $lines] = $this->validated($request);
        // Retención según el tipo de cliente; si sigue siendo empresa, se mantiene el % con el que se creó
        $client = Client::findOrFail($data['client_id']);
        $data['withholding_rate'] = match (true) {
            $data['end_client_pays'] => 0,
            $client->type === 'company' && $order->withholding_rate > 0 => $order->withholding_rate,
            default => $client->withholdingRate(),
        };
        if ($order->deposit_paid_at && ! $data['deposit_manual']) {
            unset($data['deposit_amount']); // ya cobrada: no cambia aunque cambie el material
        }

        DB::transaction(function () use ($order, $data, $lines) {
            $this->assertAvailable($lines, $data['start_date'], $data['end_date'], $order->id, (int) $data['client_id']);
            $order->update($data);
            $order->lines()->delete();
            $order->lines()->createMany($lines);
        });

        return redirect()->route('orders.show', $order)->with('status', 'Pedido actualizado.')
            ->with('error', $this->minimumWarning($order->refresh()));
    }

    /** Avanza al siguiente estado, cancela o reactiva. */
    public function transition(Request $request, Order $order)
    {
        $target = OrderStatus::from($request->validate(['status' => ['required', Rule::enum(OrderStatus::class)]])['status']);
        $current = $order->status;

        $allowed = match (true) {
            $target === OrderStatus::Cancelled => $current->canCancel(),
            $target === OrderStatus::Requested => $current === OrderStatus::Expired,
            // Pago único: proforma y fianza a la vez, sin pasar por «Reservado»
            $target === OrderStatus::Paid && $current === OrderStatus::ProformaSent => true,
            default => ($current->next()[0] ?? null) === $target,
        };
        if (! $allowed || ($current->isExpirable() && $order->isOverdue() && $target !== OrderStatus::Cancelled)) {
            return back()->with('error', 'Ese cambio de estado no es posible ahora. Si la pre-reserva ha caducado, reactívala primero.');
        }

        DB::transaction(function () use ($order, $target) {
            $changes = ['status' => $target];

            if ($target === OrderStatus::Requested) { // reactivar una pre-reserva caducada
                $order->load('lines');
                $this->assertAvailable(
                    $order->lines->map->only('article_id', 'quantity')->all(),
                    $order->start_date, $order->end_date, $order->id, $order->client_id
                );
                $changes['expires_at'] = now()->addDays((int) Setting::number('prereservation_days'));
                $changes['expiry_alerted_at'] = null;
            }
            if ($target === OrderStatus::Cancelled) { // las unidades ya escaneadas para salir vuelven a estar disponibles
                foreach ($order->units()->where(fn ($q) => $q->whereNull('return_status')->orWhere('return_status', 'sold'))->with('unit')->get() as $row) {
                    $row->unit->update(['status' => UnitStatus::Available]);
                    $row->delete();
                }
            }
            if ($target === OrderStatus::Reserved) {
                $changes['expires_at'] = null; // reserva/fianza cobrada: ya no caduca
                $changes['deposit_paid_at'] = now();
            }
            if ($target === OrderStatus::Paid) {
                $changes['expires_at'] = null; // pagado: ya no caduca
                $changes['paid_at'] = now();
                $changes['paid_by'] = auth()->id();
                $changes['deposit_paid_at'] = $order->deposit_paid_at ?? now();
            }
            $order->update($changes);
        });

        return back()->with('status', "Pedido {$order->number}: {$target->label()}.");
    }

    /** PDF de la proforma (se abre en el navegador). */
    public function proforma(Order $order)
    {
        return Proforma::pdf($order)->stream(Proforma::filename($order));
    }

    /** Envía la proforma por email al cliente y deja el pedido en «Proforma enviada». */
    public function sendProforma(Request $request, Order $order)
    {
        abort_unless($order->status->canSendProforma(), 403,
            'La proforma se envía una vez aprobado el pedido.');
        if ($order->isOverdue()) {
            return back()->with('error', 'La pre-reserva ha caducado: reactívala o amplía el plazo antes de enviar la proforma.');
        }
        $data = $request->validate([
            'email' => ['required', 'email'],
            'note' => ['nullable', 'string', 'max:2000'],
            'assembly_amount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ]);
        // El montaje se fija al enviar la proforma; ya pagado, no se cambia
        if ($request->filled('assembly_amount') && $order->status !== OrderStatus::Paid) {
            $order->update(['assembly_amount' => $data['assembly_amount']]);
        }

        try {
            Notification::route('mail', $data['email'])->notify(new ProformaSent($order, $data['note'] ?? null));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se ha podido enviar el email: '.$e->getMessage());
        }

        $changes = ['proforma_sent_at' => now(), 'proforma_sent_to' => $data['email']];
        if ($order->status === OrderStatus::Accepted) {
            $changes['status'] = OrderStatus::ProformaSent;
        }
        $order->update($changes);

        return back()->with('status', "Proforma enviada a {$data['email']}.");
    }

    /** Comisión del profesional cuando paga el cliente final: marcarla liquidada (y cómo) o deshacerlo. */
    public function commission(Request $request, Order $order)
    {
        abort_unless($order->end_client_pays && $order->discount_percent > 0, 404);
        if ($request->boolean('undo')) {
            $order->update(['commission_settled_at' => null, 'commission_method' => null]);

            return back()->with('status', 'Comisión marcada como pendiente.');
        }
        $method = $request->validate(['method' => ['required', Rule::in(array_keys(Order::COMMISSION_METHODS))]])['method'];
        $order->update(['commission_settled_at' => now(), 'commission_method' => $method]);

        return back()->with('status', 'Comisión liquidada ('.mb_strtolower(Order::COMMISSION_METHODS[$method]).').');
    }

    /** Datos de logística (horas, contacto en el lugar, notas). Se pueden cambiar hasta cerrar el pedido. */
    public function logistics(Request $request, Order $order)
    {
        abort_if(in_array($order->status, [OrderStatus::Closed, OrderStatus::Cancelled], true), 403);
        $order->update($request->validate([
            'delivery_time' => ['nullable', 'string', 'max:40'],
            'pickup_time' => ['nullable', 'string', 'max:40'],
            'site_contact_name' => ['nullable', 'string', 'max:255'],
            'site_contact_phone' => ['nullable', 'string', 'max:40'],
            'logistics_notes' => ['nullable', 'string', 'max:5000'],
        ]));

        return back()->with('status', 'Datos de logística guardados.');
    }

    /** Hoja de expedición en PDF (sin precios), una vez pagado el pedido. */
    public function expedition(Order $order)
    {
        abort_unless(in_array($order->status, [OrderStatus::Paid, OrderStatus::Delivered, OrderStatus::Returned, OrderStatus::Closed], true), 403,
            'La hoja de expedición está disponible cuando el pedido está pagado.');

        return Expedition::pdf($order)->stream(Expedition::filename($order));
    }

    /** Amplía el plazo de la pre-reserva. */
    public function extend(Request $request, Order $order)
    {
        abort_unless($order->status->isExpirable(), 403);
        $days = (int) $request->validate(['days' => ['required', 'integer', 'min:1', 'max:60']])['days'];
        $base = $order->expires_at && $order->expires_at->isFuture() ? $order->expires_at : now();
        $previous = $order->expires_at;
        DB::transaction(function () use ($order, $base, $days, $previous) {
            // Vencida (aunque aún no marcada como caducada): sus unidades ya no estaban
            // reservadas y otro pedido puede haberlas cogido.
            if ($order->isOverdue()) {
                $order->load('lines');
                try {
                    $this->assertAvailable(
                        $order->lines->map->only('article_id', 'quantity')->all(),
                        $order->start_date, $order->end_date, $order->id, $order->client_id
                    );
                } catch (ValidationException $e) {
                    throw new HttpResponseException(back()->with('error', 'No se puede ampliar: '.implode(' ', $e->validator->errors()->all())));
                }
            }
            $order->update(['expires_at' => $base->copy()->addDays($days), 'expiry_alerted_at' => null]);
            $order->extensions()->create([
                'days' => $days, 'previous_expires_at' => $previous, 'new_expires_at' => $order->expires_at, 'user_id' => auth()->id(),
            ]);
        });

        return back()->with('status', "Pre-reserva ampliada {$days} ".($days > 1 ? 'días' : 'día')." hasta el {$order->expires_at->format('d/m/Y H:i')}.");
    }

    /** Km por carretera desde la base (JSON para el botón del formulario). */
    public function distance(Request $request)
    {
        $address = trim((string) $request->input('address'));
        $city = trim((string) $request->input('city'));
        $postalCode = trim((string) $request->input('postal_code'));

        try {
            if (! Distance::configured()) {
                throw new \RuntimeException('Falta la clave de OpenRouteService en el servidor.');
            }
            if ($address === '' && $city === '' && $postalCode === '') {
                throw new \RuntimeException('Escribe primero la dirección o la población del destino.');
            }

            return response()->json(Distance::fromBase($address, $city, $postalCode));
        } catch (ConnectionException) {
            return response()->json(['error' => 'El servicio de mapas no responde ahora mismo. Introduce los km a mano.'], 422);
        } catch (QueryException $e) {
            report($e);

            return response()->json(['error' => 'Error interno al calcular la distancia.'], 500);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    private function formData(Order $order): array
    {
        $articles = Article::query()
            ->where('active', true)
            ->orWhereIn('id', $order->lines->pluck('article_id'))
            ->with('category')
            ->orderBy('reference')
            ->get();

        return [
            'order' => $order,
            'clients' => Client::with('category')->orderBy('name')->get(['id', 'name', 'trade_name', 'client_category_id', 'discount_percent']),
            'venues' => Venue::where('active', true)->orWhere('id', $order->venue_id)->orderBy('name')->get(),
            'articles' => $articles,
            'mapsEnabled' => Distance::configured(),
            'settings' => [
                'per_km' => Setting::number('transport_price_per_km'),
                'minimum' => Setting::number('transport_minimum'),
                'deposit_pct' => Setting::number('deposit_percent'),
                'minimum_material' => Setting::number('minimum_material'),
            ],
        ];
    }

    /** @return array{0: array, 1: array<int, array{article_id:int, quantity:int, unit_price:float}>} */
    private function validated(Request $request): array
    {
        $v = $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'event_date' => ['nullable', 'date', 'required_without_all:start_date,end_date'],
            'start_date' => ['nullable', 'date', 'required_without:event_date'],
            'end_date' => ['nullable', 'date', 'required_without:event_date', 'after_or_equal:start_date'],
            'venue_id' => ['nullable', Rule::exists('venues', 'id')],
            'destination_address' => ['nullable', 'string', 'max:255'],
            'destination_city' => ['nullable', 'string', 'max:255'],
            'destination_postal_code' => ['nullable', 'regex:/^\d{5}$/'],
            'distance_km' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'trucks' => ['required', 'integer', 'min:1', 'max:20'],
            'transport_amount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'assembly_amount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'end_client_name' => ['nullable', 'required_if_accepted:end_client_pays', 'string', 'max:150'],
            'end_client_email' => ['nullable', 'email', 'max:255'],
            'end_client_tax_id' => ['nullable', 'string', 'max:20'],
            'end_client_address' => ['nullable', 'string', 'max:255'],
            'event_start_time' => ['nullable', 'date_format:H:i'],
            'event_end_time' => ['nullable', 'date_format:H:i'],
            ...array_fill_keys(array_keys(Order::EVENT_PEOPLE), ['nullable', 'string', 'max:150']),
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.article_id' => ['nullable', Rule::exists('articles', 'id')],
            'lines.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'lines.*.custom_texts' => ['nullable', 'array'],
            'lines.*.custom_texts.*' => ['nullable', 'string', 'max:300'],
        ], [
            'lines.required' => 'Añade al menos un artículo.',
            'end_date.after_or_equal' => 'La recogida no puede ser anterior a la entrega.',
            'event_date.required_without_all' => 'Indica la fecha del evento o las fechas de entrega y recogida.',
            'start_date.required_without' => 'Indica la fecha de entrega (o la del evento).',
            'end_date.required_without' => 'Indica la fecha de recogida (o la del evento).',
            'destination_postal_code.regex' => 'El código postal tiene 5 cifras.',
            'event_start_time.date_format' => 'La hora de inicio no es válida.',
            'event_end_time.date_format' => 'La hora de fin no es válida.',
            'end_client_name.required_if_accepted' => 'Escribe el nombre del cliente final que paga.',
        ]);

        // Agrupar líneas por artículo e ignorar filas vacías
        $prices = Article::whereIn('id', collect($v['lines'])->pluck('article_id')->filter())->pluck('rental_price', 'id');
        $lines = collect($v['lines'])
            ->filter(fn ($l) => ! empty($l['article_id']) && ! empty($l['quantity']))
            ->groupBy('article_id')
            ->map(fn ($group, $articleId) => [
                'article_id' => (int) $articleId,
                'quantity' => (int) $group->sum('quantity'),
                'unit_price' => (float) ($group->first()['unit_price'] ?? $prices[$articleId] ?? 0),
                'custom_texts' => OrderLine::normalizeTexts($group->flatMap(fn ($l) => (array) ($l['custom_texts'] ?? []))->all(), (int) $group->sum('quantity')),
            ])
            ->values()
            ->all();

        if (! $lines) {
            throw ValidationException::withMessages(['lines' => 'Añade al menos un artículo con cantidad.']);
        }

        // Evento en fin de semana: reserva mínima de viernes a domingo
        [$start, $end] = Order::weekendBlock($v['event_date'] ?? null, $v['start_date'] ?? null, $v['end_date'] ?? null);
        if (! empty($v['event_date']) && ($v['event_date'] < $start || $v['event_date'] > $end)) {
            throw ValidationException::withMessages(['event_date' => 'La fecha del evento tiene que estar entre la entrega y la recogida.']);
        }

        $manual = $request->boolean('transport_manual');
        $data = [
            'client_id' => $v['client_id'],
            'event_date' => $v['event_date'] ?? null,
            'start_date' => $start,
            'end_date' => $end,
            'venue_id' => $v['venue_id'] ?? null,
            'destination_address' => $v['destination_address'] ?? null,
            'destination_city' => $v['destination_city'] ?? null,
            'destination_postal_code' => $v['destination_postal_code'] ?? null,
            'distance_km' => $v['distance_km'] ?? null,
            'trucks' => $v['trucks'],
            'transport_manual' => $manual,
            'transport_amount' => $manual
                ? (float) ($v['transport_amount'] ?? 0)
                : Order::calculateTransport(isset($v['distance_km']) ? (float) $v['distance_km'] : null, (int) $v['trucks']),
            'discount_percent' => $v['discount_percent'] ?? 0,
            'deposit_manual' => $request->boolean('deposit_manual'),
            'deposit_amount' => $request->boolean('deposit_manual')
                ? (float) ($v['deposit_amount'] ?? 0)
                : Order::depositFor(collect($lines)->sum(fn ($l) => $l['quantity'] * $l['unit_price'])),
            'assembly_amount' => $v['assembly_amount'] ?? 0,
            'notes' => $v['notes'] ?? null,
            'end_client_pays' => $request->boolean('end_client_pays'),
            'end_client_name' => $v['end_client_name'] ?? null,
            'end_client_email' => $v['end_client_email'] ?? null,
            'end_client_tax_id' => $v['end_client_tax_id'] ?? null,
            'end_client_address' => $v['end_client_address'] ?? null,
            'event_start_time' => $v['event_start_time'] ?? null,
            'event_end_time' => $v['event_end_time'] ?? null,
        ];
        foreach (array_keys(Order::EVENT_PEOPLE) as $field) {
            $data[$field] = $v[$field] ?? null;
        }

        return [$data, $lines];
    }

    /** Aviso (no bloquea) si el material no llega al pedido mínimo. */
    private function minimumWarning(Order $order): ?string
    {
        $min = Setting::number('minimum_material');
        $sub = $order->load('lines')->subtotal();

        return $min > 0 && $sub < $min
            ? 'Ojo: el material suma '.Money::eur($sub).', por debajo del pedido mínimo de '.Money::eur($min).' (se guarda igualmente).'
            : null;
    }

    private function assertAvailable(array $lines, $from, $to, ?int $exceptOrderId, int $clientId): void
    {
        $errors = array_merge(
            Availability::exclusiveErrors($lines, $clientId),
            Availability::shortages($lines, $from, $to, $exceptOrderId),
        );
        if ($errors) {
            throw ValidationException::withMessages(['lines' => $errors]);
        }
    }
}
