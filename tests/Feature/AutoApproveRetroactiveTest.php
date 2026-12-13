<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\SuccessRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Pending order whose refreshed rate meets threshold auto-approves. */
class AutoApproveRetroactiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_refresh_auto_approves_pending_order_at_threshold(): void
    {
        DB::table('businesses')->insert([
            'id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        User::factory()->create(['business_id' => 1, 'is_owner' => true]);
        foreach (range(1, 3) as $i) {
            Order::create([
                'business_id' => 1, 'invoice_no' => "OB{$i}",
                'customer_name' => 'Good Customer', 'customer_phone' => '01712345678',
                'status' => 'Delivered', 'grand_total' => 500,
            ]);
        }
        $pending = Order::create([
            'business_id' => 1, 'invoice_no' => 'OB99',
            'customer_name' => 'Good Customer', 'customer_phone' => '01712345678',
            'status' => 'Pending', 'grand_total' => 500,
            'fraud_rate' => null, 'fraud_verdict' => 'not_checked',
        ]);

        app(SuccessRateService::class)->refreshOrderSnapshot($pending);

        $this->assertSame('Processing', $pending->fresh()->status);
        $this->assertSame(100, (int) $pending->fresh()->fraud_rate);
    }
}
