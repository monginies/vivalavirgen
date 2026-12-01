<?php

namespace Tests\Feature;

use App\Enums\UnitStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\User;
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
