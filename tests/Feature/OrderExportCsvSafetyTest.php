<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\User;
use App\Services\TokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrderExportCsvSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function sellerWithOrder(): array
    {
        $biz = Business::create([
            'public_id' => 'SN-CSVTEST',
            'name' => 'CSV Test Shop',
            'status' => 'approved',
        ]);
        $pack = PointPack::create([
            'name' => 'Test Pack',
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

        $order = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'OB901',
            'customer_name' => '=CMD|calc বাংলা কাস্টমার',
            'customer_phone' => '01755001122',
            'customer_address' => '+SUM(1+1) উত্তরা, ঢাকা',
            'district' => 'Dhaka',
            'source' => 'Facebook',
            'status' => 'Pending',
            'subtotal' => 200,
            'discount' => 0,
            'delivery_charge' => 60,
            'advance' => 0,
            'grand_total' => 260,
        ]);

        return [$user, $order, $biz];
    }

    public function test_orders_export_includes_utf8_bom_and_sanitizes_formulas(): void
    {
        [$user] = $this->sellerWithOrder();

        $res = $this->actingAs($user)->get('/orders/export');
        $res->assertOk();
        $csv = $res->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'Orders export must start with UTF-8 BOM');
        $this->assertStringContainsString("'=CMD|calc", $csv, 'Formula cell starting with = must be prefixed with apostrophe');
        $this->assertStringContainsString("'+SUM(1+1)", $csv, 'Formula cell starting with + must be prefixed with apostrophe');
        $this->assertStringContainsString('বাংলা কাস্টমার', $csv);
    }

    public function test_orders_dashboard_export_includes_utf8_bom_and_sanitizes_formulas(): void
    {
        [$user] = $this->sellerWithOrder();

        $res = $this->actingAs($user)->get('/orders/dashboard/export');
        $res->assertOk();
        $csv = $res->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'Dashboard export must start with UTF-8 BOM');
        $this->assertStringContainsString("'=CMD|calc", $csv);
    }

    public function test_pos_orders_today_boundary_respects_asia_dhaka_midnight(): void
    {
        [$user, , $biz] = $this->sellerWithOrder();

        // 2026-12-26 23:55 Asia/Dhaka == 2026-12-26 17:55 UTC
        $lateNightUtc = Carbon::create(2026, 12, 26, 23, 55, 0, 'Asia/Dhaka')->utc();
        // 2026-12-27 00:05 Asia/Dhaka == 2026-12-26 18:05 UTC (same UTC day, NEXT Dhaka day!)
        $earlyNextUtc = Carbon::create(2026, 12, 27, 0, 5, 0, 'Asia/Dhaka')->utc();

        $o1 = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'OB902',
            'customer_name' => 'Late Night POS',
            'customer_phone' => '01755002211',
            'source' => 'POS',
            'status' => 'Delivered',
            'subtotal' => 500,
            'grand_total' => 500,
            'advance' => 500,
            'payment_method' => 'Cash',
        ]);
        $o2 = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'OB903',
            'customer_name' => 'After Midnight POS',
            'customer_phone' => '01755002212',
            'source' => 'POS',
            'status' => 'Delivered',
            'subtotal' => 700,
            'grand_total' => 700,
            'advance' => 700,
            'payment_method' => 'Cash',
        ]);

        DB::table('orders')->where('id', $o1->id)->update(['created_at' => $lateNightUtc]);
        DB::table('orders')->where('id', $o2->id)->update(['created_at' => $earlyNextUtc]);

        Carbon::setTestNow(Carbon::create(2026, 12, 27, 0, 10, 0, 'Asia/Dhaka'));
        try {
            $this->actingAs($user)
                ->get('/orders/pos')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('summary.today_orders', 1)
                    ->where('summary.today_sales', 700)
                );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_deleted_order_with_product_item_restores_without_500_error(): void
    {
        [$user, $order, $biz] = $this->sellerWithOrder();
        $product = \App\Models\Product::create([
            'business_id' => $biz->id,
            'name' => 'Restore Test Tee',
            'sku' => 'RESTORE-TEE-1',
            'type' => 'single',
            'price' => 200,
            'cost' => 100,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        \App\Models\OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'qty' => 2,
            'price' => 200,
            'cost' => 100,
        ]);

        // Approve (reserve 2), then delete (release 2), then restore (re-reserve 2, no 500, no extra point!)
        $this->actingAs($user)->post("/orders/{$order->id}/approve")->assertRedirect();
        $this->assertEquals(2, $product->fresh()->reserved_qty);

        $this->actingAs($user)->delete("/orders/{$order->id}", ['reason' => 'Mistake'])->assertRedirect();
        $this->assertEquals(0, $product->fresh()->reserved_qty);
        $this->assertNull(Order::find($order->id));

        $log = \App\Models\DeletionLog::where('business_id', $biz->id)->latest('id')->firstOrFail();
        $walletBefore = (int) DB::table('business_wallets')->where('business_id', $biz->id)->value('balance');

        $this->actingAs($user)->post("/settings/deletion-logs/{$log->id}/restore")->assertRedirect()->assertSessionHas('success');

        $restored = Order::where('business_id', $biz->id)->where('invoice_no', 'OB901')->first();
        $this->assertNotNull($restored);
        $this->assertEquals(2, $product->fresh()->reserved_qty);
        $this->assertEquals($walletBefore, (int) DB::table('business_wallets')->where('business_id', $biz->id)->value('balance'));
    }
}
