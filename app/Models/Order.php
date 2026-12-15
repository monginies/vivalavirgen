<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'number', 'client_id', 'end_client_pays', 'end_client_name', 'end_client_email', 'end_client_tax_id', 'end_client_address',
        'commission_settled_at', 'commission_method', 'status', 'source', 'event_date', 'event_start_time', 'event_end_time',
        'event_wedding', 'event_catering', 'event_florist', 'referral', 'venue_id', 'start_date', 'end_date', 'delivery_time', 'pickup_time',
        'destination_address', 'destination_city', 'destination_postal_code', 'distance_km', 'trucks',
        'transport_manual', 'transport_amount', 'assembly_amount', 'discount_percent', 'deposit_amount', 'deposit_manual', 'site_contact_name', 'site_contact_phone', 'logistics_notes',
        'vat_rate', 'withholding_rate', 'expires_at', 'expiry_alerted_at', 'proforma_sent_at', 'proforma_sent_to', 'settlement_vat', 'settlement_sent_at', 'settlement_sent_to', 'paid_at', 'paid_by', 'deposit_paid_at', 'payment_alerted_at', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'event_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'expires_at' => 'datetime',
            'expiry_alerted_at' => 'datetime',
            'proforma_sent_at' => 'datetime',
            'settlement_sent_at' => 'datetime',
            'settlement_vat' => 'boolean',
            'paid_at' => 'datetime',
            'deposit_paid_at' => 'datetime',
            'payment_alerted_at' => 'datetime',
            'deposit_manual' => 'boolean',
            'end_client_pays' => 'boolean',
            'commission_settled_at' => 'datetime',
            'distance_km' => 'integer',
            'transport_manual' => 'boolean',
            'transport_amount' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'assembly_amount' => 'decimal:2',
            'deposit_amount' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'withholding_rate' => 'decimal:2',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    /** Unidades físicas que han salido con este pedido (escaneo de QR). */
    public function units(): HasMany
    {
        return $this->hasMany(OrderUnit::class)->orderBy('out_at');
    }

    /** Ampliaciones de la pre-reserva, de la más reciente a la más antigua. */
    public function extensions(): HasMany
    {
        return $this->hasMany(OrderExtension::class)->latest('id');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Pedidos que retienen material ahora mismo (las pre-reservas vencidas no cuentan aunque aún no se hayan marcado). */
    public function scopeBlocking(Builder $query): Builder
    {
        return $query
            ->whereIn('status', OrderStatus::blocking())
            ->where(fn ($q) => $q
                ->whereNotIn('status', OrderStatus::expirable())
                ->orWhereNull('expires_at')
                ->orWhere('expires_at', '>', now()));
    }

    public function isOverdue(): bool
    {
        return $this->status->isExpirable() && $this->expires_at && $this->expires_at->isPast();
    }

    /** Marca como caducadas las pre-reservas vencidas. Devuelve cuántas. */
    public static function expireOverdue(): int
    {
        return static::query()
            ->whereIn('status', OrderStatus::expirable())
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => OrderStatus::Expired, 'updated_at' => now()]);
    }

    public static function nextNumber(): string
    {
        $prefix = 'PED-'.now()->year.'-';
        $last = static::where('number', 'like', $prefix.'%')->max('number');
        $n = $last ? (int) substr($last, strlen($prefix)) : 0;

        return $prefix.str_pad($n + 1, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Si el evento cae en fin de semana (viernes, sábado o domingo), el material
     * queda reservado como mínimo de viernes a domingo. Las fechas que ya cubran
     * más días se respetan.
     *
     * @return array{0: string, 1: string} [entrega, recogida] en Y-m-d
     */
    public static function weekendBlock(?string $event, ?string $start, ?string $end): array
    {
        if ($event) {
            $e = CarbonImmutable::parse($event);
            if (in_array($e->dayOfWeek, [CarbonImmutable::FRIDAY, CarbonImmutable::SATURDAY, CarbonImmutable::SUNDAY], true)) {
                $friday = $e->dayOfWeek === CarbonImmutable::FRIDAY ? $e : $e->previous(CarbonImmutable::FRIDAY);
                $sunday = $friday->addDays(2);
                $start = $start ? min(CarbonImmutable::parse($start), $friday) : $friday;
                $end = $end ? max(CarbonImmutable::parse($end), $sunday) : $sunday;
            }
            $start ??= $e;
            $end ??= $e;
        }

        return [
            $start ? CarbonImmutable::parse($start)->toDateString() : null,
            $end ? CarbonImmutable::parse($end)->toDateString() : null,
        ];
    }

    /** Transporte: 2 trayectos × km × €/km × camiones, con mínimo. Sin km, 0. */
    public static function calculateTransport(?float $km, int $trucks): float
    {
        if (! $km) {
            return 0;
        }
        $amount = 2 * $km * Setting::number('transport_price_per_km') * max(1, $trucks);

        return round(max($amount, Setting::number('transport_minimum')), 2);
    }

    // --- Importes (sin IVA salvo el total) ---

    public function subtotal(): float
    {
        return round($this->lines->sum(fn ($l) => $l->quantity * $l->unit_price), 2);
    }

    /** Descuento aplicado al pedido. Si paga el cliente final, va a tarifa: la comisión se liquida aparte. */
    public function discountAmount(): float
    {
        return $this->end_client_pays ? 0.0 : $this->commissionAmount();
    }

    /** Descuento / comisión del cliente sobre el material, se aplique o no al pedido. */
    public function commissionAmount(): float
    {
        return round($this->subtotal() * $this->discount_percent / 100, 2);
    }

    public const COMMISSION_METHODS = ['invoice' => 'Nos hace factura', 'deducted' => 'Descontada de un pago'];

    /** Datos del cliente final para la proforma y la factura, si paga él. */
    public function endClient(): ?array
    {
        return $this->end_client_pays && filled($this->end_client_name) ? [
            'name' => $this->end_client_name, 'email' => $this->end_client_email,
            'tax_id' => $this->end_client_tax_id, 'address' => $this->end_client_address,
        ] : null;
    }

    /** Pagados por el cliente final con la comisión del profesional sin liquidar. */
    public function scopeCommissionPending(Builder $query): Builder
    {
        return $query->where('end_client_pays', true)->where('discount_percent', '>', 0)->whereNull('commission_settled_at')
            ->whereIn('status', [OrderStatus::Paid, OrderStatus::Delivered, OrderStatus::Returned, OrderStatus::Closed]);
    }

    /** Material con descuento + transporte + montaje (el descuento solo se aplica al material). */
    /** «Tu comisión» para profesionales (wedding, catering…); «Tu descuento» para el resto. */
    public function discountLabel(): string
    {
        return $this->client?->professionLabel() ? 'Tu comisión' : 'Tu descuento';
    }

    public function taxableBase(): float
    {
        return round($this->subtotal() - $this->discountAmount() + $this->transport_amount + $this->assembly_amount, 2);
    }

    public function vatAmount(): float
    {
        return round($this->taxableBase() * $this->vat_rate / 100, 2);
    }

    /** Retención (IRPF) sobre la base imponible; la fianza no lleva retención. */
    public function withholdingAmount(): float
    {
        if ($this->end_client_pays) {
            return 0.0; // el cliente final es particular: sin retención
        }

        return round($this->taxableBase() * $this->withholding_rate / 100, 2);
    }

    /** Total de la proforma: base + IVA − retención (sin fianza). */
    public function total(): float
    {
        return round($this->taxableBase() + $this->vatAmount() - $this->withholdingAmount(), 2);
    }

    /** Lo que paga el cliente: total con IVA más la fianza. */
    public function amountDue(): float
    {
        return round($this->total() + $this->deposit_amount, 2);
    }

    // --- Reserva/fianza y plazos de pago ---

    /** Reserva/fianza: % del material a precio de tarifa (antes de la comisión), sin IVA. */
    public static function depositFor(float $materialAtList): float
    {
        return round($materialAtList * Setting::number('deposit_percent') / 100, 2);
    }

    /** Día del evento (o de entrega si no hay fecha de evento). */
    public function eventDay(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->event_date ?? $this->start_date)->startOfDay();
    }

    /** Último día para pagar la proforma entera (una semana antes del evento). */
    public function paymentDeadline(): CarbonImmutable
    {
        return $this->eventDay()->subDays((int) Setting::number('final_payment_days'));
    }

    /**
     * Pago único (proforma + fianza a la vez) cuando el evento está muy cerca.
     * Si la fianza ya se cobró por separado, el pago ya va en dos partes.
     */
    public function singlePayment(): bool
    {
        if ($this->deposit_paid_at) {
            return false;
        }

        return today()->diffInDays($this->eventDay(), false) < Setting::number('single_payment_days');
    }

    /** Fianza cobrada y proforma sin pagar con el plazo ya pasado. */
    public function paymentOverdue(): bool
    {
        return $this->status === OrderStatus::Reserved && today()->greaterThan($this->paymentDeadline());
    }

    /** Pedidos con la fianza cobrada y la proforma vencida. */
    public function scopeLatePayment(Builder $query): Builder
    {
        return $query->where('status', OrderStatus::Reserved)
            ->whereRaw('COALESCE(event_date, start_date) < ?', [today()->addDays((int) Setting::number('final_payment_days'))->toDateString()]);
    }

    /** Texto del plan de pago para los emails (markdown). */
    public function paymentPlanText(): string
    {
        $eur = fn ($v) => Money::eur($v);
        if ($this->deposit_amount <= 0) {
            return 'Total a pagar: **'.$eur($this->total()).'** (IVA incluido).';
        }
        if ($this->singlePayment()) {
            return 'Como el evento es en menos de '.(int) Setting::number('single_payment_days').' días, se paga todo junto al confirmar: proforma '.$eur($this->total())
                .' + reserva/fianza '.$eur($this->deposit_amount).' = **'.$eur($this->amountDue()).'**. La reserva/fianza se devuelve después del evento, una vez revisado el material.';
        }

        return 'Para confirmar el pedido: **reserva/fianza de '.$eur($this->deposit_amount).'** (sin IVA; se devuelve después del evento, una vez revisado el material). '
            .'Después, **antes del '.$this->paymentDeadline()->format('d/m/Y').'**, el total de la proforma: **'.$eur($this->total()).'** (IVA incluido).';
    }

    /** Valor guardado cuando el cliente marca que no hay wedding planner, catering, florista o referido. */
    public const NONE = 'No hay';

    /**
     * Personas del evento que pide la web antes de enviar el pedido:
     * columna => [etiqueta, casilla «no hay», aviso si falta].
     */
    public const EVENT_PEOPLE = [
        'event_wedding' => ['Wedding planner', 'No hay wedding planner', 'Escribe el nombre del wedding planner o marca «No hay wedding planner».'],
        'event_catering' => ['Catering', 'Sin catering', 'Escribe el nombre del catering o marca «Sin catering».'],
        'event_florist' => ['Florista', 'Sin florista', 'Escribe el nombre del florista o marca «Sin florista».'],
        'referral' => ['Referido', 'Nadie me ha recomendado', 'Dinos quién te ha recomendado o marca «Nadie me ha recomendado».'],
    ];

    /** «18:00 – 02:00», o la que haya; null si no hay ninguna. */
    public function eventHours(): ?string
    {
        return collect([$this->event_start_time, $this->event_end_time])->filter()->join(' – ') ?: null;
    }

    /** Wedding planner, catering y florista que sí hay, para logística: «Catering: X · Florista: Y». */
    public function eventPeople(): string
    {
        return collect(['event_wedding' => 'Wedding', 'event_catering' => 'Catering', 'event_florist' => 'Florista'])
            ->filter(fn ($label, $field) => filled($this->{$field}) && $this->{$field} !== self::NONE)
            ->map(fn ($label, $field) => "{$label}: {$this->{$field}}")
            ->join(' · ');
    }

    public function destination(): string
    {
        return collect([$this->venue?->name, $this->destination_address, trim($this->destination_postal_code.' '.$this->destination_city)])
            ->filter()->unique()->join(', ');
    }
}
