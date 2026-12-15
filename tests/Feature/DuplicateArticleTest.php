<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DuplicateArticleTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_prefills_form_and_copies_photos_without_units(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['is_superadmin' => true]);
        $cat = Category::create(['name' => 'Mesas', 'code' => 'MES']);
        $vip = Client::create(['type' => 'company', 'name' => 'Bodas Sol']);
        $src = Article::create(['category_id' => $cat->id, 'reference' => 'MES-0001', 'name' => 'Mesa larga', 'description' => 'Madera de pino',
            'location' => 'H3-2', 'rental_price' => 100, 'replacement_price' => 500, 'active' => true, 'exclusive' => true]);
        $src->clients()->sync([$vip->id]);
        $src->addUnits(4);
        $this->actingAs($user)->post(route('article-photos.store', $src), ['photos' => [UploadedFile::fake()->image('a.jpg', 800, 600), UploadedFile::fake()->image('b.jpg', 800, 600)]]);
        $src->refresh()->load('photos');
        $src->update(['office_photo_id' => $src->photos->last()->id]);

        $this->actingAs($user)->get(route('articles.show', $src))->assertSee(route('articles.create', ['from' => $src->id]), false);
        $this->actingAs($user)->get(route('articles.create', ['from' => $src->id]))->assertOk()
            ->assertSee('Duplicando')->assertSee('value="Mesa larga (copia)"', false)->assertSee('Madera de pino')
            ->assertSee('Copiar también sus 2 fotos')->assertSee('<option value="'.$vip->id.'" selected', false);

        $this->actingAs($user)->post(route('articles.store'), [
            'category_id' => $cat->id, 'name' => 'Mesa larga roble', 'description' => 'Madera de roble', 'location' => 'H3-2',
            'rental_price' => 120, 'replacement_price' => 600, 'active' => 1, 'exclusive' => 1, 'clients' => [$vip->id],
            'copy_from' => $src->id, 'copy_photos' => 1,
        ])->assertSessionHasNoErrors();

        $copy = Article::where('name', 'Mesa larga roble')->firstOrFail();
        $this->assertSame('MES-0002', $copy->reference);
        $this->assertSame(0, $copy->units()->count());
        $this->assertSame([$vip->id], $copy->clients->pluck('id')->all());
        $this->assertCount(2, $copy->photos);
        foreach ($copy->photos as $p) {
            $this->assertStringStartsWith("articles/{$copy->id}/", $p->path);
            Storage::disk('public')->assertExists([$p->path, $p->thumb_path]);
        }
        $this->assertSame($copy->photos->last()->id, $copy->office_photo_id);
        // El original no cambia
        $this->assertCount(2, $src->fresh()->photos);
        $this->assertSame(4, $src->units()->count());
    }
}
