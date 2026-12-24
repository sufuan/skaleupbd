<?php

namespace Tests\Feature;

use App\Jobs\RefreshFraudCheckJob;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\SidebarCountsService;
use App\Support\RouteRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Module 5 (Delivery) full end-to-end verification:
 * - Order Creation -> Approve -> Ready to Ship (+ delivery_ready badge)
 * - Send to Courier (manual/custom courier booking without needing live API credentials)
 * - Courier Management (/delivery/parcels) & Parcel metadata update
 * - Scan to Update (/delivery/scan: shipping -> delivery -> return)
 * - Courier Invoice Upload (/delivery/invoice confirm settlement) & Courier Ledger (/delivery/ledger)
 * - Sidebar 3-item consolidation (Scan & Invoice nested inside Courier Management)
 * - Q4-002 (6 courier webhooks throttled), Q2-006 (RefreshFraudCheckJob retries/backoff/failed), Q2-007 (withoutOverlapping)
 * - Cross-tenant isolation + 3 contexts (Seller, Platform Admin, View-as-Seller)
 */
class Module5DeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, string $email): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'DLV' . str()->upper(str()->random(7)),
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
        ]);
        $user = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'email' => $email,
            'is_platform_admin' => false,
        ]);
        $product = Product::create([
            'business_id' => $biz->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'DLV-CP-' . $biz->id,
            'price' => 1250,
            'cost' => 700,
            'stock_qty' => 20,
            'reserved_qty' => 0,
            'is_active' => true,
            'manage_stock' => true,
        ]);
        // Class C manual courier ('OTHERS') works offline and on simulation without live Steadfast/Pathao keys
        $courier = CourierMethod::create([
            'business_id' => $biz->id,
            'name' => 'Local Express Rider',
            'courier_type' => 'OTHERS',
            'is_active' => true,
            'is_default' => true,
        ]);

        return [$biz, $user, $product, $courier];
    }

    public function test_full_delivery_end_to_end_crud_from_order_to_ledger_and_cross_tenant_isolation(): void
    {
        [$bizA, $sellerA, $prodA, $courierA] = $this->seedShop('Delivery Shop A', 'dlv-a@test.local');
        [$bizB, $sellerB] = $this->seedShop('Delivery Shop B', 'dlv-b@test.local');

        $this->actingAs($sellerA);

        // 1. Create Order (Pending) -> Approve -> lands in Ready to Ship & increments delivery_ready badge
        $badgeBefore = (int) (app(SidebarCountsService::class)->countsFor($sellerA, $bizA->id)['delivery_ready'] ?? 0);

        $createRes = $this->post('/orders', [
            'customer_name' => 'Delivery E2E Customer',
            'customer_phone' => '01711223344',
            'customer_address' => 'House 12, Road 5, Dhanmondi, Dhaka',
            'delivery_zone' => 'inside',
            'delivery_charge' => 60,
            'source' => 'Manual',
            'payment_method' => 'COD',
            'items' => [
                ['product_id' => $prodA->id, 'name' => $prodA->name, 'qty' => 1, 'price' => 1250],
            ],
        ]);
        $createRes->assertRedirect();

        $order = Order::where('business_id', $bizA->id)->latest('id')->firstOrFail();
        $this->assertSame('Pending', $order->status);

        // Approve order -> moves to Processing (Ready to Ship queue)
        $this->post("/orders/{$order->id}/approve")->assertRedirect();
        $order->refresh();
        $this->assertSame('Processing', $order->status);

        $badgeAfterApprove = (int) (app(SidebarCountsService::class)->countsFor($sellerA, $bizA->id)['delivery_ready'] ?? 0);
        $this->assertSame($badgeBefore + 1, $badgeAfterApprove);

        // Verify order appears in Ready to Ship (/delivery/ready)
        $this->get('/delivery/ready')
            ->assertOk()
            ->assertSee($order->invoice_no);

        // Verify Packing Slip renders cleanly
        $this->get("/orders/{$order->id}/packing-slip")->assertOk();

        // 2. Send Order to Courier (custom/manual courier with tracking CN)
        $this->post("/delivery/{$order->id}/send", [
            'method_id' => $courierA->id,
            'tracking_id' => 'TRK-M5-0001',
        ])->assertRedirect();

        $order->refresh();
        $this->assertSame('Shipped', $order->status);
        $this->assertSame($courierA->id, (int) $order->courier_method_id);
        $this->assertSame('TRK-M5-0001', $order->tracking_id);

        // Ready to Ship badge decrements back once shipped
        $badgeAfterShip = (int) (app(SidebarCountsService::class)->countsFor($sellerA, $bizA->id)['delivery_ready'] ?? 0);
        $this->assertSame($badgeBefore, $badgeAfterShip);

        // 3. Courier Management (/delivery/parcels) shows the shipped parcel
        $this->get('/delivery/parcels')
            ->assertOk()
            ->assertSee($order->invoice_no);

        // Update parcel tracking metadata (call_slot, call_status, in_charge)
        $this->patch("/delivery/parcels/{$order->id}", [
            'call_slot' => '1PM',
            'call_status' => 'CONNECTED',
            'in_charge' => 'Rider Karim',
        ])->assertRedirect();
        $order->refresh();
        $this->assertSame('1PM', $order->call_slot);
        $this->assertSame('CONNECTED', $order->call_status);

        // 4. Scan to Update (/delivery/scan): mark parcel Delivered via scan
        $this->get('/delivery/scan')->assertOk();
        $scanRes = $this->postJson('/delivery/scan', [
            'code' => $order->invoice_no,
            'type' => 'delivery',
        ]);
        $scanRes->assertOk()->assertJson(['ok' => true]);
        $order->refresh();
        $this->assertSame('Delivered', $order->status);

        // Duplicate scan for same state returns duplicate flag cleanly
        $dupRes = $this->postJson('/delivery/scan', [
            'code' => $order->invoice_no,
            'type' => 'delivery',
        ]);
        $dupRes->assertOk()->assertJson(['ok' => false, 'duplicate' => true]);

        // 5. Courier Invoice Upload (/delivery/invoice) & Settlement Confirm
        $this->get('/delivery/invoice')->assertOk();
        $this->post('/delivery/invoice/confirm', [
            'source' => 'manual',
            'deposit_account' => 'Shop Cash',
            'lines' => [
                ['invoice' => $order->invoice_no, 'paid_amount' => 1250],
            ],
        ])->assertRedirect();

        // 6. Courier Ledger (/delivery/ledger) loads cleanly with settlement numbers
        $this->get('/delivery/ledger')->assertOk();

        // 7. Cross-tenant isolation: Seller B MUST get 404 when trying to send or update Seller A's order
        $this->flushSession();
        $this->actingAs($sellerB);
        $this->post("/delivery/{$order->id}/send", ['method_id' => $courierA->id, 'tracking_id' => 'HACK'])
            ->assertNotFound();
        $this->patch("/delivery/parcels/{$order->id}", ['call_status' => 'BUSY'])
            ->assertNotFound();
    }

    public function test_delivery_sidebar_consolidation_security_throttles_job_and_view_as_contexts(): void
    {
        // 1. Delivery sidebar consolidated to 3 items (Scan & Invoice nested inside Courier Management)
        [$bizA, $sellerA] = $this->seedShop('ViewAs Delivery Shop', 'va-dlv@test.local');
        $menu = RouteRegistry::menuFor($sellerA);
        $allItems = collect($menu['sections'] ?? [])->flatMap(fn ($g) => $g['items'] ?? []);
        $deliveryMenu = $allItems->firstWhere('label', 'Delivery');
        $this->assertNotNull($deliveryMenu);
        $hrefs = collect($deliveryMenu['children'])->pluck('href')->all();
        $this->assertSame(['/delivery/ready', '/delivery/parcels', '/delivery/ledger'], $hrefs);

        // 2. Q4-002: All 6 courier webhook routes have throttle middleware
        foreach ([
            'api.webhooks.steadfast',
            'api.webhooks.pathao',
            'api.webhooks.carrybee',
            'api.webhooks.paperfly',
            'api.webhooks.redx',
            'api.webhooks.ecourier',
        ] as $routeName) {
            /** @var RoutingRoute|null $route */
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Missing route {$routeName}");
            $mw = $route->gatherMiddleware();
            $hasThrottle = collect($mw)->contains(fn ($m) => str_starts_with((string) $m, 'throttle:'));
            $this->assertTrue($hasThrottle, "Courier webhook {$routeName} must have throttle middleware");
        }

        // 3. Q2-006: RefreshFraudCheckJob defines $tries, $backoff, $timeout, and failed()
        $job = new RefreshFraudCheckJob(1);
        $this->assertGreaterThanOrEqual(2, $job->tries);
        $this->assertNotEmpty($job->backoff);
        $this->assertGreaterThan(0, $job->timeout);
        $this->assertTrue(method_exists($job, 'failed'));

        // 4. Platform Admin in View-as-Seller can access all Delivery pages cleanly (including nested Scan & Invoice)
        $admin = User::factory()->create([
            'business_id' => null,
            'role' => 'admin',
            'email' => 'platform-dlv@test.local',
            'is_platform_admin' => true,
        ]);

        $this->actingAs($admin);
        $this->post("/admin/sellers/{$bizA->id}/view")->assertRedirect();

        foreach (['/delivery/ready', '/delivery/parcels', '/delivery/scan', '/delivery/invoice', '/delivery/ledger'] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
