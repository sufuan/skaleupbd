<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderStockLockConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function sellerSetup(): array
    {
        $biz = Business::create([
            'public_id' => 'SN-LOCKTEST',
            'name' => 'Lock Test Shop',
            'status' => 'approved',
        ]);
        $pack = PointPack::create([
            'name' => 'Lock Pack',
            'price_bdt' => 500,
            'credits' => 100,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => [],
        ]);
        app(TokenService::class)->purchase($biz->id, $pack->id, 500, 'test', null, null);

        $user = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
        ]);

        return [$user, $biz];
    }

    public function test_pos_sale_locks_product_row_for_update_and_prevents_oversell(): void
    {
        [$user, $biz] = $this->sellerSetup();
        $product = Product::create([
            'business_id' => $biz->id,
            'name' => 'Last Unit Watch',
            'sku' => 'LOCK-WATCH-01',
            'type' => 'single',
            'price' => 1234.50,
            'cost' => 700,
            'stock_qty' => 1,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        DB::enableQueryLog();
        $r1 = $this->actingAs($user)->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 1234.50]],
            'customer_name' => 'Buyer 1',
            'customer_phone' => '01788001111',
        ]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $r1->assertStatus(201);
        $this->assertEquals(0, $product->fresh()->stock_qty);

        // Verify the shortage check re-read the product row inside the transaction (FOR UPDATE on MySQL)
        $reReadProduct = collect($queries)->contains(function ($q) use ($product) {
            return str_contains(strtolower($q['query']), 'from "products"')
                && str_contains(strtolower($q['query']), 'order by "id" asc')
                && in_array($product->id, $q['bindings'] ?? [], false);
        });
        $this->assertTrue($reReadProduct, 'Shortage check must re-read target product rows inside transaction with deterministic orderBy(id) lock');

        // Second sale for the last unit MUST be rejected with 422 and never push stock below 0
        $r2 = $this->actingAs($user)->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 1234.50]],
            'customer_name' => 'Buyer 2',
            'customer_phone' => '01788002222',
        ]);
        $r2->assertStatus(422);
        $this->assertEquals(0, $product->fresh()->stock_qty);
    }

    public function test_pos_sale_locks_variant_row_for_update_and_prevents_oversell(): void
    {
        [$user, $biz] = $this->sellerSetup();
        $product = Product::create([
            'business_id' => $biz->id,
            'name' => 'Variant Shirt',
            'sku' => 'LOCK-SHIRT-01',
            'type' => 'single',
            'price' => 500,
            'cost' => 300,
            'stock_qty' => 1,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'business_id' => $biz->id,
            'product_id' => $product->id,
            'name' => 'Black / L',
            'sku' => 'LOCK-SHIRT-BL',
            'price' => 500,
            'cost' => 300,
            'stock_qty' => 1,
            'reserved_qty' => 0,
        ]);

        $this->actingAs($user)->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 500]],
        ])->assertStatus(201);

        $this->actingAs($user)->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 500]],
        ])->assertStatus(422);

        $this->assertEquals(0, $variant->fresh()->stock_qty);
    }
}
