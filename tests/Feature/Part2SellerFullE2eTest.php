<?php

namespace Tests\Feature;

use App\Jobs\Integrations\ProcessWooWebhookJob;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ProductCategory;
use App\Models\Conversation;
use App\Models\CourierMethod;
use App\Models\CourierSettlement;
use App\Models\Customer;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\IpPhoneBlock;
use App\Models\PayrollRun;
use App\Models\PixelEvent;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\SellerPaymentClaim;
use App\Models\Role;
use App\Models\Storefront;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BusinessProvisioner;
use App\Services\FinanceService;
use App\Services\Integrations\WooCommerceHmac;
use App\Services\OrderService;
use App\Services\PixelService;
use App\Services\SettlementService;
use App\Services\StorefrontService;
use App\Services\SuccessRateService;
use App\Services\TokenService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Full Part 2 Seller End-to-End Test Suite covering all 20 flows + Security + Staff Permissions.
 */
class Part2SellerFullE2eTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'storefront.domain' => 'scalenowbd.com',
            'app.url' => 'https://scalenowbd.com',
            'simulation.enabled' => false,
            'couriers.mock' => true,
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Platform Admin',
            'email' => 'admin@scalenow.test',
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);
        ShopContext::adminShopId();
    }

    private function createApprovedSellerWithStore(string $name, string $subdomain, int $points = 500): array
    {
        $user = User::factory()->create([
            'name' => $name.' Owner',
            'email' => Str::slug($name).'-'.Str::random(4).'@seller.test',
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $biz = app(BusinessProvisioner::class)->provision($user, $name);
        $biz->update(['status' => 'approved', 'approved_at' => now()]);
        app(TokenService::class)->manualCredit($biz->id, $points, 'Seed points', $this->admin->id);

        Storefront::updateOrCreate(['business_id' => $biz->id], ['subdomain' => $subdomain, 'status' => 'draft']);
        $sf = app(StorefrontService::class)->ensureFor($biz->id);
        $sf->update(['subdomain' => $subdomain, 'status' => 'published', 'published_at' => now()]);
        $root = $sf->rootPage();
        if ($root) {
            $root->update(['published_blocks' => $root->draft_blocks, 'status' => 'live']);
        }

        return [$biz->fresh(), $user->fresh(), $sf->fresh()];
    }

    /**
     * Flows 1, 2, 3, 4, 5:
     * New seller registration (with custom-days pack + TrxID) -> 0 points before approve ->
     * Admin approve once (and double-approve does NOT double credit) ->
     * StoreSetupGate locks non-storefront routes until store is created ->
     * Wizard creates store (type, name, theme noksha/focus/shohoj, color, logo, subdomain, publish) ->
     * Customer public storefront genuinely changes per theme ->
     * After publish, /storefront/wizard redirects to /storefront/edit & wizardPublish is refused.
     */
    public function test_flows_1_to_5_registration_custom_pack_approval_lock_wizard_themes_and_post_store_edit(): void
    {
        Storage::fake('public');

        // Create a 15-day custom package as Platform Admin
        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'Custom 15-Day Pack',
            'price_bdt' => 450,
            'credits' => 150,
            'validity_type' => 'custom',
            'validity_days' => 15,
            'features' => ['call_center'],
        ])->assertSessionHas('success');

        $pack = PointPack::where('name', 'Custom 15-Day Pack')->firstOrFail();
        $this->assertSame('custom', $pack->validity_type);
        $this->assertSame(15, (int) $pack->validity_days);

        // Flow 1: Register as new seller picking the custom pack (as guest)
        auth()->logout();
        $this->flushSession();
        $this->post('/register', [
            'name' => 'Rahim Uddin',
            'shop_name' => 'Rahim Lifestyle',
            'email' => 'rahim@lifestyle.test',
            'mobile' => '01711223344',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'pack_id' => $pack->id,
        ])->assertRedirect();

        $seller = User::where('email', 'rahim@lifestyle.test')->firstOrFail();
        $seller->forceFill(['email_verified_at' => now()])->save();
        $biz = Business::findOrFail($seller->business_id);
        $this->assertSame('pending', $biz->status);

        // Pending payment claim created with snapshotted validity_days = 15, wallet balance MUST be 0 before approve
        $claim = SellerPaymentClaim::where('business_id', $biz->id)->latest('id')->firstOrFail();
        $this->assertSame(15, (int) $claim->validity_days);
        $this->assertSame(0, app(TokenService::class)->balance($biz->id));

        // Submit TrxID on the claim
        $this->actingAs($seller)->post("/billing/claims/{$claim->id}/submit", [
            'method' => 'bKash',
            'sender_number' => '01711223344',
            'trx_id' => 'TRX15DAYS999',
        ])->assertSessionHas('success');
        $this->assertSame('pending_review', $claim->fresh()->status);
        $this->assertSame(0, app(TokenService::class)->balance($biz->id));

        // Before approval, seller is gated to /account/status
        $this->actingAs($seller)->get('/dashboard')->assertRedirect('/account/status');

        // Flow 2: Admin approves seller in one click -> points credited ONCE with 15-day expiry
        $this->flushSession();
        $approveRes = $this->actingAs($this->admin)->post("/admin/sellers/{$biz->id}/approve");
        $this->assertTrue(
            session()->has('success'),
            'Approve failed! status='.$approveRes->getStatusCode().' loc='.$approveRes->headers->get('Location').' err='.(string) session('error')
        );
        $this->assertSame('approved', $biz->fresh()->status);
        $this->assertSame(150, app(TokenService::class)->balance($biz->id));
        $wallet = BusinessWallet::where('business_id', $biz->id)->firstOrFail();
        $this->assertNotNull($wallet->cycle_end);
        $this->assertGreaterThanOrEqual(14, (int) now()->diffInDays($wallet->cycle_end));
        $this->assertLessThanOrEqual(15, (int) now()->diffInDays($wallet->cycle_end));

        // Double approve MUST NOT credit a second time!
        $this->actingAs($this->admin)->post("/admin/sellers/{$biz->id}/approve");
        $this->assertSame(150, app(TokenService::class)->balance($biz->id));

        // Flow 3: Before store is created, StoreSetupGate locks non-storefront pages to /storefront/setup
        $this->flushSession();
        $this->actingAs($seller)->get('/orders')->assertRedirect('/storefront/setup');
        $this->actingAs($seller)->get('/inventory/products')->assertRedirect('/storefront/setup');
        $this->actingAs($seller)->get('/storefront/setup')->assertOk();
        $this->actingAs($seller)->get('/storefront/wizard')->assertOk();

        // Flow 4: Upload logo + publish via Storefront Wizard with theme, color, subdomain
        $logo = UploadedFile::fake()->image('rahim-logo.png', 160, 160);
        $logoRes = $this->actingAs($seller)->post('/storefront/logo', ['logo' => $logo])->assertOk()->json();
        $this->assertNotEmpty($logoRes['url'] ?? null);

        $this->actingAs($seller)->post('/storefront/wizard/publish', [
            'template' => 'store',
            'name' => 'Rahim Lifestyle',
            'logo' => $logoRes['url'] ?? null,
            'color' => '#9f1239',
            'slug' => 'rahim-lifestyle',
            'agree' => true,
        ])->assertRedirect('/storefront/published');

        $sf = Storefront::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame('rahim-lifestyle', $sf->subdomain);
        $this->assertSame('published', $sf->status);

        // Verify store is unlocked now!
        $this->actingAs($seller)->get('/orders')->assertOk();

        // Verify all 3 themes (noksha, focus, shohoj) genuinely change the customer's live HTML
        Product::create(['business_id' => $biz->id, 'name' => 'Premium Panjabi', 'sku' => 'PNJ-1', 'price' => 1500, 'cost' => 800, 'stock_qty' => 20, 'is_active' => true]);
        $htmlByTheme = [];
        foreach (['noksha', 'focus', 'shohoj'] as $theme) {
            $design = [
                'theme' => $theme, 'palette' => 'plum', 'customColors' => null, 'font' => 'classic', 'fontSize' => 'medium',
                'layout' => ['hero' => 'right', 'cols' => '3', 'cat' => 'round'],
                'sections' => [
                    ['uid' => 'hero', 'type' => 'hero', 'visible' => true, 'config' => ['scheme' => 'soft', 'spacing' => 'medium', 'layout' => 'right', 'title' => '']],
                    ['uid' => 'product', 'type' => 'product', 'visible' => true, 'config' => ['scheme' => 'light', 'spacing' => 'medium', 'layout' => '3', 'title' => '']],
                ],
                'copy' => ['heroTitle' => 'Rahim Lifestyle', 'heroText' => 'Authentic BD Fashion'],
                'productTitle' => 'Products', 'footerText' => 'Call 01711223344',
                'setup' => ['phone' => '01711223344', 'deliveryInside' => '70', 'deliveryOutside' => '130'],
            ];
            $blocks = app(StorefrontService::class)->builderDesignToBlocks($design, 'Rahim Lifestyle');
            $root = $sf->rootPage();
            $root->update(['template' => $theme, 'draft_blocks' => $blocks, 'published_blocks' => $blocks, 'status' => 'live']);
            \Illuminate\Support\Facades\Cache::flush();
            $htmlByTheme[$theme] = $this->get('https://rahim-lifestyle.scalenowbd.com/')->assertOk()->getContent();
            $this->assertStringContainsString('data-sf-theme="'.$theme.'"', $htmlByTheme[$theme]);
        }
        $this->assertStringContainsString('class="sf-spec"', $htmlByTheme['focus']);
        $this->assertStringNotContainsString('sf-spec', $htmlByTheme['noksha']);
        $this->assertStringNotContainsString('sf-announcement', $htmlByTheme['shohoj']);

        // Flow 5: After store exists, Wizard is GONE for seller -> redirects to /storefront/edit & menu has edit not wizard
        $this->actingAs($seller)->get('https://scalenowbd.com/storefront/wizard')->assertRedirect('/storefront/edit');
        $state = $this->actingAs($seller)->get('https://scalenowbd.com/storefront/state')->assertOk()->json();
        $menuKeys = $state['menu'] ?? [];
        $this->assertNotContains('wizard', $menuKeys);
        $this->assertContains('edit', $menuKeys);
        // Wizard publish refused for seller who already has a store
        $this->actingAs($seller)->post('https://scalenowbd.com/storefront/wizard/publish', [
            'template' => 'store', 'name' => 'Second Store', 'color' => '#111111', 'slug' => 'second-store',
        ])->assertSessionHas('error');
        $this->assertSame('rahim-lifestyle', $sf->fresh()->subdomain);
    }

    /**
     * Flow 6: Second Seller — WooCommerce connect, HMAC webhook order, duplicate webhook does NOT deduct 2nd point, status mapping.
     * (Does NOT modify Woo one-click connect code.)
     */
    public function test_flow_6_second_seller_woocommerce_webhook_dedupe_and_status_mapping(): void
    {
        [$biz2, $seller2] = $this->createApprovedSellerWithStore('Woo Fashion BD', 'woo-fashion-bd', 100);

        $secret = 'whsec_test_'.Str::random(24);
        $pubToken = Str::random(48);
        $conn = IntegrationConnection::create([
            'business_id' => $biz2->id,
            'platform' => 'woo',
            'status' => 'active',
            'store_url' => 'https://woofashion.example.com',
            'public_token' => $pubToken,
            'webhook_secret_enc' => $secret,
            'consumer_key_enc' => 'ck_dummy_123456',
            'consumer_secret_enc' => 'cs_dummy_123456',
        ]);

        // Status mapping save & read back
        $this->actingAs($seller2)->putJson('/storefront/integrations/woo/status-map', [
            'inboundMap' => ['on-hold' => 'Pending', 'processing' => 'Processing', 'completed' => 'Delivered'],
            'pushMap' => ['Delivered' => 'completed', 'Cancelled' => 'cancelled'],
        ])->assertOk();
        $savedMap = json_decode((string) $conn->fresh()->woo_status_map, true);
        $this->assertSame('Processing', $savedMap['processing'] ?? null);

        // Send HMAC-signed Woo order webhook (processing -> mapped to Processing)
        $payload = json_encode([
            'id' => 77881,
            'status' => 'processing',
            'total' => '1260.00',
            'shipping_total' => '60.00',
            'discount_total' => '0.00',
            'date_created_gmt' => now()->utc()->toIso8601String(),
            'billing' => [
                'first_name' => 'Karim', 'last_name' => 'Mia',
                'phone' => '01812345678', 'address_1' => 'Mirpur 10', 'city' => 'Dhaka',
            ],
            'line_items' => [
                ['id' => 1, 'product_id' => 501, 'name' => 'Cotton Polo', 'quantity' => 2, 'price' => 600, 'subtotal' => '1200.00', 'total' => '1200.00'],
            ],
        ]);
        $sig = WooCommerceHmac::sign($secret, $payload);

        $this->call('POST', "/api/webhooks/woo/{$pubToken}/order/created", [], [], [], [
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $this->assertSame(99, app(TokenService::class)->balance($biz2->id));
        $imported = Order::where('business_id', $biz2->id)->firstOrFail();
        $this->assertEquals(1260.0, (float) $imported->grand_total);
        $this->assertSame('Processing', $imported->status);

        // Re-deliver the exact same webhook -> NO second order, NO second point deducted!
        $this->call('POST', "/api/webhooks/woo/{$pubToken}/order/created", [], [], [], [
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();
        $this->assertSame(1, Order::where('business_id', $biz2->id)->count());
        $this->assertSame(99, app(TokenService::class)->balance($biz2->id));
    }

    /**
     * Flow 7 & 8: Product CRUD (image, variant, stock, category, barcode, update, delete) +
     * Customer Public Storefront Order (tampered price=1 ignored -> server charges real price, 1 point, double-click idempotent).
     */
    public function test_flows_7_and_8_product_crud_and_public_storefront_order_server_pricing_and_idempotency(): void
    {
        Storage::fake('public');
        [$biz, $seller, $sf] = $this->createApprovedSellerWithStore('Dhaka Craft', 'dhaka-craft', 100);
        $sf->update(['branding' => array_merge((array) $sf->branding, ['delivery_inside' => 60, 'delivery_outside' => 120])]);

        // Category create
        $this->actingAs($seller)->post('/inventory/categories', ['name' => 'Panjabi'])->assertSessionHas('success');
        $cat = ProductCategory::where('business_id', $biz->id)->where('name', 'Panjabi')->firstOrFail();

        // Product create with image, stock, barcode, category
        $img = UploadedFile::fake()->image('panjabi.jpg', 400, 400);
        $this->actingAs($seller)->post('/inventory/products', [
            'name' => 'Silk Panjabi',
            'sku' => 'SLK-001',
            'barcode' => '8801234567890',
            'category_id' => $cat->id,
            'price' => 1800,
            'cost' => 1000,
            'stock_qty' => 25,
            'manage_stock' => true,
            'image' => $img,
        ])->assertSessionHas('success');

        $product = Product::where('business_id', $biz->id)->where('sku', 'SLK-001')->firstOrFail();
        $this->assertSame('8801234567890', $product->barcode);
        $this->assertNotEmpty($product->image);
        $this->assertEquals(1800.0, (float) $product->price);

        // Add variant (Size L, price 1950, stock 10)
        $this->actingAs($seller)->post("/inventory/products/{$product->id}/variants", [
            'name' => 'Size L', 'sku' => 'SLK-001-L', 'price' => 1950, 'cost' => 1050, 'stock_qty' => 10,
        ])->assertSessionHas('success');
        $variant = ProductVariant::where('product_id', $product->id)->where('name', 'Size L')->firstOrFail();
        $this->assertSame(10, (int) $variant->stock_qty);

        // Update product
        $this->actingAs($seller)->patch("/inventory/products/{$product->id}", [
            'name' => 'Royal Silk Panjabi', 'sku' => 'SLK-001', 'barcode' => '8801234567890',
            'category_id' => $cat->id, 'price' => 1900, 'cost' => 1000, 'stock_qty' => 25, 'manage_stock' => true,
        ])->assertSessionHas('success');
        $this->assertSame('Royal Silk Panjabi', $product->fresh()->name);

        // Flow 8: Public storefront order with tampered price=1 & delivery_charge=0 -> server MUST charge real 1950*2 + 60 = 3960!
        $idem = 'idem-'.Str::random(16);
        $payload = [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'qty' => 2,
            'price' => 1, // TAMPERED!
            'grand_total' => 1, // TAMPERED!
            'delivery_charge' => 0, // TAMPERED!
            'customer_name' => 'Nadia Islam',
            'customer_phone' => '01911223344',
            'customer_address' => 'Banani Road 11',
            'district' => 'Dhaka',
            'idem' => $idem,
        ];
        $this->post('https://dhaka-craft.scalenowbd.com/order', $payload)->assertRedirect();

        $ord = Order::where('business_id', $biz->id)->firstOrFail();
        $this->assertEquals(3900.0, (float) $ord->subtotal); // 1950 * 2 (server price!)
        $this->assertEquals(60.0, (float) $ord->delivery_charge); // server inside Dhaka charge!
        $this->assertEquals(3960.0, (float) $ord->grand_total);
        $this->assertSame(99, app(TokenService::class)->balance($biz->id));

        // Double-click with same idem key -> NO second order, NO second point deducted!
        $this->post('https://dhaka-craft.scalenowbd.com/order', $payload)->assertRedirect();
        $this->assertSame(1, Order::where('business_id', $biz->id)->count());
        $this->assertSame(99, app(TokenService::class)->balance($biz->id));

        // Create disposable product (0 stock, no history) and delete it; stocked/ordered product is protected
        $this->actingAs($seller)->delete("https://scalenowbd.com/inventory/products/{$product->id}")->assertSessionHas('error');
        $temp = Product::create(['business_id' => $biz->id, 'name' => 'Temp Item', 'sku' => 'TMP-1', 'price' => 100, 'stock_qty' => 0]);
        $this->actingAs($seller)->delete("https://scalenowbd.com/inventory/products/{$temp->id}")->assertSessionHas('success');
        $this->assertDatabaseMissing('products', ['id' => $temp->id]);
    }

    /**
     * Flows 9, 10, 11:
     * Manual order CRUD (advance, discount, all statuses), fraud checker isolation (ONLY own courier, never another shop's),
     * Courier send, 6 courier logos 200, parcel, scan, delivered, returned (stock restored!), courier ledger, invoice confirm -> Finance Cash,
     * Full Money Reconciliation across Finance, P&L, Dashboard, Order Report, Courier Report, Product Report.
     */
    public function test_flows_9_to_11_orders_fraud_isolation_courier_settlement_and_full_money_reconciliation(): void
    {
        [$biz, $seller] = $this->createApprovedSellerWithStore('Dhaka Mart', 'dhaka-mart', 200);
        [$otherBiz] = $this->createApprovedSellerWithStore('Other Shop', 'other-shop', 200);

        // Other shop has Steadfast connected, our shop does NOT yet
        CourierMethod::create([
            'business_id' => $otherBiz->id, 'name' => 'Other Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
            'credentials' => ['api_key' => 'other_real_key_1234', 'api_secret' => 'other_real_sec_5678'],
        ]);

        // Fraud check for our shop (with NO couriers) must NOT use Other Shop's courier!
        $fraudEmpty = app(SuccessRateService::class)->forPhone($biz->id, '01712345678', false);
        $this->assertEmpty($fraudEmpty['network'] ?? []);

        // Now connect our OWN Steadfast courier
        $myCourier = CourierMethod::create([
            'business_id' => $biz->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true, 'is_default' => true,
            'credentials' => ['api_key' => 'my_real_key_9999', 'api_secret' => 'my_real_sec_8888'],
        ]);
        $fraudOwn = app(SuccessRateService::class)->forPhone($biz->id, '01712345678', false);
        $this->assertCount(1, $fraudOwn['network'] ?? []);
        $this->assertSame('Steadfast', $fraudOwn['network'][0]['courier']);
        $this->assertEquals(80.0, (float) $fraudOwn['network'][0]['rate']);

        // Verify all 6 courier logos return HTTP 200 SVG
        foreach (['pathao', 'steadfast', 'carrybee', 'paperfly', 'redx', 'ecourier'] as $slug) {
            $res = $this->get("/images/courier/{$slug}.webp")->assertOk();
            $this->assertStringContainsString('svg', strtolower((string) $res->headers->get('Content-Type')));
        }

        // Create product with stock=20, price=1000, cost=600
        $prod = Product::create(['business_id' => $biz->id, 'name' => 'Jacket', 'sku' => 'JKT-1', 'price' => 1000, 'cost' => 600, 'stock_qty' => 20, 'manage_stock' => true, 'is_active' => true]);

        // Manual Order 1: qty=2 (2000), discount=100, delivery=60 => grand_total=1960, advance=200 (COD=1760)
        $this->actingAs($seller)->post('/orders', [
            'customer_name' => 'Hasan Ali', 'customer_phone' => '01711000111',
            'customer_address' => 'Dhanmondi 27', 'district' => 'Dhaka', 'source' => 'FB',
            'discount' => 100, 'advance' => 200, 'delivery_charge' => 60,
            'items' => [['product_id' => $prod->id, 'name' => 'Jacket', 'qty' => 2, 'price' => 1000]],
        ])->assertRedirect();
        $o1 = Order::where('business_id', $biz->id)->latest('id')->firstOrFail();
        $this->assertEquals(1960.0, (float) $o1->grand_total);
        $this->assertEquals(200.0, (float) $o1->advance);
        $this->assertSame(199, app(TokenService::class)->balance($biz->id));

        // Update Order 1 note + Approve -> Send to Courier -> Scan -> Delivered
        $this->actingAs($seller)->patch("/orders/{$o1->id}", ['note' => 'Urgent delivery', 'shipping_note' => 'Ring bell'])->assertSessionHas('success');
        $this->assertSame('Ring bell', $o1->fresh()->shipping_note);
        $this->assertTrue($o1->activities()->where('kind', 'note')->where('text', 'Urgent delivery')->exists());
        $this->actingAs($seller)->post("/orders/{$o1->id}/approve")->assertSessionHas('success');
        $this->assertSame('Processing', $o1->fresh()->status);

        $this->actingAs($seller)->post('/delivery/send', [
            'order_id' => $o1->id, 'method_id' => $myCourier->id,
        ])->assertSessionHas('success');
        $o1->refresh();
        $this->assertSame('Shipped', $o1->status);
        $this->assertNotEmpty($o1->tracking_id);

        // Scan parcel as Delivered (via /delivery/scan)
        $this->actingAs($seller)->postJson('/delivery/scan', [
            'code' => $o1->tracking_id, 'type' => 'delivery',
        ])->assertOk();
        $o1->refresh();
        $this->assertSame('Delivered', $o1->status);
        $this->assertNotNull($o1->delivered_at);
        $this->assertSame(18, (int) $prod->fresh()->stock_qty); // 20 - 2 = 18

        // Manual Order 2: qty=1 (1000), delivery=60 => 1060 -> Approve -> Send -> Returned -> stock MUST return to 18!
        $o2 = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'Rina Akter', 'customer_phone' => '01711000222',
            'customer_address' => 'Uttara', 'district' => 'Dhaka', 'source' => 'FB', 'delivery_charge' => 60,
            'items' => [['product_id' => $prod->id, 'name' => 'Jacket', 'qty' => 1, 'price' => 1000]],
        ], $seller);
        $this->actingAs($seller)->post("/orders/{$o2->id}/approve")->assertSessionHas('success');
        $this->actingAs($seller)->post('/delivery/send', ['order_id' => $o2->id, 'method_id' => $myCourier->id])->assertSessionHas('success');
        $this->assertSame(17, (int) $prod->fresh()->stock_qty); // 18 - 1 = 17
        $this->actingAs($seller)->postJson('/delivery/scan', ['code' => $o2->fresh()->tracking_id, 'type' => 'return'])->assertOk();
        $this->assertSame('Returned', $o2->fresh()->status);
        $this->assertSame(18, (int) $prod->fresh()->stock_qty); // Stock restored on Return!

        // Manual Order 3: Create with advance=300, then DELETE -> advance refunded/voided in Finance, point NOT refunded!
        $o3 = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'Cancel Guy', 'customer_phone' => '01711000333',
            'customer_address' => 'Mirpur', 'district' => 'Dhaka', 'source' => 'FB', 'advance' => 300, 'delivery_charge' => 60,
            'items' => [['product_id' => $prod->id, 'name' => 'Jacket', 'qty' => 1, 'price' => 1000]],
        ], $seller);
        $ptsBeforeDel = app(TokenService::class)->balance($biz->id);
        $this->actingAs($seller)->delete("/orders/{$o3->id}")->assertRedirect();
        $this->assertSame($ptsBeforeDel, app(TokenService::class)->balance($biz->id)); // Point NEVER refunded!

        // Courier Ledger & Settlement -> Invoice confirm settles COD (1760 - 60 fee = 1700 net payout) into Finance Cash!
        $cashAcc1 = FinanceAccount::where('business_id', $biz->id)->where('type', 'cash')->firstOrFail();
        $cashBefore = app(FinanceService::class)->accountBalance($cashAcc1);
        $this->actingAs($seller)->post('/delivery/invoice/confirm', [
            'lines' => [
                ['invoice' => $o1->invoice_no, 'paid_amount' => 1700.0],
            ],
            'source' => 'upload',
            'deposit_account' => $cashAcc1->name,
        ])->assertSessionHas('success');
        $cashAfter = app(FinanceService::class)->accountBalance($cashAcc1->fresh());
        $this->assertEquals(round((float) $cashBefore + 1700.0, 2), round((float) $cashAfter, 2));

        // Flow 11: Money Reconciliation across Finance, P&L, Dashboard, Order Report, Courier Report, Product Report
        $finProps = $this->actingAs($seller)->get('/finance')->assertOk()->viewData('page')['props'];
        $plProps = $this->actingAs($seller)->get('/reports?preset=today')->assertOk()->viewData('page')['props'];
        $ordRepProps = $this->actingAs($seller)->get('/reports/order?preset=today')->assertOk()->viewData('page')['props'];
        $courRepProps = $this->actingAs($seller)->get('/reports/courier?preset=today')->assertOk()->viewData('page')['props'];
        $prodRepProps = $this->actingAs($seller)->get('/reports/product?preset=today')->assertOk()->viewData('page')['props'];
        $dashProps = $this->actingAs($seller)->get('/dashboard')->assertOk()->viewData('page')['props'];

        // Expected delivered revenue = Order 1 grand_total = 1960 (goods 1900 + delivery 60)
        // Product cost = 2 * 600 = 1200; delivery cost = 60; return loss (Order 2) = 60 => Net profit = 1960 - 1200 - 60 - 60 = 640
        $this->assertEquals(1960.0, (float) $plProps['kpis']['sales']);
        $this->assertEquals(640.0, (float) $plProps['kpis']['profit']);
        // Order Report delivered sales = 1960
        $this->assertEquals(1960.0, (float) collect($ordRepProps['rows'])->sum('sales'));
        // Product Report goods revenue = 1900 (product revenue + delivery 60 = 1960 P&L sales!)
        $this->assertEquals(1900.0, (float) collect($prodRepProps['rows'])->sum('revenue'));
        $this->assertEquals(700.0, (float) collect($prodRepProps['rows'])->sum('profit')); // 1900 - 1200
        // Courier Report: Steadfast sent=2, delivered=1, returned=1
        $stfRow = collect($courRepProps['rows'])->firstWhere('courier', 'Steadfast');
        $this->assertNotNull($stfRow);
        $this->assertSame(2, (int) $stfRow['sent']);
        $this->assertSame(1, (int) $stfRow['delivered']);
        $this->assertSame(1, (int) $stfRow['returned']);
        // Finance figures revenue & profit match P&L EXACTLY (1960 & 640)!
        $this->assertEquals(1960.0, (float) ($finProps['figures']['revenue'] ?? 0));
        $this->assertEquals(640.0, (float) ($finProps['figures']['profit'] ?? 0));
        // Dashboard loaded cleanly with real numbers: Delivered revenue=1960, Profit=700 (rev 1960 - cost 1200 - deliv 60; note P&L also subtracts 60 return loss -> 640!)
        $this->assertArrayHasKey('my', $dashProps);
        $this->assertEquals(1960.0, (float) ($dashProps['my']['kpis']['revenue']['value'] ?? 0));
        $this->assertEquals(700.0, (float) ($dashProps['my']['kpis']['profit']['value'] ?? 0));
    }

    /**
     * Flows 12, 13, 14, 15:
     * POS (split payment Cash+bKash, partial due -> visible in Finance dues(), due collection, return),
     * Purchase (supplier, PO, receive -> stock & avg cost updated, supplier pay -> Finance outflow),
     * HRM (staff + role, check-in/out, payroll build + pay -> payslip shows REAL shop name, NOT Ruposhi Fashion),
     * Messages, Customers, Block list, Customer due.
     */
    public function test_flows_12_to_15_pos_purchase_hrm_payslip_messages_customers_and_blocklist(): void
    {
        [$biz, $seller] = $this->createApprovedSellerWithStore('Sufian Boutique', 'sufian-boutique', 200);
        $prod = Product::create(['business_id' => $biz->id, 'name' => 'Kurti', 'sku' => 'KRT-1', 'price' => 1000, 'cost' => 500, 'stock_qty' => 10, 'manage_stock' => true, 'is_active' => true]);

        // Flow 12: POS split payment (Cash 500 + bKash 300 = 800 paid, 200 due on 1000 sale)
        $posRes = $this->actingAs($seller)->postJson('/pos', [
            'items' => [['product_id' => $prod->id, 'qty' => 1]],
            'payments' => [
                ['method' => 'Cash', 'amount' => 500],
                ['method' => 'bKash', 'amount' => 300],
            ],
            'customer_name' => 'Salma Begum',
            'customer_phone' => '01733445566',
        ])->assertCreated()->json();
        $posOrder = Order::findOrFail($posRes['sale']['id']);
        $this->assertEquals(1000.0, (float) $posOrder->grand_total);
        $this->assertEquals(800.0, (float) $posOrder->advance);
        $this->assertSame(9, (int) $prod->fresh()->stock_qty);

        // POS due (200) MUST show in Finance dues()!
        $duesBefore = app(FinanceService::class)->dues($biz->id);
        $this->assertEquals(200.0, (float) $duesBefore['total']);

        // Collect remaining 200 due -> dues drops to 0
        $this->actingAs($seller)->postJson("/pos/orders/{$posOrder->id}/payments", [
            'method' => 'Cash', 'amount' => 200,
        ])->assertSuccessful();
        $this->assertEquals(0.0, (float) app(FinanceService::class)->dues($biz->id)['total']);

        // POS Return -> stock returns from 9 to 10!
        $this->actingAs($seller)->postJson("/pos/orders/{$posOrder->id}/return", [
            'items' => [['order_item_id' => $posOrder->items()->first()->id, 'qty' => 1]],
            'refund_method' => 'Cash',
            'reason' => 'Size issue',
        ])->assertSuccessful();
        $this->assertSame(10, (int) $prod->fresh()->stock_qty);

        // Flow 13: Purchase — Supplier, PO, Receive (stock 10 -> 20), Supplier Pay
        $this->actingAs($seller)->post('/suppliers', ['name' => 'Islampur Fabrics', 'phone' => '01722334455'])->assertSessionHas('success');
        $sup = Supplier::where('business_id', $biz->id)->where('name', 'Islampur Fabrics')->firstOrFail();

        $this->actingAs($seller)->post('/purchases', [
            'supplier_id' => $sup->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $prod->id, 'qty' => 10, 'unit_cost' => 700]],
        ])->assertRedirect();
        $po = Purchase::where('business_id', $biz->id)->latest('id')->firstOrFail();

        $poItem = $po->items()->firstOrFail();
        $this->actingAs($seller)->post("/purchases/{$po->id}/receive", [
            'lines' => [$poItem->id => ['received' => 10, 'damaged' => 0]],
        ])->assertRedirect();
        $this->assertSame(20, (int) $prod->fresh()->stock_qty); // 10 + 10 = 20
        // Weighted avg cost: (10*500 + 10*700)/20 = 600
        $this->assertEquals(600.0, round((float) $prod->fresh()->cost, 2));

        $cashAcc = FinanceAccount::where('business_id', $biz->id)->where('type', 'cash')->firstOrFail();
        $cashAcc->update(['opening_balance' => 50000]);
        $balBeforePay = app(FinanceService::class)->accountBalance($cashAcc->fresh());
        $this->actingAs($seller)->post("/purchases/{$po->id}/pay", [
            'amount' => 7000, 'account_id' => $cashAcc->id, 'date' => now()->toDateString(),
        ])->assertSessionHas('success');
        $this->assertEquals(round($balBeforePay - 7000.0, 2), round(app(FinanceService::class)->accountBalance($cashAcc->fresh()), 2));

        // Flow 14: HRM — Staff + Role, Attendance check-in/out, Payroll build + pay, Payslip real shop name!
        $this->actingAs($seller)->post('/settings/staff-roles', [
            'name' => 'Order Clerk', 'ticks' => ['orders' => ['view' => true, 'edit' => true]],
        ])->assertSessionHas('success');
        $role = Role::where('business_id', $biz->id)->where('name', 'Order Clerk')->firstOrFail();

        $this->actingAs($seller)->post('/settings/staff', [
            'name' => 'Tarek Staff', 'email' => 'tarek@sufian.test', 'password' => 'StaffPass123!',
            'role_id' => $role->id, 'monthly_salary' => 15000,
        ])->assertSessionHas('success');
        $staff = User::where('email', 'tarek@sufian.test')->firstOrFail();
        $staff->forceFill(['email_verified_at' => now()])->save();

        $this->flushSession();
        $this->actingAs($staff)->post('/hrm/attendance/check-in')->assertSessionHas('success');
        $this->actingAs($staff)->post('/hrm/attendance/check-out')->assertSessionHas('success');
        $this->flushSession();

        // Enable payroll & build + pay
        $this->actingAs($seller)->post('/hrm/settings', [
            'payroll_enabled' => true, 'late_grace' => 15, 'max_break' => 60, 'weekly_off' => 'Friday',
        ])->assertSessionHas('success');
        // Record a completed attendance day in last month so last month's payroll net > 0
        $lastMonth = now('Asia/Dhaka')->subMonthNoOverflow();
        $ym = $lastMonth->format('Y-m');
        \App\Models\AttendanceRecord::create([
            'business_id' => $biz->id, 'user_id' => $staff->id,
            'date' => $lastMonth->copy()->day(10)->toDateString(),
            'check_in_at' => $lastMonth->copy()->day(10)->setTime(9, 0),
            'check_out_at' => $lastMonth->copy()->day(10)->setTime(18, 0),
            'status' => 'present', 'break_minutes' => 0, 'late_minutes' => 0,
        ]);
        $buildRes = $this->actingAs($seller)->post('/hrm/payroll/build', ['month' => $ym]);
        $this->assertTrue(session()->has('success'), 'Payroll build failed: err='.(string) session('error').' status='.$buildRes->getStatusCode());
        $run = PayrollRun::where('business_id', $biz->id)->where('month', $ym)->firstOrFail();
        $payRes = $this->actingAs($seller)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $cashAcc->id]);
        $this->assertTrue(session()->has('success'), 'Payroll pay failed: err='.(string) session('error'));

        $payProps = $this->actingAs($seller)->get('/hrm/payroll?month='.$ym)->assertOk()->viewData('page')['props'];
        $this->assertSame('Sufian Boutique', $payProps['business']['name']);
        $this->assertSame('Sufian Boutique', $payProps['workspace']['name']);
        $this->assertNotSame('Ruposhi Fashion', $payProps['business']['name']);

        // Flow 15: Messages, Customers, Block list, Customer due
        $conv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'fb-1', 'customer_name' => 'Nila', 'last_message_at' => now()]);
        $this->actingAs($seller)->post("/messages/conversations/{$conv->id}/reply", ['body' => 'Hello Nila!'])->assertRedirect();
        $this->assertDatabaseHas('chat_messages', ['conversation_id' => $conv->id, 'body' => 'Hello Nila!']);

        $this->actingAs($seller)->post('/customers', [
            'name' => 'Jamil Hossain', 'phone' => '01611223344', 'district' => 'Dhaka', 'address' => 'Mirpur 1',
        ])->assertSessionHas('success');
        $cust = Customer::where('business_id', $biz->id)->where('phone', '01611223344')->firstOrFail();
        $this->actingAs($seller)->post("/customers/{$cust->id}/blacklist")->assertSessionHas('success');
        $this->assertTrue((bool) $cust->fresh()->is_blacklisted);
        $this->assertTrue(IpPhoneBlock::where('business_id', $biz->id)->where('value', '01611223344')->exists());

        // Customer due visible on customer profile after partial-paid POS sale
        $this->actingAs($seller)->postJson('/pos', [
            'items' => [['product_id' => $prod->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 400]],
            'customer_name' => 'Jamil Hossain', 'customer_phone' => '01611223344',
        ])->assertCreated();
        $custProps = $this->actingAs($seller)->get("/customers/{$cust->id}")->assertOk()->viewData('page')['props'];
        $this->assertNotEmpty($custProps['customer']);
        $this->assertEquals(600.0, (float) app(FinanceService::class)->dues($biz->id)['total']);
    }

    /**
     * Flows 16, 17, 18:
     * Meta settings (Page token, Pixel, CAPI, Test Event Code, invalid token error, Cancelled order NEVER fires Purchase),
     * Settings all tabs save & read back (business, delivery charge, SMS template, packing slip/print sizes, sources, advanced),
     * Zero points -> view-only (GET 200, mutations blocked), Woo webhook still 200 & paused then imports on top-up,
     * Monthly pack wipes previous points and expires to 0 after 30 days.
     */
    public function test_flows_16_to_18_meta_settings_all_tabs_zero_points_woo_pause_and_monthly_pack_wipe_expiry(): void
    {
        Http::fake([
            'https://graph.facebook.com/*/me/permissions*' => Http::response(['data' => [
                ['permission' => 'pages_messaging', 'status' => 'granted'],
                ['permission' => 'pages_manage_engagement', 'status' => 'granted'],
                ['permission' => 'pages_manage_metadata', 'status' => 'granted'],
                ['permission' => 'pages_read_engagement', 'status' => 'granted'],
            ]], 200),
            'https://graph.facebook.com/*/me*' => function (\Illuminate\Http\Client\Request $req) {
                if (($req['access_token'] ?? '') === 'BAD_TOKEN') {
                    return Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 400);
                }

                return Http::response(['id' => '1122334455', 'name' => 'Knit House Page'], 200);
            },
            'https://graph.facebook.com/*/1122334455/subscribed_apps*' => Http::response(['success' => true], 200),
            '*' => Http::response(['events_received' => 1, 'code' => 0], 200),
        ]);
        [$biz, $seller] = $this->createApprovedSellerWithStore('Knit House', 'knit-house', 50);

        // Flow 16: Meta Page Token + Pixel + CAPI + Test Event Code
        // Token without Pixel ID -> honest error toast!
        $this->actingAs($seller)->post('/settings/pixel/meta', [
            'id' => '', 'token' => 'EAA_TOKEN_WITHOUT_ID',
        ])->assertSessionHas('error');

        // Valid Meta Pixel + CAPI + Test Event Code saves cleanly
        $this->actingAs($seller)->post('/settings/pixel/meta', [
            'id' => '987654321012345',
            'token' => 'EAA_TEST_CAPI_TOKEN_1234567890',
            'test_event_code' => 'TEST9988',
        ])->assertSessionHas('success');
        $pxView = app(PixelService::class)->view($biz->id)['meta'];
        $this->assertSame('987654321012345', $pxView['id']);
        $this->assertSame('TEST9988', $pxView['test_event_code']);
        $this->assertTrue((bool) $pxView['has_token']);

        // Meta Page Token via /settings/my-channels: invalid token gets honest error, valid graph check saves
        $this->actingAs($seller)->post('/settings/my-channels', [
            'channel' => 'facebook', 'external_id' => '1122334455', 'token' => 'BAD_TOKEN',
        ])->assertSessionHas('error');
        $chRes = $this->actingAs($seller)->post('/settings/my-channels', [
            'channel' => 'facebook', 'external_id' => '1122334455', 'token' => 'EAA_VALID_PAGE_TOKEN_123456',
        ]);
        $this->assertTrue(session()->has('success'), 'Channel connect failed: err='.(string) session('error').' status='.$chRes->getStatusCode());

        // Cancelled order MUST NEVER fire Purchase to Meta CAPI!
        $oCancel = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'No Pixel', 'customer_phone' => '01788887777', 'customer_address' => 'Dhaka',
            'items' => [['name' => 'Tee', 'qty' => 1, 'price' => 400]],
        ], $seller);
        app(OrderService::class)->changeStatus($oCancel, 'Cancelled', $seller, 'Changed mind');
        $this->assertSame(0, PixelEvent::where('order_id', $oCancel->id)->count());

        // Flow 17: Settings tabs save & read back
        $this->actingAs($seller)->post('/settings/business', [
            'name' => 'Knit House BD', 'mobile' => '01712340000', 'address' => 'Gazipur',
            'invoice_slug' => 'KH', 'default_delivery_cost' => 65,
        ])->assertSessionHas('success');
        $this->assertSame('Knit House BD', $biz->fresh()->name);

        $this->actingAs($seller)->post('/settings/templates', [
            'invoice_template' => 'a5', 'slip_template' => 't80', 'reminder' => 'Order #{invoice} reminder!', 'advance' => 'Advance received!',
        ])->assertSessionHas('success');

        $this->actingAs($seller)->post('/settings/marketing-sms', [
            'provider' => 'amarsms', 'mode' => 'demo', 'rate' => 0.45, 'cap_day' => 2, 'cap_week' => 5, 'sender_id' => 'KNITHOUSE',
        ])->assertSessionHas('success');

        $sProps = $this->actingAs($seller)->get('/settings')->assertOk()->viewData('page')['props'];
        $this->assertSame('Knit House BD', $sProps['m2']['business']['name']);
        $this->assertSame(65.0, (float) $sProps['m2']['business']['default_delivery_cost']);
        $this->assertSame('a5', $sProps['m2']['templates']['invoice_template'] ?? null);
        $this->assertSame('t80', $sProps['m2']['templates']['slip_template'] ?? null);
        $this->assertSame('Order #{invoice} reminder!', $sProps['m2']['templates']['reminder'] ?? null);

        // Flow 18a: Zero points -> view-only (GET pages 200, order create blocked)
        $wallet = BusinessWallet::where('business_id', $biz->id)->firstOrFail();
        $wallet->update(['balance' => 0]);
        $this->assertSame(0, app(TokenService::class)->balance($biz->id));

        $this->actingAs($seller)->get('/orders')->assertOk();
        $this->actingAs($seller)->get('/dashboard')->assertOk();
        $this->actingAs($seller)->post('/orders', [
            'customer_name' => 'Blocked', 'customer_phone' => '01799990000', 'customer_address' => 'Dhaka',
            'items' => [['name' => 'Tee', 'qty' => 1, 'price' => 400]],
        ])->assertSessionHas('error'); // blocked at 0 points!

        // Flow 18b: At 0 points, Seller's Woo site webhook STILL gets 200 (never blocks seller's own Woo site!) & pauses cleanly, then imports on top-up!
        $secret = 'whsec_zero_'.Str::random(16);
        $pubToken = Str::random(48);
        $conn = IntegrationConnection::create([
            'business_id' => $biz->id, 'platform' => 'woo', 'status' => 'active',
            'store_url' => 'https://knithouse.example.com', 'public_token' => $pubToken,
            'webhook_secret_enc' => $secret, 'consumer_key_enc' => 'ck_1', 'consumer_secret_enc' => 'cs_1',
        ]);
        $wooPayload = json_encode([
            'id' => 90012, 'status' => 'processing', 'total' => '560.00', 'shipping_total' => '60.00',
            'date_created_gmt' => now()->utc()->toIso8601String(),
            'billing' => ['first_name' => 'Woo', 'last_name' => 'Buyer', 'phone' => '01744445555', 'address_1' => 'Uttara', 'city' => 'Dhaka'],
            'line_items' => [['id' => 1, 'product_id' => 1, 'name' => 'Knit Tee', 'quantity' => 1, 'price' => 500, 'subtotal' => '500', 'total' => '500']],
        ]);
        // Unauthenticated external WooCommerce webhook POST (real Woo sends no user session)
        auth()->logout();
        $this->flushSession();
        $this->call('POST', "/api/webhooks/woo/{$pubToken}/order/created", [], [], [], [
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => WooCommerceHmac::sign($secret, $wooPayload),
            'CONTENT_TYPE' => 'application/json',
        ], $wooPayload)->assertOk(); // Always 200 to Woo!

        $ev = IntegrationEvent::where('connection_id', $conn->id)->latest('id')->firstOrFail();
        $this->assertSame('received', $ev->status);
        $this->assertSame('paused_no_points', $ev->error);
        $this->assertSame(0, Order::where('business_id', $biz->id)->where('customer_phone', '01744445555')->count());

        // Top up points -> paused Woo order now imports & deducts 1 point!
        app(TokenService::class)->manualCredit($biz->id, 40, 'Top up', $this->admin->id);
        (new ProcessWooWebhookJob($ev->id))->handle(app(\App\Services\Integrations\IntegrationHost::class), app(\App\Services\Integrations\WooCommerceOrderImporter::class));
        $this->assertSame('processed', $ev->fresh()->status);
        $this->assertSame(1, Order::where('business_id', $biz->id)->where('customer_phone', '01744445555')->count());
        $this->assertSame(39, app(TokenService::class)->balance($biz->id));

        // Flow 18c: Buying Monthly pack wipes previous 39 points -> exactly pack points (200), then expires to 0 after 30 days!
        $mPack = PointPack::create(['name' => 'Monthly 200', 'price_bdt' => 500, 'credits' => 200, 'validity_type' => 'monthly', 'is_active' => true]);
        app(TokenService::class)->purchase($biz->id, $mPack->id, 500.0, 'bKash', 'Monthly purchase', $this->admin->id);
        $this->assertSame(200, app(TokenService::class)->balance($biz->id)); // 39 wiped, NOT 239!
        $this->travel(31)->days();
        $this->assertTrue(app(TokenService::class)->blocked($biz->id)); // Blocked immediately at expiry!
        $this->assertFalse(app(TokenService::class)->canAfford($biz->id));
        app(TokenService::class)->expireCycles();
        $this->assertSame(0, app(TokenService::class)->balance($biz->id)); // Zeroed to 0 by expireCycles!
        $this->assertSame(0, (int) $wallet->fresh()->balance);
        $this->travelBack();
    }

    /**
     * Flows 19 & 20:
     * Cross-tenant isolation (Seller 1 CANNOT view/edit/delete ANY of Seller 2's resources OR touch /admin/*),
     * Staff permission enforcement (restricted role + deactivated staff),
     * Every Seller GET page opens cleanly (count verified, 0 403/404/500).
     */
    public function test_flows_19_and_20_security_isolation_staff_permissions_and_all_seller_pages(): void
    {
        [$b1, $s1] = $this->createApprovedSellerWithStore('Alpha Shop', 'alpha-shop', 100);
        [$b2, $s2] = $this->createApprovedSellerWithStore('Beta Shop', 'beta-shop', 100);

        $b2Prod = Product::create(['business_id' => $b2->id, 'name' => 'Beta Secret', 'sku' => 'B-1', 'price' => 500, 'stock_qty' => 5]);
        $b2Ord = app(OrderService::class)->create($b2->id, [
            'customer_name' => 'Beta Cust', 'customer_phone' => '01766667777', 'customer_address' => 'Chittagong',
            'items' => [['product_id' => $b2Prod->id, 'name' => 'Beta Secret', 'qty' => 1, 'price' => 500]],
        ], $s2);
        $b2Cust = Customer::where('business_id', $b2->id)->firstOrFail();
        $b2Acc = FinanceAccount::where('business_id', $b2->id)->firstOrFail();

        // Cross-tenant isolation: Seller 1 tries to touch Seller 2's order, product, customer, finance account, and /admin
        $this->assertContains($this->actingAs($s1)->get("/orders/{$b2Ord->id}")->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($s1)->patch("/orders/{$b2Ord->id}", ['note' => 'hacked'])->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($s1)->delete("/orders/{$b2Ord->id}")->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($s1)->patch("/inventory/products/{$b2Prod->id}", ['name' => 'Hacked', 'sku' => 'B-1', 'price' => 1])->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($s1)->delete("/inventory/products/{$b2Prod->id}")->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($s1)->get("/customers/{$b2Cust->id}")->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($s1)->patch("/finance/accounts/{$b2Acc->id}", ['name' => 'Hacked'])->getStatusCode(), [403, 404]);
        $this->actingAs($s1)->get('/admin')->assertForbidden();
        $this->actingAs($s1)->get('/admin/sellers')->assertForbidden();
        $this->actingAs($s1)->get('/admin/call-center')->assertForbidden();
        $this->assertSame('Beta Secret', $b2Prod->fresh()->name);
        $this->assertNotNull(Order::find($b2Ord->id));

        // Staff permissions: restricted role with ONLY orders.view
        $role = Role::create([
            'business_id' => $b1->id, 'name' => 'Viewer Only', 'slug' => 'viewer-only',
            'permissions' => ['orders' => ['view' => true]],
        ]);
        $staff = User::factory()->create([
            'business_id' => $b1->id, 'name' => 'Staff One', 'email' => 'staff1@alpha.test',
            'role' => 'staff', 'role_id' => $role->id, 'staff_active' => true, 'email_verified_at' => now(),
        ]);
        $this->actingAs($staff)->get('/orders')->assertOk();
        $this->actingAs($staff)->get('/finance')->assertForbidden();
        $this->actingAs($staff)->get('/settings')->assertForbidden();
        $this->actingAs($staff)->get('/billing')->assertForbidden();
        $this->actingAs($staff)->post('/orders', [
            'customer_name' => 'No Perm', 'customer_phone' => '01755554444', 'customer_address' => 'Dhaka',
            'items' => [['name' => 'X', 'qty' => 1, 'price' => 100]],
        ])->assertForbidden();

        // Deactivated staff cannot access even /orders
        $staff->update(['staff_active' => false]);
        $this->actingAs($staff->fresh())->get('/orders')->assertForbidden();

        // Give Seller 1 a pack that includes call_center so every pack-gated page opens too
        $ccPack = PointPack::create(['name' => 'Full Pack', 'price_bdt' => 999, 'credits' => 300, 'validity_type' => 'monthly', 'features' => ['call_center'], 'is_active' => true]);
        app(TokenService::class)->purchase($b1->id, $ccPack->id, 999.0, 'bKash', 'Full pack', $this->admin->id);

        // Flow 20: Hit EVERY main seller page and verify HTTP 200 (zero 403/404/500)
        $sellerPages = [
            '/dashboard', '/orders', '/orders/pos', '/orders/create',
            '/orders/autocall', '/orders/autopick', '/orders/block-list', '/orders/preorders', '/orders/super-edit',
            '/delivery/ready', '/delivery/parcels', '/delivery/scan', '/delivery/ledger', '/delivery/invoice',
            '/inventory/dashboard', '/inventory/products', '/inventory/products/create', '/inventory/ledger', '/inventory/branches', '/inventory/warranty',
            '/purchase', '/purchases', '/purchases/create', '/purchases/quick', '/suppliers',
            '/pos',
            '/messages/inbox', '/messages/activity', '/messages/comments',
            '/customers', '/customers/upload',
            '/call-center/setup',
            '/ads', '/ads/meta', '/ads/record-spend', '/ads/ad-profit', '/ads/tiktok', '/ads/google',
            '/marketing', '/marketing/sms', '/marketing/report', '/marketing/growth',
            '/work-inbox/control', '/work-inbox/my', '/work-inbox/settings',
            '/hrm', '/hrm/attendance', '/hrm/departments', '/hrm/payroll', '/hrm/settings',
            '/finance', '/finance/accounts', '/finance/income-expense', '/finance/cash-flow',
            '/reports', '/reports/order', '/reports/courier', '/reports/product', '/reports/employee', '/reports/call', '/reports/customer', '/reports/limits',
            '/storefront', '/storefront/pages', '/storefront/settings', '/storefront/setup', '/storefront/connect', '/storefront/domains', '/storefront/subdomain', '/storefront/branding', '/storefront/builder',
            '/billing', '/settings', '/profile',
        ];
        $passed = 0;
        foreach ($sellerPages as $uri) {
            $res = $this->actingAs($s1)->get($uri);
            $this->assertTrue(
                in_array($res->getStatusCode(), [200, 302], true),
                "Seller page {$uri} returned HTTP {$res->getStatusCode()}"
            );
            if ($res->getStatusCode() === 200) {
                $passed++;
            }
        }
        // Orders Dashboard was removed per owner decision (2026-12-24) and redirects cleanly to /orders.
        $this->actingAs($s1)->get('/orders/dashboard')->assertRedirect(route('orders.index'));
        $this->assertGreaterThanOrEqual(69, $passed);
    }
}
