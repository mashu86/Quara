<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductSize;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MoveActiveProductsTest extends TestCase
{
    use RefreshDatabase;

    private Category $tops;
    private Category $dresses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->tops = Category::create(['name' => 'Tops', 'slug' => 'tops', 'status' => 'active']);
        $this->dresses = Category::create(['name' => 'Dresses', 'slug' => 'dresses', 'status' => 'inactive']);
    }

    private function makeProduct(Category $category, float $price, int $stock = 2, array $extra = []): Product
    {
        $product = Product::create($extra + [
            'category_id' => $category->id, 'name' => 'Item ' . $price, 'price' => $price,
            'final_price' => $price, 'status' => 'active',
        ]);
        $product->categories()->attach($category->id);
        ProductSize::create(['product_id' => $product->id, 'size' => 'M', 'stock' => $stock]);

        return $product;
    }

    private function newCategory(array $filters = []): array
    {
        return $filters + ['name' => 'Under 500', 'text_color' => '#ffffff', 'status' => 'active', 'source_status' => 'all'];
    }

    public function test_page_and_menu_load(): void
    {
        $this->get(route('admin.categories.move-products'))->assertOk()
            ->assertSee('Move Active Products')
            ->assertSee('Inactive categories');
    }

    public function test_only_matched_available_products_move_and_the_rest_stay(): void
    {
        $cheap = $this->makeProduct($this->tops, 300);
        $expensive = $this->makeProduct($this->tops, 900);
        $sold = $this->makeProduct($this->tops, 350, 0);
        $booked = $this->makeProduct($this->tops, 400, 2, ['booked_by' => 'Customer']);
        $otherCategory = $this->makeProduct($this->dresses, 200);

        $this->getJson(route('admin.categories.move-products.preview', [
            'source_category_ids' => [$this->tops->id], 'min_price' => 100, 'max_price' => 500,
        ]))->assertOk()->assertJsonPath('count', 1);

        $this->post(route('admin.categories.move-products.store'), $this->newCategory([
            'source_category_ids' => [$this->tops->id], 'min_price' => 100, 'max_price' => 500,
        ]))->assertRedirect(route('admin.categories.index'));

        $new = Category::where('name', 'Under 500')->firstOrFail();
        $this->assertSame($new->id, $cheap->fresh()->category_id);
        $this->assertSame([$new->id], $cheap->fresh()->categories->pluck('id')->all());

        foreach ([$expensive, $sold, $booked] as $stays) {
            $this->assertSame($this->tops->id, $stays->fresh()->category_id);
        }
        $this->assertSame($this->dresses->id, $otherCategory->fresh()->category_id);
    }

    public function test_status_filter_limits_source_categories(): void
    {
        $active = $this->makeProduct($this->tops, 300);
        $inactive = $this->makeProduct($this->dresses, 300);

        $this->post(route('admin.categories.move-products.store'), $this->newCategory(['source_status' => 'inactive']))
            ->assertRedirect(route('admin.categories.index'));

        $new = Category::where('name', 'Under 500')->firstOrFail();
        $this->assertSame($new->id, $inactive->fresh()->category_id);
        $this->assertSame($this->tops->id, $active->fresh()->category_id);
    }

    public function test_nothing_is_created_when_no_product_matches(): void
    {
        $this->makeProduct($this->tops, 900);

        $this->post(route('admin.categories.move-products.store'), $this->newCategory(['max_price' => 100]))
            ->assertSessionHasErrors('source_category_ids');
        $this->assertFalse(Category::where('name', 'Under 500')->exists());
    }
}
