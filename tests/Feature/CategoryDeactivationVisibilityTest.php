<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductSize;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryDeactivationVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Product $available;
    private Product $soldOut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->category = Category::create(['name' => 'Seasonal', 'slug' => 'seasonal', 'status' => 'active', 'show_in_collection' => true]);
        $this->available = $this->makeProduct('Available Top', 3);
        $this->soldOut = $this->makeProduct('Sold Top', 0);
    }

    private function makeProduct(string $name, int $stock): Product
    {
        $product = Product::create(['category_id' => $this->category->id, 'name' => $name, 'price' => 100, 'status' => 'active']);
        ProductSize::create(['product_id' => $product->id, 'size' => 'M', 'stock' => $stock]);

        return $product;
    }

    private function listedIds(): array
    {
        return Product::active()->visibleInCollection()->pluck('id')->all();
    }

    public function test_preview_lists_products_with_availability(): void
    {
        $this->getJson(route('admin.categories.deactivation-preview', $this->category))
            ->assertOk()
            ->assertJsonPath('counts.total', 2)
            ->assertJsonPath('counts.available', 1);
    }

    public function test_show_all_is_the_default_and_keeps_every_product_listed(): void
    {
        $this->postJson(route('admin.categories.toggle-status', $this->category))->assertJsonPath('status', 'inactive');

        $this->assertEqualsCanonicalizing([$this->available->id, $this->soldOut->id], $this->listedIds());
        $this->assertNull($this->available->fresh()->category_id);
    }

    public function test_available_only_hides_sold_products(): void
    {
        $this->postJson(route('admin.categories.toggle-status', $this->category), ['client_visibility' => 'available_only'])->assertOk();

        $this->assertSame([$this->available->id], $this->listedIds());
        $this->assertSame('active', $this->soldOut->fresh()->status);
    }

    public function test_hide_all_hides_every_product_until_category_is_activated_again(): void
    {
        $this->postJson(route('admin.categories.toggle-status', $this->category), ['client_visibility' => 'hide_all'])->assertOk();
        $this->assertSame([], $this->listedIds());
        $this->assertSame('active', $this->available->fresh()->status);

        $this->postJson(route('admin.categories.toggle-status', $this->category))->assertJsonPath('status', 'active');
        $this->assertCount(2, $this->listedIds());
    }

    public function test_offer_category_can_be_toggled_from_category_list_without_detaching_products(): void
    {
        $offer = Category::create([
            'name' => 'Combo Deal', 'slug' => 'combo-deal', 'status' => 'inactive',
            'is_offer_category' => true, 'offer_type' => 'combo', 'is_combo_offer' => true,
            'min_count' => 2, 'combo_price' => 150, 'is_active_offer' => false,
        ]);
        $this->available->update(['combo_category_id' => $offer->id]);

        $this->postJson(route('admin.categories.toggle-status', $offer))->assertOk()->assertJsonPath('status', 'active');
        $this->assertTrue($offer->fresh()->is_active_offer);

        $this->postJson(route('admin.categories.toggle-status', $offer))->assertOk()->assertJsonPath('status', 'inactive');
        $this->assertFalse($offer->fresh()->is_active_offer);
        $this->assertSame($offer->id, $this->available->fresh()->combo_category_id);
    }

    public function test_offer_category_deactivation_can_hide_products_and_shows_the_choice_in_the_list(): void
    {
        $offer = Category::create([
            'name' => 'Combo Deal', 'slug' => 'combo-deal', 'status' => 'active',
            'is_offer_category' => true, 'offer_type' => 'combo', 'is_combo_offer' => true,
            'min_count' => 2, 'combo_price' => 150, 'is_active_offer' => true,
        ]);
        $this->available->update(['combo_category_id' => $offer->id]);

        $this->postJson(route('admin.categories.toggle-status', $offer), ['client_visibility' => 'hide_all'])
            ->assertOk()
            ->assertJsonPath('status', 'inactive')
            ->assertJsonPath('client_visibility_label', 'Products hidden');
        $this->assertNotContains($this->available->id, $this->listedIds());
        $this->assertSame($offer->id, $this->available->fresh()->combo_category_id);

        $this->get(route('admin.categories.index'))->assertOk()->assertSee('Products hidden');

        $this->postJson(route('admin.categories.toggle-status', $offer))->assertJsonPath('status', 'active');
        $this->assertContains($this->available->id, $this->listedIds());
        $this->assertNull($offer->fresh()->inactive_client_visibility);
    }

    public function test_edit_form_applies_the_chosen_mode(): void
    {
        $this->put(route('admin.categories.update', $this->category), [
            'name' => 'Seasonal', 'text_color' => '#ffffff', 'status' => 'inactive', 'client_visibility' => 'hide_all',
        ])->assertRedirect(route('admin.categories.index'));

        $this->assertSame([], $this->listedIds());
    }
}
