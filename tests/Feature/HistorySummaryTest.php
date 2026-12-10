<?php

// Pre-connect history (owner order 2026-12-10): orders imported from
// the seller's store from BEFORE connecting to Scalenow Bd are marked
// is_history. Dashboard numbers count only post-connect activity; the
// history shows as one small summary card.

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\DashboardStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HistorySummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            'id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Pre-connect history: big old numbers that must not pollute
        // the dashboard.
        Order::create(['business_id' => 1, 'invoice_no' => 'OB1', 'source' => 'WEB',
            'customer_name' => 'Old', 'customer_phone' => '01711111111',
            'status' => 'Delivered', 'grand_total' => 100000, 'is_history' => true,
            'created_at' => now()->subDays(60), 'approved_at' => now()->subDays(60)]);
        Order::create(['business_id' => 1, 'invoice_no' => 'OB2', 'source' => 'WEB',
            'customer_name' => 'Old', 'customer_phone' => '01711111111',
            'status' => 'Returned', 'grand_total' => 5000, 'is_history' => true,
            'created_at' => now()->subDays(50), 'approved_at' => now()->subDays(50)]);
        Order::create(['business_id' => 1, 'invoice_no' => 'OB3', 'source' => 'WEB',
            'customer_name' => 'Old', 'customer_phone' => '01711111111',
            'status' => 'Cancelled', 'grand_total' => 7000, 'is_history' => true,
            'created_at' => now()->subDays(40)]);
        // Post-connect: the only order the dashboard may count.
        Order::create(['business_id' => 1, 'invoice_no' => 'OB4', 'source' => 'WEB',
            'customer_name' => 'New', 'customer_phone' => '01722222222',
            'status' => 'Delivered', 'grand_total' => 2000,
            'created_at' => now(), 'approved_at' => now()]);
    }

    public function test_dashboard_counts_only_post_connect_orders(): void
    {
        $stats = app(DashboardStatsService::class);
        $today = now('Asia/Dhaka')->toDateString();
        $my = $stats->myDashboard(1, $today, 'approved', $today);

        $this->assertSame(1, $my['kpis']['orders']['value']);
        $this->assertSame(2000.0, $my['kpis']['revenue']['value']);
        $this->assertSame(2000.0, $my['revenue_all_time']);
    }

    public function test_history_summary_card_aggregates_pre_connect_orders(): void
    {
        $summary = app(DashboardStatsService::class)->historySummary(1);

        $this->assertSame(3, $summary['orders']);
        $this->assertSame(105000.0, $summary['booked_value']); // Cancelled excluded
        $this->assertSame(1, $summary['delivered']);
        $this->assertSame(100000.0, $summary['revenue']);
        $this->assertSame(1, $summary['returned']);
        $this->assertSame(1, $summary['cancelled']);
    }

    public function test_dashboard_page_carries_the_history_summary(): void
    {
        $owner = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
        $this->actingAs($owner)->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('history.orders', 3)
                ->where('history.revenue', 100000));
    }
}
