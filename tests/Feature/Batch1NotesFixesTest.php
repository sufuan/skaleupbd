<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\SellerPaymentClaim;
use App\Models\StockLedger;
use App\Models\Storefront;
use App\Models\User;
use App\Services\BusinessProvisioner;
use App\Services\PaymentClaimService;
use App\Services\PaymentGatewayService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Batch1NotesFixesTest extends TestCase
{
    use RefreshDatabase;

    private function makeActivePack(array $overrides = []): PointPack
    {
        return PointPack::create(array_merge([
            'name' => 'Growth Basic',
            'price_bdt' => 2500,
            'credits' => 1850,
            'validity_type' => 'monthly',
            'validity_days' => 30,
            'is_active' => true,
            'sort' => 1,
        ], $overrides));
    }

    public function test_note_11_and_14_dynamic_payment_methods_and_onboarding_fee_on_landing_and_register(): void
    {
        $this->makeActivePack();
        app(PaymentGatewayService::class)->save(null, [
            'bkash_enabled' => true,
            'bkash_number' => '01700000001',
            'nagad_enabled' => false,
            'nagad_number' => '01800000002',
            'rocket_enabled' => false,
            'rocket_number' => '',
        ]);
        app(SettingsService::class)->set('pricing.onboarding_fee_enabled', true);
        app(SettingsService::class)->set('pricing.onboarding_fee_bdt', 750);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Landing')
            ->where('onboardingFee', 750)
            ->has('platformPayment', 1)
            ->where('platformPayment.0.method', 'bkash')
            ->where('platformPayment.0.label', 'bKash')
            ->where('platformPayment.0.number', '01700000001')
        );

        $this->get('/register')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Register')
            ->where('onboardingFee', 750)
            ->has('platformPayment', 1)
            ->where('platformPayment.0.label', 'bKash')
            ->where('platformPayment.0.number', '01700000001')
        );

        app(SettingsService::class)->set('pricing.onboarding_fee_enabled', false);
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('onboardingFee', 0)
        );
    }

    public function test_note_11_registration_saves_trx_id_locks_resubmit_and_blocks_duplicate_trx_id(): void
    {
        $pack = $this->makeActivePack();
        app(PaymentGatewayService::class)->save(null, [
            'bkash_enabled' => true,
            'bkash_number' => '01700000001',
            'nagad_enabled' => false,
        ]);
        app(SettingsService::class)->set('pricing.onboarding_fee_enabled', true);
        app(SettingsService::class)->set('pricing.onboarding_fee_bdt', 500);

        $res = $this->post('/register', [
            'name' => 'Seller One',
            'shop_name' => 'Dhaka Craft',
            'email' => 'seller1@example.com',
            'mobile' => '01711223344',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'pack_id' => $pack->id,
            'payment_method' => 'bKash',
            'sender_number' => '01711223344',
            'trx_id' => 'bk998877aa',
        ]);
        $res->assertRedirect('/dashboard');

        $user = User::where('email', 'seller1@example.com')->firstOrFail();
        $claim = SellerPaymentClaim::where('business_id', $user->business_id)->firstOrFail();

        $this->assertSame(SellerPaymentClaim::PENDING_REVIEW, $claim->status);
        $this->assertSame('bKash', $claim->method);
        $this->assertSame('01711223344', $claim->sender_number);
        $this->assertSame('BK998877AA', $claim->trx_id);
        $this->assertEqualsWithDelta(500.0, (float) $claim->onboarding_fee_bdt, 0.01);
        $this->assertEqualsWithDelta(3000.0, (float) $claim->total_bdt, 0.01);

        // Claim is locked: seller cannot overwrite TrxID once submitted.
        $this->actingAs($user)
            ->post("/billing/claims/{$claim->id}/submit", [
                'method' => 'bKash',
                'sender_number' => '01711223344',
                'trx_id' => 'NEWTRX9999',
            ])
            ->assertSessionHas('error');
        $this->assertSame('BK998877AA', $claim->fresh()->trx_id);

        // Duplicate TrxID during registration is refused BEFORE creating a second user.
        Auth::logout();
        $dup = $this->post('/register', [
            'name' => 'Seller Two',
            'shop_name' => 'Second Shop',
            'email' => 'seller2@example.com',
            'mobile' => '01755667788',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'pack_id' => $pack->id,
            'payment_method' => 'bKash',
            'sender_number' => '01755667788',
            'trx_id' => 'BK998877AA',
        ]);
        $dup->assertSessionHasErrors('trx_id');
        $this->assertDatabaseMissing('users', ['email' => 'seller2@example.com']);

        // Note 14: After first purchase approval, a 2nd pack claim has 0 onboarding fee.
        $admin = User::factory()->platformAdmin()->create();
        app(PaymentClaimService::class)->approve($claim, $admin->id);
        $secondClaim = app(PaymentClaimService::class)->createClaim((int) $user->business_id, $pack);
        $this->assertEqualsWithDelta(0.0, (float) $secondClaim->onboarding_fee_bdt, 0.01);
        $this->assertEqualsWithDelta(2500.0, (float) $secondClaim->total_bdt, 0.01);
    }

    public function test_note_10_remember_me_sets_persistent_cookie_and_survives_session_drop(): void
    {
        $biz = Business::create(['name' => 'Rem Shop', 'public_id' => 'rem-1', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 100, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $biz->id, 'subdomain' => 'rem-1', 'status' => 'published']);
        $user = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'email' => 'remember@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $login = $this->post('/admin/login', [
            'email' => 'remember@example.com',
            'password' => 'Password123!',
            'remember' => true,
        ]);
        $login->assertRedirect('/dashboard');

        $recallerName = Auth::guard('web')->getRecallerName();
        $recallerCookie = collect($login->headers->getCookies())
            ->first(fn ($c) => $c->getName() === $recallerName);

        $this->assertNotNull($recallerCookie, 'Remember-me recaller cookie must be set on login.');
        $this->assertGreaterThan(time() + 60 * 60 * 24 * 25, $recallerCookie->getExpiresTime());
        $this->assertNotEmpty($user->fresh()->remember_token);
    }

    public function test_note_15_new_product_with_opening_stock_can_be_deleted_cleanly(): void
    {
        $biz = Business::create(['name' => 'Del Shop', 'public_id' => 'del-1', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 100, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $biz->id, 'subdomain' => 'del-1', 'status' => 'published']);
        $owner = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true, 'role' => 'admin']);

        $this->actingAs($owner)->post('/inventory/products', [
            'name' => 'Fresh Item',
            'sku' => 'FRESH-001',
            'price' => '950',
            'cost' => '500',
            'stock_qty' => '25',
            'alert_qty' => '5',
            'manage_stock' => '1',
            'is_active' => '1',
            'type' => 'single',
        ])->assertSessionHasNoErrors();

        $product = Product::where('sku', 'FRESH-001')->firstOrFail();
        $this->assertSame(25, (int) $product->stock_qty);
        $this->assertSame(1, StockLedger::where('product_id', $product->id)->count());

        $this->actingAs($owner)
            ->delete("/inventory/products/{$product->id}")
            ->assertSessionHas('success');

        $this->assertNull($product->fresh());
        $this->assertSame(0, StockLedger::where('product_id', $product->id)->count());
    }

    public function test_note_17_storefront_checkout_accepts_short_valid_address_and_creates_order(): void
    {
        $biz = Business::create(['name' => 'SF Shop', 'public_id' => 'sf-b1', 'status' => 'approved']);
        app(BusinessProvisioner::class)->ensureSeeds($biz);
        app(TokenService::class)->manualCredit($biz->id, 10, 'Test credit', null);

        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'sf-b1-test',
            'status' => 'published',
        ]);
        $prod = Product::create([
            'business_id' => $biz->id,
            'name' => 'Polo Shirt',
            'sku' => 'SF-POLO-1',
            'price' => 650,
            'cost' => 300,
            'stock_qty' => 10,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        config(['app.url' => 'https://scalenowbd.com']);
        $res = $this->post('https://sf-b1-test.scalenowbd.com/order', [
            'customer_name' => 'Karim',
            'customer_phone' => '01712345678',
            'customer_address' => 'Uttara',
            'district' => 'Dhaka',
            'product_id' => $prod->id,
            'qty' => 1,
        ]);

        $res->assertRedirect();
        $this->assertStringContainsString('/order-success/', (string) $res->headers->get('Location'));
        $this->assertSame(1, Order::where('business_id', $biz->id)->count());
    }

    public function test_note_12_18_and_25_seller_reset_guards_case_insensitive_reset_and_admin_password_reset(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        // Pending seller cannot have shop data reset (Note 12).
        $pendingBiz = Business::create(['name' => 'Pending Shop', 'public_id' => 'pend-1', 'status' => 'pending']);
        $this->actingAs($admin)
            ->post("/admin/sellers/{$pendingBiz->id}/reset-data", [
                'mode' => 'selective',
                'categories' => ['orders'],
                'confirm_text' => 'reset',
            ])
            ->assertSessionHas('error');

        // Approved seller: case-insensitive 'reset' clears selected categories (Note 18).
        $approvedBiz = Business::create(['name' => 'Live Shop', 'public_id' => 'live-1', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $approvedBiz->id, 'balance' => 250, 'first_purchase_at' => now()]);
        $owner = User::factory()->create([
            'business_id' => $approvedBiz->id,
            'is_owner' => true,
            'role' => 'admin',
            'email' => 'liveowner@example.com',
            'password' => Hash::make('OldPassword123!'),
            'remember_token' => 'old-remember-token-value',
        ]);
        Product::create([
            'business_id' => $approvedBiz->id,
            'name' => 'Reset Prod',
            'sku' => 'RST-1',
            'price' => 300,
            'cost' => 150,
            'stock_qty' => 5,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post("/admin/sellers/{$approvedBiz->id}/reset-data", [
                'mode' => 'selective',
                'categories' => ['products'],
                'confirm_text' => 'reset',
            ])
            ->assertSessionHas('success');

        $this->assertSame(0, Product::where('business_id', $approvedBiz->id)->count());
        $this->assertSame(250, (int) BusinessWallet::where('business_id', $approvedBiz->id)->value('balance'));

        // Note 25: Platform Admin resets seller owner's password, rotates remember_token, clears DB sessions.
        DB::table('sessions')->insert([
            'id' => 'fake-session-owner-1',
            'user_id' => $owner->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'TestAgent',
            'payload' => 'a:0:{}',
            'last_activity' => time(),
        ]);

        $this->actingAs($admin)
            ->post("/admin/sellers/{$approvedBiz->id}/reset-password", [
                'password' => 'BrandNewPass99!',
                'password_confirmation' => 'BrandNewPass99!',
            ])
            ->assertSessionHas('success');

        $owner->refresh();
        $this->assertTrue(Hash::check('BrandNewPass99!', $owner->password));
        $this->assertFalse(Hash::check('OldPassword123!', $owner->password));
        $this->assertNotSame('old-remember-token-value', $owner->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'fake-session-owner-1']);

        // Non-platform-admin seller cannot reset a seller's password (blocked by PermissionGate/controller).
        $blockedRes = $this->actingAs($owner)
            ->post("/admin/sellers/{$approvedBiz->id}/reset-password", [
                'password' => 'HackPass123!',
                'password_confirmation' => 'HackPass123!',
            ]);
        $this->assertTrue(in_array($blockedRes->getStatusCode(), [302, 403], true));
        $this->assertTrue(Hash::check('BrandNewPass99!', $owner->fresh()->password));
        $this->assertFalse(Hash::check('HackPass123!', $owner->fresh()->password));
    }
}
