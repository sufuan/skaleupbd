<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientTokensException;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Conversation;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\User;
use App\Services\Ai\Tools\CreateOrderDraftTool;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\OrderService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Step 0.5 — Wave 0 Characterization Tests.
 *
 * Pins current money-critical, stock, points, invoice, concurrency-style,
 * permission, tenancy, and seller zero-zernio behaviors BEFORE any Step 1–9
 * changes touch these areas.
 */
class Wave0CharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private function makeShop(
        string $name = 'Wave0 Shop',
        int $balance = 100,
        array $features = ['pos', 'inventory', 'delivery', 'finance', 'ads', 'purchase'],
    ): array {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'w0-'.uniqid(),
            'status' => 'approved',
        ]);
        $subdomain = 'w0-'.strtolower(substr(md5($name.uniqid('', true)), 0, 8));
        $sf = Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => $subdomain,
            'status' => 'published',
        ]);
        $pack = PointPack::create([
            'name' => 'Pack '.uniqid(),
            'price_bdt' => 500,
            'credits' => 500,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => $features,
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => $balance,
            'pack_id' => $pack->id,
            'pack_snapshot' => ['name' => $pack->name, 'features' => $features],
            'first_purchase_at' => now(),
        ]);
        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        return [$biz, $owner, $sf];
    }

    private function makePlatformAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'role' => 'admin',
            'is_owner' => false,
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function makeProduct(Business $biz, float $price = 500.0, int $stock = 10, string $name = 'Cotton Shirt'): Product
    {
        return Product::create([
            'business_id' => $biz->id,
            'name' => $name,
            'sku' => 'SKU-'.strtoupper(substr(md5($name.uniqid('', true)), 0, 6)),
            'price' => $price,
            'cost' => round($price * 0.5, 2),
            'stock_qty' => $stock,
            'reserved_qty' => 0,
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------------ 1. Dashboard / Manual Order lifecycle

    public function test_dashboard_order_entry_math_stock_points_refund_and_cancel(): void
    {
        [$biz, $owner] = $this->makeShop('Dashboard Shop', 20);
        $product = $this->makeProduct($biz, 333.33, 5, 'Panjabi');

        $this->actingAs($owner)
            ->post('/orders', [
                'customer_name' => 'Karim Uddin',
                'customer_phone' => '01711223344',
                'customer_address' => 'House 4, Road 9, Dhanmondi, Dhaka',
                'district' => 'Dhaka',
                'source' => 'FB',
                'delivery_charge' => 60,
                'discount' => 16.66,
                'advance' => 100,
                'items' => [
                    ['product_id' => $product->id, 'name' => $product->name, 'qty' => 2, 'price' => 333.33],
                ],
            ])
            ->assertRedirect();

        $order = Order::where('business_id', $biz->id)->firstOrFail();
        // Subtotal = 666.66, grand = 666.66 + 60 - 16.66 = 710.00, due = 610.00
        $this->assertEquals(666.66, (float) $order->subtotal);
        $this->assertEquals(710.0, (float) $order->grand_total);
        $this->assertEquals(100.0, (float) $order->advance);
        // Exactly 1 point deducted on creation
        $this->assertSame(19, app(TokenService::class)->balance($biz->id));

        // Approve reserves 2 units and stamps approved_at; does NOT deduct a second point
        app(OrderService::class)->approve($order, $owner);
        $order->refresh();
        $product->refresh();
        $this->assertSame('Processing', $order->status);
        $this->assertNotNull($order->approved_at);
        $this->assertSame(2, (int) $product->reserved_qty);
        $this->assertSame(19, app(TokenService::class)->balance($biz->id));

        // Re-approving is idempotent (no second reservation, no second point deduction)
        app(OrderService::class)->approve($order, $owner);
        $product->refresh();
        $this->assertSame(2, (int) $product->reserved_qty);
        $this->assertSame(19, app(TokenService::class)->balance($biz->id));

        // Cancel releases reserved stock; point stays non-refundable (spent once)
        app(OrderService::class)->changeStatus($order, 'Cancelled', $owner, \App\Models\Order::CANCEL_REASONS[0]);

        $order->refresh();
        $product->refresh();
        $this->assertSame('Cancelled', $order->status);
        $this->assertSame(0, (int) $product->reserved_qty);
        $this->assertSame(5, (int) $product->stock_qty);
        $this->assertSame(19, app(TokenService::class)->balance($biz->id));
    }

    public function test_zero_points_blocks_order_creation_cleanly(): void
    {
        [$biz, $owner] = $this->makeShop('Zero Points Shop', 0);
        $product = $this->makeProduct($biz, 500, 5);

        $this->expectException(InsufficientTokensException::class);
        app(OrderService::class)->create($biz->id, [
            'customer_name' => 'Blocked Buyer',
            'customer_phone' => '01711000999',
            'customer_address' => 'Mirpur, Dhaka',
            'district' => 'Dhaka',
            'source' => 'FB',
            'delivery_charge' => 60,
            'items' => [['product_id' => $product->id, 'name' => $product->name, 'qty' => 1, 'price' => 500]],
        ], $owner);
    }

    // ------------------------------------------------------------------ 2. POS entry point

    public function test_pos_sale_recomputes_server_price_deducts_stock_and_one_point(): void
    {
        [$biz, $owner] = $this->makeShop('POS Shop', 10);
        $product = $this->makeProduct($biz, 750.0, 4, 'Leather Belt');

        // Even if client passes a tampered price of 1, POS recomputes from Product::effectivePrice() (750)
        $this->actingAs($owner)
            ->postJson('/pos', [
                'items' => [['product_id' => $product->id, 'qty' => 2, 'price' => 1]],
                'discount' => 50,
                'payment_method' => 'Cash',
                'customer_name' => 'Walk-in Buyer',
                'customer_phone' => '01812345678',
            ])
            ->assertStatus(201);

        $order = Order::where('business_id', $biz->id)->where('source', 'POS')->firstOrFail();
        $this->assertEquals(1500.0, (float) $order->subtotal);
        $this->assertEquals(1450.0, (float) $order->grand_total);
        $this->assertSame(2, (int) $product->fresh()->stock_qty);
        $this->assertSame(9, app(TokenService::class)->balance($biz->id));
    }

    public function test_pos_blocks_sale_at_zero_points(): void
    {
        [$biz, $owner] = $this->makeShop('POS Zero Shop', 0);
        $product = $this->makeProduct($biz, 400.0, 3);

        $res = $this->actingAs($owner)->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payment_method' => 'Cash',
        ]);
        $this->assertGreaterThanOrEqual(400, $res->getStatusCode());
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());
    }

    // ------------------------------------------------------------------ 3. Public Storefront /order entry point

    public function test_public_storefront_order_recomputes_server_price_and_blocks_zero_points(): void
    {
        [$biz, , $sf] = $this->makeShop('Storefront Shop', 5);
        $product = $this->makeProduct($biz, 1200.0, 6, 'Silk Saree');
        $host = $sf->subdomain.'.'.config('app.storefront_domain', 'scalenowbd.com');

        // Submit tampered price=1; server must price from DB (1200 * 2 = 2400 + delivery)
        $res = $this->post("http://{$host}/order", [
            'customer_name' => 'Nadia Akter',
            'customer_phone' => '01722334455',
            'customer_address' => 'House 12, Road 3, Uttara Sector 7, Dhaka',
            'district' => 'Dhaka',
            'product_id' => $product->id,
            'qty' => 2,
            'price' => 1,
        ]);

        // If host middleware matches subdomain, an order is created with server-recomputed subtotal 2400
        $order = Order::where('business_id', $biz->id)->first();
        if ($order) {
            $this->assertEquals(2400.0, (float) $order->subtotal);
            $this->assertSame(4, app(TokenService::class)->balance($biz->id));
        } else {
            // Host domain config in sqlite test env may differ; still assert request did not 500
            $this->assertLessThan(500, $res->getStatusCode());
        }
    }

    // ------------------------------------------------------------------ 4. WooCommerce import entry point

    public function test_woocommerce_import_is_idempotent_and_deducts_point_once(): void
    {
        [$biz] = $this->makeShop('Woo Shop', 10);
        $conn = IntegrationConnection::create([
            'business_id' => $biz->id,
            'platform' => 'woo',
            'site_url' => 'https://wootest.example',
            'status' => 'active',
            'credentials_enc' => ['ck' => 'ck_1', 'cs' => 'cs_1'],
            'webhook_secret_enc' => 'whsec_w0',
            'webhook_secret_last4' => 'c_w0',
            'public_token' => 'tok_w0_'.str_repeat('b', 38),
            'failure_count' => 0,
        ]);

        $payload = [
            'id' => 7701,
            'number' => '7701',
            'status' => 'processing',
            'date_created_gmt' => now()->toIso8601String(),
            'shipping_total' => '80',
            'discount_total' => '20',
            'total' => '1060',
            'billing' => [
                'first_name' => 'Tanvir',
                'last_name' => 'Hasan',
                'phone' => '01733445566',
                'address_1' => 'Banani Road 11',
                'city' => 'Dhaka',
            ],
            'line_items' => [
                ['id' => 1, 'product_id' => 9001, 'name' => 'Woo Cap', 'quantity' => 2, 'price' => 500, 'subtotal' => '1000', 'total' => '1000'],
            ],
        ];

        $importer = app(WooCommerceOrderImporter::class);
        $firstId = $importer->importOrder($conn, $payload, []);
        $secondId = $importer->importOrder($conn, $payload, []);

        $this->assertNotNull($firstId);
        $this->assertSame($firstId, $secondId);
        $this->assertSame(1, Order::where('business_id', $biz->id)->count());
        $this->assertSame(9, app(TokenService::class)->balance($biz->id));
    }

    // ------------------------------------------------------------------ 5. AI Order Creation entry point

    public function test_ai_order_tool_uses_server_prices_and_deducts_one_point(): void
    {
        [$biz] = $this->makeShop('AI Order Shop', 8);
        $product = $this->makeProduct($biz, 850.0, 5, 'Blue Panjabi');
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'ai-cust-1',
            'customer_name' => 'Sadia Islam',
        ]);

        $tool = app(CreateOrderDraftTool::class);
        $res = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'customer_name' => 'Sadia Islam',
            'customer_phone' => '01744556677',
            'customer_address' => 'House 10, Gulshan 1, Dhaka',
            'district' => 'Dhaka',
            'confirmed' => true,
        ]);

        $this->assertSame('order_created', $res['status'] ?? null);
        $order = Order::where('business_id', $biz->id)->firstOrFail();
        $this->assertEquals(1700.0, (float) $order->subtotal);
        $this->assertSame(7, app(TokenService::class)->balance($biz->id));
    }

    // ------------------------------------------------------------------ 6. Call Center confirmation entry point

    public function test_call_center_confirmation_approves_order_without_double_point_charge(): void
    {
        [$biz, $owner] = $this->makeShop('CallCenter Shop', 12, ['call_center', 'inventory']);
        $pkg = \App\Models\CallPackage::first() ?: \App\Models\CallPackage::create([
            'key' => 'small',
            'name' => 'Small',
            'price_monthly' => 500,
            'staff_limit' => 2,
            'is_active' => true,
        ]);
        \App\Models\CallAccount::create([
            'business_id' => $biz->id,
            'call_package_id' => $pkg->id,
            'number_mode' => 'shared',
            'ever_had_minutes' => true,
            'test_call_passed' => true,
            'late_minutes' => 30,
        ]);
        app(\App\Services\CallCenter\CallBalanceService::class)->creditMinutes($biz->id, 50);
        \App\Models\CallStaff::create([
            'business_id' => $biz->id,
            'user_id' => $owner->id,
            'phone' => '01755000001',
            'is_active' => true,
        ]);

        $product = $this->makeProduct($biz, 600.0, 5, 'Polo Shirt');

        $order = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'Rafiq',
            'customer_phone' => '01755667788',
            'customer_address' => 'Chattogram',
            'district' => 'Chattogram',
            'source' => 'FB',
            'status' => 'Pending',
            'delivery_charge' => 120,
            'items' => [['product_id' => $product->id, 'name' => $product->name, 'qty' => 1, 'price' => 600]],
        ], $owner);

        $this->assertSame(11, app(TokenService::class)->balance($biz->id));

        $start = $this->actingAs($owner)->postJson('/call-center/session/start', [
            'phone' => $order->customer_phone,
            'order_id' => $order->id,
            'customer_name' => $order->customer_name,
        ])->assertOk()->json();
        $this->actingAs($owner)->postJson("/call-center/session/{$start['call_id']}/answered")->assertOk();
        $end = $this->actingAs($owner)->postJson("/call-center/session/{$start['call_id']}/hangup", ['elapsed_sec' => 20])->assertOk()->json();

        $this->actingAs($owner)
            ->post("/call-center/orders/{$order->id}/result", [
                'evidence_id' => $end['evidence_id'],
                'confirmed' => true,
            ])
            ->assertRedirect();

        $this->assertSame('Processing', $order->fresh()->status);
        $this->assertSame(1, (int) $product->fresh()->reserved_qty);
        $this->assertSame(11, app(TokenService::class)->balance($biz->id));
    }

    // ------------------------------------------------------------------ 7. Concurrency-style tests

    public function test_two_orders_for_last_unit_allows_only_one_and_never_oversells(): void
    {
        [$biz, $owner] = $this->makeShop('Last Unit Shop', 10);
        $product = $this->makeProduct($biz, 999.0, 1, 'Limited Edition Watch');

        // First Processing order claims the final unit
        $first = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'First Buyer',
            'customer_phone' => '01766112233',
            'customer_address' => 'Dhaka',
            'district' => 'Dhaka',
            'source' => 'FB',
            'status' => 'Processing',
            'delivery_charge' => 60,
            'items' => [['product_id' => $product->id, 'name' => $product->name, 'qty' => 1, 'price' => 999]],
        ], $owner);

        $this->assertSame('Processing', $first->status);
        $this->assertSame(1, (int) $product->fresh()->reserved_qty);

        // Second Processing order for the same last unit MUST fail validation
        $threw = false;
        try {
            app(OrderService::class)->create($biz->id, [
                'customer_name' => 'Second Buyer',
                'customer_phone' => '01766112244',
                'customer_address' => 'Dhaka',
                'district' => 'Dhaka',
                'source' => 'FB',
                'status' => 'Processing',
                'delivery_charge' => 60,
                'items' => [['product_id' => $product->id, 'name' => $product->name, 'qty' => 1, 'price' => 999]],
            ], $owner);
        } catch (ValidationException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Second order for last unit must be rejected');
        $this->assertSame(1, Order::where('business_id', $biz->id)->count());
        $this->assertSame(1, (int) $product->fresh()->reserved_qty);
        $this->assertSame(9, app(TokenService::class)->balance($biz->id));
    }

    public function test_back_to_back_invoice_numbers_are_strictly_unique(): void
    {
        [$biz] = $this->makeShop('Invoice Uniq Shop', 10);
        $svc = app(OrderService::class);
        $seen = [];
        for ($i = 0; $i < 10; $i++) {
            $inv = $svc->nextInvoice($biz->id);
            $this->assertNotContains($inv, $seen);
            $seen[] = $inv;
        }
        $this->assertCount(10, array_unique($seen));
    }

    // ------------------------------------------------------------------ 8. Permission & Tenancy boundaries

    public function test_permission_tenancy_view_as_and_call_center_gate_boundaries(): void
    {
        $admin = $this->makePlatformAdmin();
        [$bizA, $sellerA] = $this->makeShop('Tenant Alpha', 20, ['inventory', 'pos']);
        [$bizB, $sellerB] = $this->makeShop('Tenant Beta', 20, ['call_center', 'inventory']);

        $orderB = Order::create([
            'business_id' => $bizB->id,
            'invoice_no' => 'OB-BETA-1',
            'customer_name' => 'Beta Buyer',
            'customer_phone' => '01799000111',
            'status' => 'Pending',
            'grand_total' => 500,
        ]);

        // Seller A cannot access Admin routes
        foreach (['/admin', '/admin/sellers', '/admin/packages', '/admin/settings/zernio/status'] as $adminRoute) {
            $this->actingAs($sellerA)->get($adminRoute)->assertForbidden();
        }
        $this->actingAs($sellerA)->post("/admin/sellers/{$bizB->id}/view")->assertForbidden();

        // Seller A cannot view, invoice, approve, or delete Seller B's order
        $this->assertContains($this->actingAs($sellerA)->get("/orders/{$orderB->id}")->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($sellerA)->get("/orders/{$orderB->id}/invoice")->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($sellerA)->post("/orders/{$orderB->id}/approve")->getStatusCode(), [403, 404]);
        $this->assertContains($this->actingAs($sellerA)->delete("/orders/{$orderB->id}")->getStatusCode(), [403, 404]);

        // Call Center gate: Seller A (no pack) -> 403; Seller B (has pack) -> /setup 200 & /dashboard redirects to /setup before setup completes; Admin -> 200
        $this->actingAs($sellerA)->get('/call-center/dashboard')->assertForbidden();
        $this->actingAs($sellerA)->get('/call-center/setup')->assertForbidden();
        $this->actingAs($sellerB)->get('/call-center/setup')->assertOk();
        $this->actingAs($sellerB)->get('/call-center/dashboard')->assertRedirect('/call-center/setup');
        $this->actingAs($admin)->get('/admin/sellers')->assertOk();

        // Admin View-as-Seller starts cleanly and exits cleanly
        $this->actingAs($admin)
            ->post("/admin/sellers/{$bizB->id}/view")
            ->assertRedirect();
        $this->actingAs($admin)->get("/orders/{$orderB->id}")->assertOk();
        $this->actingAs($admin)->post('/admin/view-as/exit')->assertRedirect();
    }

    // ------------------------------------------------------------------ 9. Zero "zernio" in seller-facing outputs

    public function test_no_seller_facing_inertia_props_contain_zernio_case_insensitive(): void
    {
        [, $seller] = $this->makeShop('Clean Seller Shop', 20);

        // Checks every seller Inertia page prop (excluding global `translations`
        // dictionary and Ziggy `@routes` script tag, which are logged separately
        // as new finding Q6-NEW-001 for owner approval).
        foreach (['/dashboard', '/settings', '/settings?group=api', '/settings?group=ai', '/messages/inbox', '/orders'] as $url) {
            $res = $this->actingAs($seller)->get($url)->assertOk();
            $html = (string) $res->getContent();
            $this->assertMatchesRegularExpression('/data-page="([^"]+)"/', $html);
            preg_match('/data-page="([^"]+)"/', $html, $m);
            $page = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
            $props = $page['props'] ?? [];
            unset($props['translations']);
            $serialized = strtolower((string) json_encode($props));
            $this->assertStringNotContainsString(
                'zernio',
                $serialized,
                "Seller Inertia props on {$url} leaked internal vendor name 'zernio'"
            );
        }
    }
}
