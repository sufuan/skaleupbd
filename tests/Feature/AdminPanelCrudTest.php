<?php

namespace Tests\Feature;

use App\Models\BusinessWallet;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\PointPack;
use App\Models\SellerPayment;
use App\Models\SellerPaymentClaim;
use App\Models\TokenLedger;
use App\Models\User;
use App\Services\PaymentClaimService;
use App\Services\TokenService;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Admin panel full gate 2026-12-20. The EXISTING platform backend driven
 * through the real routes with the redesign's EXACT payloads and prop
 * names: Platform/Dashboard + Sellers (finalStepModules buckets),
 * SellerDetail (profile / subscribe / payment / add-points / approval
 * card registration credit), Claims (duplicate-TrxID guard), AuditLog,
 * Settings PackagesSettings + Pricing/Registration forms,
 * PlatformDynamicSettings six sections (incl. the FileReader data-URL
 * logo the design actually sends), platform payment gateway, staff and
 * roles for the admin. Design untouched; DB read-back everywhere.
 *
 * Owner rules pinned: admin everything directly, no gate, own shop
 * outside the seller counts and never points-blocked; a seller never
 * reaches an admin surface nor sees platform pricing controls; first
 * seller approval settles the registration pack in the same click,
 * upgrades only by claim approval, no double credit ever; packs are
 * DB rows; the SMS key is encrypted and only ever masked.
 */
class AdminPanelCrudTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private PointPack $pack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00', 'UTC')); // 12:00 Dhaka
        $this->shop(1, 'Fashion Shop', 'approved');
        $this->seller = User::factory()->create(['business_id' => 1, 'is_owner' => true, 'name' => 'Shop Owner']);
        $this->admin = User::factory()->platformAdmin()->create();
        $this->pack = PointPack::create([
            'name' => 'Panel Lite', 'price_bdt' => 500, 'credits' => 330,
            'validity_type' => 'monthly', 'is_active' => true, 'sort' => 1, 'features' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function shop(int $id, string $name, string $status, array $extra = []): void
    {
        DB::table('businesses')->insert(array_merge([
            'id' => $id, 'name' => $name, 'public_id' => 'shop-'.$id, 'status' => $status,
            'owner_name' => 'Owner '.$id, 'phone' => '0171000000'.$id, 'email' => "shop{$id}@example.test",
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
        DB::table('storefronts')->insert([
            'business_id' => $id, 'subdomain' => 'sf-'.$id.'-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function props($u, string $url): array
    {
        return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props'];
    }

    private function balance(int $biz): int
    {
        return app(TokenService::class)->balance($biz);
    }

    private function order(int $biz, string $status, float $total, array $extra = []): Order
    {
        return Order::create(array_merge([
            'business_id' => $biz, 'invoice_no' => 'AD'.random_int(10000, 99999).$biz,
            'customer_name' => 'Karim', 'customer_phone' => '01711111111',
            'status' => $status, 'source' => 'WEB', 'subtotal' => $total, 'grand_total' => $total,
        ], $extra));
    }

    // ---------- Overview + sellers list ----------

    public function test_overview_counts_agree_with_seller_buckets_and_admin_shop_is_out(): void
    {
        $this->shop(2, 'Pending Shop', 'pending');
        $this->shop(3, 'Suspended Shop', 'rejected', ['status_note' => 'Fraud']);
        $this->shop(4, 'Expired Shop', 'approved');
        $this->shop(5, 'No Pack Shop', 'approved');
        // 1: active, expiring in 5 days. 3: suspended WITH a live pack.
        // 4: pack cycle already over.
        foreach ([1, 3, 4] as $biz) {
            app(TokenService::class)->purchase($biz, $this->pack->id, 500, 'bKash', null, null);
        }
        BusinessWallet::where('business_id', 1)->update(['cycle_end' => now()->addDays(5)]);
        BusinessWallet::where('business_id', 4)->update(['cycle_end' => now()->subDay()]);
        $this->order(1, 'Delivered', 1000);
        $this->order(1, 'Pending', 500);
        $this->order(1, 'Cancelled', 9000);
        SellerPayment::create(['business_id' => 1, 'amount' => 777, 'method' => 'Cash', 'note' => 'Manual top-up', 'paid_at' => now()]);

        // The admin's OWN shop, with a pack, an order and money rows:
        // none of it is a seller, an income or a platform order.
        $adminShop = ShopContext::adminShopId();
        app(TokenService::class)->purchase($adminShop, $this->pack->id, 500, 'bKash', null, null);
        $this->order($adminShop, 'Delivered', 55555);

        $p = $this->props($this->admin, '/admin');
        $s = $p['stats'];
        $this->assertSame(5, $s['sellers']);
        $this->assertSame(1, $s['active'], 'suspended/pending never read active - same buckets as the sellers page');
        $this->assertSame(1, $s['expired']);
        $this->assertSame(1, $s['pending_approvals']);
        $this->assertSame(1, $s['expiring_soon']);
        $this->assertSame(5, $s['new_today']);
        $this->assertSame(3, $s['orders_total'], 'admin own orders are not platform seller orders');
        $this->assertEquals(1500, $s['sales_total'], 'cancelled excluded, admin shop excluded');
        // Package income only: 3 x (500 pack + 1000 onboarding), never
        // the 777 manual row, never the admin shop purchase.
        $this->assertEquals(4500, $s['income_total']);
        $this->assertEquals(4500, $s['income_month']);
        $this->assertSame(990, $s['points_sold']);
        $this->assertCount(5, $p['sellers']);
        $this->assertSame(3, collect($p['packages'])->firstWhere('name', 'Panel Lite')['sellers'], 'admin wallet is not a seller on the pack');
        $this->assertSame([1], collect($p['expiring'])->pluck('id')->all());
        $this->assertNotContains('Scalenow Bd', collect($p['recentPayments'])->pluck('seller')->all());

        // Sellers page: the design filters and counts client-side over
        // the whole list, so a search term must not shrink the counts
        // or hide a shop whose phone lives in a setting.
        $p = $this->props($this->admin, '/admin/sellers?q=Fashion&approval=pending');
        $this->assertCount(5, $p['sellers']);
        $this->assertSame('Fashion', $p['q']);
        $this->assertSame('pending', $p['approval']);
        $this->assertSame(1, $p['pendingApprovals']);
        $row = collect($p['sellers'])->firstWhere('id', 3);
        $this->assertSame('rejected', $row['approval_status']);
        $this->assertSame('Fraud', $row['status_note']);
    }

    // ---------- Approvals ----------

    public function test_first_approval_props_show_the_registration_snapshot_and_credit_once(): void
    {
        $this->shop(2, 'Pending Shop', 'pending');
        $claim = app(PaymentClaimService::class)->createClaim(2, $this->pack);
        // The live pack changes after registration: the approval card
        // and the credit must both stay on what the seller signed up for.
        $this->pack->update(['credits' => 999, 'price_bdt' => 900]);

        $p = $this->props($this->admin, '/admin/sellers/2');
        $this->assertSame('Panel Lite', $p['seller']['registration_package']);
        $this->assertSame($this->pack->id, $p['seller']['registration_package_id']);
        $this->assertSame(330, $p['seller']['registration_credits']);
        $this->assertEquals(500, $p['seller']['registration_price_bdt']);
        $this->assertSame('monthly', $p['seller']['registration_validity_type']);

        $this->actingAs($this->admin)->post('/admin/sellers/2/approve', [])->assertSessionHas('success');
        $this->assertSame('approved', DB::table('businesses')->where('id', 2)->value('status'));
        $this->assertSame(330, $this->balance(2), 'snapshot credits, not the edited live pack');
        $this->assertSame(SellerPaymentClaim::APPROVED, $claim->fresh()->status);
        $this->assertEquals(1500, SellerPayment::where('business_id', 2)->sum('amount')); // 500 + onboarding 1000

        // Double approve and a later claim approve credit nothing more.
        $this->actingAs($this->admin)->post('/admin/sellers/2/approve', [])->assertRedirect();
        $this->actingAs($this->admin)->post("/admin/claims/{$claim->id}/approve", [])->assertRedirect();
        $this->assertSame(330, $this->balance(2));
        $this->assertSame(1, TokenLedger::where('business_id', 2)->where('kind', 'purchase')->count());

        $p = $this->props($this->admin, '/admin/audit-log');
        $this->assertSame('approved', $p['decisions'][0]['action']);
        $this->assertSame('Pending Shop', $p['decisions'][0]['shop']);
        $this->assertSame($this->admin->name, $p['decisions'][0]['admin_name']);
    }

    public function test_reject_suspend_restore_and_restore_never_settles_a_later_claim(): void
    {
        $this->shop(2, 'Pending Shop', 'pending');
        // Reject needs the note the seller will read.
        $this->actingAs($this->admin)->from('/admin/sellers/2')
            ->post('/admin/sellers/2/reject', ['status_note' => ''])->assertSessionHasErrors('status_note');
        $this->actingAs($this->admin)->post('/admin/sellers/2/reject', ['status_note' => 'Trade licence missing'])
            ->assertSessionHas('success');
        $this->assertSame('rejected', DB::table('businesses')->where('id', 2)->value('status'));
        $this->assertSame('Trade licence missing', DB::table('businesses')->where('id', 2)->value('status_note'));

        // Approved with no claim, then a claim is opened, then the shop
        // is suspended and restored: restore is NOT a payment approval.
        $this->actingAs($this->admin)->post('/admin/sellers/2/approve', [])->assertSessionHas('success');
        $claim = app(PaymentClaimService::class)->createClaim(2, $this->pack);
        $this->actingAs($this->admin)->post('/admin/sellers/2/reject', ['status_note' => 'Suspended for review'])
            ->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/admin/sellers/2/approve', [])->assertSessionHas('success');
        $this->assertSame('approved', DB::table('businesses')->where('id', 2)->value('status'));
        $this->assertSame(SellerPaymentClaim::PENDING_PAYMENT, $claim->fresh()->status,
            'a claim opened after the first approval waits for its own claim approval');
        $this->assertSame(0, $this->balance(2));

        // The audit log keeps every decision, notes included.
        $p = $this->props($this->admin, '/admin/audit-log');
        $this->assertSame(['approved', 'rejected', 'approved', 'rejected'],
            collect($p['decisions'])->pluck('action')->all());
        $this->assertSame('Trade licence missing', $p['decisions'][3]['note']);
    }

    // ---------- Claims ----------

    public function test_claim_approve_reject_duplicate_trxid_and_unpaid_refused(): void
    {
        $this->shop(2, 'Second Shop', 'approved');
        app(TokenService::class)->purchase(1, $this->pack->id, 500, 'bKash', null, null);
        BusinessWallet::where('business_id', 1)->update(['balance' => 12]);

        // Real seller road: claim, then the offline payment details.
        $this->actingAs($this->seller)->post('/billing/claims', ['pack_id' => $this->pack->id])
            ->assertSessionHas('success');
        $claim = SellerPaymentClaim::where('business_id', 1)->latest('id')->first();
        $this->assertEquals(0, $claim->onboarding_fee_bdt, 'upgrade: no second onboarding fee');
        // Unpaid claims cannot be approved, however the button is pressed.
        $this->actingAs($this->admin)->post("/admin/claims/{$claim->id}/approve", [])->assertSessionHas('error');
        $this->assertSame(12, $this->balance(1));

        $this->actingAs($this->seller)->post("/billing/claims/{$claim->id}/submit", [
            'method' => 'bKash', 'sender_number' => '01711111111', 'trx_id' => 'TRXAAA111',
        ])->assertSessionHas('success');
        $p = $this->props($this->admin, '/admin/claims');
        $this->assertSame(1, $p['counts']['pending_review']);
        $row = collect($p['claims'])->firstWhere('id', $claim->id);
        $this->assertSame('Fashion Shop', $row['shop']);
        $this->assertSame(12, $row['current_balance']);
        $this->assertFalse($row['seller_pending']);

        $this->actingAs($this->admin)->post("/admin/claims/{$claim->id}/approve", [])->assertSessionHas('success');
        $this->assertSame(330, $this->balance(1), 'monthly pack replaces the leftover 12');
        $this->actingAs($this->admin)->post("/admin/claims/{$claim->id}/approve", [])->assertRedirect();
        $this->assertSame(330, $this->balance(1), 'double approve credits nothing');
        // An approved claim cannot be rejected back.
        $this->actingAs($this->admin)->post("/admin/claims/{$claim->id}/reject", ['admin_note' => 'Oops'])
            ->assertSessionHas('error');

        // The same TrxID on another shop, dressed as another method:
        // the design blocks the button, the server refuses the credit.
        $dup = app(PaymentClaimService::class)->createClaim(2, $this->pack);
        app(PaymentClaimService::class)->submitPayment($dup, 'Nagad', '01722222222', 'TRXAAA111');
        $this->actingAs($this->admin)->post("/admin/claims/{$dup->id}/approve", [])->assertSessionHas('error');
        $this->assertSame(0, $this->balance(2));
        $this->assertSame(SellerPaymentClaim::PENDING_REVIEW, $dup->fresh()->status);

        // Reject with the seller-visible note; no credit, seller can retry.
        $this->actingAs($this->admin)->post("/admin/claims/{$dup->id}/reject", ['admin_note' => 'TrxID already used'])
            ->assertSessionHas('success');
        $this->assertSame(SellerPaymentClaim::REJECTED, $dup->fresh()->status);
        $this->assertSame('TrxID already used', $dup->fresh()->admin_note);
        $this->assertSame(0, $this->balance(2));
    }

    // ---------- Seller detail CRUD ----------

    public function test_seller_detail_profile_purchase_payment_points_ledger_customers_refund(): void
    {
        $customer = Customer::create(['business_id' => 1, 'name' => 'Farhana', 'phone' => '01712345678', 'address' => 'Mirpur']);
        $delivered = $this->order(1, 'Delivered', 2000, ['customer_id' => $customer->id]);
        $this->order(1, 'Cancelled', 5000, ['customer_id' => $customer->id]);

        // Profile edit, the design form verbatim (empty strings included).
        $this->actingAs($this->admin)->patch('/admin/sellers/1', [
            'name' => 'Fashion Shop BD', 'owner_name' => 'Rahim Uddin', 'phone' => '01799999999',
            'email' => 'rahim@example.test', 'address' => 'Baburhat, Narsingdi',
        ])->assertSessionHas('success');
        $this->assertSame('Fashion Shop BD', DB::table('businesses')->where('id', 1)->value('name'));

        // Record a purchase with the amount left blank = pack price.
        $this->actingAs($this->admin)->post('/admin/sellers/1/subscribe', [
            'package_id' => $this->pack->id, 'amount' => '', 'method' => 'bKash', 'note' => '',
        ])->assertSessionHas('success');
        $this->assertSame(330, $this->balance(1));
        $this->assertEquals(1500, SellerPayment::where('business_id', 1)->sum('amount'));

        // One order spends one point; the ledger row names its invoice.
        TokenLedger::create(['business_id' => 1, 'kind' => 'deduct', 'amount' => -1, 'balance_after' => 329,
            'order_id' => $delivered->id, 'note' => 'Order entered']);
        BusinessWallet::where('business_id', 1)->update(['balance' => 329]);

        // Free-form payment and manual points (number inputs send strings).
        $this->actingAs($this->admin)->post('/admin/sellers/1/payments', [
            'amount' => '250', 'method' => 'Nagad', 'note' => 'Setup help',
        ])->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/admin/sellers/1/points', [
            'amount' => '50', 'note' => 'Eid bonus',
        ])->assertSessionHas('success');
        $this->assertSame(379, $this->balance(1));
        $this->actingAs($this->admin)->from('/admin/sellers/1')
            ->post('/admin/sellers/1/points', ['amount' => '-10', 'note' => 'Take back'])
            ->assertSessionHasErrors('amount');

        $p = $this->props($this->admin, '/admin/sellers/1');
        $this->assertEquals(1750, $p['seller']['paid_total']);
        $this->assertSame(379, $p['wallet']['balance']);
        $this->assertSame('Panel Lite', $p['wallet']['pack']);
        $this->assertTrue($p['wallet']['refund_eligible']);
        $deduct = collect($p['tokenLedger'])->firstWhere('kind', 'deduct');
        $this->assertSame($delivered->invoice_no, $deduct['invoice'], 'the design prints Order <invoice>');
        $this->assertSame('Panel Lite pack', collect($p['purchaseHistory'])->pluck('label')->first(
            fn ($l) => str_contains($l, 'Panel Lite')));
        $this->assertEquals(2000, $p['customers'][0]['spent'], 'delivered only');
        $this->assertSame(2, $p['customers'][0]['orders']);
        $this->assertSame(330, collect($p['packages'])->firstWhere('id', $this->pack->id)['credits']);

        // 7-day first-purchase refund: money reversed, pack points taken
        // back, the manual bonus stays, and it can never run twice.
        $this->actingAs($this->admin)->post('/admin/sellers/1/refund-first-purchase', [])
            ->assertSessionHas('success');
        $this->assertSame(49, $this->balance(1)); // 379 - 330
        $this->assertEquals(250, SellerPayment::where('business_id', 1)->sum('amount'));
        $this->actingAs($this->admin)->post('/admin/sellers/1/refund-first-purchase', [])
            ->assertSessionHas('error');
        $this->assertSame(49, $this->balance(1));
    }

    // ---------- Packages / pricing / registration ----------

    public function test_package_crud_pricing_and_registration_settings_are_db_dynamic(): void
    {
        // Add-pack form verbatim: strings from number inputs, feature ticks.
        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'Panel Growth', 'price_bdt' => '2500', 'credits' => '2000',
            'validity_type' => 'yearly_wallet', 'features' => ['call_center'],
        ])->assertSessionHas('success');
        $growth = PointPack::where('name', 'Panel Growth')->firstOrFail();
        $this->assertTrue($growth->is_active);
        $this->assertSame(['call_center'], $growth->features);

        $p = $this->props($this->admin, '/settings?group=packages');
        $row = collect($p['packagesData']['packs'])->firstWhere('id', $growth->id);
        $this->assertEquals(2500, $row['price_bdt']);
        $this->assertEquals(1.25, $row['rate']);
        $this->assertSame(['PBX Call Center'], $row['feature_labels']);
        $this->assertSame(0, $row['sellers']);

        // Edit + hide: buyers stop seeing it, the row keeps its history.
        $this->actingAs($this->admin)->patch("/settings/packages/{$growth->id}", [
            'name' => 'Panel Growth Plus', 'price_bdt' => '2700', 'credits' => '2200',
            'validity_type' => 'yearly_wallet', 'active' => false, 'features' => ['call_center'],
        ])->assertSessionHas('success');
        $this->assertFalse($growth->fresh()->is_active);
        $p = $this->props($this->seller, '/billing');
        $this->assertNotContains('Panel Growth Plus', collect($p['packs'])->pluck('name')->all(),
            'a hidden pack is not sold; billing prices are the DB rows');
        $this->assertEquals(500, collect($p['packs'])->firstWhere('name', 'Panel Lite')['price_bdt']);

        // Unknown feature keys never enter a pack.
        $this->actingAs($this->admin)->from('/settings')->post('/settings/packages', [
            'name' => 'Bad', 'price_bdt' => '1', 'credits' => '1',
            'validity_type' => 'monthly', 'features' => ['everything_free'],
        ])->assertSessionHasErrors('features.0');

        // A pack a seller sits on cannot be deleted; a free one can.
        app(TokenService::class)->purchase(1, $this->pack->id, 500, 'bKash', null, null);
        $this->actingAs($this->admin)->delete("/settings/packages/{$this->pack->id}")->assertSessionHas('error');
        $this->assertNotNull($this->pack->fresh());
        $this->actingAs($this->admin)->delete("/settings/packages/{$growth->id}")->assertSessionHas('success');
        $this->assertNull(PointPack::find($growth->id));

        // Pricing form verbatim; the numbers drive the engine at once.
        $this->actingAs($this->admin)->post('/settings/pricing', [
            'points_per_order' => '2', 'onboarding_fee_bdt' => '800', 'onboarding_fee_enabled' => false,
            'low_balance_threshold' => '30', 'payment_instructions' => 'Send money to bKash, then share the TrxID',
            'enforcement_enabled' => true,
        ])->assertSessionHas('success');
        $tokens = app(TokenService::class);
        $this->assertSame(2, $tokens->pointsPerOrder());
        $this->assertEquals(0, $tokens->onboardingFee(), 'fee off = charged nowhere');
        $this->shop(9, 'New Shop', 'approved');
        $claim = app(PaymentClaimService::class)->createClaim(9, $this->pack);
        $this->assertEquals(500, $claim->total_bdt);

        $this->actingAs($this->admin)->post('/settings/registration', [
            'verify_enabled' => true, 'verify_channel' => 'both',
        ])->assertSessionHas('success');
        $p = $this->props($this->admin, '/settings?group=packages');
        $this->assertTrue($p['packagesData']['registration']['verify_enabled']);
        $this->assertSame('both', $p['packagesData']['registration']['verify_channel']);
        $this->assertSame(2, $p['packagesData']['pricing']['points_per_order']);
        $this->assertEquals(800, $p['packagesData']['pricing']['onboarding_fee_bdt']);

        // The platform menu way in.
        $this->actingAs($this->admin)->get('/admin/packages')->assertRedirect('/settings?group=packages');
    }

    // ---------- Platform settings, six sections ----------

    public function test_platform_settings_design_payloads_logo_upload_and_masked_sms_key(): void
    {
        Storage::fake('public');
        // The design's Upload Logo sends a FileReader data URL in
        // logo_url - a 1x1 PNG here, a real photo in the browser.
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        $this->actingAs($this->admin)->post('/admin/settings/branding', [
            'site_name' => 'Scalenow Bd', 'tagline' => 'F-Commerce OS', 'logo_url' => $png,
            'favicon_url' => '', 'announcement_enabled' => true,
            'announcement_text' => 'Eid offer', 'announcement_link' => '/register',
            'registration_open' => true, 'maintenance_mode' => false,
            'maintenance_message' => 'Back soon',
        ])->assertSessionHas('success');
        $p = $this->props($this->admin, '/settings');
        $logo = $p['platformDynamic']['branding']['logo_url'];
        $this->assertStringStartsWith('/storage/platform/', $logo, 'uploaded logo stored as a file, not rejected');
        Storage::disk('public')->assertExists(str_replace('/storage/', '', $logo));
        $this->assertSame('Eid offer', $p['platformDynamic']['branding']['announcement_text']);
        // A script dressed as a logo is still refused.
        $this->actingAs($this->admin)->from('/settings')->post('/admin/settings/branding', [
            'logo_url' => 'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
        ])->assertSessionHasErrors('logo_url');

        $this->actingAs($this->admin)->post('/admin/settings/landing', [
            'hero_badge' => 'Badge', 'hero_title' => 'Title', 'hero_subtitle' => 'Sub',
            'hero_cta' => 'Start', 'hero_secondary_cta' => 'Demo',
            'features' => [['id' => 'f_1', 'title' => 'Courier', 'desc' => 'One click']],
            'how_it_works' => [['step' => '1', 'title' => 'Join', 'desc' => 'Three minutes']],
            'faqs' => [['id' => 'q_1', 'q' => 'Refund?', 'a' => 'Points never come back']],
            'footer_about' => 'About', 'footer_copyright' => '2026 Scalenow Bd',
            'contact' => ['phone' => '01711000999', 'whatsapp' => '01711000999',
                'email' => 'support@example.test', 'address' => 'Narsingdi'],
            'sync_pricing_from_packages' => true,
        ])->assertSessionHas('success');

        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit', 'sender_id' => 'SCALENOW', 'mode' => 'live',
            'api_key' => 'test-sms-key-9876', 'api_key_set' => false, 'api_key_last4' => '', 'api_key_masked' => '',
            'otp_length' => 6, 'otp_expiry_minutes' => 5, 'max_otp_per_hour' => 3,
            'admin_alert_phone' => '01711000999',
        ])->assertSessionHas('success');
        $stored = PlatformSetting::where('key', 'sms_otp')->first()->value;
        $this->assertArrayNotHasKey('api_key', $stored);
        $this->assertSame('test-sms-key-9876', Crypt::decryptString($stored['api_key_enc']));
        // Saving the masked form again (blank key) keeps the key.
        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit', 'sender_id' => 'SCALENOWBD', 'mode' => 'live', 'api_key' => '',
            'otp_length' => 6, 'otp_expiry_minutes' => 5, 'max_otp_per_hour' => 3, 'admin_alert_phone' => '',
        ])->assertSessionHas('success');

        $this->actingAs($this->admin)->post('/admin/settings/courier-platform', [
            'enabled_couriers' => ['PATHAO', 'STEADFAST', 'PAPERFLY', 'CARRYBEE'],
            'sandbox_mode' => false, 'webhook_base_url' => 'https://scalenowbd.com/api/webhooks/courier',
            'auto_sync_interval_minutes' => 15,
        ])->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/admin/settings/call-center-pricing', [
            'rate_per_minute_bdt' => 1.5, 'minimum_recharge_bdt' => 500, 'free_trial_minutes' => 30,
            'included_agent_seats' => 1,
            'packages' => [['id' => 'cc_1', 'name' => 'Custom Minutes', 'minutes' => 500, 'price_bdt' => 700, 'active' => true]],
        ])->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/admin/settings/ai-limits', [
            'default_daily_shop_cap' => 500, 'max_shops_free_tier' => 1, 'allow_custom_seller_prompts' => true,
        ])->assertSessionHas('success');

        // Platform payment numbers sellers pay us on; secrets only as flags.
        $this->actingAs($this->admin)->post('/settings/payment-gateway/platform', [
            'bkash_number' => '01711000999', 'bkash_enabled' => true,
            'nagad_number' => '', 'nagad_enabled' => false, 'rocket_number' => '', 'rocket_enabled' => false,
            'ssl_store_id' => '', 'ssl_enabled' => false, 'ssl_password' => '',
            'shurjo_username' => '', 'shurjo_enabled' => false, 'shurjo_password' => '',
            'instructions' => 'Send money, then share the TrxID',
        ])->assertSessionHas('success');

        $p = $this->props($this->admin, '/settings');
        $d = $p['platformDynamic'];
        $this->assertSame('Title', $d['landing']['hero_title']);
        $this->assertSame('Courier', $d['landing']['features'][0]['title']);
        $this->assertSame('01711000999', $d['landing']['contact']['phone']);
        $this->assertSame('', $d['sms_otp']['api_key']);
        $this->assertTrue($d['sms_otp']['api_key_set']);
        $this->assertSame('9876', $d['sms_otp']['api_key_last4']);
        $this->assertSame('SCALENOWBD', $d['sms_otp']['sender_id']);
        $this->assertArrayNotHasKey('api_key_enc', $d['sms_otp']);
        $this->assertSame(['PATHAO', 'STEADFAST', 'PAPERFLY', 'CARRYBEE'], $d['courier_platform']['enabled_couriers']);
        $this->assertEquals(1.5, $d['call_center_pricing']['rate_per_minute_bdt']);
        $this->assertSame(500, $d['call_center_pricing']['packages'][0]['minutes']);
        $this->assertSame(500, $d['ai_limits']['default_daily_shop_cap']);
        $this->assertSame('01711000999', $p['platformPaymentGateway']['bkash_number']);
        $this->assertStringNotContainsString('test-sms-key', json_encode($p));
    }

    public function test_maintenance_and_registration_switches_are_enforced_admin_passes(): void
    {
        $this->actingAs($this->admin)->post('/admin/settings/branding', [
            'registration_open' => false, 'maintenance_mode' => false,
        ])->assertSessionHas('success');
        auth()->logout();
        $this->get('/register')->assertForbidden();
        $this->post('/register', [])->assertForbidden();

        $this->actingAs($this->admin)->post('/admin/settings/branding', [
            'registration_open' => true, 'maintenance_mode' => true, 'maintenance_message' => 'Back at 6 PM',
        ])->assertSessionHas('success');
        $this->actingAs($this->seller)->get('/dashboard')->assertStatus(503)->assertSee('Back at 6 PM');
        $this->actingAs($this->admin)->get('/admin')->assertOk();
        $this->actingAs($this->admin)->post('/admin/settings/branding', ['maintenance_mode' => false])
            ->assertSessionHas('success');
        $this->actingAs($this->seller)->get('/dashboard')->assertOk();
    }

    // ---------- Access, view-as, staff, tools ----------

    public function test_seller_never_reaches_admin_and_sees_no_platform_controls(): void
    {
        app(TokenService::class)->purchase(1, $this->pack->id, 500, 'bKash', null, null);
        foreach (['/admin', '/admin/sellers', '/admin/sellers/1', '/admin/claims', '/admin/audit-log',
            '/admin/packages', '/admin/storefronts', '/admin/call-center'] as $url) {
            $this->actingAs($this->seller)->get($url)->assertForbidden();
        }
        $this->actingAs($this->seller)->post('/admin/sellers/1/approve', [])->assertForbidden();
        $this->actingAs($this->seller)->post('/admin/sellers/1/points', ['amount' => '9999', 'note' => 'Me'])
            ->assertForbidden();
        $this->actingAs($this->seller)->post('/settings/packages', [
            'name' => 'Free', 'price_bdt' => '0', 'credits' => '9999', 'validity_type' => 'monthly', 'features' => [],
        ])->assertForbidden();
        $this->actingAs($this->seller)->post('/settings/pricing', [])->assertForbidden();
        $this->actingAs($this->seller)->post('/settings/registration', [])->assertForbidden();
        $this->actingAs($this->seller)->post('/settings/payment-gateway/platform', [])->assertForbidden();
        foreach (['branding', 'landing', 'sms-otp', 'courier-platform', 'call-center-pricing', 'ai-limits'] as $s) {
            $this->actingAs($this->seller)->post("/admin/settings/{$s}", [])->assertForbidden();
        }
        $this->assertSame(330, $this->balance(1));

        $p = $this->props($this->seller, '/settings');
        $this->assertNull($p['packagesData'], 'no platform pricing controls for a seller');
        $this->assertNull($p['platformDynamic']);
        $this->assertNull($p['platformPaymentGateway']);
        $this->assertFalse($p['isPlatform']);
    }

    public function test_admin_everything_directly_view_as_audit_staff_and_tools(): void
    {
        // Own shop, no choose-a-shop gate, never points-blocked.
        $p = $this->props($this->admin, '/billing');
        $this->assertFalse($p['blocked']);
        $this->assertFalse($p['low']);
        $this->actingAs($this->admin)->get('/admin/storefronts')->assertOk();
        $this->actingAs($this->admin)->get('/support')->assertRedirect('/module/support');
        $this->actingAs($this->admin)->get('/module/support')->assertOk();

        // Staff and roles in his OWN shop, directly (the design shows the
        // group only when can_manage is true).
        $p = $this->props($this->admin, '/settings');
        $this->assertTrue($p['staffRoles']['can_manage'], 'admin manages his own shop staff');
        $this->actingAs($this->admin)->post('/settings/staff-roles', [
            'name' => 'Platform Caller',
            'ticks' => ['orders' => ['view' => true, 'edit' => true, 'delete' => false, 'export' => false]],
        ])->assertSessionHas('success');
        $role = DB::table('roles')->where('name', 'Platform Caller')->first();
        $this->assertSame(ShopContext::adminShopId(), (int) $role->business_id);
        $this->actingAs($this->admin)->post('/settings/staff', [
            'name' => 'Support Person', 'email' => 'support-person@example.test',
            'password' => 'a-strong-password', 'role_id' => $role->id, 'monthly_salary' => '20000',
        ])->assertSessionHas('success');
        $staff = User::where('email', 'support-person@example.test')->firstOrFail();
        $this->actingAs($this->admin)->patch("/settings/staff/{$staff->id}", [
            'name' => 'Support Person', 'role_id' => $role->id, 'monthly_salary' => '22000',
            'staff_active' => false, 'password' => '',
        ])->assertSessionHas('success');
        $this->assertFalse((bool) $staff->fresh()->staff_active);

        // View-as a seller with full power, then out; both audited.
        $this->actingAs($this->admin)->post('/admin/sellers/1/view')->assertRedirect('/dashboard');
        $p = $this->props($this->admin, '/settings');
        $this->assertTrue($p['staffRoles']['can_manage']);
        $this->assertNotNull($p['platformDynamic'], 'platform sections keep working in view-as');
        $this->actingAs($this->admin)->post('/admin/view-as/exit')->assertRedirect();
        $p = $this->props($this->admin, '/admin/audit-log');
        $this->assertSame('Fashion Shop', $p['rows'][0]['shop']);
        $this->assertSame('closed', $p['rows'][0]['state']);
        $this->assertSame(1, $p['pagination']['total']);
    }
}
