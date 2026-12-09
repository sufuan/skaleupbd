<?php

// Dashboard date RANGE (owner order 2026-12-09): the dashboard date
// control is a from/to range, not a single day. Every date-sensitive
// block reads the same range, and each "Previous" figure is the
// equal-length window immediately before it. A lone day still works
// (a one-day range), which keeps the old ?day= links and callers valid.

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\DashboardStatsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardDateRangeTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Range Shop', 'public_id' => 'biz_public_range', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    /** An order placed at Dhaka noon on the given Dhaka date. */
    private function orderOn(string $dhakaDate, int $total = 1000): Order
    {
        $this->seq++;
        $noon = Carbon::parse($dhakaDate.' 12:00', 'Asia/Dhaka')->utc();

        return Order::create([
            'business_id' => 1, 'invoice_no' => 'RG'.(7000 + $this->seq),
            'customer_name' => 'Range Customer', 'customer_phone' => '01711111111',
            'source' => 'WEB', 'status' => 'Delivered', 'grand_total' => $total,
            'created_at' => $noon, 'updated_at' => $noon, 'approved_at' => $noon,
        ]);
    }

    private function seedOrders(): void
    {
        // Range under test: 2026-11-25 .. 2026-12-01 (7 days).
        $this->orderOn('2026-11-25');
        $this->orderOn('2026-11-25');
        $this->orderOn('2026-12-01');
        // Previous equal-length window: 2026-11-18 .. 2026-11-24.
        $this->orderOn('2026-11-24');
        // Outside both windows.
        $this->orderOn('2026-11-10');
    }

    public function test_my_dashboard_counts_the_whole_range_and_compares_the_previous_window(): void
    {
        $this->seedOrders();
        $stats = app(DashboardStatsService::class)->myDashboard(1, '2026-11-25', 'created', '2026-12-01');

        $this->assertSame('2026-11-25', $stats['from']);
        $this->assertSame('2026-12-01', $stats['to']);
        $this->assertSame(7, $stats['days']);
        $this->assertSame('25 Nov – 1 Dec', $stats['range_short']);
        $this->assertSame('2026-11-18', $stats['prev_from']);
        $this->assertSame('2026-11-24', $stats['prev_to']);

        $this->assertSame(3, $stats['kpis']['orders']['value']);
        $this->assertSame(1, $stats['kpis']['orders']['prev']);
        $this->assertSame(3000.0, $stats['kpis']['revenue']['value']);
        $this->assertSame(1000.0, $stats['kpis']['revenue']['prev']);

        // One bar per day across the range.
        $this->assertCount(7, $stats['web_series']);
        $this->assertSame(2, $stats['web_series'][0]['web']);
        $this->assertSame(1, $stats['web_series'][6]['web']);
    }

    public function test_overview_and_activity_read_the_same_range(): void
    {
        $this->seedOrders();
        $svc = app(DashboardStatsService::class);

        $ov = $svc->overview(1, '2026-11-25', '2026-12-01');
        $this->assertSame(3, $ov['received']);
        $this->assertSame(3000.0, $ov['revenue']);
        $this->assertSame(1000.0, $ov['revenue_prev']);

        $act = $svc->activity(1, '2026-11-25', '2026-12-01');
        $this->assertSame(3, $act['created_day']);
        $this->assertSame(3, $act['web_day']);
    }

    public function test_a_single_day_still_behaves_like_the_old_dashboard(): void
    {
        $this->seedOrders();
        $stats = app(DashboardStatsService::class)->myDashboard(1, '2026-11-25', 'created');

        $this->assertSame(1, $stats['days']);
        $this->assertSame('2026-11-25', $stats['to']);
        $this->assertSame(2, $stats['kpis']['orders']['value']);
        $this->assertSame(1, $stats['kpis']['orders']['prev'], 'previous is the day before');
    }

    public function test_dashboard_route_accepts_from_to_and_the_legacy_day_param(): void
    {
        $this->seedOrders();
        $seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);

        $this->actingAs($seller)->get('/dashboard?from=2026-11-25&to=2026-12-01')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('my.from', '2026-11-25')
                ->where('my.to', '2026-12-01')
                ->where('my.kpis.orders.value', 3));

        $this->actingAs($seller)->get('/dashboard?day=2026-11-25')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('my.from', '2026-11-25')
                ->where('my.to', '2026-11-25'));
    }

    public function test_dashboard_route_swaps_a_reversed_range_and_clamps_the_future(): void
    {
        $this->seedOrders();
        $seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
        $today = now('Asia/Dhaka')->toDateString();

        $this->actingAs($seller)->get('/dashboard?from=2026-12-01&to=2026-11-25')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('my.from', '2026-11-25')
                ->where('my.to', '2026-12-01'));

        $this->actingAs($seller)->get('/dashboard?from=2999-01-01&to=2999-01-31')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('my.to', $today)
                ->where('my.from', $today));
    }
}
