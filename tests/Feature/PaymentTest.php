<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Reserva/fianza del 25 % del material, proforma una semana antes, pago único y pedido mínimo. */
class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Client $client;

    private Article $table;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        $this->travelTo('2026-12-15 10:00');
        $this->user = User::factory()->create(['is_superadmin' => true]);
        $this->client = Client::create(['type' => 'company', 'name' => 'Bodas Sol', 'email' => 'sol@example.com', 'discount_percent' => 10]);
        $cat = Category::create(['name' => 'Mesas', 'code' => 'MES']);
        $this->table = Article::create(['category_id' => $cat->id, 'reference' => 'MES-0001', 'name' => 'Mesa larga',
            'rental_price' => 100, 'replacement_price' => 500, 'active' => true]);
        $this->table->addUnits(30);
    }

    private function store(string $event, int $qty, array $extra = [])
    {
        return $this->actingAs($this->user)->post(route('orders.store'), $extra + [
            'client_id' => $this->client->id, 'event_date' => $event, 'trucks' => 1, 'discount_percent' => 10,
            'lines' => [['article_id' => $this->table->id, 'quantity' => $qty, 'unit_price' => 100]],
        ]);
    }

    private function go(Order $o, string $status)
    {
        return $this->actingAs($this->user)->from(route('orders.show', $o))->post(route('orders.transition', $o), ['status' => $status]);
    }

    public function test_deposit_is_25_percent_of_material_at_list_price(): void
    {
        $this->store('2027-03-10', 12); // miércoles, lejos
        $o = Order::firstOrFail();
        // 12 × 100 = 1.200 de tarifa (la comisión del 10 % no cuenta) → 300
        $this->assertEquals(300, $o->deposit_amount);
        $this->assertEquals(round($o->total() + 300, 2), $o->amountDue());

        // Fianza a mano
        $this->actingAs($this->user)->put(route('orders.update', $o), [
            'client_id' => $this->client->id, 'event_date' => '2027-03-10', 'trucks' => 1, 'deposit_manual' => 1, 'deposit_amount' => 250,
            'lines' => [['article_id' => $this->table->id, 'quantity' => 12, 'unit_price' => 100]],
        ])->assertSessionHasNoErrors();
        $this->assertEquals(250, $o->fresh()->deposit_amount);
    }

    public function test_split_payment_flow_with_reserved_status(): void
    {
        $this->store('2027-03-10', 12);
        $o = Order::firstOrFail();
        $this->go($o, 'accepted');
        $o->update(['status' => OrderStatus::ProformaSent]);

        $this->assertFalse($o->fresh()->singlePayment());
        $this->assertSame('2027-03-03', $o->fresh()->paymentDeadline()->toDateString());
        $this->actingAs($this->user)->get(route('orders.show', $o))
            ->assertSee('Marcar reserva/fianza cobrada')->assertSee('Pagado todo de una vez')->assertSee('03/03/2027');

        $this->go($o, 'reserved')->assertSessionHasNoErrors();
        $o->refresh();
        $this->assertSame(OrderStatus::Reserved, $o->status);
        $this->assertNull($o->expires_at); // ya no caduca
        $this->assertNotNull($o->deposit_paid_at);
        $this->assertTrue($o->status->isBlocking());

        // Cambiar el material no cambia la fianza ya cobrada
        $this->actingAs($this->user)->put(route('orders.update', $o), [
            'client_id' => $this->client->id, 'event_date' => '2027-03-10', 'trucks' => 1,
            'lines' => [['article_id' => $this->table->id, 'quantity' => 20, 'unit_price' => 100]],
        ])->assertSessionHasNoErrors();
        $this->assertEquals(300, $o->fresh()->deposit_amount);

        $this->actingAs($this->user)->get(route('dashboard'))->assertSee('pedido reservado con la proforma pendiente de pago')->assertSee('Hasta el 03/03');

        $this->go($o, 'paid');
        $this->assertSame(OrderStatus::Paid, $o->fresh()->status);
        $this->assertNotNull($o->fresh()->paid_at);
    }

    public function test_overdue_final_payment_warns_but_does_not_cancel(): void
    {
        $this->store('2027-01-20', 12);
        $o = Order::firstOrFail();
        $o->update(['status' => OrderStatus::Reserved, 'deposit_paid_at' => now(), 'expires_at' => null]);
        $this->assertFalse($o->paymentOverdue());

        $this->travelTo('2027-01-14 09:00'); // plazo: 13/01
        $this->assertTrue($o->fresh()->paymentOverdue());
        $this->assertSame(1, Order::latePayment()->count());
        $this->actingAs($this->user)->get(route('dashboard'))->assertSee('fuera de plazo')->assertSee('Venció el 13/01');

        $this->artisan('orders:expiry-alerts')->assertSuccessful();
        $this->assertNotNull($o->fresh()->payment_alerted_at);
        $this->artisan('orders:expire');
        $this->assertSame(OrderStatus::Reserved, $o->fresh()->status);
    }

    public function test_event_within_ten_days_is_single_payment(): void
    {
        $this->store('2026-12-23', 12); // miércoles, a 8 días
        $o = Order::firstOrFail();
        $o->update(['status' => OrderStatus::ProformaSent]);
        $this->assertTrue($o->fresh()->singlePayment());
        $this->actingAs($this->user)->get(route('orders.show', $o))
            ->assertSee('Marcar pagado todo (proforma + fianza)')->assertSee('Solo reserva/fianza cobrada')->assertSee('Pago único al confirmar');
        $this->assertStringContainsString('se paga todo junto', $o->fresh()->paymentPlanText());

        $this->go($o, 'paid')->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Paid, $o->fresh()->status);
        $this->assertNotNull($o->fresh()->deposit_paid_at);
    }

    public function test_proforma_pdf_shows_both_payments(): void
    {
        $this->store('2027-03-10', 12);
        $o = Order::with('lines.article', 'client')->firstOrFail();
        $html = view('pdf.proforma', ['order' => $o, 'company' => array_fill_keys(['name', 'tax_id', 'address', 'phone', 'email', 'iban', 'bank', 'bizum'], null), 'terms' => null])->render();
        $this->assertStringContainsString('reserva/fianza: 300,00 €', $html);
        $this->assertStringContainsString('03/03/2027', $html);
        $this->assertStringContainsString('total de la proforma: '.Money::eur($o->total()), $html);
    }

    public function test_backoffice_only_warns_below_minimum(): void
    {
        $this->store('2027-03-10', 5)->assertSessionHas('error', fn ($m) => str_contains($m, 'pedido mínimo'));
        $this->assertSame(1, Order::count());
        $this->store('2027-03-17', 10)->assertSessionMissing('error');
    }

    public function test_web_blocks_orders_below_minimum(): void
    {
        $this->client->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();
        $this->actingAs($this->client, 'client')->post(route('portal.cart.add', $this->table), ['quantity' => 5]);
        $this->post(route('portal.cart.date'), ['event_date' => '2027-03-10']);
        $this->post(route('portal.checkout'), ['event_date' => '2027-03-10', 'city' => 'Málaga', 'event_start_time' => '19:00', 'event_end_time' => '23:00',
            'event_wedding_none' => 1, 'event_catering_none' => 1, 'event_florist_none' => 1, 'referral_none' => 1])
            ->assertSessionHasErrors(['items' => 'El pedido mínimo es de 1.000,00 € en material (sin IVA). Ahora llevas 500,00 €.']);
        $this->assertSame(0, Order::count());
        $this->get(route('portal.cart'))->assertSee('id="s-min"', false)->assertSee('25 % del material');
    }
}
