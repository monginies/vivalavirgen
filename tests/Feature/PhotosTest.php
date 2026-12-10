<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\UnitStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use App\Support\Expedition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhotosTest extends TestCase
{
    use RefreshDatabase;

    private function article(): Article
    {
        $cat = Category::create(['name' => 'Sillas', 'code' => 'SIL']);

        return Article::create(['category_id' => $cat->id, 'reference' => 'SIL-0001', 'name' => 'Silla', 'rental_price' => 1, 'replacement_price' => 1, 'active' => true]);
    }

    public function test_upload_several_photos_at_once_resizes_and_orders_them(): void
    {
        Storage::fake('public');
        $a = $this->article();
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('article-photos.store', $a), [
            'photos' => [
                UploadedFile::fake()->image('a.jpg', 3000, 2000),
                UploadedFile::fake()->image('b.png', 800, 600),
                UploadedFile::fake()->image('c.webp', 400, 400),
            ],
        ])->assertRedirect()->assertSessionHas('status', '3 fotos añadidas.');

        $photos = $a->photos()->get();
        $this->assertCount(3, $photos);
        $this->assertSame([0, 1, 2], $photos->pluck('position')->all());
        [$w, $h] = getimagesize(Storage::disk('public')->path($photos[0]->path));
        $this->assertSame([1600, 1067], [$w, $h]);
        [$tw] = getimagesize(Storage::disk('public')->path($photos[0]->thumb_path));
        $this->assertSame(480, $tw);
        $this->assertSame($photos[0]->thumbUrl(), $a->fresh()->photoUrl());

        // JSON (subida desde la ficha, de una en una)
        $this->actingAs($user)->postJson(route('article-photos.store', $a), ['photos' => [UploadedFile::fake()->image('d.jpg')]])
            ->assertOk()->assertJsonCount(1, 'photos');
        $this->assertSame(3, $a->photos()->max('position'));

        // Cambiar la principal y borrar
        $this->actingAs($user)->post(route('article-photos.main', $photos[2]))->assertRedirect();
        $this->assertSame($photos[2]->id, $a->fresh()->mainPhoto->id);
        $this->actingAs($user)->delete(route('article-photos.destroy', $photos[2]))->assertRedirect();
        Storage::disk('public')->assertMissing($photos[2]->path);
        $this->assertSame([0, 1, 2], $a->photos()->pluck('position')->all());

        $this->actingAs($user)->get(route('articles.show', $a))->assertOk()->assertSee('Añadir fotos');
        $this->actingAs($user)->get(route('articles.index'))->assertOk();
    }

    public function test_rejects_non_images_and_creates_article_with_photos(): void
    {
        Storage::fake('public');
        $a = $this->article();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('article-photos.store', $a), ['photos' => [UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')]])
            ->assertStatus(422);

        $this->actingAs($user)->post(route('articles.store'), [
            'category_id' => $a->category_id, 'name' => 'Mesa', 'rental_price' => 5, 'replacement_price' => 50, 'active' => 1,
            'photos' => [UploadedFile::fake()->image('x.jpg'), UploadedFile::fake()->image('y.jpg')],
        ])->assertRedirect();
        $this->assertSame(2, Article::where('name', 'Mesa')->first()->photos()->count());
    }

    public function test_backoffice_has_its_own_featured_photo(): void
    {
        Storage::fake('public');
        $a = $this->article();
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('article-photos.store', $a), ['photos' => [UploadedFile::fake()->image('web.jpg'), UploadedFile::fake()->image('almacen.jpg')]]);
        [$web, $office] = $a->photos()->get()->all();

        // Sin elegir, el backoffice usa la de la web
        $this->assertSame($web->id, $a->fresh()->backofficePhoto()->id);

        // Con el maletín se elige otra solo para el backoffice
        $this->actingAs($user)->postJson(route('article-photos.office', $office))->assertJson(['office' => true]);
        $a->refresh();
        $this->assertSame($office->id, $a->office_photo_id);
        $this->assertSame($web->id, $a->mainPhoto->id); // la web no cambia
        $this->actingAs($user)->get(route('articles.index'))->assertSee($office->thumbUrl())->assertDontSee($web->thumbUrl());
        $this->actingAs($user)->get(route('articles.show', $a))->assertSee($office->url());
        $this->actingAs($user)->get(route('articles.edit', $a))->assertSee('class="ph is-office" data-id="'.$office->id.'"', false);

        // En los pedidos y la proforma sale la del backoffice; en la web, la de la web
        $client = Client::create(['type' => 'individual', 'name' => 'Ana', 'email' => 'ana@example.com']);
        $client->forceFill(['password' => 'secreta123', 'email_verified_at' => now(), 'approved_at' => now()])->save();
        $o = Order::create(['number' => 'PED-2026-0060', 'client_id' => $client->id, 'status' => OrderStatus::ProformaSent,
            'start_date' => today()->addDays(10), 'end_date' => today()->addDays(12), 'proforma_sent_at' => now()]);
        $o->lines()->create(['article_id' => $a->id, 'quantity' => 1, 'unit_price' => 1]);
        $this->actingAs($user)->get(route('orders.show', $o))->assertSee($office->thumbUrl())->assertDontSee($web->thumbUrl());
        $this->actingAs($client, 'client')->get(route('portal.orders.show', $o->number))->assertSee($office->thumbUrl())->assertDontSee($web->thumbUrl());
        $this->assertNotNull(Expedition::photo($a->fresh()));
        $html = view('pdf.proforma', ['order' => $o->fresh(['client', 'lines.article']), 'company' => array_fill_keys(['name', 'tax_id', 'address', 'phone', 'email', 'iban', 'bank', 'bizum'], null), 'terms' => null])->render();
        $this->assertStringContainsString('<img src="data:image/png;base64,', $html);

        // Pulsar otra vez la quita; borrarla también
        $this->actingAs($user)->postJson(route('article-photos.office', $office))->assertJson(['office' => false]);
        $this->assertNull($a->fresh()->office_photo_id);
        $this->actingAs($user)->postJson(route('article-photos.office', $office));
        $this->actingAs($user)->deleteJson(route('article-photos.destroy', $office))->assertNoContent();
        $this->assertNull($a->fresh()->office_photo_id);
        $this->assertSame($web->id, $a->fresh()->backofficePhoto()->id);
    }

    public function test_units_can_be_removed_safely(): void
    {
        $a = $this->article();
        $a->addUnits(6); // SIL-0001-001 … 006
        $u = fn ($n) => $a->units()->where('code', 'SIL-0001-00'.$n)->first();
        $u(2)->update(['status' => UnitStatus::Retired]);
        $u(3)->update(['status' => UnitStatus::Maintenance]);
        $u(4)->update(['status' => UnitStatus::Rented]);
        $user = User::factory()->create();
        $data = ['category_id' => $a->category_id, 'name' => $a->name, 'rental_price' => 5, 'replacement_price' => 50, 'active' => 1];
        $codes = fn () => $a->units()->pluck('code')->map(fn ($c) => substr($c, -1))->join(',');

        // El formulario ofrece quitar hasta las no alquiladas (5)
        $this->actingAs($user)->get(route('articles.edit', $a))->assertOk()
            ->assertSee('name="remove_units"', false)->assertSee('data-max="5"', false);

        // Se quitan primero de baja y en reparación, luego la disponible de código más alto
        $this->actingAs($user)->put(route('articles.update', $a), $data + ['remove_units' => 3])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Artículo actualizado. Se han quitado 3 unidades.');
        $this->assertSame('1,4,5', $codes());

        // Nunca las alquiladas
        $this->actingAs($user)->put(route('articles.update', $a), $data + ['remove_units' => 3])
            ->assertSessionHasErrors(['remove_units' => 'Solo se pueden quitar 2: las demás están fuera con pedidos.']);
        $this->actingAs($user)->delete(route('units.destroy', $u(4)))->assertSessionHas('error');
        $this->actingAs($user)->put(route('articles.update', $a), $data + ['remove_units' => 1, 'add_units' => 2])->assertSessionHasErrors('remove_units');
        $this->assertSame('1,4,5', $codes());

        // Ni tantas que no lleguen para lo ya reservado (un pedido pagado lleva 3)
        $client = Client::create(['type' => 'individual', 'name' => 'Ana']);
        $o = Order::create(['number' => 'PED-2026-0050', 'client_id' => $client->id, 'status' => OrderStatus::Paid,
            'start_date' => today()->addDays(10), 'end_date' => today()->addDays(12)]);
        $o->lines()->create(['article_id' => $a->id, 'quantity' => 3, 'unit_price' => 1]);
        $this->actingAs($user)->put(route('articles.update', $a), $data + ['remove_units' => 1])
            ->assertSessionHasErrors(['remove_units' => 'Los pedidos ya reservados necesitan hasta 3 a la vez; quitándolas quedarían 2 utilizables.']);
        $this->actingAs($user)->delete(route('units.destroy', $u(1)))->assertSessionHas('error');
        $this->assertSame('1,4,5', $codes());

        // También desde la ficha, de golpe
        $this->actingAs($user)->post(route('articles.units.remove', $a), ['remove' => 1])->assertSessionHasErrors('remove');
        $this->actingAs($user)->get(route('articles.show', $a))->assertSee('Quitar unidades')->assertSee('max="2"', false);

        // Sin ese pedido, cada unidad se puede borrar desde la ficha
        $o->update(['status' => OrderStatus::Cancelled]);
        $this->actingAs($user)->get(route('articles.show', $a))->assertOk()->assertSee('aria-label="Eliminar SIL-0001-001"', false)
            ->assertDontSee('aria-label="Eliminar SIL-0001-004"', false);
        $this->actingAs($user)->delete(route('units.destroy', $u(1)))->assertRedirect(route('articles.show', $a));
        $this->assertSame('4,5', $codes());
        $this->actingAs($user)->post(route('articles.units.remove', $a), ['remove' => 1])->assertSessionHas('status', 'Se ha quitado 1 unidad.');
        $this->assertSame('4', $codes());
    }

    public function test_units_can_be_added_from_the_edit_form(): void
    {
        $a = $this->article();
        $a->addUnits(3);
        $a->units()->first()->update(['status' => UnitStatus::Maintenance]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('articles.edit', $a))->assertOk()
            ->assertSee('Tiene <b>3</b> unidades', false)->assertSee('Disponible: 2')->assertSee('name="add_units"', false)->assertSee('+10');

        $data = ['category_id' => $a->category_id, 'name' => $a->name, 'rental_price' => 5, 'replacement_price' => 50, 'active' => 1];
        $this->actingAs($user)->put(route('articles.update', $a), $data + ['add_units' => 5, 'acquired_at' => '2026-12-01'])
            ->assertRedirect(route('articles.show', $a))->assertSessionHas('status', 'Artículo actualizado. Se han añadido 5 unidades.');
        $this->assertSame(8, $a->units()->count());
        $this->assertSame('2026-12-01', $a->units()->reorder()->orderByDesc('id')->first()->acquired_at->toDateString());
        $this->assertSame($a->reference.'-008', $a->units()->reorder()->orderByDesc('id')->value('code'));

        // Sin añadir nada, todo sigue igual
        $this->actingAs($user)->put(route('articles.update', $a), $data + ['add_units' => 0])->assertSessionHas('status', 'Artículo actualizado.');
        $this->assertSame(8, $a->units()->count());
        $this->actingAs($user)->put(route('articles.update', $a), $data + ['add_units' => 900])->assertSessionHasErrors('add_units');

        // Al crear se usa el mismo apartado
        $this->actingAs($user)->get(route('articles.create'))->assertOk()->assertSee('name="initial_units"', false)->assertSee('Cada unidad es una pieza física');
    }

    public function test_edit_form_shows_thumbnails_and_camera(): void
    {
        Storage::fake('public');
        $a = $this->article();
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('article-photos.store', $a), ['photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]]);
        [$first, $second] = $a->photos()->get()->all();

        // Editar: miniaturas de las fotos que ya tiene, sin formularios anidados y con la cámara del móvil
        $html = $this->actingAs($user)->get(route('articles.edit', $a))->assertOk()
            ->assertSee($first->thumbUrl())->assertSee($second->thumbUrl())
            ->assertSee('2 fotos.')->assertSee('Hacer foto')->assertSee('capture="environment"', false)
            ->assertDontSee('ficha del artículo')->getContent();
        $form = substr($html, strpos($html, '<form class="card"'));
        $form = substr($form, 0, strpos($form, '</form>'));
        $this->assertSame(1, substr_count($form, '<form'), 'Las fotos no deben abrir otro formulario dentro del de edición');
        $this->assertStringNotContainsString('name="photos[]"', $form); // no se envían con «Guardar»

        // Cambiar la principal sin recargar
        $this->actingAs($user)->postJson(route('article-photos.main', $second))->assertNoContent();
        $this->assertSame($second->id, $a->fresh()->mainPhoto->id);

        // Guardar el artículo sigue funcionando
        $this->actingAs($user)->put(route('articles.update', $a), [
            'category_id' => $a->category_id, 'name' => 'Mesa nueva', 'rental_price' => 5, 'replacement_price' => 50, 'active' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Nuevo: zona para elegir o hacer fotos, que se suben al guardar
        $this->actingAs($user)->get(route('articles.create'))->assertOk()
            ->assertSee('name="photos[]"', false)->assertSee('Hacer foto')->assertSee('Añadir fotos');
        $this->actingAs($user)->get(route('articles.show', $a))->assertOk()->assertSee($first->thumbUrl())->assertSee('Hacer foto');
    }
}
