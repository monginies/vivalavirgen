<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeaturedCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_featured_category_shows_as_full_width_banner(): void
    {
        $user = User::factory()->create(['is_superadmin' => true]);
        $est = Category::create(['name' => 'Estaciones', 'code' => 'EST', 'description' => 'Rincones montados', 'visible' => true, 'sort' => 0]);
        Category::create(['name' => 'Sillas', 'code' => 'SIL', 'visible' => true, 'sort' => 1]);

        // Sin destacar: tarjeta normal
        $this->get(route('portal.home'))->assertOk()->assertDontSee('pt-banner', false);

        $this->actingAs($user)->put(route('categories.update', $est), [
            'name' => 'Estaciones', 'code' => 'EST', 'description' => 'Rincones montados', 'visible' => 1, 'featured' => 1, 'sort' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($est->fresh()->featured);
        $this->actingAs($user)->get(route('categories.index'))->assertSee('Destacada');
        $this->actingAs($user)->get(route('categories.edit', $est))->assertSee('Destacar en la web');

        $html = $this->get(route('portal.home'))->assertOk()->assertSee('Rincones montados')->getContent();
        $this->assertSame(1, substr_count($html, 'class="pt-coll pt-banner"'));
        $this->assertLessThan(strpos($html, 'class="pt-coll" href'), strpos($html, 'class="pt-coll pt-banner"'));

        // Quitarlo
        $this->actingAs($user)->put(route('categories.update', $est), [
            'name' => 'Estaciones', 'code' => 'EST', 'visible' => 1, 'featured' => 0, 'sort' => 0,
        ]);
        $this->assertFalse($est->fresh()->featured);
        $this->get(route('portal.home'))->assertDontSee('pt-banner', false);
    }
}
