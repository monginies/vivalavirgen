<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Support\Proforma;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pedido de un profesional que paga su cliente final: a tarifa, sin retención y comisión aparte. */
class EndClientBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Client $pro;

    private Article $table;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        $this->travelTo('2026-12-15 10:00');
        $this->user = User::factory()->create(['is_superadmin' => true]);
        $this->pro = Client::create(['type' => 'company', 'profession' => 'wedding', 'name' => 'Bodas Sol', 'email' => 'sol@example.com', 'discount_percent' => 10]);
        $cat = Category::create(['name' => 'Mesas', 'code' => 'MES']);
        $this->table = Article::create(['category_id' => $cat->id, 'reference' => 'MES-0001', 'name' => 'Mesa larga',
            'rental_price' => 100, 'replacement_price' => 500, 'active' => true]);
        $this->table->addUnits(30);
    }

    private function save(string $method, string $url, array $extra = [])
    {
        return $this->actingAs($this->user)->{$method}($url, $extra + [
            'client_id' => $this->pro->id, 'event_date' => '2027-03-10', 'trucks' => 1, 'discount_percent' => 10,
            'transport_manual' => 1, 'transport_amount' => 100,
            'lines' => [['article_id' => $this->table->id, 'quantity' => 12, 'unit_price' => 100]],
        ]);
    }

    public function test_professional_pays_by_default_with_commission_and_withholding(): void
    {
        $this->save('post', route('orders.store'))->assertSessionHasNoErrors();
        $o = Order::firstOrFail();
        $this->assertFalse($o->end_client_pays);
        $this->assertEquals(120, $o->discountAmount());
        $this->assertEquals(7, $o->withholding_rate);
        // 1.080 + 100 = 1.180 base, +21 % −7 %
        $this->assertEquals(1345.20, $o->total());
    }

    public function test_end_client_pays_at_list_price_without_withholding(): void
    {
        $this->save('post', route('orders.store'), ['end_client_pays' => 1])->assertSessionHasErrors('end_client_name');

        $this->save('post', route('orders.store'), ['end_client_pays' => 1, 'end_client_name' => 'Lucía y Juan', 'end_client_tax_id' => '12345678Z',
            'end_client_email' => 'lucia@example.com'])->assertSessionHasNoErrors();
        $o = Order::firstOrFail();
        $this->assertTrue($o->end_client_pays);
        $this->assertEquals(0, $o->withholding_rate);
        $this->assertEquals(0, $o->discountAmount());
        $this->assertEquals(120, $o->commissionAmount());
        // 1.200 + 100 = 1.300 base, +21 % = 1.573; la fianza sigue siendo el 25 % del material
        $this->assertEquals(1573, $o->total());
        $this->assertEquals(300, $o->deposit_amount);

        // Proforma a nombre del cliente final, gestionada por el profesional
        $html = view('pdf.proforma', ['order' => Proforma::atListPrice($o->load('client', 'lines.article')), 'endClient' => $o->endClient(),
            'company' => array_fill_keys(['name', 'tax_id', 'address', 'phone', 'email', 'iban', 'bank', 'bizum'], null), 'terms' => null])->render();
        $this->assertStringContainsString('Lucía y Juan', $html);
        $this->assertStringContainsString('12345678Z', $html);
        $this->assertStringNotContainsString('IRPF', $html);

        $o->update(['status' => OrderStatus::Accepted]); // el formulario de envío de la proforma sale ya aceptado
        $this->actingAs($this->user)->get(route('orders.show', $o))->assertOk()
            ->assertSee('Paga el cliente final')->assertSee('Comisión del profesional: 10 % · 120,00 €')->assertSee('value="lucia@example.com"', false);

        // Si se desmarca, vuelve a pagar el profesional con su comisión y su retención
        $this->save('put', route('orders.update', $o))->assertSessionHasNoErrors();
        $this->assertFalse($o->fresh()->end_client_pays);
        $this->assertEquals(7, $o->fresh()->withholding_rate);
    }

    public function test_commission_is_settled_and_listed_until_then(): void
    {
        $this->save('post', route('orders.store'), ['end_client_pays' => 1, 'end_client_name' => 'Lucía y Juan']);
        $o = Order::firstOrFail();
        $this->assertSame(0, Order::commissionPending()->count()); // aún no pagado

        $o->update(['status' => OrderStatus::Paid, 'expires_at' => null]);
        $this->assertSame(1, Order::commissionPending()->count());
        $this->actingAs($this->user)->get(route('dashboard'))->assertSee('comisión de profesionales por liquidar')->assertSee('120,00 €');

        $this->actingAs($this->user)->post(route('orders.commission', $o), ['method' => 'deducted'])->assertSessionHas('status');
        $this->assertNotNull($o->fresh()->commission_settled_at);
        $this->assertSame('deducted', $o->fresh()->commission_method);
        $this->assertSame(0, Order::commissionPending()->count());
        $this->actingAs($this->user)->get(route('orders.show', $o))->assertSee('Descontada de un pago');

        $this->actingAs($this->user)->post(route('orders.commission', $o), ['undo' => 1]);
        $this->assertNull($o->fresh()->commission_settled_at);
    }

    public function test_portal_saves_end_client_data_on_the_order(): void
    {
        $this->save('post', route('orders.store'));
        $o = Order::firstOrFail();
        $o->update(['proforma_sent_at' => now()]);
        $this->pro->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();

        $this->actingAs($this->pro, 'client')->post(route('portal.orders.end-client', $o->number), [
            'action' => 'download', 'name' => 'Lucía y Juan', 'tax_id' => '12345678Z',
        ])->assertOk();
        $this->assertSame('Lucía y Juan', $o->fresh()->end_client_name);
        $this->assertFalse($o->fresh()->end_client_pays); // quién paga lo decide el equipo
        $this->actingAs($this->pro, 'client')->get(route('portal.orders.show', $o->number))->assertSee('value="Lucía y Juan"', false);

        // Si el equipo marca que paga el cliente final, el profesional ve su comisión aparte
        $o->update(['end_client_pays' => true, 'withholding_rate' => 0]);
        $this->actingAs($this->pro, 'client')->get(route('portal.orders.show', $o->number))
            ->assertSee('tu comisión se liquida aparte')->assertSee('120,00 €');
    }
}
