<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\UnitStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\SettlementSent;
use App\Services\Availability;
use App\Support\Settlement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ScanTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Client $client;

    private Article $chair;

    private Article $table;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        $this->user = User::factory()->create(['is_superadmin' => true]);
        $this->client = Client::create(['type' => 'company', 'name' => 'Bodas Bonitas SL']);
        $cat = Category::create(['name' => 'Salón', 'code' => 'SAL']);
        $mk = fn ($n, $a = []) => Article::create($a + ['category_id' => $cat->id, 'reference' => Article::nextReference($cat), 'name' => $n,
            'rental_price' => 10, 'replacement_price' => 80, 'active' => true]);
        $this->chair = $mk('Butaca');
        $this->chair->addUnits(4);
        $this->table = $mk('Mesa');
        $this->table->addUnits(2);
        $set = $mk('Rincón', ['is_bundle' => true]);
        $set->components()->sync([$this->chair->id => ['quantity' => 2], $this->table->id => ['quantity' => 1]]);
        $this->order = $this->paidOrder([[$set->id, 1]]);
    }

    private function paidOrder(array $lines): Order
    {
        $o = Order::create(['number' => Order::nextNumber(), 'client_id' => $this->client->id, 'status' => OrderStatus::Paid,
            'start_date' => '2026-12-04', 'end_date' => '2026-12-06']);
        foreach ($lines as [$id, $q]) {
            $o->lines()->create(['article_id' => $id, 'quantity' => $q, 'unit_price' => 10]);
        }

        return $o;
    }

    private function scan(string $mode, string $code, ?Order $o = null)
    {
        return $this->actingAs($this->user)->postJson(route('scan.scan', [$o ?? $this->order, $mode]), ['code' => $code]);
    }

    public function test_full_out_and_in_flow(): void
    {
        [$c1, $c2, $c3] = $this->chair->units->take(3)->all();
        $t1 = $this->table->units->first();

        $this->actingAs($this->user)->get(route('scan.show', [$this->order, 'salida']))->assertOk()->assertSee('Activar cámara');
        $this->actingAs($this->user)->get(route('scan.show', [$this->order, 'entrada']))->assertForbidden();

        // Por la URL del QR, por el código y repetido
        $this->scan('salida', $c1->qrUrl())->assertJson(['level' => 'ok']);
        $this->scan('salida', strtolower($c2->code))->assertJson(['level' => 'ok']);
        $this->scan('salida', $c2->code)->assertJson(['level' => 'warn']);
        $this->scan('salida', $c3->code)->assertJson(['level' => 'warn']); // sobra
        $this->scan('salida', 'XXX')->assertJson(['level' => 'error']);
        $this->assertSame(UnitStatus::Rented, $c1->fresh()->status);

        // Quitar la que sobra
        $this->actingAs($this->user)->postJson(route('scan.update', [$this->order, 'salida', $c3]))->assertOk();
        $this->assertSame(UnitStatus::Available, $c3->fresh()->status);

        $this->scan('salida', $t1->qr_token)->assertJson(['level' => 'ok']);
        $this->actingAs($this->user)->post(route('scan.finish', [$this->order, 'salida']))->assertRedirect(route('expeditions.show', $this->order));
        $this->assertSame(OrderStatus::Delivered, $this->order->fresh()->status);

        // Entrada: una devuelta, una rota, una perdida
        $this->scan('entrada', $c3->code)->assertJson(['level' => 'error']); // no salió
        $this->scan('entrada', $c1->qrUrl())->assertJson(['level' => 'ok']);
        $this->actingAs($this->user)->postJson(route('scan.update', [$this->order, 'entrada', $c2]), ['status' => 'damaged'])->assertOk();
        $this->actingAs($this->user)->postJson(route('scan.update', [$this->order, 'entrada', $t1]), ['status' => 'lost'])->assertOk();
        $this->assertSame(UnitStatus::Available, $c1->fresh()->status);
        $this->assertSame(UnitStatus::Maintenance, $c2->fresh()->status);
        $this->assertSame(UnitStatus::Retired, $t1->fresh()->status);

        $this->actingAs($this->user)->post(route('scan.finish', [$this->order, 'entrada']));
        $this->assertSame(OrderStatus::Returned, $this->order->fresh()->status);
        $this->actingAs($this->user)->get(route('orders.show', $this->order))->assertOk()
            ->assertSee('Incidencias a la vuelta')->assertSee('Reposición de lo perdido');
    }

    public function test_unit_out_with_another_order_cannot_leave_and_cancel_releases(): void
    {
        $c1 = $this->chair->units->first();
        $this->scan('salida', $c1->code)->assertJson(['level' => 'ok']);

        $other = $this->paidOrder([[$this->chair->id, 1]]);
        $this->scan('salida', $c1->code, $other)->assertJson(['level' => 'error']);

        $this->actingAs($this->user)->post(route('orders.transition', $this->order), ['status' => 'cancelled']);
        $this->assertSame(UnitStatus::Available, $c1->fresh()->status);
        $this->scan('salida', $c1->code, $other)->assertJson(['level' => 'ok']);
    }

    public function test_shared_qr_article_goes_out_and_in_by_quantity(): void
    {
        // Vela que ya existía con 50 unidades y se pasa a «un solo QR»
        $candle = Article::create(['category_id' => $this->chair->category_id, 'reference' => 'SAL-0099', 'name' => 'Vela blanca',
            'rental_price' => 1, 'replacement_price' => 2, 'active' => true]);
        $candle->addUnits(50);
        $this->actingAs($this->user)->put(route('articles.update', $candle), [
            'category_id' => $candle->category_id, 'name' => 'Vela blanca', 'rental_price' => 1, 'replacement_price' => 2, 'active' => 1, 'shared_qr' => 1,
        ])->assertSessionHasNoErrors();
        $candle->refresh();
        $this->assertTrue($candle->shared_qr);
        $this->assertNotNull($candle->qr_token);

        // Una sola etiqueta y su QR abre la ficha del artículo
        $this->actingAs($this->user)->get(route('articles.labels', $candle))->assertOk()->assertSee('un solo QR para todas sus unidades', false);
        $pdf = $this->actingAs($this->user)->get(route('articles.labels.pdf', $candle))->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('#/Type\s*/Page[^s]#', $pdf));
        $this->actingAs($this->user)->get($candle->qrUrl())->assertRedirect(route('articles.show', $candle));
        // Ni la ficha ni las unidades muestran QR por unidad
        $this->actingAs($this->user)->get(route('articles.show', $candle))->assertOk()
            ->assertSee('un solo QR para todas sus unidades', false)->assertDontSee(route('units.qr', $candle->units->first()))
            ->assertSee('Ver las 50 unidades una a una');
        $this->actingAs($this->user)->get(route('units.show', $candle->units->first()))->assertOk()
            ->assertSee('no lleva etiqueta propia')->assertDontSee($candle->units->first()->qrUrl());

        // Salida: al escanear se pide la cantidad
        $order = $this->paidOrder([[$candle->id, 30]]);
        $this->scan('salida', $candle->qrUrl(), $order)->assertJson(['level' => 'ask', 'ask' => ['needed' => 30, 'available' => 50, 'outNow' => 0]]);
        $bulk = fn ($mode, $data) => $this->actingAs($this->user)->postJson(route('scan.bulk', [$order, $mode, $candle]), $data);
        $bulk('salida', ['quantity' => 30])->assertJson(['level' => 'ok'])->assertJsonPath('html', fn ($h) => str_contains($h, '<b>30</b> salen'));
        $this->assertSame(30, $candle->units()->where('status', UnitStatus::Rented)->count());
        $bulk('salida', ['quantity' => 60])->assertJson(['level' => 'error']);
        $bulk('salida', ['quantity' => 25])->assertJson(['level' => 'warn']); // se corrige a la baja
        $this->assertSame(25, $candle->units()->where('status', UnitStatus::Rented)->count());
        $this->scan('salida', 'SAL-0099', $order)->assertJson(['level' => 'ask', 'ask' => ['outNow' => 25]]); // también por referencia
        $this->actingAs($this->user)->post(route('scan.finish', [$order, 'salida']));
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);

        // Entrada: bien, a reparar, sin arreglo y perdidas
        $this->scan('entrada', $candle->qrUrl(), $order)->assertJson(['level' => 'ask', 'ask' => ['out' => 25]]);
        $bulk('entrada', ['ok' => 20, 'damaged' => 4, 'lost' => 3])->assertJson(['level' => 'error']); // 27 > 25
        $bulk('entrada', ['ok' => 20, 'damaged' => 2, 'broken' => 1, 'lost' => 1])->assertJson(['level' => 'warn'])
            ->assertJsonPath('message', 'SAL-0099 Vela blanca: 20 bien, 2 a reparar, 1 sin arreglo, 1 perdida, 1 sin contar.');
        $counts = $candle->units()->get()->countBy(fn ($u) => $u->status->value);
        $this->assertSame([45, 2, 2, 1], [$counts['available'], $counts['maintenance'], $counts['retired'], $counts['rented']]);
        $this->assertSame(2, $order->units()->where('return_status', 'damaged')->count()); // queda registrado para cobrarlas
        $bulk('entrada', ['ok' => 21, 'damaged' => 2, 'broken' => 1, 'lost' => 1])->assertJson(['level' => 'ok']);
        $this->assertSame(0, $candle->units()->where('status', UnitStatus::Rented)->count());

        // Al crear un artículo también se puede marcar; un combinado nunca
        $this->actingAs($this->user)->post(route('articles.store'), ['category_id' => $candle->category_id, 'name' => 'Copa vino', 'rental_price' => 1,
            'replacement_price' => 3, 'active' => 1, 'shared_qr' => 1, 'initial_units' => 100]);
        $glass = Article::where('name', 'Copa vino')->first();
        $this->assertTrue($glass->shared_qr);
        $this->assertSame(100, $glass->units()->count());
        $this->actingAs($this->user)->post(route('articles.store'), ['category_id' => $candle->category_id, 'name' => 'Pack', 'rental_price' => 1,
            'replacement_price' => 0, 'active' => 1, 'shared_qr' => 1, 'is_bundle' => 1, 'components' => [['article_id' => $glass->id, 'quantity' => 2]]]);
        $this->assertFalse(Article::where('name', 'Pack')->first()->shared_qr);
    }

    public function test_sold_articles_leave_for_good(): void
    {
        $cat = $this->chair->category_id;
        $candle = Article::create(['category_id' => $cat, 'reference' => 'SAL-0098', 'name' => 'Vela', 'rental_price' => 1, 'replacement_price' => 1,
            'active' => true, 'sold' => true, 'shared_qr' => true]);
        $candle->addUnits(50);

        // Lo comprometido no depende de las fechas: otro fin de semana también descuenta
        $first = $this->paidOrder([[$candle->id, 30]]);
        $this->assertSame(20, Availability::forArticles([$candle->id], '2027-03-05', '2027-03-07')[$candle->id]['available']);

        // Salida: pasan a «Vendida» y dejan de contar en el stock
        $bulk = fn ($o, $mode, $data) => $this->actingAs($this->user)->postJson(route('scan.bulk', [$o, $mode, $candle]), $data);
        $bulk($first, 'salida', ['quantity' => 30])->assertJson(['level' => 'ok']);
        $this->assertSame(30, $candle->units()->where('status', UnitStatus::Sold)->count());
        $this->assertSame(20, Availability::forArticles([$candle->id], '2027-03-05', '2027-03-07')[$candle->id]['available']);
        $this->actingAs($this->user)->post(route('scan.finish', [$first, 'salida']));

        // Entrada: solo se indica lo que vuelve sin usar
        $this->scan('entrada', $candle->qrUrl(), $first)->assertJson(['level' => 'ask', 'ask' => ['sold' => true, 'out' => 30]]);
        $bulk($first, 'entrada', ['unused' => 4])->assertJsonPath('message', 'SAL-0098 Vela: 26 vendidas, 4 vuelven sin usar ✓');
        $this->assertSame([26, 24], [$candle->units()->where('status', UnitStatus::Sold)->count(), $candle->units()->where('status', UnitStatus::Available)->count()]);
        $this->actingAs($this->user)->post(route('scan.finish', [$first, 'entrada']))->assertSessionHas('status'); // no quedan «sin volver»
        $this->assertSame(24, Availability::forArticles([$candle->id], '2027-03-05', '2027-03-07')[$candle->id]['available']);

        // Con QR por unidad también; y al cancelar el pedido vuelven al stock
        $loose = Article::create(['category_id' => $cat, 'reference' => 'SAL-0097', 'name' => 'Caligrafía', 'rental_price' => 1, 'replacement_price' => 1, 'active' => true, 'sold' => true]);
        $loose->addUnits(2);
        $u = $loose->units()->first();
        $second = $this->paidOrder([[$loose->id, 1]]);
        $this->scan('salida', $u->code, $second)->assertJson(['level' => 'ok']);
        $this->assertSame(UnitStatus::Sold, $u->fresh()->status);
        $this->actingAs($this->user)->get(route('scan.show', [$second, 'salida']))->assertOk()->assertSee('venta');
        $this->actingAs($this->user)->post(route('orders.transition', $second), ['status' => 'cancelled']);
        $this->assertSame(UnitStatus::Available, $u->fresh()->status);

        $third = $this->paidOrder([[$loose->id, 1]]);
        $this->scan('salida', $u->code, $third);
        $third->update(['status' => OrderStatus::Delivered]);
        $this->scan('entrada', $u->code, $third)->assertJson(['level' => 'ok'])->assertJsonPath('message', $u->code.' Caligrafía ✓ vuelve sin usar');
        $this->assertSame(UnitStatus::Available, $u->fresh()->status);

        // Se ve como venta en la ficha y en la proforma
        $this->actingAs($this->user)->get(route('articles.show', $candle))->assertSee('Venta');
    }

    public function test_out_screen_shows_locators_in_warehouse_order(): void
    {
        $this->chair->update(['location' => 'H3-2']);
        $this->table->update(['location' => 'B1-1']);
        $this->actingAs($this->user)->get(route('scan.show', [$this->order, 'salida']))->assertOk()
            ->assertSee('<span class="scan-loc" title="Localizador">B1-1</span>', false)
            ->assertSeeInOrder(['B1-1', 'Mesa', 'H3-2', 'Butaca']);
    }

    public function test_repairs_page_records_cost_and_outcome(): void
    {
        foreach (['salida', 'entrada'] as $mode) {
            if ($mode === 'entrada') {
                $this->order->update(['status' => OrderStatus::Delivered]);
            }
            foreach ($this->chair->units->take(2) as $u) {
                $this->scan($mode, $u->code);
            }
        }
        [$c1, $c2] = $this->chair->units->take(2)->all();
        $this->actingAs($this->user)->postJson(route('scan.update', [$this->order, 'entrada', $c1]), ['status' => 'damaged'])->assertOk();
        $this->actingAs($this->user)->postJson(route('scan.update', [$this->order, 'entrada', $c2]), ['status' => 'damaged'])->assertOk();
        $this->assertSame(UnitStatus::Maintenance, $c1->fresh()->status);

        // Aparecen en Reparaciones, con el pedido del que volvieron
        $this->actingAs($this->user)->get(route('repairs.index'))->assertOk()->assertSee($c1->code)->assertSee($this->order->number);
        $this->actingAs($this->user)->get(route('dashboard'))->assertSeeText('2 unidades en reparación');

        // Se apunta el coste y se marca reparada → Disponible
        $this->actingAs($this->user)->post(route('repairs.update', $c1), ['action' => 'repaired', 'charge' => '35.50'])->assertSessionHas('status');
        $row = $this->order->units()->where('unit_id', $c1->id)->first();
        $this->assertSame(UnitStatus::Available, $c1->fresh()->status);
        $this->assertEquals(35.5, $row->charge);
        $this->assertNotNull($row->repaired_at);

        // Sin arreglo → De baja; se cobrará la reposición
        $this->actingAs($this->user)->post(route('repairs.update', $c2), ['action' => 'scrap'])->assertSessionHas('status');
        $this->assertSame(UnitStatus::Retired, $c2->fresh()->status);
        $this->assertSame('broken', $this->order->units()->where('unit_id', $c2->id)->value('return_status'));
        $this->actingAs($this->user)->get(route('repairs.index'))->assertSee('No hay nada en reparación');
    }

    public function test_settlement_discounts_damages_from_deposit(): void
    {
        Notification::fake();
        $this->client->update(['email' => 'cliente@example.com']);
        $this->order->update(['deposit_amount' => 150, 'vat_rate' => 21]);
        [$c1, $c2] = $this->chair->units->take(2)->all();
        $t1 = $this->table->units->first();
        foreach ([$c1, $c2, $t1] as $u) {
            $this->scan('salida', $u->code);
        }
        $this->order->update(['status' => OrderStatus::Delivered]);
        foreach ([$c1, $c2, $t1] as $u) {
            $this->scan('entrada', $u->code);
        }
        $this->actingAs($this->user)->postJson(route('scan.update', [$this->order, 'entrada', $c1]), ['status' => 'damaged']);
        $this->actingAs($this->user)->postJson(route('scan.update', [$this->order, 'entrada', $c2]), ['status' => 'lost']);
        $this->order->update(['status' => OrderStatus::Returned]);

        // El arreglo aún no tiene coste: no se puede enviar
        $this->actingAs($this->user)->get(route('orders.show', $this->order))->assertOk()
            ->assertSee('Liquidación de la fianza')->assertSee('1 sin valorar');
        $this->actingAs($this->user)->post(route('orders.settlement.send', $this->order), ['email' => 'cliente@example.com'])->assertSessionHas('error');

        // Arreglo 30 € + perdida a reposición 80 € = 110 + 21 % IVA = 133,10 → se devuelven 16,90 de 150
        $this->actingAs($this->user)->post(route('orders.settlement.update', $this->order), ['charges' => ['u'.$c1->id => '30'], 'settlement_vat' => 1]);
        $st = Settlement::for($this->order->fresh());
        $this->assertSame([110.0, 23.1, 133.1, 16.9, 0.0, 0], [$st['subtotal'], $st['vat'], $st['total'], $st['refund'], $st['due'], $st['pending']]);

        // Sin IVA: 110 → se devuelven 40
        $this->actingAs($this->user)->post(route('orders.settlement.update', $this->order), ['charges' => ['u'.$c1->id => '30'], 'settlement_vat' => 0]);
        $this->assertSame(40.0, Settlement::for($this->order->fresh())['refund']);
        $this->actingAs($this->user)->get(route('orders.show', $this->order))->assertSee('A devolver al cliente')->assertSee('40,00 €');

        // Si los daños superan la fianza, se cobra la diferencia
        $this->actingAs($this->user)->post(route('orders.settlement.update', $this->order), ['charges' => ['u'.$c2->id => '200'], 'settlement_vat' => 0]);
        $this->assertSame(80.0, Settlement::for($this->order->fresh())['due']); // 30 + 200 − 150

        // PDF y envío
        $res = $this->actingAs($this->user)->get(route('orders.settlement.pdf', $this->order))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->actingAs($this->user)->post(route('orders.settlement.send', $this->order), ['email' => 'cliente@example.com'])->assertSessionHas('status');
        $this->assertNotNull($this->order->fresh()->settlement_sent_at);
        Notification::assertSentTo(new AnonymousNotifiable, SettlementSent::class,
            fn ($n, $c, $to) => $to->routes['mail'] === 'cliente@example.com' && count($n->toMail($to)->rawAttachments) === 1
                && str_contains(implode(' ', $n->toMail($to)->introLines), 'Importe a pagar: 80,00 €'));
    }
}
