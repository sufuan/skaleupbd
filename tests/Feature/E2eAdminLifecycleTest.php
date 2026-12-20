<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierMethod;
use App\Models\CourierPayment;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\SellerPaymentClaim;
use App\Models\Storefront;
use App\Models\TokenLedger;
use App\Models\User;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * END-TO-END ADMIN lifecycle (owner order 2026-12-20): one real admin,
 * first to last, in the order real life happens - real login, packages
 * (dynamic on landing/register), own store through the wizard, product
 * with a photo, order -> processing -> courier -> delivered -> ledger ->
 * finance -> reports, a seller who registers, is approved once, gets a
 * store built FOR him in view-as, billing claim, platform settings, and
 * finally every page his own sidebar offers. Payloads are the redesign's
 * real form shapes (strings from number inputs, the whole Show form, the
 * Create form without mode); design untouched, existing backend only.
 * Couriers run on the app's MockDriver, every other external HTTP is
 * faked - no real courier/Meta/SMS/Gemini call, no real data.
 *
 * Owner rules pinned throughout: super admin has all seller menus
 * directly plus the platform Overview, no 403/404/shop-choosing gate,
 * points never deducted and never blocked at zero, Call Center/dial pad
 * without any package, wizard always opens.
 */
class E2eAdminLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00', 'UTC')); // 12:00 Dhaka
        config(['couriers.mock' => true]);
        Http::fake(['*' => Http::response([], 404)]); // Meta/SMS/Gemini: never real
        Storage::fake('public');
        $this->admin = User::factory()->platformAdmin()->create([
            'name' => 'Platform Admin', 'email' => 'admin-e2e@example.test',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function props(string $url, ?User $u = null): array
    {
        return $this->actingAs($u ?? $this->admin)->get($url)->assertOk()->viewData('page')['props'];
    }

    private function loginAdmin(): void
    {
        $this->get('/login')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk();
        $this->post('/admin/login', [
            'email' => 'admin-e2e@example.test', 'password' => 'password', 'remember' => false,
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->admin);
    }

    /** AddProduct.jsx useForm shape (forceFormData: strings, '' boxes). */
    private function productPayload(array $over = []): array
    {
        return array_merge([
            'name' => 'Premium Cotton Panjabi', 'sku' => 'E2E-PNJ-001', 'barcode' => '8801234567890',
            'price' => '1200', 'cost' => '700', 'original_price' => '1600',
            'offer_price' => '', 'offer_starts_at' => '', 'offer_ends_at' => '',
            'aliases' => 'eid panjabi', 'max_discount_pct' => '10',
            'stock_qty' => '10', 'alert_qty' => '3',
            'manage_stock' => '1', 'featured' => '0', 'is_active' => '1', 'type' => 'single',
            'category_id' => '', 'brand_id' => '', 'weight' => '0.450', 'weight_unit' => 'kg',
            'short_description' => 'Soft premium cotton', 'long_description' => 'Eid collection.',
            'shipping_note' => '', 'admin_note' => '', 'warranty_policy' => '', 'warranty_coverage' => '',
            'gallery' => [], 'mode' => 'single', 'variants' => [], 'components' => [],
        ], $over);
    }

    /** Orders/Create.jsx shape: no mode, source LABEL, client totals absent. */
    private function orderPayload(Product $p, array $over = []): array
    {
        return array_merge([
            'customer_name' => 'Rahim Uddin', 'customer_phone' => '01712345678',
            'customer_email' => 'rahim@example.test',
            'customer_address' => 'House 5, Road 2, Mirpur 10', 'district' => 'Dhaka', 'area' => 'Mirpur',
            'source' => 'Facebook', 'delivery_method' => 'Steadfast',
            'shipping_note' => 'Call before coming', 'delivery_note' => '',
            'preorder_reason' => '', 'notify_date' => '',
            'discount' => 100, 'delivery_charge' => 60, 'advance' => 200, 'txn_id' => 'TXNE2E001',
            'tags' => ['vip'], 'payment_method' => 'bKash', 'reference_link' => '',
            'invoice_prefix' => 'OB',
            'items' => [['product_id' => $p->id, 'variant_id' => null, 'name' => $p->name,
                'sku' => $p->sku, 'qty' => 2, 'price' => (float) $p->price]],
            'attachment' => null,
        ], $over);
    }

    /** Orders/Show.jsx: every save sends the whole form, TOTAL advance. */
    private function showForm(Order $o, array $over = []): array
    {
        return array_merge([
            'source' => $o->source, 'processing_status' => $o->processing_status ?: 'Processing',
            'cancellation_reason' => '', 'delivery_method' => $o->delivery_method ?? '',
            'delivery_note' => $o->delivery_note ?? '', 'shipping_note' => $o->shipping_note ?? '',
            'tags' => $o->tags ?? [], 'note' => '',
            'advance_payment' => (float) $o->advance, 'discount' => (float) $o->discount,
            'delivery_charge' => (float) $o->delivery_charge,
            'cross_sale' => (bool) $o->cross_sale, 'is_preorder' => (bool) $o->is_preorder,
        ], $over);
    }

    public function test_admin_first_to_last_real_lifecycle(): void
    {
        // ---------- 1. Real login, dashboard, super-admin shell ----------
        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->post('/admin/login', ['email' => 'admin-e2e@example.test', 'password' => 'wrong', 'remember' => false])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->loginAdmin();
        $this->actingAs($this->admin)->get('/dashboard')->assertOk();
        $this->actingAs($this->admin)->get('/admin')->assertOk(); // platform Overview
        // Dial pad / Call Center with no package, no setup, no minutes.
        $shell = $this->props('/call-center/dashboard')['shell'];
        $this->assertTrue($shell['has_package']);
        $this->assertTrue($shell['setup_done']);
        $this->assertEmpty($shell['block_reason'] ?? null);
        $this->assertFalse((bool) ($shell['fee_overdue'] ?? false));
        $this->assertNotSame(0, $shell['minutes_left'] ?? null, 'minutes_left=0 blocks the dial pad');

        // ---------- 2. Packages: create, edit, dynamic, throwaway ----------
        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'E2E Growth', 'price_bdt' => '2500', 'credits' => '2000',
            'validity_type' => 'yearly_wallet', 'features' => ['call_center'],
        ])->assertSessionHas('success');
        $pack = PointPack::where('name', 'E2E Growth')->firstOrFail();
        $this->actingAs($this->admin)->patch("/settings/packages/{$pack->id}", [
            'name' => 'E2E Growth', 'price_bdt' => '2700', 'credits' => '2200',
            'validity_type' => 'yearly_wallet', 'active' => true, 'features' => ['call_center'],
        ])->assertSessionHas('success');
        $pack->refresh();
        $this->assertEquals(2700, (float) $pack->price_bdt);
        $this->assertSame(2200, (int) $pack->credits);
        $this->assertSame(['call_center'], $pack->features);

        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'E2E Throwaway', 'price_bdt' => '300', 'credits' => '100',
            'validity_type' => 'monthly', 'features' => [],
        ])->assertSessionHas('success');
        $throw = PointPack::where('name', 'E2E Throwaway')->firstOrFail();
        $this->actingAs($this->admin)->patch("/settings/packages/{$throw->id}", [
            'name' => 'E2E Throwaway', 'price_bdt' => '300', 'credits' => '100',
            'validity_type' => 'monthly', 'active' => false, 'features' => [],
        ])->assertSessionHas('success');

        // Signed out, the public sees the EDITED DB row at once, never the
        // hidden one - landing and register both dynamic, nothing baked in.
        $this->actingAs($this->admin)->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        foreach (['/', '/register'] as $url) {
            $packs = $this->get($url)->assertOk()->viewData('page')['props']['packs'];
            $row = collect($packs)->firstWhere('name', 'E2E Growth');
            $this->assertNotNull($row, "{$url} must show the pack just made");
            $this->assertEquals(2700, $row['price_bdt'], $url);
            $this->assertSame(2200, (int) $row['credits'], $url);
            $this->assertNotContains('E2E Throwaway', collect($packs)->pluck('name')->all(), $url);
        }
        $this->loginAdmin();
        $this->actingAs($this->admin)->delete("/settings/packages/{$throw->id}")->assertSessionHas('success');
        $this->assertNull(PointPack::find($throw->id));

        // ---------- 3. Own shop: wizard, publish, product, stock ----------
        $this->actingAs($this->admin)->get('/storefront/wizard')->assertOk();
        $this->actingAs($this->admin)->post('/storefront/wizard/publish', [
            'template' => 'focus', 'name' => 'Admin E2E Store', 'color' => '#411550', 'slug' => 'admin-e2e-store',
        ])->assertRedirect('/storefront/published');
        $own = ShopContext::adminShopId();
        $sf = Storefront::where('business_id', $own)->firstOrFail();
        $this->assertSame('published', $sf->status);
        $this->assertSame('Admin E2E Store', $sf->branding['display_name']);
        $this->actingAs($this->admin)->get('/storefront/published')->assertOk();
        $this->actingAs($this->admin)->get('/storefront/wizard')->assertOk(); // always, even after publish

        // Zero points from here on: nothing may block or deduct.
        BusinessWallet::updateOrCreate(['business_id' => $own], ['balance' => 0, 'status' => 'active']);
        $billing = $this->props('/billing');
        $this->assertFalse($billing['blocked']);

        $this->actingAs($this->admin)->post('/inventory/products', $this->productPayload([
            'image' => UploadedFile::fake()->image('panjabi.jpg', 800, 800),
        ]))->assertSessionHas('success');
        $panjabi = Product::where('business_id', $own)->where('sku', 'E2E-PNJ-001')->firstOrFail();
        $this->assertNotNull($panjabi->image);
        Storage::disk('public')->assertExists($panjabi->image);
        $this->assertSame(10, (int) $panjabi->stock_qty);

        // Edit through the modal shape: price moves, stock does not.
        $this->actingAs($this->admin)->post("/inventory/products/{$panjabi->id}", $this->productPayload([
            '_method' => 'PATCH', 'name' => 'Premium Cotton Panjabi - Eid', 'price' => '1300',
            'stock_qty' => '9999', 'remove_image' => '0', 'components_present' => '1',
        ]))->assertSessionHas('success');
        $panjabi->refresh();
        $this->assertSame('Premium Cotton Panjabi - Eid', $panjabi->name);
        $this->assertEquals(1300, (float) $panjabi->price);
        $this->assertSame(10, (int) $panjabi->stock_qty, 'edit form never moves stock');
        $this->actingAs($this->admin)->post("/inventory/products/{$panjabi->id}/adjust",
            ['delta' => 5, 'reason' => 'Manual Adjustment', 'note' => 'Baburhat lot'])->assertSessionHas('success');
        $this->assertSame(15, (int) $panjabi->fresh()->stock_qty);

        $this->actingAs($this->admin)->post('/inventory/products', $this->productPayload([
            'name' => 'Eid Cap', 'sku' => 'E2E-CAP-001', 'barcode' => '', 'price' => '350',
            'cost' => '200', 'stock_qty' => '10',
        ]))->assertSessionHas('success');
        $cap = Product::where('business_id', $own)->where('sku', 'E2E-CAP-001')->firstOrFail();

        // ---------- 4. Order: create to delivered, money everywhere ----------
        $this->actingAs($this->admin)->get('/orders/create')->assertOk();
        $this->actingAs($this->admin)->post('/orders', $this->orderPayload($panjabi->fresh()))
            ->assertSessionHas('success');
        $order = Order::where('business_id', $own)->firstOrFail();
        $this->assertSame('Pending', $order->status);
        $this->assertEquals(2600, (float) $order->subtotal);      // 2 x 1300, server money
        $this->assertEquals(2560, (float) $order->grand_total);   // -100 discount +60 delivery
        $this->assertEquals(200, (float) $order->advance);
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $own)->value('balance'));
        $this->assertSame(0, TokenLedger::where('business_id', $own)->count(), 'admin order spends no point');

        // Read it back, save the whole Show form twice: advance must not double.
        $shown = $this->props("/orders/{$order->id}");
        $this->assertEquals(200, (float) $shown['order']['advance']);
        foreach ([1, 2] as $i) {
            $this->actingAs($this->admin)->patch("/orders/{$order->id}",
                $this->showForm($order->fresh(), ['note' => $i === 1 ? 'Customer confirmed on call' : '']))
                ->assertSessionHas('success');
            $this->assertEquals(200, (float) $order->fresh()->advance, "save {$i} doubled the advance");
        }
        $this->assertSame(1, $order->activities()->where('kind', 'note')->count());

        // Address: the design has no order-address field (Show.jsx sends
        // none), so the real road is the customer record the order made.
        $customer = Customer::where('business_id', $own)->where('phone', '01712345678')->firstOrFail();
        $this->actingAs($this->admin)->patch("/customers/{$customer->id}", [
            'name' => 'Rahim Uddin', 'address' => 'House 9, Banani', 'district' => 'Dhaka',
            'area' => 'Banani', 'email' => 'rahim@example.test',
        ])->assertSessionHas('success');
        $this->assertSame('House 9, Banani', $customer->fresh()->address);

        // Pending -> Processing, add a line, totals and reservation move once.
        $this->actingAs($this->admin)->post("/orders/{$order->id}/approve")->assertSessionHas('success');
        $this->assertSame('Processing', $order->fresh()->status);
        $this->actingAs($this->admin)->post("/orders/{$order->id}/items", ['product_id' => $cap->id, 'qty' => 1])
            ->assertSessionHas('success');
        $order->refresh();
        $this->assertEquals(2950, (float) $order->subtotal);
        $this->assertEquals(2910, (float) $order->grand_total);
        $this->assertSame(2, (int) $panjabi->fresh()->reserved_qty);
        $this->assertSame(1, (int) $cap->fresh()->reserved_qty);

        // Connect a courier (mock driver proves the credentials road), ship.
        $this->actingAs($this->admin)->post('/settings/couriers', [
            'name' => 'Steadfast', 'courier_type' => 'STEADFAST', 'charge_inside_dhaka' => 60,
            'charge_outside_dhaka' => 120, 'default_shipping_note' => 'Call first', 'sandbox' => false,
            'credentials' => ['api_key' => 'e2e-key', 'api_secret' => 'e2e-secret'],
        ])->assertSessionHas('success');
        $sfMethod = CourierMethod::where('business_id', $own)->where('courier_type', 'STEADFAST')->firstOrFail();
        $this->actingAs($this->admin)->post("/delivery/{$order->id}/send", [
            'method_id' => $sfMethod->id, 'pickup_store_id' => null, 'tracking_id' => null,
            'method_label' => 'Steadfast', 'invoice' => $order->invoice_no,
        ])->assertSessionHas('success');
        $order->refresh();
        $this->assertSame('Shipped', $order->status);
        $this->assertNotEmpty($order->tracking_id);
        $this->assertSame(13, (int) $panjabi->fresh()->stock_qty, 'shipped units left the shelf');

        // Delivered through the scan console, once only.
        $this->actingAs($this->admin)->postJson('/delivery/scan',
            ['code' => $order->invoice_no, 'type' => 'delivered'])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('Delivered', $order->fresh()->status);
        $this->actingAs($this->admin)->postJson('/delivery/scan',
            ['code' => $order->invoice_no, 'type' => 'delivery'])->assertJson(['ok' => false, 'duplicate' => true]);

        // Ledger: COD 2910-200 advance = 2710 collected, 60 charge, 2650 still.
        $ledger = $this->props('/delivery/ledger');
        $this->assertEquals(2710, $ledger['total']['collected']);
        $this->assertEquals(60, $ledger['total']['charges']);
        $this->assertEquals(2650, $ledger['total']['still']);
        $prop = $this->actingAs($this->admin)->postJson('/delivery/payments/propose',
            ['method_id' => $sfMethod->id, 'amount' => 2650])->assertOk()->json();
        $this->actingAs($this->admin)->post('/delivery/payments', [
            'method_id' => $sfMethod->id, 'amount' => 2650, 'date' => '2026-12-20',
            'reference' => 'E2E-PAY-1', 'deposit_account' => null, 'allocations' => $prop['allocations'],
        ])->assertSessionHas('success');
        $this->assertSame(1, CourierPayment::where('business_id', $own)->count());
        $this->assertEquals(0, $this->props('/delivery/ledger')['total']['still']);

        // Finance and Reports read the same delivered money, hand-computed:
        // sales 2910, cost 2x700+200=1600, courier 60, profit 1250.
        $fin = $this->props('/finance?period=month')['figures'];
        $this->assertEquals(2910, $fin['sales']);
        $this->assertEquals(1600, $fin['productCost']);
        $this->assertEquals(60, $fin['courierCharges']);
        $this->assertEquals(1250, $fin['profit']);
        $this->assertSame(1, $fin['deliveredOrders']);
        $pl = $this->props('/reports');
        $this->assertEquals(2910, $pl['kpis']['sales']);
        $this->assertEquals(1250, $pl['kpis']['profit'], 'P&L and Finance are one truth');
        $this->assertSame(1, $this->props('/reports/order')['kpis']['total']);
        $this->assertNotEmpty($this->props('/reports/product')['rows']);
        $this->assertSame('Steadfast', collect($this->props('/reports/courier')['rows'])->first()['courier']);

        // A separate pending order deletes cleanly; points still untouched.
        $this->actingAs($this->admin)->post('/orders', $this->orderPayload($cap, [
            'customer_name' => 'Duplicate Buyer', 'customer_phone' => '01812345678',
            'discount' => 0, 'advance' => 0, 'txn_id' => '', 'tags' => [],
            'items' => [['product_id' => $cap->id, 'variant_id' => null, 'name' => $cap->name,
                'sku' => $cap->sku, 'qty' => 1, 'price' => 350]],
        ]))->assertSessionHas('success');
        $dup = Order::where('business_id', $own)->where('status', 'Pending')->firstOrFail();
        $this->actingAs($this->admin)->delete("/orders/{$dup->id}", ['reason' => 'Duplicate'])
            ->assertSessionHas('success');
        $this->assertNull(Order::find($dup->id));
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $own)->value('balance'));
        $this->assertSame(0, TokenLedger::where('business_id', $own)->count());
        $this->assertFalse($this->props('/billing')['blocked'], 'zero balance never blocks the admin');

        // ---------- 5. A seller registers; admin approves, builds his store ----------
        $this->actingAs($this->admin)->post('/logout');
        $this->post('/register', [
            'name' => 'E2E Seller', 'shop_name' => 'E2E Fashion', 'email' => 'seller-e2e@example.test',
            'mobile' => '+880 1812-345678', 'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1', 'pack_id' => $pack->id,
        ])->assertRedirect('/dashboard');
        $sellerBiz = Business::where('name', 'E2E Fashion')->firstOrFail();
        $this->assertSame('pending', $sellerBiz->status, 'approval is the owner job only');
        $claim = SellerPaymentClaim::where('business_id', $sellerBiz->id)->firstOrFail();
        $this->assertEquals(2700, (float) $claim->amount_bdt, 'the edited pack price, not a baked one');
        $this->assertSame(2200, (int) $claim->pack_credits);
        $this->assertSame(0, (int) (BusinessWallet::where('business_id', $sellerBiz->id)->value('balance') ?? 0));
        $seller = User::where('email', 'seller-e2e@example.test')->firstOrFail();
        $this->post('/logout');

        $this->loginAdmin();
        $this->actingAs($this->admin)->get('/admin/sellers')->assertOk();
        $this->actingAs($this->admin)->post("/admin/sellers/{$sellerBiz->id}/approve", [])
            ->assertSessionHas('success');
        $this->assertSame('approved', $sellerBiz->fresh()->status);
        $this->assertSame(2200, (int) BusinessWallet::where('business_id', $sellerBiz->id)->value('balance'),
            'first approval credits the registration pack in the same click');
        $this->actingAs($this->admin)->post("/admin/sellers/{$sellerBiz->id}/approve", [])->assertRedirect();
        $this->assertSame(2200, (int) BusinessWallet::where('business_id', $sellerBiz->id)->value('balance'),
            'double approve credits nothing');

        // View-as with full power: build the seller's store FOR him.
        $this->actingAs($this->admin)->post("/admin/sellers/{$sellerBiz->id}/view")->assertRedirect('/dashboard');
        $this->actingAs($this->admin)->get('/dashboard')->assertOk();
        $this->actingAs($this->admin)->get('/storefront/wizard')->assertOk();
        $this->actingAs($this->admin)->post('/storefront/wizard/publish', [
            'template' => 'noksha', 'name' => 'E2E Fashion', 'color' => '#5b314d', 'slug' => 'e2e-fashion',
        ])->assertRedirect('/storefront/published');
        $sellerSf = Storefront::where('business_id', $sellerBiz->id)->firstOrFail();
        $this->assertSame('published', $sellerSf->status);
        $this->assertSame('e2e-fashion', $sellerSf->subdomain);
        $this->assertSame('Admin E2E Store', $sf->fresh()->branding['display_name'],
            'building for the seller never touches the admin store');
        // Full power, not view-only: a product in the seller shop, his shop only.
        $this->actingAs($this->admin)->post('/inventory/products', $this->productPayload([
            'name' => 'Seller Kurti', 'sku' => 'E2E-KRT-001', 'barcode' => '', 'price' => '990',
            'cost' => '550', 'stock_qty' => '7',
        ]))->assertSessionHas('success');
        $this->assertSame($sellerBiz->id,
            (int) Product::where('sku', 'E2E-KRT-001')->firstOrFail()->business_id);
        $viewNav = collect($this->props('/dashboard')['nav']['sections'])
            ->flatMap(fn ($sec) => collect($sec['items'])->flatMap(
                fn ($i) => array_merge([$i['label']], collect($i['children'] ?? [])->filter(fn ($c) => is_array($c))->pluck('label')->all())));
        $this->assertContains('Staff & Roles', $viewNav->all(), 'view-as full power includes the shop staff menu');
        $this->actingAs($this->admin)->post('/admin/view-as/exit')->assertRedirect();
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $own)->value('balance'));
        $this->assertSame(2200, (int) BusinessWallet::where('business_id', $sellerBiz->id)->value('balance'),
            'wizard/product work spends no seller point');

        // ---------- 6. Billing claim, platform settings, call/HRM/Meta ----------
        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'E2E Topup', 'price_bdt' => '1000', 'credits' => '500',
            'validity_type' => 'yearly_wallet', 'features' => ['call_center'],
        ])->assertSessionHas('success');
        $topup = PointPack::where('name', 'E2E Topup')->firstOrFail();
        // Real life again: the seller signs in himself to buy points.
        $this->actingAs($this->admin)->post('/logout');
        $this->post('/admin/login', ['email' => 'seller-e2e@example.test', 'password' => 'secret-pass-1', 'remember' => false])
            ->assertRedirect('/dashboard');
        $this->actingAs($seller)->post('/billing/claims', ['pack_id' => $topup->id])
            ->assertSessionHas('success');
        $upClaim = SellerPaymentClaim::where('business_id', $sellerBiz->id)->latest('id')->firstOrFail();
        $this->actingAs($seller)->post("/billing/claims/{$upClaim->id}/submit", [
            'method' => 'bKash', 'sender_number' => '01812345678', 'trx_id' => 'TRXE2E999',
        ])->assertSessionHas('success');
        $this->actingAs($seller)->post('/logout');
        $this->loginAdmin();
        $this->actingAs($this->admin)->get('/admin/claims')->assertOk();
        $this->actingAs($this->admin)->post("/admin/claims/{$upClaim->id}/approve", [])
            ->assertSessionHas('success');
        $this->assertSame(2700, (int) BusinessWallet::where('business_id', $sellerBiz->id)->value('balance'),
            '2200 + 500 topup, credited once');
        $this->actingAs($this->admin)->post("/admin/claims/{$upClaim->id}/approve", [])->assertRedirect();
        $this->assertSame(2700, (int) BusinessWallet::where('business_id', $sellerBiz->id)->value('balance'));

        $this->actingAs($this->admin)->post('/admin/settings/branding', [
            'site_name' => 'Scalenow Bd', 'tagline' => 'F-Commerce OS', 'logo_url' => '',
            'favicon_url' => '', 'announcement_enabled' => true,
            'announcement_text' => 'Eid offer', 'announcement_link' => '/register',
            'registration_open' => true, 'maintenance_mode' => false, 'maintenance_message' => 'Back soon',
        ])->assertSessionHas('success');
        $branding = $this->props('/settings')['platformDynamic']['branding'];
        $this->assertSame('Scalenow Bd', $branding['site_name']);
        $this->assertSame('Eid offer', $branding['announcement_text']);
        $this->assertTrue((bool) $branding['registration_open']);
        $this->assertFalse((bool) $branding['maintenance_mode']);

        foreach (['/admin/call-center', '/admin/call-center/number-stock', '/admin/call-center/approvals',
            '/hrm', '/hrm/attendance', '/admin/storefronts', '/admin/audit-log'] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
        }
        // Meta/Ads honest: nothing connected, no fake success anywhere.
        $ads = $this->props('/ads')['ads'];
        $this->assertFalse($ads['meta']['connected']);
        $this->assertSame([], $ads['campaigns']);
        $this->actingAs($this->admin)->post('/ads/sync', [])->assertSessionHasErrors('ads');
        $this->actingAs($this->admin)->post('/ads/test-connection', [])->assertSessionHasErrors('ads');

        // Dial pad session with no package/minutes: works, charges nothing.
        $call = $this->actingAs($this->admin)->postJson('/call-center/session/start',
            ['phone' => '01712345678'])->assertOk()->json();
        $this->actingAs($this->admin)->postJson("/call-center/session/{$call['call_id']}/answered")->assertOk();
        $ended = $this->actingAs($this->admin)->postJson("/call-center/session/{$call['call_id']}/hangup",
            ['elapsed_sec' => 25])->assertOk()->json();
        $this->assertSame(0, $ended['minutes_charged']);

        // Overview after a whole life: one seller, his own shop/order out
        // of the platform counts, package money in (2700 pack + 1000
        // onboarding + 1000 topup).
        $stats = $this->props('/admin')['stats'];
        $this->assertSame(1, $stats['sellers']);
        $this->assertSame(0, $stats['orders_total'], 'admin own delivered order is not a seller order');
        $this->assertEquals(4700, $stats['income_total']);
        $this->assertSame(2700, $stats['points_sold']);

        // ---------- 7. Every page his own sidebar offers, with data in ----------
        $nav = $this->props('/dashboard')['nav'];
        $labels = [];
        $hrefs = [];
        foreach ($nav['sections'] as $sec) {
            foreach ($sec['items'] as $item) {
                $labels[] = $item['label'];
                if (! empty($item['href'])) {
                    $hrefs[] = $item['href'];
                }
                foreach ($item['children'] ?? [] as $c) {
                    if (! is_array($c) || isset($c['note'])) {
                        continue;
                    }
                    $labels[] = $c['label'] ?? '';
                    $hrefs[] = $c['href'] ?? ('/settings?group='.($c['g'] ?? 'home'));
                }
            }
        }
        foreach (['Orders', 'Delivery', 'Inventory', 'Messages', 'Purchase', 'Call Center', 'Ads',
            'Marketing', 'Customers', 'Storefront', 'HRM', 'Finance', 'Reports', 'Points & Billing',
            'Settings', 'Sellers', 'All Storefronts', 'Staff & Roles', 'Seller Packages'] as $label) {
            $this->assertContains($label, $labels, "admin sidebar is missing {$label}");
        }
        $hrefs = array_values(array_unique(array_merge($hrefs, [
            '/admin', '/admin/sellers', '/admin/claims', '/admin/audit-log', '/admin/packages',
            '/admin/storefronts', "/admin/sellers/{$sellerBiz->id}", '/storefront/wizard',
            '/profile', '/billing', '/pos', '/reports/limits', '/orders/super-edit',
        ])));
        $this->assertGreaterThan(50, count($hrefs), 'the sweep must be the whole menu, not a sample');
        $bad = [];
        foreach ($hrefs as $url) {
            $status = $this->actingAs($this->admin)->followingRedirects()->get($url)->getStatusCode();
            if ($status !== 200) {
                $bad[] = "{$url} => {$status}";
            }
        }
        $this->assertSame([], $bad, 'admin pages must never 403/404/500: '.implode(', ', $bad));

        // Last word on points: a whole life at zero, nothing deducted.
        $this->assertSame(0, (int) BusinessWallet::where('business_id', $own)->value('balance'));
        $this->assertSame(0, TokenLedger::where('business_id', $own)->count());
    }
}
