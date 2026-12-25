<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\CustomerLoyaltyLedger;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SmsLog;
use App\Models\Storefront;
use App\Models\User;
use App\Services\CustomerLoyaltyService;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Support\RouteRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Module 10 Step 0.5 (Ads Fixes + Customers Full Details Report & Loyalty Points):
 * - Ads audit fixes: Q4-002 throttles, Q2-007 withoutOverlapping, /module/ads 404, orphan Ads/Index.jsx removed
 * - Customers sidebar single link (no dropdown, no Bulk Upload), /customers/upload redirects safely
 * - Dual phone format support (01... & 8801..., Bangla digits, canonical 8801XXXXXXXXX via to880())
 * - Customer Loyalty Points ledger (auto earn on Delivered, auto reverse on Returned, manual award/redeem, atomic overdraft block, cross-tenant 404)
 * - Customer Full Details Report (products/services, channels, status breakdown, financials/COGS/RTO/SMS expense, net profit, chats & SMS)
 */
class Module10AdsCustomersTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, string $email): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'M10'.str()->upper(str()->random(7)),
            'status' => 'approved',
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
            'first_purchase_at' => now(),
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'm10-'.strtolower(str()->random(6)),
            'status' => 'published',
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'email' => $email,
            'is_platform_admin' => false,
        ]);

        return [$biz, $seller];
    }

    public function test_ads_audit_fixes_throttles_schedule_and_cleanup(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());
        $findMiddleware = function (string $uri, string $method) use ($routes): array {
            $match = $routes->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));
            $this->assertNotNull($match, "Expected route {$method} /{$uri} to exist");

            return $match->gatherMiddleware();
        };

        foreach (['ads/connect', 'ads/sync', 'ads/sync-all', 'ads/test-connection', 'ads/platform/{platform}/connect', 'settings/pixel/{provider}/test'] as $uri) {
            $this->assertTrue(
                collect($findMiddleware($uri, 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')),
                "Route POST /{$uri} must have throttle middleware (Q4-002)",
            );
        }

        $schedule = app(Schedule::class);
        $adsSync = collect($schedule->events())->first(fn ($ev) => str_contains((string) $ev->command, 'ads:sync-meta'));
        $this->assertNotNull($adsSync);
        $this->assertTrue((bool) $adsSync->withoutOverlapping);
        $this->assertSame(10, (int) $adsSync->expiresAt);

        $this->assertFileDoesNotExist(resource_path('js/Pages/Ads/Index.jsx'));

        [, $seller] = $this->seedShop('Ads Shop', 'ads-m10@test.local');
        $this->actingAs($seller)->get('/module/ads')->assertStatus(404);
    }

    public function test_customers_sidebar_is_single_link_without_bulk_upload_and_phone_dual_format(): void
    {
        [, $seller] = $this->seedShop('Cust Menu Shop', 'cust-menu-m10@test.local');

        $menu = RouteRegistry::menuFor($seller);
        $customersItem = null;
        foreach ($menu['sections'] ?? [] as $sec) {
            foreach ($sec['items'] ?? [] as $it) {
                if (($it['href'] ?? '') === '/customers') {
                    $customersItem = $it;
                }
            }
        }
        $this->assertNotNull($customersItem);
        $this->assertSame('/customers', $customersItem['href']);
        $this->assertArrayNotHasKey('children', $customersItem);
        $this->assertFileDoesNotExist(resource_path('js/Pages/Customers/Upload.jsx'));

        $this->actingAs($seller)->get('/customers/upload')->assertRedirect('/customers');

        // Dual phone format acceptance + canonical 8801XXXXXXXXX helper
        $this->assertSame('8801712345678', PhoneNormalizer::to880('01712345678'));
        $this->assertSame('8801712345678', PhoneNormalizer::to880('8801712345678'));
        $this->assertSame('8801712345678', PhoneNormalizer::to880('+880 1712-345678'));
        $this->assertSame('8801712345678', PhoneNormalizer::to880('০১৭১২৩৪৫৬৭৮'));
        $this->assertTrue(PhoneNormalizer::isValidBdMobile('8801712345678'));
        $this->assertTrue(PhoneNormalizer::isValidBdMobile('01712345678'));
        $this->assertFalse(PhoneNormalizer::isValidBdMobile('01012345678'));
        $variants = PhoneNormalizer::variants('8801712345678');
        $this->assertContains('01712345678', $variants);
        $this->assertContains('8801712345678', $variants);
        $this->assertContains('+8801712345678', $variants);
    }

    public function test_customer_full_details_report_and_loyalty_points_lifecycle(): void
    {
        [$bizA, $sellerA] = $this->seedShop('Loom Fashion', 'loom-m10@test.local');
        [, $sellerB] = $this->seedShop('Other Shop', 'other-m10@test.local');

        $product = Product::create([
            'business_id' => $bizA->id,
            'name' => 'Cotton Panjabi - Blue',
            'sku' => 'CP-102',
            'price' => 1250,
            'cost' => 700,
            'stock_qty' => 20,
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $bizA->id,
            'name' => 'Tariqul Islam',
            'phone' => '01712345678',
            'address' => 'House 12, Dhanmondi',
            'district' => 'Dhaka',
        ]);

        // Create Order #1 (Messenger, Delivered -> auto-earns floor(2560/100) = 25 points)
        $orderSvc = app(OrderService::class);
        $o1 = $orderSvc->create($bizA->id, [
            'customer_name' => 'Tariqul Islam',
            'customer_phone' => '8801712345678', // entered in 880 format!
            'customer_address' => 'House 12, Dhanmondi',
            'district' => 'Dhaka',
            'source' => 'MESSENGER',
            'delivery_charge' => 60,
            'status' => 'Processing',
            'items' => [['product_id' => $product->id, 'name' => $product->name, 'qty' => 2, 'price' => 1250]],
        ], $sellerA);
        $this->assertSame($customer->id, (int) $o1->customer_id);

        $orderSvc->changeStatus($o1, 'Shipped', $sellerA);
        $orderSvc->changeStatus($o1, 'Delivered', $sellerA);
        $this->assertSame(25, (int) $customer->fresh()->loyalty_points);

        // Idempotency: re-calling earnForOrder never double-awards
        $this->assertNull(app(CustomerLoyaltyService::class)->earnForOrder($o1->fresh(), $sellerA));
        $this->assertSame(25, (int) $customer->fresh()->loyalty_points);

        // Create Order #2 (WhatsApp, Delivered -> +13 pts = 38, then Returned -> reverses -13 pts = 25)
        $o2 = $orderSvc->create($bizA->id, [
            'customer_name' => 'Tariqul Islam',
            'customer_phone' => '01712345678',
            'customer_address' => 'House 12, Dhanmondi',
            'district' => 'Dhaka',
            'source' => 'WHATSAPP',
            'delivery_charge' => 60,
            'status' => 'Processing',
            'items' => [['product_id' => $product->id, 'name' => $product->name, 'qty' => 1, 'price' => 1250]],
        ], $sellerA);
        $orderSvc->changeStatus($o2, 'Shipped', $sellerA);
        $orderSvc->changeStatus($o2, 'Delivered', $sellerA);
        $this->assertSame(38, (int) $customer->fresh()->loyalty_points);

        $orderSvc->changeStatus($o2, 'Returned', $sellerA);
        $this->assertSame(25, (int) $customer->fresh()->loyalty_points);

        // Link a conversation + SMS log for the Full Details Report
        Conversation::create([
            'business_id' => $bizA->id,
            'customer_id' => $customer->id,
            'channel' => 'messenger',
            'customer_name' => 'Tariqul Islam',
            'customer_phone' => '8801712345678',
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        SmsLog::create([
            'business_id' => $bizA->id,
            'customer_id' => $customer->id,
            'phone' => '01712345678',
            'source_type' => 'automation',
            'source_key' => 'delivered',
            'source_label' => 'Delivered notice',
            'body' => 'Order delivered',
            'parts' => 1,
            'cost' => 1.00,
            'status' => 'sent',
            'created_at' => now(),
        ]);

        // Manual loyalty bonus + redeem + overdraft block
        $this->actingAs($sellerA);
        $this->post("/customers/{$customer->id}/loyalty", [
            'type' => 'earn',
            'points' => 15,
            'note' => 'VIP birthday bonus',
        ])->assertRedirect();
        $this->assertSame(40, (int) $customer->fresh()->loyalty_points);

        $this->post("/customers/{$customer->id}/loyalty", [
            'type' => 'redeem',
            'points' => 10,
            'note' => 'Redeemed for discount',
        ])->assertRedirect();
        $this->assertSame(30, (int) $customer->fresh()->loyalty_points);

        // Cannot redeem more than balance (30)
        $this->post("/customers/{$customer->id}/loyalty", [
            'type' => 'redeem',
            'points' => 500,
            'note' => 'Overdraft attempt',
        ])->assertSessionHas('error');
        $this->assertSame(30, (int) $customer->fresh()->loyalty_points);

        // Cross-tenant 404 isolation
        $this->actingAs($sellerB)->post("/customers/{$customer->id}/loyalty", [
            'type' => 'earn',
            'points' => 999,
            'note' => 'Hijack',
        ])->assertStatus(404);
        $this->assertSame(30, (int) $customer->fresh()->loyalty_points);

        // Full Details Report Inertia props verification
        $this->actingAs($sellerA);
        $props = $this->get("/customers/{$customer->id}")->assertOk()->viewData('page')['props'];
        $this->assertSame('8801712345678', $props['customer']['phone880']);
        $this->assertSame(30, $props['customer']['loyalty_points']);
        $this->assertEquals(2560.0, $props['report']['delivered_revenue']);
        $this->assertEquals(1.0, $props['report']['sms_cost']);
        $this->assertCount(2, $props['channels']);
        $this->assertCount(1, $props['products']);
        $this->assertSame(2, $props['products'][0]['qty_delivered']);
        $this->assertSame(1, $props['products'][0]['qty_returned']);
        $this->assertCount(1, $props['conversations']);
        $this->assertSame(1, $props['smsSummary']['sent']);
        $this->assertGreaterThanOrEqual(4, count($props['loyaltyLedger']));
    }
}
