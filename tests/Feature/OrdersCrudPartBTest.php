<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CallLog;
use App\Models\Customer;
use App\Models\IpPhoneBlock;
use App\Models\Order;
use App\Models\OrderActivity;
use App\Models\OrderItem;
use App\Models\OrderSource;
use App\Models\OrderStatusHistory;
use App\Models\PointPack;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\RouteRegistry;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Orders tools CRUD gate (Part B): AutoPick, AutoCall, BlockList,
 * Preorders, Orders Dashboard + export, SuperEdit.
 *
 * Payloads and prop names are the redesign JSX's own (read-only check):
 * e.g. Dashboard sends the source LABEL and payment_status
 * cod|advance|paid, BlockList sends expires_days as a string, AutoCall
 * logs {order_id, phone, outcome, minutes}. Seller + platform admin
 * (own shop and view-as) + cross-tenant + zero balance. SMS runs in
 * demo mode with Http faked - no real SMS can leave.
 */
class OrdersCrudPartBTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private const PAGES = [
        '/orders/autopick' => ['Orders/AutoPick', ['queues', 'autoOpen', 'myToday']],
        '/orders/autocall' => ['Orders/AutoCall', ['stats', 'waitingOrders', 'logs']],
        '/orders/block-list' => ['Orders/BlockList', ['blocks']],
        '/orders/preorders' => ['Orders/Preorders', ['orders', 'counts', 'tab', 'reasons', 'filters']],
        '/orders/dashboard' => ['Orders/Dashboard', ['filters', 'hasFilter', 'result', 'sources', 'statuses', 'couriers', 'processingStatuses']],
        '/orders/super-edit' => ['Orders/SuperEdit', ['order', 'searched', 'statuses', 'recent']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);
        $this->admin = User::factory()->platformAdmin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Business, 1: User} approved shop + owner */
    private function seller(array $features = ['call_center'], int $balance = 500): array
    {
        $biz = Business::create(['name' => 'Shop '.uniqid(), 'public_id' => 'ob-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert(['business_id' => $biz->id, 'subdomain' => 'ob-'.uniqid(),
            'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $pack = PointPack::create(['name' => 'Pack '.uniqid(), 'price_bdt' => 2500, 'credits' => 2000,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => $features]);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => $balance, 'status' => 'active',
            'pack_id' => $pack->id, 'pack_snapshot' => ['features' => $features], 'first_purchase_at' => now()]);
        $owner = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true, 'role' => 'admin']);
        foreach ([['FB', 'Facebook'], ['WEB', 'Website'], ['POS', 'POS (Counter Sale)']] as $i => [$c, $l]) {
            OrderSource::create(['business_id' => $biz->id, 'code' => $c, 'label' => $l, 'is_visible' => true, 'sort' => $i]);
        }

        return [$biz, $owner];
    }

    private function order(int $biz, array $attrs = []): Order
    {
        static $n = 0;
        $n++;
        $o = new Order(array_merge([
            'business_id' => $biz, 'invoice_no' => 'OB'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'customer_name' => 'Customer '.$n, 'customer_phone' => '01711'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'status' => 'Pending', 'source' => 'FB', 'district' => 'Dhaka',
            'subtotal' => 1000, 'grand_total' => 1000, 'advance' => 0,
        ], $attrs));
        $o->save();

        return $o;
    }

    private function props($response): array
    {
        $response->assertOk();

        return json_decode(json_encode($response->viewData('page')['props']), true);
    }

    private function menuHrefs(array $menu): array
    {
        $hrefs = [];
        array_walk_recursive($menu, function ($v, $k) use (&$hrefs) {
            if ($k === 'href') {
                $hrefs[] = $v;
            }
        });

        return $hrefs;
    }

    // ------------------------------------------------------------ pages + menu

    public function test_every_page_opens_with_the_props_the_design_reads_for_seller_and_admin_own_shop(): void
    {
        [$biz, $owner] = $this->seller();
        $this->order($biz->id);
        // Admin own shop at zero points: never blocked, never 403/404.
        $own = ShopContext::adminShopId();
        BusinessWallet::updateOrCreate(['business_id' => $own], ['balance' => 0, 'status' => 'active']);

        foreach ([$owner, $this->admin] as $user) {
            foreach (self::PAGES as $url => [$component, $keys]) {
                $r = $this->actingAs($user)->get($url);
                $this->assertSame(200, $r->status(), "{$url} for user {$user->id}");
                $this->assertSame($component, $r->viewData('page')['component']);
                foreach ($keys as $k) {
                    $this->assertArrayHasKey($k, $r->viewData('page')['props'], "{$url} missing {$k}");
                }
            }
        }
        $stats = $this->props($this->actingAs($owner)->get('/orders/autocall'))['stats'];
        $this->assertSame(['calls_today', 'verified', 'failed', 'minutes', 'waiting', 'balance'], array_keys($stats));
    }

    public function test_orders_menu_admin_has_every_seller_entry_and_call_pack_gate_is_seller_only(): void
    {
        [$biz, $owner] = $this->seller();
        [$noCall, $noCallOwner] = $this->seller(features: []);
        $tools = ['/orders/autopick', '/orders/autocall', '/orders/block-list', '/orders/preorders', '/orders/dashboard'];

        foreach ($tools as $href) {
            $this->assertContains($href, $this->menuHrefs(RouteRegistry::menuFor($owner)), "seller menu {$href}");
            $this->assertContains($href, $this->menuHrefs(RouteRegistry::menuFor($this->admin)), "admin menu {$href}");
            // Admin inside a no-Call-Center seller still keeps every menu.
            $this->assertContains($href, $this->menuHrefs(RouteRegistry::menuFor($this->admin, $noCall->id)), "view-as menu {$href}");
        }
        // Pack without Call Center: seller sees no Auto Call and cannot open it.
        $this->assertNotContains('/orders/autocall', $this->menuHrefs(RouteRegistry::menuFor($noCallOwner)));
        $this->actingAs($noCallOwner)->get('/orders/autocall')->assertForbidden();
        $this->actingAs($noCallOwner)->get('/orders/autopick')->assertOk();
    }

    // ------------------------------------------------------------ AutoPick

    public function test_autopick_counts_match_the_queue_next_is_oldest_and_toggle_persists(): void
    {
        [$biz, $owner] = $this->seller();
        [$other] = $this->seller();
        $oldest = $this->order($biz->id, ['processing_status' => null]);
        $oldest->forceFill(['created_at' => now()->subHours(5)])->save();
        $this->order($biz->id, ['processing_status' => 'Processing']);
        $this->order($biz->id, ['status' => 'Incomplete', 'processing_status' => 'No Response']);
        // Never in a working queue: POS, archived, imported history,
        // finished orders, another shop's order.
        $this->order($biz->id, ['source' => 'POS']);
        $this->order($biz->id, ['archived_at' => now()]);
        $this->order($biz->id, ['is_history' => true]);
        $this->order($biz->id, ['status' => 'Delivered']);
        $this->order($other->id);

        $p = $this->props($this->actingAs($owner)->get('/orders/autopick'));
        $byStatus = collect($p['queues'])->pluck('count', 'status');
        $this->assertSame(Order::PROCESSING_STATUSES, collect($p['queues'])->pluck('status')->all());
        $this->assertSame(2, $byStatus['Processing']); // null processing_status counts here, once
        $this->assertSame(1, $byStatus['No Response']);
        $this->assertSame(3, $byStatus->sum(), 'queue counts must equal the workable orders, no double count');

        $this->actingAs($owner)->get('/orders/autopick/Processing/next')
            ->assertRedirect(route('orders.show', $oldest));
        $this->actingAs($owner)->get('/orders/autopick/'.rawurlencode('Stock Out').'/next')
            ->assertSessionHas('success');
        $this->actingAs($owner)->get('/orders/autopick/Bogus/next')->assertNotFound();

        $this->actingAs($owner)->post('/orders/autopick/toggle', ['enabled' => false])->assertRedirect();
        $this->assertFalse($this->props($this->actingAs($owner)->get('/orders/autopick'))['autoOpen']);
        $this->actingAs($owner)->post('/orders/autopick/toggle', ['enabled' => true]);
        $this->assertTrue($this->props($this->actingAs($owner)->get('/orders/autopick'))['autoOpen']);
        // A toggle with no value must not silently switch the shop off.
        $this->actingAs($owner)->post('/orders/autopick/toggle', [])->assertSessionHasErrors('enabled');
        $this->assertTrue($this->props($this->actingAs($owner)->get('/orders/autopick'))['autoOpen']);
    }

    public function test_autopick_my_today_is_the_dhaka_day_not_the_utc_day(): void
    {
        [$biz, $owner] = $this->seller();
        // 20:30 UTC = 02:30 next day in Dhaka.
        Carbon::setTestNow(Carbon::parse('2026-12-20 20:30:00', 'UTC'));
        $o = $this->order($biz->id, ['status' => 'Processing']);
        foreach (['2026-12-20 17:30:00', '2026-12-20 19:00:00'] as $at) { // Dhaka 23:30 yesterday, 01:00 today
            $h = OrderStatusHistory::create(['order_id' => $o->id, 'from_status' => 'Pending',
                'to_status' => 'Processing', 'note' => 'Approved', 'actor_id' => $owner->id, 'actor_name' => $owner->name]);
            $h->forceFill(['created_at' => Carbon::parse($at, 'UTC')])->save();
        }
        $this->assertSame(1, $this->props($this->actingAs($owner)->get('/orders/autopick'))['myToday']);
    }

    // ------------------------------------------------------------ AutoCall

    public function test_autocall_waiting_list_is_the_working_queue_and_log_charges_only_answered_at_the_real_rate(): void
    {
        [$biz, $owner] = $this->seller();
        [$other] = $this->seller();
        $settings = app(SettingsService::class);
        $settings->set('autocall.rate', 2.5);
        $settings->set("autocall.{$biz->id}.balance", 100.0);
        $waiting = $this->order($biz->id);
        $this->order($biz->id, ['source' => 'POS']);
        $this->order($biz->id, ['archived_at' => now()]);
        $this->order($biz->id, ['is_history' => true]);
        $this->order($biz->id, ['status' => 'Delivered']);
        $this->order($other->id);

        $p = $this->props($this->actingAs($owner)->get('/orders/autocall'));
        $this->assertSame(1, $p['stats']['waiting']);
        $this->assertSame([$waiting->id], collect($p['waitingOrders'])->pluck('id')->all());
        $this->assertSame(['id', 'invoice', 'name', 'phone', 'total'], array_keys($p['waitingOrders'][0]));

        // Unanswered: logged, order marked, but NO charge (charge only after Answer).
        $this->actingAs($owner)->post('/orders/autocall/log', [
            'order_id' => $waiting->id, 'phone' => '01999999999', 'outcome' => 'no_answer', 'minutes' => 3,
        ])->assertSessionHas('success');
        $log = CallLog::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame($waiting->customer_phone, $log->phone, 'the order phone is authoritative, not the posted one');
        $this->assertSame('failed', $waiting->fresh()->auto_call_status);
        $this->assertSame(100.0, (float) $settings->get("autocall.{$biz->id}.balance"));

        // Answered (verified): configured rate x minutes, not a hard-coded 1 taka.
        $this->actingAs($owner)->post('/orders/autocall/log', [
            'order_id' => $waiting->id, 'phone' => $waiting->customer_phone, 'outcome' => 'verified', 'minutes' => 2,
        ])->assertSessionHas('success');
        $this->assertSame(95.0, (float) $settings->get("autocall.{$biz->id}.balance"));
        $this->assertSame('verified', $waiting->fresh()->auto_call_status);

        // A call still ringing (placeholder 'failed' outcome) is not a statistic.
        CallLog::create(['business_id' => $biz->id, 'phone' => '01710000009', 'outcome' => 'failed',
            'state' => 'ringing', 'source' => 'human', 'minutes' => 0]);
        $p = $this->props($this->actingAs($owner)->get('/orders/autocall'));
        $this->assertSame(2, $p['stats']['calls_today']);
        $this->assertSame(1, $p['stats']['verified']);
        $this->assertSame(1, $p['stats']['failed']);
        $this->assertCount(2, $p['logs']);

        // Cross-tenant order and bad outcome write nothing.
        $foreign = Order::where('business_id', $other->id)->firstOrFail();
        $this->actingAs($owner)->post('/orders/autocall/log', [
            'order_id' => $foreign->id, 'phone' => $foreign->customer_phone, 'outcome' => 'verified', 'minutes' => 1,
        ])->assertNotFound();
        $this->actingAs($owner)->post('/orders/autocall/log', [
            'phone' => '01711111111', 'outcome' => 'maybe', 'minutes' => 1,
        ])->assertSessionHasErrors('outcome');
        $this->assertSame(3, CallLog::count()); // 2 logged + the ringing row, nothing from the refused posts
    }

    // ------------------------------------------------------------ Block List

    public function test_block_list_crud_reblock_blacklist_sync_cleanup_and_tenant_isolation(): void
    {
        [$biz, $owner] = $this->seller();
        [$other, $otherOwner] = $this->seller();
        $customer = Customer::create(['business_id' => $biz->id, 'name' => 'Fake Buyer',
            'phone' => '01712345678', 'is_blacklisted' => false]);

        // Exact JSX payload: expires_days arrives as a string, phone may be +880 form.
        $this->actingAs($owner)->post('/orders/block-list', [
            'type' => 'phone', 'value' => '+8801712345678', 'reason' => 'Repeat fake', 'expires_days' => '30',
        ])->assertSessionHas('success');
        $block = IpPhoneBlock::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame('01712345678', $block->value);
        $this->assertNotNull($block->expires_at);
        $this->assertTrue((bool) $customer->fresh()->is_blacklisted, 'phone block must blacklist the customer too');

        // Re-blocking an expired entry must really block again, not fake-succeed.
        $block->update(['expires_at' => now()->subDay(), 'reason' => 'old']);
        $this->actingAs($owner)->post('/orders/block-list', [
            'type' => 'phone', 'value' => '01712345678', 'reason' => 'Fake again', 'expires_days' => '',
        ])->assertSessionHas('success');
        $this->assertSame(1, IpPhoneBlock::where('business_id', $biz->id)->count());
        $this->assertNull($block->fresh()->expires_at);
        $this->assertSame('Fake again', $block->fresh()->reason);

        $this->actingAs($owner)->post('/orders/block-list', ['type' => 'ip', 'value' => '103.112.45.88', 'reason' => '', 'expires_days' => ''])
            ->assertSessionHas('success');
        $this->actingAs($owner)->post('/orders/block-list', ['type' => 'ip', 'value' => 'not-an-ip'])
            ->assertSessionHasErrors('value');
        $this->actingAs($owner)->post('/orders/block-list', ['type' => 'phone', 'value' => '123'])
            ->assertSessionHasErrors('value');

        // Cleanup removes only this shop's expired rows and lifts the blacklist.
        $expired = IpPhoneBlock::create(['business_id' => $biz->id, 'type' => 'phone', 'value' => '01812345678',
            'expires_at' => now()->subDay()]);
        Customer::create(['business_id' => $biz->id, 'name' => 'Old', 'phone' => '01812345678', 'is_blacklisted' => true]);
        $foreignExpired = IpPhoneBlock::create(['business_id' => $other->id, 'type' => 'ip', 'value' => '1.2.3.4',
            'expires_at' => now()->subDay()]);
        $this->actingAs($owner)->post('/orders/block-list/cleanup')->assertSessionHas('success');
        $this->assertNull(IpPhoneBlock::find($expired->id));
        $this->assertNotNull(IpPhoneBlock::find($foreignExpired->id));
        $this->assertFalse((bool) Customer::where('phone', '01812345678')->value('is_blacklisted'));

        $p = $this->props($this->actingAs($owner)->get('/orders/block-list'));
        $this->assertCount(2, $p['blocks']);
        $this->assertSame(['id', 'type', 'value', 'reason', 'added_by', 'blocked_at', 'expires', 'expired'], array_keys($p['blocks'][0]));

        // Another shop cannot delete it; the owner can, and the customer is freed.
        $this->actingAs($otherOwner)->delete("/orders/block-list/{$block->id}")->assertNotFound();
        $this->actingAs($owner)->delete("/orders/block-list/{$block->id}")->assertSessionHas('success');
        $this->assertNull(IpPhoneBlock::find($block->id));
        $this->assertFalse((bool) $customer->fresh()->is_blacklisted);
    }

    // ------------------------------------------------------------ Preorders

    public function test_preorders_counts_search_and_notify_is_safe_and_never_double_sends(): void
    {
        [$biz, $owner] = $this->seller();
        [$other] = $this->seller();
        $pre = $this->order($biz->id, ['is_preorder' => true, 'preorder_reason' => 'Stock out',
            'customer_name' => 'Rahim Uddin', 'customer_phone' => '01715550001']);
        OrderItem::create(['order_id' => $pre->id, 'name' => 'Winter Hoodie', 'sku' => 'WH-1', 'qty' => 1, 'price' => 1000]);
        $done = $this->order($biz->id, ['is_preorder' => true, 'preorder_notified' => true, 'preorder_reason' => 'Stock out']);
        $plain = $this->order($biz->id);
        $foreign = $this->order($other->id, ['is_preorder' => true]);

        $p = $this->props($this->actingAs($owner)->get('/orders/preorders'));
        $this->assertSame(['all' => 2, 'notified' => 1, 'pending' => 1], $p['counts']);
        $this->assertCount(2, $p['orders']);
        // The design's search box says "invoice, product, customer, phone".
        foreach ([$pre->invoice_no, 'Hoodie', 'WH-1', 'Rahim', '01715550001'] as $term) {
            $rows = $this->props($this->actingAs($owner)->get('/orders/preorders?code='.rawurlencode($term)))['orders'];
            $this->assertSame([$pre->id], collect($rows)->pluck('id')->all(), "search {$term}");
        }
        $this->assertCount(1, $this->props($this->actingAs($owner)->get('/orders/preorders?tab=pending'))['orders']);
        $this->assertCount(2, $this->props($this->actingAs($owner)->get('/orders/preorders?reason='.rawurlencode('Stock out')))['orders']);

        // No SMS balance: honest error, flag untouched.
        $this->actingAs($owner)->post("/orders/preorders/{$pre->id}/notify")->assertSessionHas('error');
        $this->assertFalse((bool) $pre->fresh()->preorder_notified);

        // Demo mode + balance: one logged send, Http faked so nothing real leaves.
        app(SettingsService::class)->set("marketing.{$biz->id}.sms_balance", 100.0);
        $this->actingAs($owner)->post("/orders/preorders/{$pre->id}/notify")->assertSessionHas('success');
        $this->assertTrue((bool) $pre->fresh()->preorder_notified);
        $sent = SmsLog::where('business_id', $biz->id)->where('status', 'sent')->count();
        $this->assertSame(1, $sent);
        // Second click / already notified / not a preorder / other shop: no new SMS spend.
        $this->actingAs($owner)->post("/orders/preorders/{$pre->id}/notify")->assertSessionHas('error');
        $this->actingAs($owner)->post("/orders/preorders/{$done->id}/notify")->assertSessionHas('error');
        $this->actingAs($owner)->post("/orders/preorders/{$plain->id}/notify")->assertNotFound();
        $this->actingAs($owner)->post("/orders/preorders/{$foreign->id}/notify")->assertNotFound();
        $this->assertSame(1, SmsLog::where('business_id', $biz->id)->where('status', 'sent')->count());
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------ Dashboard + export

    public function test_dashboard_numbers_reconcile_and_every_design_filter_really_filters(): void
    {
        [$biz, $owner] = $this->seller();
        [$other] = $this->seller();
        $a = $this->order($biz->id, ['status' => 'Delivered', 'source' => 'FB', 'grand_total' => 1500,
            'advance' => 1500, 'customer_name' => 'Karim Rahman', 'customer_phone' => '01716660001',
            'district' => 'Dhaka', 'taken_by' => 'Staff Sumi', 'delivery_method' => 'Pathao - Inside Dhaka', 'tags' => ['VIP']]);
        OrderItem::create(['order_id' => $a->id, 'name' => 'Panjabi', 'sku' => 'PJ-9', 'qty' => 2, 'price' => 750]);
        $this->order($biz->id, ['status' => 'Pending', 'source' => 'WEB', 'grand_total' => 800, 'advance' => 200, 'district' => 'Khulna']);
        $this->order($biz->id, ['status' => 'Cancelled', 'source' => 'FB', 'grand_total' => 600, 'advance' => 0]);
        $this->order($biz->id, ['status' => 'Delivered', 'source' => 'WEB', 'grand_total' => 500, 'advance' => 0, 'archived_at' => now()]); // archived: money still counts
        $this->order($biz->id, ['status' => 'Delivered', 'source' => 'FB', 'grand_total' => 9999, 'is_history' => true]); // pre-connect history: never in report numbers
        $foreign = $this->order($other->id, ['status' => 'Delivered', 'grand_total' => 99999]);

        $get = fn (string $qs) => $this->props($this->actingAs($owner)->get('/orders/dashboard?'.$qs));
        $all = $get('from=2020-01-01')['result'];
        $this->assertSame(4, $all['total']);
        $this->assertSame(2000.0, (float) $all['revenue'], 'Delivered only');
        $this->assertSame(2800.0, (float) $all['booked'], 'everything except Cancelled');
        $this->assertSame(4, array_sum($all['breakdown']));
        $this->assertSame(2, $all['breakdown']['Delivered']);

        // The select sends the LABEL ("Facebook"), orders store the code (FB).
        $this->assertSame(2, $get('source=Facebook')['result']['total']);
        $this->assertSame(2, $get('source=FB')['result']['total']);
        // The design's payment values, not the old full|partial|none.
        $this->assertSame(1, $get('payment_status=paid')['result']['total']);
        $this->assertSame(1, $get('payment_status=advance')['result']['total']);
        $this->assertSame(2, $get('payment_status=cod')['result']['total']);
        // Search box says invoice, phone, customer.
        foreach ([$a->invoice_no, '01716660001', 'Karim'] as $term) {
            $this->assertSame(1, $get('search='.rawurlencode($term))['result']['total'], "search {$term}");
        }
        $this->assertSame(1, $get('district=Khul')['result']['total'], 'free-text district is partial');
        $this->assertSame(1, $get('taken_by=Sumi')['result']['total'], 'free-text staff is partial');
        $this->assertSame(1, $get('product=PJ-9')['result']['total']);
        $this->assertSame(1, $get('courier='.rawurlencode('Pathao - Inside Dhaka'))['result']['total']);
        $this->assertSame(1, $get('tag=VIP')['result']['total']);
        $this->assertSame(2, $get('status=Delivered')['result']['total']);
        $this->assertNull($this->props($this->actingAs($owner)->get('/orders/dashboard'))['result']);

        // Export = same selection, this shop only, server money.
        $csv = $this->actingAs($owner)->get('/orders/dashboard/export?source=Facebook')
            ->assertOk()->streamedContent();
        $this->assertStringContainsString($a->invoice_no, $csv);
        $this->assertStringContainsString('Panjabi x2', $csv);
        $this->assertStringNotContainsString($foreign->invoice_no, $csv);
        $this->assertSame(3, substr_count(trim($csv), "\n") + 1, 'header + 2 Facebook orders');
    }

    public function test_dashboard_date_range_is_dhaka_days(): void
    {
        [$biz, $owner] = $this->seller();
        $o = $this->order($biz->id);
        // 19:30 UTC on the 20th is 01:30 on the 21st in Dhaka.
        $o->forceFill(['created_at' => Carbon::parse('2026-12-20 19:30:00', 'UTC')])->save();
        $get = fn (string $qs) => $this->props($this->actingAs($owner)->get('/orders/dashboard?'.$qs))['result']['total'];
        $this->assertSame(1, $get('from=2026-12-21&to=2026-12-21'));
        $this->assertSame(0, $get('from=2026-12-20&to=2026-12-20'));
    }

    // ------------------------------------------------------------ SuperEdit

    public function test_super_edit_owner_admin_money_untouched_no_fake_audit_and_isolation(): void
    {
        [$biz, $owner] = $this->seller();
        [$other, $otherOwner] = $this->seller();
        $o = $this->order($biz->id, ['grand_total' => 1234, 'advance' => 234]);
        OrderItem::create(['order_id' => $o->id, 'name' => 'Shirt', 'qty' => 1, 'price' => 1234]);

        $p = $this->props($this->actingAs($owner)->get('/orders/super-edit?invoice='.strtolower($o->invoice_no)));
        $this->assertSame($o->id, $p['order']['id']);
        $this->assertSame(1234.0, (float) $p['order']['total']);

        // The design sends only {status}; a forged total must change nothing.
        $this->actingAs($owner)->post("/orders/super-edit/{$o->id}", ['status' => 'Incomplete', 'grand_total' => 1, 'total' => 1])
            ->assertSessionHas('success');
        $this->assertSame('Incomplete', $o->fresh()->status);
        $this->assertSame(1234.0, (float) $o->fresh()->grand_total);
        $this->assertSame(1, OrderActivity::where('order_id', $o->id)->where('kind', 'super_edit')->count());

        // Same status again: no fake "Override saved", no second audit row.
        $this->actingAs($owner)->post("/orders/super-edit/{$o->id}", ['status' => 'Incomplete'])
            ->assertSessionHas('error');
        $this->assertSame(1, OrderActivity::where('order_id', $o->id)->where('kind', 'super_edit')->count());
        $this->actingAs($owner)->post("/orders/super-edit/{$o->id}", ['status' => 'Bogus'])
            ->assertSessionHasErrors('status');

        // Seller cannot see or touch another shop's order; staff cannot open the tool.
        $foreign = $this->order($other->id);
        $this->assertNull($this->props($this->actingAs($owner)->get('/orders/super-edit?invoice='.$foreign->invoice_no))['order']);
        $this->actingAs($owner)->post("/orders/super-edit/{$foreign->id}", ['status' => 'Cancelled'])->assertNotFound();
        $staff = User::factory()->create(['business_id' => $biz->id, 'is_owner' => false, 'role' => 'staff']);
        $this->actingAs($staff)->get('/orders/super-edit')->assertForbidden();

        // Platform admin: full power across shops, points never touched.
        $own = ShopContext::adminShopId();
        BusinessWallet::updateOrCreate(['business_id' => $own], ['balance' => 0, 'status' => 'active']);
        $this->actingAs($this->admin)->post("/orders/super-edit/{$foreign->id}", ['status' => 'Incomplete'])
            ->assertSessionHas('success');
        $this->assertSame('Incomplete', $foreign->fresh()->status);
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $own)->value('balance'));
    }

    public function test_super_edit_admin_search_prefers_the_shop_in_context_on_duplicate_invoice(): void
    {
        [$biz] = $this->seller();
        $own = ShopContext::adminShopId();
        $sellerOrder = $this->order($biz->id, ['invoice_no' => 'DUP-1']);
        $ownOrder = $this->order($own, ['invoice_no' => 'DUP-1']);
        $p = $this->props($this->actingAs($this->admin)->get('/orders/super-edit?invoice=DUP-1'));
        $this->assertSame($ownOrder->id, $p['order']['id'], 'own shop wins over an earlier seller row with the same invoice');
        $this->assertNotSame($sellerOrder->id, $p['order']['id']);
    }

    // ------------------------------------------------------------ admin view-as + zero balance

    public function test_admin_view_as_full_power_on_the_viewed_shop_only_and_no_call_balance_debit(): void
    {
        [$biz] = $this->seller(features: []); // no Call Center pack - admin still gets everything
        $o = $this->order($biz->id);
        app(SettingsService::class)->set("autocall.{$biz->id}.balance", 50.0);
        $session = [ShopContext::SESSION_BUSINESS => $biz->id,
            ShopContext::SESSION_ADMIN => $this->admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp];

        foreach (array_keys(self::PAGES) as $url) {
            $this->actingAs($this->admin)->withSession($session)->get($url)->assertOk();
        }
        $this->actingAs($this->admin)->withSession($session)
            ->post('/orders/block-list', ['type' => 'device', 'value' => 'fp_admin1', 'reason' => 'support'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('ip_phone_blocks', ['business_id' => $biz->id, 'value' => 'fp_admin1']);
        $this->actingAs($this->admin)->withSession($session)->post('/orders/autocall/log', [
            'order_id' => $o->id, 'phone' => $o->customer_phone, 'outcome' => 'verified', 'minutes' => 5,
        ])->assertSessionHas('success');
        $this->assertSame(50.0, (float) app(SettingsService::class)->get("autocall.{$biz->id}.balance"),
            'admin-logged calls never debit a shop');
    }

    public function test_zero_balance_seller_views_everything_mutations_blocked_existing_order_lifecycle_open(): void
    {
        [$biz, $owner] = $this->seller(balance: 0);
        $o = $this->order($biz->id);
        foreach (array_keys(self::PAGES) as $url) {
            $this->actingAs($owner)->get($url)->assertOk();
        }
        $this->actingAs($owner)->get('/orders/dashboard/export')->assertOk();

        $this->actingAs($owner)->post('/orders/block-list', ['type' => 'ip', 'value' => '1.2.3.4'])
            ->assertSessionHas('error');
        $this->actingAs($owner)->post('/orders/autocall/log', [
            'order_id' => $o->id, 'phone' => $o->customer_phone, 'outcome' => 'verified', 'minutes' => 1,
        ])->assertSessionHas('error');
        $this->actingAs($owner)->post('/orders/autopick/toggle', ['enabled' => false])->assertSessionHas('error');
        $this->assertSame(0, IpPhoneBlock::count());
        $this->assertSame(0, CallLog::count());

        // Established owner rule in TokenGate (Y1-F5): an order that already
        // entered and was charged keeps its lifecycle at zero balance.
        $this->actingAs($owner)->post("/orders/super-edit/{$o->id}", ['status' => 'Incomplete'])
            ->assertSessionHas('success');
        $this->assertSame('Incomplete', $o->fresh()->status);
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }
}
