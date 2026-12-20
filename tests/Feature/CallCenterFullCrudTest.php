<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallAccount;
use App\Models\CallLog;
use App\Models\CallMinutePack;
use App\Models\CallNumber;
use App\Models\CallPackage;
use App\Models\CallPackageLead;
use App\Models\CallPayment;
use App\Models\CallReview;
use App\Models\CallStaff;
use App\Models\MissedCallback;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\SellerPaymentClaim;
use App\Models\Setting;
use App\Models\User;
use App\Services\CallCenter\CallBalanceService;
use App\Services\CallCenter\CallConfigService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Database\Seeders\CallCenterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Call Center FULL module CRUD gate, admin + seller (owner order
 * 2026-12-20). Every GET page, every write endpoint that can run
 * without an external PBX/SMS (testing env binds the mock telephony
 * provider and the bridge is unconfigured, so connect / test-call /
 * auto-run / session calls stay local; Http is faked besides), DB
 * save proof per write, tenant isolation, pack gate, and the admin
 * rule: platform admin with NO call package, NO setup and NO minutes
 * opens every seller call page, gets an unblocked shell/dial pad and
 * calls for free.
 *
 * Legacy /call-center/auto, /ai-review, /team, /agents are redirects
 * by design, so they are asserted as final-200 after following.
 */
class CallCenterFullCrudTest extends TestCase
{
    use RefreshDatabase;

    private const SELLER_PAGES = [
        '/call-center/dashboard', '/call-center/orders', '/call-center/missed',
        '/call-center/history', '/call-center/report', '/call-center/setup',
        '/reports/call', '/orders/autocall',
    ];

    private const SELLER_LEGACY = [
        '/call-center/auto', '/call-center/ai-review',
        '/call-center/team', '/call-center/agents',
    ];

    private const ADMIN_PAGES = [
        '/admin/call-center', '/admin/call-center/approvals',
        '/admin/call-center/sellers', '/admin/call-center/number-stock',
        '/admin/call-center/packages-pricing', '/admin/call-center/usage-reports',
        '/admin/call-center/contact-leads', '/admin/call-center/activity-log',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);
        $this->seed(CallCenterSeeder::class);
        foreach (['callcenter.pay.bkash' => '01712345678', 'callcenter.pay.nagad' => '01912345678'] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v, 'type' => 'string', 'group' => 'callcenter']);
        }
        $this->admin = User::create(['name' => 'Platform Admin', 'email' => 'admin-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'is_platform_admin' => true]);
    }

    /** @return array{0: Business, 1: User} approved shop + owner, points pack with $features */
    private function seller(string $name, array $features = ['call_center']): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'ccfull-'.uniqid(),
            'status' => 'approved', 'owner_name' => 'Owner', 'phone' => '01710000001']);
        DB::table('storefronts')->insert(['business_id' => $biz->id, 'subdomain' => 'ccfull-'.uniqid(),
            'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $owner = User::create(['name' => 'Owner '.$name, 'email' => 'owner-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $biz->id,
            'is_owner' => true, 'staff_active' => true]);
        $pack = PointPack::create(['name' => 'Pack '.uniqid(), 'price_bdt' => 2500, 'credits' => 2000,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => $features]);
        app(TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'cc-full-crud', $owner->id);

        return [$biz, $owner];
    }

    private function shopUser(Business $biz, string $name): User
    {
        return User::create(['name' => $name, 'email' => 'staff-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'staff', 'business_id' => $biz->id,
            'is_owner' => false, 'staff_active' => true, 'permissions' => ['callcenter']]);
    }

    /** All 5 setup steps done + minutes, i.e. a working Call Center. */
    private function makeOperating(Business $biz, int $minutes = 100): User
    {
        $staff = $this->shopUser($biz, 'Call Staff '.$biz->id);
        CallAccount::create(['business_id' => $biz->id,
            'call_package_id' => CallPackage::where('key', 'small')->firstOrFail()->id,
            'number_mode' => 'shared', 'ever_had_minutes' => true,
            'test_call_passed' => true, 'late_minutes' => 30]);
        CallStaff::create(['business_id' => $biz->id, 'user_id' => $staff->id,
            'phone' => '01711000001', 'is_active' => true]);
        app(CallBalanceService::class)->creditMinutes($biz->id, $minutes);

        return $staff;
    }

    private function order(Business $biz, string $phone = '01755551111'): Order
    {
        return Order::create(['business_id' => $biz->id, 'invoice_no' => '#'.uniqid(),
            'customer_name' => 'Farhana', 'customer_phone' => $phone,
            'status' => 'Pending', 'source' => 'WHATSAPP', 'grand_total' => 900]);
    }

    /** Collect every non-200 instead of stopping at the first, so a failure names all endpoints. */
    private function assertPagesOk(User $user, array $urls, bool $follow = false): void
    {
        $bad = [];
        foreach ($urls as $url) {
            $req = $this->actingAs($user);
            if ($follow) {
                $req = $req->followingRedirects();
            }
            $status = $req->get($url)->getStatusCode();
            if ($status !== 200) {
                $bad[] = "GET {$url} => {$status}";
            }
        }
        $this->assertSame([], $bad, 'Pages not 200: '.implode('; ', $bad));
    }

    // ---------------------------------------------------------------- pages

    public function test_seller_every_call_page_loads(): void
    {
        [$shop, $owner] = $this->seller('Karim Traders');
        $this->makeOperating($shop);
        $this->order($shop);
        MissedCallback::create(['business_id' => $shop->id, 'customer_phone' => '01612345678',
            'name' => 'Missed One', 'tries' => 1, 'last_missed_at' => now()]);

        $this->assertPagesOk($owner, self::SELLER_PAGES);
        $this->assertPagesOk($owner, self::SELLER_LEGACY, follow: true);
    }

    public function test_admin_every_admin_page_loads_and_seller_is_denied(): void
    {
        [$shop, $owner] = $this->seller('Karim Traders');
        $this->makeOperating($shop);

        $this->assertPagesOk($this->admin, self::ADMIN_PAGES);

        $leaked = [];
        foreach (self::ADMIN_PAGES as $url) {
            if ($this->actingAs($owner)->get($url)->getStatusCode() === 200) {
                $leaked[] = $url;
            }
        }
        $this->assertSame([], $leaked, 'Seller could open admin pages: '.implode(', ', $leaked));

        // Admin writes are not a seller surface either.
        $this->actingAs($owner)->post('/admin/call-center/number-stock', [
            'number' => '09639224111', 'provider' => 'X', 'host' => 'h', 'username' => 'u',
            'password' => 'p', 'cost' => 1, 'sale' => 2,
        ]);
        $this->assertDatabaseMissing('call_numbers', ['number' => '09639224111']);
        $this->actingAs($owner)->post("/admin/call-center/sellers/{$shop->id}/adjust-minutes",
            ['minutes' => 999, 'reason' => 'self']);
        $this->assertSame(100, app(CallBalanceService::class)->minutes($shop->id));
    }

    // ---------------------------------------------------------------- admin CRUD

    public function test_admin_number_stock_pricing_and_leads_crud(): void
    {
        [$shop] = $this->seller('Karim Traders');

        // Number stock create / update / delete.
        $this->actingAs($this->admin)->post('/admin/call-center/number-stock', [
            'number' => '09639224998', 'provider' => 'HostServerBD', 'host' => 'sip.example.com',
            'username' => 'u98', 'password' => 's3cret-pass', 'cost' => 400, 'sale' => 500,
        ])->assertSessionHasNoErrors();
        $n = CallNumber::where('number', '09639224998')->firstOrFail();
        $this->assertNotSame('s3cret-pass', $n->getRawOriginal('sip_password'));

        $this->actingAs($this->admin)->put("/admin/call-center/number-stock/{$n->id}", [
            'number' => '09639224998', 'provider' => 'HostServerBD', 'host' => 'sip2.example.com',
            'username' => 'u98', 'password' => '', 'cost' => 450, 'sale' => 650,
        ])->assertSessionHasNoErrors();
        $this->assertSame(650.0, (float) $n->fresh()->fee);
        $this->assertSame('s3cret-pass', $n->fresh()->sip_password);

        $this->actingAs($this->admin)->delete("/admin/call-center/number-stock/{$n->id}")
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('call_numbers', ['id' => $n->id]);

        // Pricing settings.
        $this->actingAs($this->admin)->put('/admin/call-center/packages-pricing/settings', [
            'numFee' => 610, 'install' => 360, 'rate' => 1, 'vat' => 15, 'minRech' => 100,
            'bkash' => '01712345678', 'nagad' => '01912345678', 'shared' => '09639224864', 'late' => 25,
        ])->assertSessionHasNoErrors();
        $config = app(CallConfigService::class);
        $this->assertSame(610.0, $config->numberFee());
        $this->assertSame(360.0, $config->installFee());

        // Call package + minute pack update.
        $pkg = CallPackage::where('key', 'small')->firstOrFail();
        $this->actingAs($this->admin)->put("/admin/call-center/packages-pricing/packages/{$pkg->id}", [
            'price' => 950, 'staffLimit' => 4, 'isActive' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(950.0, (float) $pkg->fresh()->price_monthly);
        $this->assertSame(4, (int) $pkg->fresh()->staff_limit);

        $pack = CallMinutePack::firstOrFail();
        $this->actingAs($this->admin)->put("/admin/call-center/packages-pricing/packs/{$pack->id}", [
            'amount' => 420, 'isFeatured' => true, 'isActive' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $pack->fresh()->is_featured);
        $this->assertSame(420.0, (float) $pack->fresh()->amount);

        // Contact lead status + note.
        $lead = CallPackageLead::create(['business_id' => $shop->id, 'phone' => '01710000009', 'status' => 'new']);
        $this->actingAs($this->admin)->post("/admin/call-center/contact-leads/{$lead->id}/status",
            ['status' => 'contacted'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put("/admin/call-center/contact-leads/{$lead->id}/note",
            ['note' => 'Call tomorrow'])->assertSessionHasNoErrors();
        $this->assertSame('contacted', $lead->fresh()->status);
        $this->assertSame('Call tomorrow', $lead->fresh()->note);
    }

    public function test_admin_approvals_and_seller_account_actions(): void
    {
        [$shop] = $this->seller('Karim Traders');
        $this->makeOperating($shop, 0);
        $balance = app(CallBalanceService::class);

        $pay = fn (array $over = []) => CallPayment::create(array_merge([
            'business_id' => $shop->id, 'kind' => 'minutes', 'amount' => 500, 'method' => 'bKash',
            'from_number' => '01710000001', 'trx_id' => 'TRX'.strtoupper(uniqid()), 'status' => 'pending',
            'meta' => ['minutes' => 500, 'title' => 'Starter pack (500 min)'],
        ], $over));

        // Approve credits once; reject needs and saves a reason.
        $p = $pay();
        $this->actingAs($this->admin)->post("/admin/call-center/approvals/{$p->id}/approve",
            ['bonus_minutes' => 50])->assertSessionHasNoErrors();
        $this->assertSame(550, $balance->minutes($shop->id));
        $this->actingAs($this->admin)->post("/admin/call-center/approvals/{$p->id}/approve",
            ['bonus_minutes' => 50])->assertSessionHas('error');
        $this->assertSame(550, $balance->minutes($shop->id));

        $r = $pay();
        $this->actingAs($this->admin)->post("/admin/call-center/approvals/{$r->id}/reject",
            ['reason' => 'TrxID did not match'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $r->fresh()->status);
        $this->assertSame('TrxID did not match', $r->fresh()->reject_reason);

        // Adjust minutes, fee due/paid, suspend/activate.
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/adjust-minutes",
            ['minutes' => 100, 'reason' => 'cash payment'])->assertSessionHasNoErrors();
        $this->assertSame(650, $balance->minutes($shop->id));
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/adjust-minutes",
            ['minutes' => -99999, 'reason' => 'x'])->assertSessionHasErrors('minutes');

        $account = fn () => CallAccount::where('business_id', $shop->id)->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/fee-due")->assertSessionHasNoErrors();
        $this->assertTrue((bool) $account()->fee_overdue);
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/fee-paid")->assertSessionHasNoErrors();
        $this->assertFalse((bool) $account()->fee_overdue);

        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/suspend")->assertSessionHasNoErrors();
        $this->assertNotNull($account()->suspended_at);
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/activate")->assertSessionHasNoErrors();
        $this->assertNull($account()->suspended_at);

        // Change package.
        $medium = CallPackage::where('key', 'medium')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/change-package",
            ['package_id' => $medium->id])->assertSessionHasNoErrors();
        $this->assertSame($medium->id, $account()->call_package_id);

        // Release an assigned own number back to stock.
        $number = CallNumber::where('status', 'available')->firstOrFail();
        $number->update(['status' => 'assigned', 'business_id' => $shop->id, 'sip_extension' => '1003']);
        $account()->update(['number_mode' => 'own', 'call_number_id' => $number->id]);
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$shop->id}/release-number")
            ->assertSessionHasNoErrors();
        $this->assertSame('available', $number->fresh()->status);
        $this->assertNull($number->fresh()->business_id);
        $this->assertDatabaseHas('call_admin_audit_logs', ['action' => 'approve_payment', 'admin_user_id' => $this->admin->id]);
    }

    // ---------------------------------------------------------------- seller CRUD

    public function test_seller_setup_and_settings_writes_save(): void
    {
        [$shop, $owner] = $this->seller('Karim Traders');
        $this->makeOperating($shop);
        $settings = app(SettingsService::class);
        $account = fn () => CallAccount::where('business_id', $shop->id)->firstOrFail();

        // Shared number (from no number).
        $account()->update(['number_mode' => null, 'call_number_id' => null]);
        $this->actingAs($owner)->post('/call-center/number/shared')->assertSessionHas('success');
        $this->assertSame('shared', $account()->number_mode);

        // Staff add + remove.
        $extra = $this->shopUser($shop, 'Second Caller');
        $this->actingAs($owner)->post('/call-center/staff',
            ['user_id' => $extra->id, 'phone' => '01711000002'])->assertSessionHas('success');
        $row = CallStaff::where('business_id', $shop->id)->where('user_id', $extra->id)->firstOrFail();
        $this->actingAs($owner)->delete("/call-center/staff/{$row->id}")->assertSessionHas('success');
        $this->assertFalse(CallStaff::whereKey($row->id)->where('is_active', true)->exists());

        // Test call (mock provider, no PBX) flips the setup step.
        $account()->update(['test_call_passed' => false]);
        $this->actingAs($owner)->post('/call-center/test-call')->assertSessionHas('success');
        $this->assertTrue((bool) $account()->test_call_passed);

        // Late minutes, auto settings, scoring rules, legacy rules.
        $this->actingAs($owner)->post('/call-center/settings/late-minutes', ['late_minutes' => 45])
            ->assertSessionHas('success');
        $this->assertSame(45, (int) $account()->late_minutes);

        $this->actingAs($owner)->post('/call-center/auto/settings', [
            'auto_call_enabled' => true, 'auto_key1_action' => 'confirm',
            'auto_key2_action' => 'agent', 'auto_announcement' => 'Press 1 to confirm',
        ])->assertSessionHas('success');
        $this->assertTrue((bool) $account()->auto_call_enabled);
        $this->assertSame('confirm', $account()->auto_key1_action);
        $this->assertSame('Press 1 to confirm', $account()->auto_announcement);

        $this->actingAs($owner)->post('/call-center/report/scoring-rules', ['rules' => [
            ['id' => 'greeting', 'label' => 'Greeting', 'desc' => 'Polite open', 'weight' => 20, 'enabled' => true],
            ['id' => 'closing', 'label' => 'Closing', 'desc' => '', 'weight' => 10, 'enabled' => false],
        ]])->assertSessionHas('success');
        $rules = $settings->get("callcenter.{$shop->id}.scoring_rules");
        $this->assertSame('greeting', $rules[0]['id']);
        $this->assertSame(20.0, (float) $rules[0]['weight']);

        $this->actingAs($owner)->post('/call-center/rules', [
            'key1_action' => 'confirm', 'key2_action' => 'transfer',
            'announcement' => 'Hello', 'voice_source' => 'text',
        ])->assertSessionHas('success');
        $this->assertSame('transfer', $settings->get("autocall.{$shop->id}.key2_action"));

        // PBX setup save, own-number request, one-click connect (bridge
        // unconfigured in tests: seat row only, nothing external).
        $this->actingAs($owner)->post('/call-center/setup', [
            'number' => '09639224864', 'staff_id' => $owner->id, 'ring_mode' => 'together',
        ])->assertSessionHas('success');
        $this->assertSame('together', $settings->get("pbx.{$shop->id}.ring_mode"));

        $this->actingAs($owner)->post('/call-center/request-number')->assertSessionHas('success');
        $this->assertTrue((bool) $settings->get("pbx.{$shop->id}.number_requested"));

        $this->actingAs($owner)->post('/call-center/connect')->assertSessionHas('success');
        $this->assertSame('09639224864', $settings->get("pbx.{$shop->id}.number"));
        $this->assertDatabaseHas('pbx_seats', ['business_id' => $shop->id]);

        // Payment submit + package contact lead.
        $micro = CallMinutePack::where('name', 'Micro')->first() ?? CallMinutePack::firstOrFail();
        $this->actingAs($owner)->post('/call-center/payments', [
            'kind' => 'minutes', 'minute_pack_id' => $micro->id, 'method' => 'bKash',
            'from_number' => '01711223344', 'trx_id' => 'FULLCRUD1',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('call_payments', ['business_id' => $shop->id,
            'kind' => 'minutes', 'trx_id' => 'FULLCRUD1', 'status' => 'pending']);

        $this->actingAs($owner)->post('/call-center/package-contact', ['phone' => '01711223355'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('call_package_leads', ['business_id' => $shop->id, 'phone' => '01711223355']);

        // Manual call log.
        $order = $this->order($shop);
        $this->actingAs($owner)->post('/call-center/log', [
            'order_id' => $order->id, 'phone' => $order->customer_phone,
            'outcome' => 'no_answer', 'minutes' => 0,
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('call_logs', ['business_id' => $shop->id,
            'order_id' => $order->id, 'source' => 'manual', 'outcome' => 'no_answer']);
    }

    public function test_seller_call_flow_auto_run_and_buy_minutes(): void
    {
        [$shop, $owner] = $this->seller('Karim Traders');
        $this->makeOperating($shop);
        $order = $this->order($shop);

        // Session start / answered / hangup, charged ceil minutes.
        $start = $this->actingAs($owner)->postJson('/call-center/session/start', [
            'phone' => $order->customer_phone, 'order_id' => $order->id,
            'customer_name' => $order->customer_name,
        ])->assertOk()->json();
        $this->actingAs($owner)->postJson("/call-center/session/{$start['call_id']}/answered")->assertOk();
        $end = $this->actingAs($owner)->postJson("/call-center/session/{$start['call_id']}/hangup",
            ['elapsed_sec' => 25])->assertOk()->json();
        $this->assertTrue($end['answered']);
        $this->assertSame(1, $end['minutes_charged']);
        $this->assertSame(99, app(CallBalanceService::class)->minutes($shop->id));

        // Order result confirms; review saves on the evidence.
        $this->actingAs($owner)->post("/call-center/orders/{$order->id}/result", [
            'evidence_id' => $end['evidence_id'], 'confirmed' => true,
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('order_call_state', ['business_id' => $shop->id,
            'order_id' => $order->id, 'state' => 'done']);

        $this->actingAs($owner)->post('/call-center/reviews', [
            'call_evidence_id' => $end['evidence_id'], 'tags' => ['Polite'], 'note' => 'Good call',
        ])->assertSessionHas('success');
        $this->assertSame(1, CallReview::where('business_id', $shop->id)->count());

        // Missed callback result.
        $cb = MissedCallback::create(['business_id' => $shop->id, 'customer_phone' => '01612345678',
            'name' => 'Missed One', 'tries' => 1, 'last_missed_at' => now()]);
        $this->actingAs($owner)->post("/call-center/missed/{$cb->id}/result", ['result' => 'later'])
            ->assertSessionHas('success');
        $this->assertSame(2, (int) $cb->fresh()->tries);
        $this->actingAs($owner)->post("/call-center/missed/{$cb->id}/result", ['result' => 'done'])
            ->assertSessionHas('success');
        $this->assertSame('done', $cb->fresh()->result);

        // Auto batch (mock provider, no external dial) + orders autocall log.
        $auto = $this->order($shop, '01855551111');
        $this->actingAs($owner)->post('/call-center/auto/run', ['order_ids' => [$auto->id]])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('call_logs', ['business_id' => $shop->id,
            'order_id' => $auto->id, 'source' => 'auto']);

        $manual = $this->order($shop, '01955551111');
        $this->actingAs($owner)->post('/orders/autocall/log', [
            'order_id' => $manual->id, 'phone' => $manual->customer_phone,
            'outcome' => 'verified', 'minutes' => 1,
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('call_logs', ['business_id' => $shop->id, 'order_id' => $manual->id]);

        // Buy-minutes claim + TrxID submit.
        $this->actingAs($owner)->post('/call-center/buy-minutes', ['package' => 'starter'])
            ->assertSessionHas('success');
        $claim = SellerPaymentClaim::where('business_id', $shop->id)
            ->where('kind', SellerPaymentClaim::KIND_CALL_MINUTES)->firstOrFail();
        $this->actingAs($owner)->post("/call-center/buy-minutes/{$claim->id}/submit", [
            'method' => 'bKash', 'sender_number' => '01711223344', 'trx_id' => 'FULLCRUD2',
        ])->assertSessionHas('success');
        $this->assertSame('FULLCRUD2', $claim->fresh()->trx_id);
        $this->assertSame(SellerPaymentClaim::PENDING_REVIEW, $claim->fresh()->status);
    }

    // ---------------------------------------------------------------- gates

    public function test_tenant_isolation_between_sellers(): void
    {
        [$a, $ownerA] = $this->seller('Shop A');
        [$b, $ownerB] = $this->seller('Shop B');
        $this->makeOperating($a);
        $this->makeOperating($b);
        $orderA = $this->order($a, '01755550001');

        $start = $this->actingAs($ownerA)->postJson('/call-center/session/start', [
            'phone' => $orderA->customer_phone, 'order_id' => $orderA->id,
        ])->assertOk()->json();
        $cbA = MissedCallback::create(['business_id' => $a->id, 'customer_phone' => '01612345678',
            'name' => 'A missed', 'tries' => 1, 'last_missed_at' => now()]);
        $staffA = CallStaff::where('business_id', $a->id)->firstOrFail();
        $this->actingAs($ownerA)->post('/call-center/buy-minutes', ['package' => 'starter']);
        $claimA = SellerPaymentClaim::where('business_id', $a->id)->firstOrFail();

        // B reaches none of A's rows, by any endpoint.
        $this->flushSession();
        $this->actingAs($ownerB)->postJson("/call-center/session/{$start['call_id']}/answered")->assertNotFound();
        $this->actingAs($ownerB)->postJson("/call-center/session/{$start['call_id']}/hangup")->assertNotFound();
        $this->actingAs($ownerB)->post("/call-center/missed/{$cbA->id}/result", ['result' => 'done'])->assertNotFound();
        $this->actingAs($ownerB)->delete("/call-center/staff/{$staffA->id}")->assertNotFound();
        $this->actingAs($ownerB)->post('/call-center/log', [
            'order_id' => $orderA->id, 'phone' => '01755550001', 'outcome' => 'verified',
        ])->assertNotFound();
        $this->actingAs($ownerB)->post("/call-center/buy-minutes/{$claimA->id}/submit", [
            'method' => 'bKash', 'sender_number' => '01711223344', 'trx_id' => 'STOLEN123',
        ])->assertNotFound();
        $this->actingAs($ownerB)->postJson('/call-center/session/start', [
            'phone' => '01755550001', 'order_id' => $orderA->id,
        ])->assertStatus(422);

        $this->assertNull($cbA->fresh()->result);
        $this->assertTrue((bool) $staffA->fresh()->is_active);
        $this->assertNull($claimA->fresh()->trx_id);

        // Finish A's call; B still cannot result or review it.
        $this->flushSession();
        $this->actingAs($ownerA)->postJson("/call-center/session/{$start['call_id']}/answered")->assertOk();
        $end = $this->actingAs($ownerA)->postJson("/call-center/session/{$start['call_id']}/hangup",
            ['elapsed_sec' => 20])->assertOk()->json();
        $this->flushSession();
        $this->actingAs($ownerB)->post("/call-center/orders/{$orderA->id}/result", [
            'evidence_id' => $end['evidence_id'], 'confirmed' => true,
        ])->assertNotFound();
        $this->actingAs($ownerB)->post('/call-center/reviews', [
            'call_evidence_id' => $end['evidence_id'], 'note' => 'not mine',
        ])->assertSessionHasErrors('call_evidence_id');
        $this->assertSame(0, CallReview::where('business_id', $b->id)->count());
        $this->assertSame('Pending', $orderA->fresh()->status);
    }

    public function test_seller_without_call_center_pack_is_blocked_everywhere(): void
    {
        // Setup fully done on purpose: the PACK alone must be the gate.
        [$shop, $owner] = $this->seller('Basic Shop', []);
        $this->makeOperating($shop);

        $open = [];
        foreach (array_merge(self::SELLER_PAGES, self::SELLER_LEGACY) as $url) {
            if ($this->actingAs($owner)->get($url)->getStatusCode() === 200) {
                $open[] = "GET {$url} => 200";
            }
        }
        $this->assertSame([], $open, 'No call_center pack, yet open: '.implode('; ', $open));

        $status = $this->actingAs($owner)->postJson('/call-center/session/start',
            ['phone' => '01755551111'])->getStatusCode();
        $this->assertContains($status, [302, 403, 422], "session/start without pack => {$status}");
        $this->actingAs($owner)->post('/call-center/buy-minutes', ['package' => 'starter']);
        $this->assertSame(0, SellerPaymentClaim::where('business_id', $shop->id)
            ->where('kind', SellerPaymentClaim::KIND_CALL_MINUTES)->count());
        $this->assertSame(0, CallLog::where('business_id', $shop->id)->count());
    }

    // ---------------------------------------------------------------- admin rule

    public function test_admin_no_package_no_setup_no_minutes_opens_every_seller_call_page(): void
    {
        // No seller, no CallAccount, no minutes anywhere: the admin works
        // in his own shop directly (owner rule 2026-12-20), nothing gated.
        $this->assertSame(0, CallAccount::whereNotNull('call_package_id')->count());

        $this->assertPagesOk($this->admin, self::SELLER_PAGES);
        $this->assertPagesOk($this->admin, self::SELLER_LEGACY, follow: true);
    }

    public function test_admin_shell_is_unblocked_and_session_call_is_free(): void
    {
        foreach (['/call-center/dashboard', '/call-center/orders', '/call-center/setup'] as $url) {
            $props = $this->actingAs($this->admin)->get($url)->assertOk()->viewData('page')['props'];
            $shell = $props['shell'] ?? null;
            $this->assertIsArray($shell, "GET {$url} has no shell prop");
            $this->assertTrue($shell['has_package'] ?? false, "GET {$url} shell.has_package is not true: ".json_encode($shell));
            $this->assertTrue($shell['setup_done'] ?? false, "GET {$url} shell.setup_done is not true: ".json_encode($shell));
            $this->assertEmpty($shell['block_reason'] ?? null, "GET {$url} shell.block_reason blocks admin: ".json_encode($shell));
            $this->assertFalse((bool) ($shell['fee_overdue'] ?? false), "GET {$url} shell.fee_overdue blocks admin");
            // Dial pad gates on has_package/setup_done/fee_overdue and
            // minutes_left === 0 (CallCenterShell.jsx): none may block.
            $this->assertNotSame(0, $shell['minutes_left'] ?? null,
                "GET {$url} shell.minutes_left=0 puts the admin dial pad in no_minutes");
        }

        // Session call works with zero minutes and charges nothing.
        $start = $this->actingAs($this->admin)->postJson('/call-center/session/start',
            ['phone' => '01755551111'])->assertOk()->json();
        $this->actingAs($this->admin)->postJson("/call-center/session/{$start['call_id']}/answered")->assertOk();
        $end = $this->actingAs($this->admin)->postJson("/call-center/session/{$start['call_id']}/hangup",
            ['elapsed_sec' => 25])->assertOk()->json();
        $this->assertTrue($end['answered']);
        $this->assertSame(0, $end['minutes_charged'], 'Admin call was charged minutes');

        $biz = (int) CallLog::findOrFail($start['call_id'])->business_id;
        $this->assertSame(0, app(CallBalanceService::class)->minutes($biz));

        // A second call right after still works (no balance wall).
        $again = $this->actingAs($this->admin)->postJson('/call-center/session/start',
            ['phone' => '01855551111'])->assertOk()->json();
        $this->actingAs($this->admin)->postJson("/call-center/session/{$again['call_id']}/hangup",
            ['no_answer' => true])->assertOk();
    }
}
