<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\TokenLedger;
use App\Models\User;
use App\Services\Integrations\IntegrationHost;
use App\Services\OrderService;
use App\Services\StorefrontService;
use App\Services\TokenService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Owner rules (2026-12-20):
 *  1. The platform admin's points are NEVER deducted - his own shop's
 *     orders, test orders, POS sales and public storefront intake need
 *     no balance, deduct nothing and never hit the zero-balance block.
 *  2. The admin can do anything, including creating a store FOR a
 *     seller: view-as wizard / subdomain / publish work full power
 *     even on an unpaid shop (Rule 2's payment lock is the seller's).
 *  3. A seller's test order still cuts 1 point, and an order entering
 *     a seller's shop spends that seller's point whoever pressed it.
 */
class AdminPointsExemptTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $adminBiz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->platformAdmin()->create();
        $this->adminBiz = ShopContext::adminShopId();
        // Zero balance, never purchased - the state that used to block him.
        BusinessWallet::updateOrCreate(
            ['business_id' => $this->adminBiz],
            ['balance' => 0, 'status' => 'active', 'first_purchase_at' => null],
        );
    }

    /** @return array{0: Business, 1: User} */
    private function sellerShop(int $balance = 0, bool $paid = false, string $status = 'approved'): array
    {
        $biz = Business::create(['name' => 'Seller '.uniqid(), 'public_id' => 'seller-'.uniqid(), 'status' => $status]);
        BusinessWallet::create([
            'business_id' => $biz->id, 'balance' => $balance, 'status' => 'active',
            'first_purchase_at' => $paid ? now() : null,
        ]);
        $user = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true]);

        return [$biz, $user];
    }

    private function product(int $biz): Product
    {
        return Product::create([
            'business_id' => $biz, 'name' => 'Test Shirt', 'sku' => 'TS-'.uniqid(),
            'price' => 500, 'cost' => 300, 'stock_qty' => 20, 'is_active' => true,
        ]);
    }

    private function connectionKey(int $biz): void
    {
        ApiKey::create(['business_id' => $biz, 'key_hash' => hash('sha256', uniqid()), 'label' => 'Storefront Connect Website']);
    }

    private function assertAdminWalletUntouched(): void
    {
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $this->adminBiz)->value('balance'));
        $this->assertSame(0, TokenLedger::where('business_id', $this->adminBiz)->count());
    }

    public function test_admin_shop_is_never_blocked_low_or_suspended_at_zero(): void
    {
        $tokens = app(TokenService::class);
        $this->assertTrue($tokens->pointsExempt($this->adminBiz));
        $this->assertTrue($tokens->canAfford($this->adminBiz));
        $this->assertFalse($tokens->blocked($this->adminBiz));
        $this->assertFalse($tokens->isLow($this->adminBiz));
        $this->assertTrue(app(IntegrationHost::class)->hasPoints($this->adminBiz));

        // Even an expired wallet container cannot block him.
        BusinessWallet::where('business_id', $this->adminBiz)
            ->update(['balance' => 50, 'cycle_end' => now()->subDay()]);
        $this->assertTrue($tokens->canAfford($this->adminBiz));
        // ...and the daily expiry job never zeroes it.
        $tokens->expireCycles();
        $this->assertSame(50, (int) BusinessWallet::where('business_id', $this->adminBiz)->value('balance'));
    }

    public function test_admin_own_order_test_order_and_pos_at_zero_deduct_nothing(): void
    {
        $this->product($this->adminBiz);
        $this->connectionKey($this->adminBiz);

        // Manual order through the one intake pipeline.
        app(OrderService::class)->create($this->adminBiz, [
            'customer_name' => 'Admin Customer', 'customer_phone' => '01711111111',
            'customer_address' => 'House 1, Dhaka', 'district' => 'Dhaka', 'status' => 'Pending',
            'items' => [['name' => 'Test Shirt', 'qty' => 1, 'price' => 500]],
        ], $this->admin);

        // Connect Website test order (HTTP, as the admin in his own shop).
        $this->actingAs($this->admin)->post('/storefront/connect/test-order')
            ->assertSessionHas('success');

        // POS counter sale (HTTP).
        $p = Product::where('business_id', $this->adminBiz)->firstOrFail();
        $this->actingAs($this->admin)->post('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1]], 'payment_method' => 'Cash',
        ])->assertRedirect();

        $this->assertSame(3, Order::where('business_id', $this->adminBiz)->count());
        $this->assertSame(1, Order::where('business_id', $this->adminBiz)->where('source', 'POS')->count());
        $this->assertAdminWalletUntouched();
    }

    public function test_public_storefront_intake_for_admin_shop_at_zero_deducts_nothing(): void
    {
        $svc = app(StorefrontService::class);
        $sf = $svc->ensureFor($this->adminBiz);
        $this->assertSame(ShopContext::ADMIN_SHOP, $sf->subdomain);
        $svc->publishChanges($sf->rootPage());
        $sf->update(['status' => 'published', 'published_at' => now()]);
        $p = $this->product($this->adminBiz);

        $this->post('https://'.ShopContext::ADMIN_SHOP.'.scalenowbd.com/order', [
            'customer_name' => 'Public Buyer', 'customer_phone' => '01822222222',
            'customer_address' => 'House 5, Road 2, Mirpur', 'district' => 'Dhaka',
            'product_id' => $p->id, 'qty' => 1, 'idem' => 'idem-'.uniqid(),
        ])->assertRedirectContains('/order-success/');

        $this->assertSame(1, Order::where('business_id', $this->adminBiz)->count());
        $this->assertAdminWalletUntouched();
    }

    public function test_seller_test_order_still_cuts_one_point_and_zero_seller_is_blocked(): void
    {
        [$biz, $seller] = $this->sellerShop(balance: 10, paid: true);
        $this->product($biz->id);
        $this->connectionKey($biz->id);

        $this->actingAs($seller)->post('/storefront/connect/test-order')->assertSessionHas('success');
        $this->assertSame(9, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
        $this->assertSame(1, TokenLedger::where('business_id', $biz->id)->where('kind', 'deduct')->count());

        // Zero balance: the seller's block is exactly as before.
        [$broke, $brokeUser] = $this->sellerShop(balance: 0, paid: true);
        $this->connectionKey($broke->id);
        $this->assertTrue(app(TokenService::class)->blocked($broke->id));
        $this->actingAs($brokeUser)->post('/storefront/connect/test-order')->assertSessionHas('error');
        $this->assertSame(0, Order::where('business_id', $broke->id)->count());
    }

    public function test_admin_in_view_as_creates_and_publishes_store_for_unpaid_seller(): void
    {
        [$biz, $seller] = $this->sellerShop(balance: 0, paid: false);
        $payload = ['template' => 'store', 'name' => 'On Behalf Shop', 'color' => '#411550',
            'slug' => 'on-behalf-'.substr(uniqid(), -6), 'agree' => true];

        // The seller alone still meets Rule 2.
        $this->actingAs($seller)->post('/storefront/wizard/publish', $payload)
            ->assertSessionHas('error');
        $this->assertNull(Storefront::where('business_id', $biz->id)->value('subdomain'));

        // The admin, in view-as, walks the wizard and publishes it.
        $this->actingAs($this->admin)->post(route('platform.viewAs.enter', $biz))->assertRedirect('/dashboard');
        $this->actingAs($this->admin)->postJson('/storefront/onboarding', ['step' => 3, 'payload' => ['name' => 'On Behalf Shop']])
            ->assertOk();
        $this->actingAs($this->admin)->post('/storefront/wizard/publish', $payload)
            ->assertRedirect('/storefront/published');

        $sf = Storefront::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame($payload['slug'], $sf->subdomain);
        $this->assertSame('published', $sf->status);
        // Publishing on behalf invents no payment and no points.
        $this->assertFalse(app(StorefrontService::class)->hasPaid($biz->id));
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }

    public function test_admin_in_view_as_sets_subdomain_and_restores_takedown_for_seller(): void
    {
        [$biz] = $this->sellerShop(balance: 0, paid: false);
        $this->actingAs($this->admin)->post(route('platform.viewAs.enter', $biz))->assertRedirect('/dashboard');

        $slug = 'admin-set-'.substr(uniqid(), -6);
        $this->actingAs($this->admin)->post('/storefront/subdomain', ['subdomain' => $slug])
            ->assertSessionHas('success');
        $svc = app(StorefrontService::class);
        $sf = $svc->ensureFor($biz->id);
        $this->assertSame($slug, $sf->subdomain);

        // A platform takedown is the admin's own to undo.
        $svc->publishChanges($sf->rootPage());
        $sf->update(['status' => 'taken_down']);
        $this->actingAs($this->admin)->post('/storefront/publish')->assertSessionHas('success');
        $this->assertSame('published', $sf->fresh()->status);
    }

    public function test_order_entering_a_seller_shop_spends_the_sellers_point_even_via_admin(): void
    {
        [$biz] = $this->sellerShop(balance: 10, paid: true);
        $this->connectionKey($biz->id);
        $this->actingAs($this->admin)->post(route('platform.viewAs.enter', $biz))->assertRedirect('/dashboard');
        $this->actingAs($this->admin)->post('/storefront/connect/test-order')->assertSessionHas('success');

        // The seller's order, the seller's point - view-as is not a free door.
        $this->assertSame(9, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
        $this->assertAdminWalletUntouched();
    }
}
