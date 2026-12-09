<?php

// Direct stock entry from the products list (owner order 2026-12-09):
// clicking the stock number lets the seller TYPE the exact quantity
// (e.g. 5000) instead of clicking + thousands of times. The frontend
// turns the typed target into one delta on the existing adjust
// endpoint; these tests pin the endpoint contract that relies on:
// the delta lands exactly, the ledger records it, the below-zero /
// into-reserved floor refuses, and another shop's product is off
// limits.

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockDirectEntryTest extends TestCase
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

    private function product(int $biz, int $stock, int $reserved = 0): Product
    {
        return Product::create([
            'business_id' => $biz, 'name' => 'Entry Shirt', 'sku' => 'ES-'.$biz.'-'.$stock.'-'.$reserved,
            'price' => 500, 'cost' => 300, 'stock_qty' => $stock, 'reserved_qty' => $reserved, 'is_active' => true,
        ]);
    }

    public function test_a_large_typed_target_lands_in_one_delta(): void
    {
        $seller = $this->seller();
        $p = $this->product(1, 17);

        // The frontend sends target - current as a single delta.
        $res = $this->actingAs($seller)->post("/inventory/products/{$p->id}/adjust", [
            'delta' => 5000 - 17, 'reason' => 'Quick Adjust',
        ]);
        $res->assertSessionHas('success');
        $this->assertSame(5000, (int) $p->fresh()->stock_qty);
        $this->assertDatabaseHas('stock_ledger', [
            'product_id' => $p->id, 'type' => 'adjust_in', 'qty' => 4983,
            'prev_stock' => 17, 'new_stock' => 5000,
        ]);
    }

    public function test_typing_a_lower_number_removes_stock(): void
    {
        $seller = $this->seller();
        $p = $this->product(1, 5000);

        $res = $this->actingAs($seller)->post("/inventory/products/{$p->id}/adjust", [
            'delta' => 120 - 5000, 'reason' => 'Quick Adjust',
        ]);
        $res->assertSessionHas('success');
        $this->assertSame(120, (int) $p->fresh()->stock_qty);
    }

    public function test_the_floor_refuses_below_zero_and_into_reserved(): void
    {
        $seller = $this->seller();
        $p = $this->product(1, 10, reserved: 4);

        $res = $this->actingAs($seller)->post("/inventory/products/{$p->id}/adjust", [
            'delta' => -11, 'reason' => 'Quick Adjust',
        ]);
        $res->assertSessionHas('error');
        $this->assertSame(10, (int) $p->fresh()->stock_qty);

        $res = $this->actingAs($seller)->post("/inventory/products/{$p->id}/adjust", [
            'delta' => -7, 'reason' => 'Quick Adjust',
        ]);
        $res->assertSessionHas('error', 'This adjustment would use stock that is reserved for orders.');
        $this->assertSame(10, (int) $p->fresh()->stock_qty);
    }

    public function test_another_shops_product_cannot_be_adjusted(): void
    {
        $seller = $this->seller(1);
        // Shop 1 needs its own product too, or the store-setup gate
        // redirects the seller before the controller's 403 can fire.
        $this->product(1, 3);
        $p = $this->product(2, 10);

        $this->actingAs($seller)->post("/inventory/products/{$p->id}/adjust", [
            'delta' => 5, 'reason' => 'Quick Adjust',
        ])->assertForbidden();
        $this->assertSame(10, (int) $p->fresh()->stock_qty);
    }
}
