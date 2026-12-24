<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Venue;
use App\Notifications\ClientApproved;
use App\Notifications\ClientResetPassword;
use App\Notifications\ClientVerifyEmail;
use App\Notifications\NewClientRegistered;
use App\Notifications\NewWebOrder;
use App\Notifications\OrderReceived;
use App\Support\Cart;
use App\Support\Push;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    private Article $chair;

    protected function tearDown(): void
    {
        Push::$faked = null;
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        Setting::put('minimum_material', '0'); // el pedido mínimo se prueba en PaymentTest
        config(['services.openrouteservice.key' => null]);
        $cat = Category::create(['name' => 'Sillas', 'code' => 'SIL']);
        $this->chair = Article::create(['category_id' => $cat->id, 'reference' => 'SIL-0001', 'name' => 'Silla Crossback', 'rental_price' => 10, 'replacement_price' => 60, 'active' => true]);
        $this->chair->addUnits(20);
    }

    private function registerData(array $over = []): array
    {
        return $over + [
            'type' => 'company', 'profession' => 'florista', 'name' => 'Bodas Bonitas SL', 'tax_id' => 'B12345678',
            'contact_name' => 'Lucía', 'phone' => '600000000', 'email' => 'lucia@example.com',
            'address' => 'Calle Mar 1', 'postal_code' => '29730', 'city' => 'Rincón de la Victoria',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123', 'privacy' => 1,
        ];
    }

    public function test_full_flow_register_verify_approve_and_order(): void
    {
        Notification::fake();

        // Catálogo público: el precio de alquiler lo ve todo el mundo; el valor de reposición, nunca
        $this->get('/')->assertOk()->assertSee('Sillas')->assertSee(route('portal.collection', 'sillas'));
        $this->get(route('portal.collection', 'sillas'))->assertOk()->assertSee('Silla Crossback')->assertSee('10,00 €')->assertSee('Ingresa para ver tu precio')->assertDontSee('60,00 €');
        $this->get(route('portal.article', 'SIL-0001'))->assertOk()->assertDontSee('60,00 €')->assertDontSee('reposición');
        // «Mi pedido» sin cuenta: solo el PVP de cada artículo, sin totales ni fianza
        $this->post(route('portal.cart.add', $this->chair), ['quantity' => 3]);
        $this->get(route('portal.cart'))->assertOk()->assertSee('PVP / ud.')->assertSee('10,00 €')->assertSee('entra con tu cuenta o crea una')
            ->assertDontSee('id="s-total"', false)->assertDontSee('Reserva/fianza')->assertDontSee('Solicitar pedido');
        $this->delete(route('portal.cart.remove', $this->chair));
        $this->get('/?q=crossback')->assertOk()->assertSee('Silla Crossback');
        $this->get(route('portal.article', 'SIL-0001'))->assertOk()->assertSee('Añadir al pedido');

        // Registro
        $this->get(route('portal.register'))->assertOk()->assertDontSee('name="city" value="catering"', false);
        $this->post(route('portal.register'), $this->registerData(['profession' => '']))->assertSessionHasErrors('profession');
        $this->post(route('portal.register'), $this->registerData(['profession' => 'otro']))->assertSessionHasErrors('profession');
        $this->post(route('portal.register'), $this->registerData())->assertRedirect(route('portal.account'));
        $client = Client::where('email', 'lucia@example.com')->firstOrFail();
        $this->assertSame('web', $client->source);
        $this->assertNull($client->client_category_id);
        $this->assertSame('florista', $client->profession);
        $this->assertSame('Empresa · Florista', $client->typeLabel());
        $this->assertNotNull($client->privacy_accepted_at);
        $this->assertFalse($client->isApproved());
        Notification::assertSentTo($client, ClientVerifyEmail::class);

        // Confirmar email → aviso al equipo
        Push::fake();
        $url = URL::temporarySignedRoute('portal.verification.verify', now()->addHour(), ['id' => $client->id, 'hash' => sha1($client->email)]);
        $this->get($url)->assertRedirect();
        $this->assertTrue($client->fresh()->hasVerifiedEmail());
        Notification::assertSentTo(new AnonymousNotifiable, NewClientRegistered::class);
        $this->assertSame('Cliente nuevo pendiente de aprobar', Push::$faked[0]['title']);
        $this->assertStringContainsString('Bodas Bonitas SL', Push::$faked[0]['body']);

        // Sin aprobar: puede preparar el pedido pero no enviarlo
        $this->post(route('portal.cart.add', $this->chair), ['quantity' => 5])->assertRedirect();
        $this->get(route('portal.cart'))->assertOk()->assertSee('pendiente de aprobación')->assertSee('PVP / ud.')->assertDontSee('id="s-total"', false);
        $this->post(route('portal.checkout'), ['event_date' => now()->next('Saturday')->toDateString(), 'city' => 'Málaga'])
            ->assertRedirect(route('portal.cart'))->assertSessionHas('error');
        $this->assertSame(0, Order::count());

        // El equipo lo aprueba
        $staff = User::factory()->create();
        $this->actingAs($staff)->get(route('clients.show', $client))->assertOk()->assertSee('Aprobar acceso');
        $this->actingAs($staff)->post(route('clients.approve', $client), ['client_category_id' => ClientCategory::where('name', 'Esparto')->value('id')])->assertRedirect();
        $this->assertTrue($client->fresh()->isApproved());
        Notification::assertSentTo($client, ClientApproved::class);

        // Ya ve su precio con descuento (10 % de 10 €)
        $this->actingAs($client->fresh(), 'client')->get(route('portal.collection', 'sillas'))->assertSee('9,00 €');
        $this->post(route('portal.cart.date'), ['event_date' => now()->addWeeks(3)->next('Saturday')->toDateString()])->assertRedirect();
        $this->get(route('portal.collection', 'sillas'))->assertSee('libres');

        // Pedido desde el carrito, a una finca
        $venue = Venue::create(['name' => 'Finca Test', 'city' => 'Málaga', 'postal_code' => '29014', 'distance_km' => 30, 'active' => true]);
        $saturday = now()->addWeeks(3)->next('Saturday')->toDateString();
        $this->actingAs($client->fresh(), 'client')->post(route('portal.checkout'), [
            'event_date' => $saturday, 'venue_id' => $venue->id, 'quantities' => [$this->chair->id => 6], 'notes' => 'Montaje a las 10',
            'event_start_time' => '18:00', 'event_end_time' => '02:00', 'event_wedding' => 'Ana Bodas', 'event_catering_none' => 1,
            'event_florist' => 'Bodas Bonitas SL', 'referral' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $order = Order::with('lines')->firstOrFail();
        $this->assertSame('web', $order->source);
        $this->assertSame(OrderStatus::Requested, $order->status);
        $this->assertSame(6, $order->lines->first()->quantity);
        $this->assertEquals(10, $order->discount_percent);
        $this->assertSame(30, $order->distance_km);
        $this->assertEquals(95, $order->transport_amount); // 2 × 30 × 0,60 = 36 → mínimo 95
        $this->assertSame(Carbon::parse($saturday)->previous('Friday')->toDateString(), $order->start_date->toDateString());
        $this->assertStringContainsString('Montaje a las 10', $order->notes);
        $this->assertSame(['18:00', '02:00', 'Ana Bodas', 'No hay', 'Bodas Bonitas SL', null],
            [$order->event_start_time, $order->event_end_time, $order->event_wedding, $order->event_catering, $order->event_florist, $order->referral]);
        $this->assertSame(0, Cart::count());
        Notification::assertSentTo($client, OrderReceived::class);
        Notification::assertSentTo(new AnonymousNotifiable, NewWebOrder::class);

        $this->assertStringStartsWith('Pedido nuevo: ', collect(Push::$faked)->last()['title']);
        $this->actingAs($client->fresh(), 'client')->get(route('portal.orders.show', $order->number))->assertOk()->assertSee('Silla Crossback');
        $this->actingAs($staff)->get(route('orders.index'))->assertSee('Web');
    }

    public function test_cannot_order_more_than_available_or_see_others_orders(): void
    {
        $cat = ClientCategory::where('name', 'Esparto')->first();
        $client = Client::create(['type' => 'individual', 'name' => 'Ana', 'email' => 'ana@example.com', 'client_category_id' => $cat->id]);
        $client->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();
        $other = Client::create(['type' => 'individual', 'name' => 'Otro']);
        $foreign = Order::create(['number' => 'PED-2026-0099', 'client_id' => $other->id, 'status' => OrderStatus::Requested, 'start_date' => '2026-12-04', 'end_date' => '2026-12-06']);

        // Al añadir: sin fecha, el tope es el stock total (20)
        $this->actingAs($client, 'client')->post(route('portal.cart.add', $this->chair), ['quantity' => 25])
            ->assertSessionHas('error', 'Silla Crossback: solo tenemos 20 disponibles.');
        $this->assertSame(0, Cart::count());
        $this->post(route('portal.cart.add', $this->chair), ['quantity' => 15])->assertSessionHas('status');
        $this->post(route('portal.cart.add', $this->chair), ['quantity' => 10])
            ->assertSessionHas('error', 'Silla Crossback: solo tenemos 5 disponibles. Ya tienes 15 en tu pedido.');
        $this->assertSame(15, Cart::count());

        // Con fecha: lo libre ese fin de semana (otro pedido ya tiene 12)
        $saturday = now()->addWeeks(2)->next('Saturday');
        $taken = Order::create(['number' => 'PED-2026-0098', 'client_id' => $other->id, 'status' => OrderStatus::Paid,
            'start_date' => $saturday->copy()->previous('Friday')->toDateString(), 'end_date' => $saturday->copy()->next('Sunday')->toDateString()]);
        $taken->lines()->create(['article_id' => $this->chair->id, 'quantity' => 12, 'unit_price' => 10]);
        $this->post(route('portal.cart.date'), ['event_date' => $saturday->toDateString()]);
        $this->post(route('portal.cart.add', $this->chair), ['quantity' => 1])
            ->assertSessionHas('error', 'Silla Crossback: no quedan unidades libres para la fecha de tu evento. Ya tienes 15 en tu pedido.');

        // Al enviar se vuelve a comprobar todo
        $this->actingAs($client, 'client')->post(route('portal.checkout'), [
            'event_date' => $saturday->toDateString(), 'postal_code' => '29730', 'city' => 'Rincón de la Victoria',
            'event_start_time' => '18:00', 'event_end_time' => '23:00', 'event_wedding_none' => 1, 'event_catering_none' => 1, 'event_florist_none' => 1, 'referral_none' => 1,
        ])->assertSessionHasErrors('items');
        $this->assertSame(2, Order::count());

        $this->actingAs($client, 'client')->get(route('portal.orders.show', $foreign->number))->assertNotFound();
    }

    public function test_event_details_are_required_before_sending(): void
    {
        $cat = ClientCategory::where('name', 'Esparto')->first();
        $client = Client::create(['type' => 'individual', 'name' => 'Ana', 'email' => 'ana@example.com', 'client_category_id' => $cat->id]);
        $client->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();
        $base = ['event_date' => now()->addWeeks(2)->next('Saturday')->toDateString(), 'city' => 'Málaga'];

        $this->actingAs($client, 'client')->post(route('portal.cart.add', $this->chair), ['quantity' => 2]);
        $this->post(route('portal.checkout'), $base + ['event_start_time' => '', 'event_end_time' => '', 'event_wedding' => '', 'event_catering' => 'Catering Sol'])
            ->assertSessionHasErrors([
                'event_start_time' => 'Indica la hora de inicio del evento.',
                'event_wedding' => 'Escribe el nombre del wedding planner o marca «No hay wedding planner».',
                'event_florist', 'event_end_time',
                'referral' => 'Dinos quién te ha recomendado o marca «Nadie me ha recomendado».', // particular: obligatorio
            ])->assertSessionDoesntHaveErrors('event_catering');
        $this->assertSame(0, Order::count());

        // Lo escrito se guarda en el carrito y «No hay» sale marcado
        $this->post(route('portal.cart.update'), $base + ['event_start_time' => '19:30', 'event_florist_none' => 1, 'event_florist' => 'ignorado']);
        $this->assertSame(['19:30', 'No hay'], [Cart::get()['event_start_time'], Cart::get()['event_florist']]);
        $this->get(route('portal.cart'))->assertOk()->assertSee('name="event_florist_none" value="1" data-none="f-event_florist" checked', false);

        // Añadir artículos no borra lo que ya había escrito
        $this->post(route('portal.cart.add', $this->chair), ['quantity' => 1]);
        $this->assertSame('No hay', Cart::get()['event_florist']);

        $this->post(route('portal.checkout'), $base + ['event_start_time' => '19:30', 'event_end_time' => '23:00', 'event_wedding_none' => 1,
            'event_catering_none' => 1, 'event_florist_none' => 1, 'referral' => 'Finca Los Olivos'])->assertSessionHasNoErrors();
        $order = Order::firstOrFail();
        $this->assertSame('Finca Los Olivos', $order->referral);
        $this->assertSame('19:30 – 23:00', $order->eventHours());
        $this->assertSame('', $order->eventPeople());
        $this->get(route('portal.orders.show', $order->number))->assertSee('19:30 – 23:00')->assertSee('Finca Los Olivos');
    }

    public function test_own_discount_overrides_client_type(): void
    {
        $staff = User::factory()->create();
        $esparto = ClientCategory::where('name', 'Esparto')->first(); // 10 %
        $client = Client::create(['type' => 'company', 'profession' => 'wedding', 'name' => 'Bodas Bonitas SL', 'email' => 'b@example.com', 'client_category_id' => $esparto->id]);
        $client->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();
        $this->assertEquals(10, $client->discountPercent());
        $this->assertFalse($client->hasOwnDiscount());

        $data = ['type' => 'company', 'profession' => 'wedding', 'name' => 'Bodas Bonitas SL', 'email' => 'b@example.com', 'client_category_id' => $esparto->id];
        $this->actingAs($staff)->put(route('clients.update', $client), $data + ['discount_percent' => '15'])->assertSessionHasNoErrors();
        $client->refresh();
        $this->assertEquals(15, $client->discountPercent());
        $this->actingAs($staff)->get(route('clients.show', $client))->assertSee('Propio 15 %');
        $this->actingAs($staff)->get(route('orders.create', ['client' => $client->id]))->assertSee('data-discount="15"', false);
        $this->actingAs($client, 'client')->get(route('portal.collection', 'sillas'))->assertSee('8,50 €'); // 10 € − 15 %

        // 0 también es un descuento propio (anula el del tipo); vacío vuelve al del tipo
        $this->actingAs($staff)->put(route('clients.update', $client), $data + ['discount_percent' => '0']);
        $this->assertSame(0.0, $client->fresh()->discountPercent());
        $this->actingAs($staff)->put(route('clients.update', $client), $data + ['discount_percent' => '']);
        $this->assertEquals(10, $client->fresh()->discountPercent());
        $this->actingAs($staff)->put(route('clients.update', $client), $data + ['discount_percent' => '120'])->assertSessionHasErrors('discount_percent');
    }

    public function test_customizable_article_collects_text_to_paint(): void
    {
        $staff = User::factory()->create();
        $sign = Article::create(['category_id' => $this->chair->category_id, 'reference' => 'SIL-0002', 'name' => 'Cartel pintado a mano',
            'rental_price' => 9, 'replacement_price' => 20, 'active' => true]);
        $sign->addUnits(5);

        // Se marca como personalizable con su pregunta
        $this->actingAs($staff)->put(route('articles.update', $sign), ['category_id' => $sign->category_id, 'name' => $sign->name,
            'rental_price' => 9, 'replacement_price' => 20, 'active' => 1, 'customizable' => 1, 'custom_prompt' => 'Texto del cartel'])->assertSessionHasNoErrors();
        $this->assertTrue($sign->fresh()->customizable);

        // En «Mi pedido» aparece el cuadro, opcional
        $client = Client::create(['type' => 'individual', 'name' => 'Ana', 'email' => 'ana@example.com', 'client_category_id' => ClientCategory::where('name', 'Esparto')->value('id')]);
        $client->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();
        $this->actingAs($client, 'client')->post(route('portal.cart.add', $sign), ['quantity' => 2]);
        $this->post(route('portal.cart.add', $this->chair), ['quantity' => 2]);
        // Un recuadro por unidad (2 carteles → 2 frases)
        $html = $this->get(route('portal.cart'))->assertOk()->assertSee('Texto del cartel')->getContent();
        $this->assertSame(2, substr_count($html, 'type="text" name="texts['.$sign->id.'][]"'));
        $this->assertStringNotContainsString('name="texts['.$this->chair->id.'][]"', $html);

        $this->post(route('portal.checkout'), ['event_date' => now()->addWeeks(2)->next('Saturday')->toDateString(), 'city' => 'Málaga',
            'event_start_time' => '18:00', 'event_end_time' => '23:00', 'event_wedding_none' => 1, 'event_catering_none' => 1, 'event_florist_none' => 1, 'referral_none' => 1,
            'texts' => [$sign->id => ['Ana & Luis', '']]])->assertSessionHasNoErrors();
        $order = Order::with('lines')->firstOrFail();
        $line = $order->lines->firstWhere('article_id', $sign->id);
        $this->assertSame(['Ana & Luis', null], $line->custom_texts);
        $this->assertSame(1, $line->missingTexts());
        $this->assertNull($order->lines->firstWhere('article_id', $this->chair->id)->custom_texts);
        $this->get(route('portal.orders.show', $order->number))->assertSee('Ana &amp; Luis', false)->assertSee('Falta 1 texto por indicar');

        // En el backoffice se ve y se puede cambiar
        $this->actingAs($staff)->get(route('orders.show', $order))->assertSee('Ana &amp; Luis', false);
        $this->actingAs($staff)->get(route('orders.edit', $order))->assertSee('data-prompt="Texto del cartel"', false);
        $this->actingAs($staff)->put(route('orders.update', $order), ['client_id' => $client->id, 'start_date' => $order->start_date->toDateString(),
            'end_date' => $order->end_date->toDateString(), 'trucks' => 1, 'lines' => [
                ['article_id' => $sign->id, 'quantity' => 3, 'unit_price' => 9, 'custom_texts' => ['Boda Ana y Luis', 'Bienvenidos', 'Candy bar']],
                ['article_id' => $this->chair->id, 'quantity' => 2, 'unit_price' => 10],
            ]])->assertSessionHasNoErrors();
        $this->assertSame(['Boda Ana y Luis', 'Bienvenidos', 'Candy bar'], $order->fresh()->lines->firstWhere('article_id', $sign->id)->custom_texts);
        $edit = $this->actingAs($staff)->get(route('orders.edit', $order))->getContent();
        $this->assertSame(3, preg_match_all('/type="text" name="lines\[\d+\]\[custom_texts\]\[\]"/', $edit));

        // Proforma y hoja de expedición lo llevan; sin texto, avisa
        $html = view('pdf.proforma', ['order' => $order->fresh(['client', 'lines.article']), 'company' => array_fill_keys(['name', 'tax_id', 'address', 'phone', 'email', 'iban', 'bank', 'bizum'], null), 'terms' => null])->render();
        $this->assertStringContainsString('1. «Boda Ana y Luis» · 2. «Bienvenidos» · 3. «Candy bar»', $html);
        $order->update(['status' => OrderStatus::Paid]);
        $this->actingAs($staff)->get(route('expeditions.show', $order))->assertSee('Pintar:')->assertSeeInOrder(['Boda Ana y Luis', 'Bienvenidos', 'Candy bar']);
        $order->lines()->where('article_id', $sign->id)->update(['custom_texts' => null]);
        $this->actingAs($staff)->get(route('expeditions.show', $order))->assertSee('sin indicar');
    }

    public function test_professional_sees_own_name_prefilled(): void
    {
        $client = Client::create(['type' => 'company', 'profession' => 'catering', 'name' => 'Catering Sol SL', 'trade_name' => 'Catering Sol', 'email' => 'sol@example.com']);
        $client->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();

        $this->actingAs($client, 'client')->post(route('portal.cart.add', $this->chair), ['quantity' => 1]);
        $this->get(route('portal.cart'))->assertOk()
            ->assertSee('name="event_catering" value="Catering Sol"', false)
            ->assertSee('name="event_florist" value=""', false)
            ->assertSee('(opcional)');
    }

    public function test_login_and_password_reset(): void
    {
        Notification::fake();
        $client = Client::create(['type' => 'individual', 'name' => 'Ana', 'email' => 'ana@example.com']);
        $client->forceFill(['password' => 'secreta123'])->save();

        $this->post(route('portal.login'), ['email' => 'ana@example.com', 'password' => 'mal'])->assertSessionHasErrors('email');
        $this->post(route('portal.login'), ['email' => 'ana@example.com', 'password' => 'secreta123'])->assertRedirect(route('portal.home'));
        $this->assertAuthenticatedAs($client, 'client');
        $this->assertGuest('web'); // no da acceso al backoffice
        $this->get('/app')->assertRedirect(route('login'));
        $this->post(route('portal.logout'));

        $this->post(route('portal.password.email'), ['email' => 'ana@example.com'])->assertSessionHas('status');
        Notification::assertSentTo($client, ClientResetPassword::class, function ($n) use ($client) {
            $this->post(route('portal.password.update'), ['token' => $n->token, 'email' => $client->email, 'password' => 'nuevaclave1', 'password_confirmation' => 'nuevaclave1'])
                ->assertRedirect(route('portal.login'));

            return true;
        });
        $this->post(route('portal.login'), ['email' => 'ana@example.com', 'password' => 'nuevaclave1'])->assertRedirect(route('portal.home'));
    }

    public function test_register_validation_and_bot_trap(): void
    {
        $this->post(route('portal.register'), $this->registerData(['privacy' => null]))->assertSessionHasErrors('privacy');
        $this->post(route('portal.register'), $this->registerData(['website' => 'spam']))->assertSessionHasErrors('website');
        $this->assertSame(0, Client::count());
    }

    public function test_deleted_client_does_not_block_email(): void
    {
        $old = Client::create(['type' => 'individual', 'name' => 'Antiguo', 'email' => 'lucia@example.com']);
        $old->delete();

        $this->post(route('portal.register'), $this->registerData())->assertSessionHasNoErrors();
        $this->assertSame(1, Client::where('email', 'lucia@example.com')->count());

        $staff = User::factory()->create();
        $this->actingAs($staff)->post(route('clients.store'), ['type' => 'individual', 'name' => 'Duplicado', 'email' => 'lucia@example.com'])
            ->assertSessionHasErrors('email');
    }

    public function test_hero_title_can_be_left_empty(): void
    {
        $this->get(route('portal.home'))->assertSee('Momentos que se quedan');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $form = collect(Setting::DEFINITIONS)->reject(fn ($d) => $d['type'] === 'image')->map(fn ($d, $k) => Setting::get($k))->all();
        $this->actingAs($admin)->put(route('settings.update'), ['hero_title' => ''] + $form)->assertSessionHasNoErrors();
        Setting::flushCache();
        $this->get(route('portal.home'))->assertOk()->assertDontSee('Momentos que se quedan')->assertSee('no-title', false);
    }
}
