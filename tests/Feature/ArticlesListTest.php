<?php

namespace Tests\Feature;

use App\Enums\UnitStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArticlesListTest extends TestCase
{
    use RefreshDatabase;

    public function test_back_from_an_article_returns_to_the_same_page_and_filters(): void
    {
        $user = User::factory()->create(['is_superadmin' => true]);
        $cat = Category::create(['name' => 'Sillas', 'code' => 'SIL']);
        $a = Article::create(['category_id' => $cat->id, 'reference' => 'SIL-0030', 'name' => 'Silla 30', 'rental_price' => 5, 'replacement_price' => 50, 'active' => true]);

        $this->actingAs($user)->get(route('articles.index', ['page' => 2, 'category' => $cat->id]))->assertOk();

        // Tras editar y guardar, la ficha vuelve al listado por donde íbamos, a la altura del artículo
        $html = $this->actingAs($user)->get(route('articles.show', $a))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="back-link" href="[^"]*articles\?[^"]*page=2[^"]*#art-'.$a->id.'"/', $html);
        $this->assertStringContainsString('category='.$cat->id, $html);
        $this->actingAs($user)->get(route('articles.index'))->assertSee('id="art-'.$a->id.'"', false);
    }

    public function test_orders_and_clients_also_remember_their_list(): void
    {
        $user = User::factory()->create(['is_superadmin' => true]);
        $client = Client::create(['type' => 'individual', 'name' => 'Ana Pérez']);

        $this->actingAs($user)->get(route('clients.index'))->assertSee('id="cli-'.$client->id.'"', false);
        $this->actingAs($user)->get(route('clients.index', ['page' => 3, 'q' => 'ana']))->assertOk();
        $this->actingAs($user)->get(route('clients.show', $client))
            ->assertSee('page=3', false)->assertSee('#cli-'.$client->id.'"', false);

        $this->actingAs($user)->get(route('orders.index', ['page' => 2, 'all' => 1]))->assertOk();
        $this->actingAs($user)->get(route('orders.create'))->assertOk(); // la ficha nueva no rompe el recuerdo
        $this->assertStringContainsString('page=2', session('orders.list'));
    }

    public function test_filter_articles_without_location(): void
    {
        $user = User::factory()->create(['is_superadmin' => true]);
        $cat = Category::create(['name' => 'Mesas', 'code' => 'MES']);
        foreach ([['MES-0001', 'Mesa ubicada', 'H3-2', false], ['MES-0002', 'Mesa sin sitio', null, false], ['MES-0003', 'Mesa vacía', '', false], ['MES-0004', 'Lote combinado', null, true]] as [$ref, $name, $loc, $bundle]) {
            Article::create(['category_id' => $cat->id, 'reference' => $ref, 'name' => $name, 'location' => $loc, 'is_bundle' => $bundle, 'rental_price' => 1, 'replacement_price' => 1, 'active' => true]);
        }

        $this->actingAs($user)->get(route('articles.index', ['no_location' => 1]))->assertOk()
            ->assertSee('Mesa sin sitio')->assertSee('Mesa vacía')->assertSee('Quedan 2 artículos sin localizador')
            ->assertDontSee('Mesa ubicada')->assertDontSee('Lote combinado');
    }

    public function test_filter_by_location_and_print_its_labels(): void
    {
        $user = User::factory()->create(['is_superadmin' => true]);
        $cat = Category::create(['name' => 'Mesas', 'code' => 'MES']);
        $make = fn ($ref, $name, $loc) => Article::create(['category_id' => $cat->id, 'reference' => $ref, 'name' => $name, 'location' => $loc, 'rental_price' => 1, 'replacement_price' => 1, 'active' => true]);
        $make('MES-0001', 'Mesa hueco diez', 'H10-1');
        $b = $make('MES-0002', 'Mesa balda dos', 'H3-2');
        $make('MES-0003', 'Mesa balda uno', 'B1-1, h3-1');
        $make('MES-0004', 'Mesa cara G', 'G3-1');
        $b->addUnits(3);
        $b->units()->first()->update(['status' => UnitStatus::Retired]);

        $this->assertTrue(Article::locationMatches('B1 -suelo', 'b1'));
        $this->assertFalse(Article::locationMatches('H30-1', 'H3'));

        $res = $this->actingAs($user)->get(route('articles.index', ['loc' => 'h3']))->assertOk()
            ->assertSee('2 artículos')->assertDontSee('Mesa hueco diez')->assertDontSee('Mesa cara G')
            ->assertSee(route('articles.location-labels', ['loc' => 'h3']), false);
        // En el orden del almacén: H3-1 antes que H3-2
        $this->assertLessThan(strpos($res->getContent(), 'Mesa balda dos'), strpos($res->getContent(), 'Mesa balda uno'));
        $this->actingAs($user)->get(route('articles.index', ['loc' => 'H']))->assertSee('3 artículos')->assertSee('<option value="H10">', false);

        $pdf = $this->actingAs($user)->get(route('articles.location-labels', ['loc' => 'H3-2']));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(2, preg_match_all('#/Type\s*/Page\b#', $pdf->getContent()));
        $this->actingAs($user)->get(route('articles.location-labels', ['loc' => 'Z9']))->assertNotFound();
    }
}
