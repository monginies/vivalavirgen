<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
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
}
