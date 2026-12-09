<?php

// POS barcode support (owner order 2026-12-09): a product carries the
// barcode printed on its packet; the POS page exposes it (and variant
// SKUs) so the counter scan box can resolve a scan to a product. One
// barcode may point at only one product per shop.

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PosBarcodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function seller(int $biz = 1): User
    {
        return User::factory()->create(['business_id' => $biz, 'is_owner' => true]);
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Packet Rice 5kg',
            'sku' => 'RICE-5',
            'barcode' => '8940001234567',
            'price' => 650,
            'cost' => 600,
            'stock_qty' => 5,
            'type' => 'single',
            'manage_stock' => true,
            'is_active' => true,
        ], $over);
    }

    public function test_barcode_is_saved_on_product_create(): void
    {
        // A first product made directly opens the store-setup gate
        // (trading activity), so the form POST below can run.
        Product::create(['business_id' => 1, 'name' => 'Seed', 'sku' => 'SEED-1', 'price' => 10, 'stock_qty' => 1, 'is_active' => true]);

        $this->actingAs($this->seller())
            ->post('/inventory/products', $this->payload())
            ->assertRedirect(route('inventory.products'));

        $this->assertSame('8940001234567', Product::where('business_id', 1)->where('sku', 'RICE-5')->first()->barcode);
    }

    public function test_duplicate_barcode_in_the_same_shop_is_rejected(): void
    {
        Product::create(['business_id' => 1, 'name' => 'First', 'sku' => 'F-1', 'barcode' => '8940001234567', 'price' => 10, 'stock_qty' => 1, 'is_active' => true]);

        $this->actingAs($this->seller())
            ->post('/inventory/products', $this->payload())
            ->assertSessionHasErrors('barcode');

        $this->assertSame(1, Product::where('business_id', 1)->count());
    }

    public function test_the_same_barcode_in_another_shop_is_allowed(): void
    {
        Product::create(['business_id' => 2, 'name' => 'Other Shop Item', 'sku' => 'O-1', 'barcode' => '8940001234567', 'price' => 10, 'stock_qty' => 1, 'is_active' => true]);
        Product::create(['business_id' => 1, 'name' => 'Seed', 'sku' => 'SEED-1', 'price' => 10, 'stock_qty' => 1, 'is_active' => true]);

        $this->actingAs($this->seller(1))
            ->post('/inventory/products', $this->payload())
            ->assertRedirect(route('inventory.products'));

        $this->assertSame('8940001234567', Product::where('business_id', 1)->where('sku', 'RICE-5')->first()->barcode);
    }

    public function test_barcode_can_be_changed_and_cleared_on_update(): void
    {
        $p = Product::create(['business_id' => 1, 'name' => 'Oil 1L', 'sku' => 'OIL-1', 'barcode' => '111', 'price' => 180, 'stock_qty' => 3, 'is_active' => true]);
        $seller = $this->seller();

        $this->actingAs($seller)
            ->patch("/inventory/products/{$p->id}", $this->payload(['name' => 'Oil 1L', 'sku' => 'OIL-1', 'barcode' => '222', 'stock_qty' => 3]))
            ->assertSessionHasNoErrors();
        $this->assertSame('222', $p->fresh()->barcode);

        // Keeping the same barcode on the same product is not a dupe.
        $this->actingAs($seller)
            ->patch("/inventory/products/{$p->id}", $this->payload(['name' => 'Oil 1L', 'sku' => 'OIL-1', 'barcode' => '222', 'stock_qty' => 3]))
            ->assertSessionHasNoErrors();

        $this->actingAs($seller)
            ->patch("/inventory/products/{$p->id}", $this->payload(['name' => 'Oil 1L', 'sku' => 'OIL-1', 'barcode' => '', 'stock_qty' => 3]))
            ->assertSessionHasNoErrors();
        $this->assertNull($p->fresh()->barcode);
    }

    public function test_a_copy_does_not_inherit_the_barcode(): void
    {
        $p = Product::create(['business_id' => 1, 'name' => 'Soap', 'sku' => 'SOAP-1', 'barcode' => '999', 'price' => 60, 'stock_qty' => 2, 'is_active' => true]);

        $this->actingAs($this->seller())->post("/inventory/products/{$p->id}/copy");

        $copy = Product::where('business_id', 1)->where('id', '!=', $p->id)->first();
        $this->assertNotNull($copy);
        $this->assertNull($copy->barcode);
    }

    public function test_pos_page_exposes_barcode_and_variant_sku_for_scanning(): void
    {
        $p = Product::create(['business_id' => 1, 'name' => 'T-Shirt', 'sku' => 'TS-1', 'barcode' => '555', 'price' => 550, 'stock_qty' => 0, 'is_active' => true]);
        ProductVariant::create(['business_id' => 1, 'product_id' => $p->id, 'name' => 'Size: L', 'sku' => 'TS-1-L', 'price' => 550, 'stock_qty' => 4]);

        $this->actingAs($this->seller())
            ->get('/pos')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Pos/Index')
                ->where('products.0.barcode', '555')
                ->where('products.0.sku', 'TS-1')
                ->where('products.0.variants.0.sku', 'TS-1-L')
            );
    }
}
