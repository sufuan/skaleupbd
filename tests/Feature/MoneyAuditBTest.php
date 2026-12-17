<?php

// Money audit, Area B regression: zone label, order money caps,
// order-edit guards, settlement allocation guards, Steadfast payout
// amounts, POS summaries, Woo total reconciliation, offer price.

namespace Tests\Feature;

use App\Models\CourierMethod;
use App\Models\CourierPayment;
use App\Models\CourierSettlementAllocation;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\User;
use App\Services\Couriers\SteadfastDriver;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\OrderService;
use App\Services\SettlementService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MoneyAuditBTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function seller(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    private function fund(): void
    {
        $pack = PointPack::create([
            'name' => 'Fund Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => [],
        ]);
        app(TokenService::class)->purchase(1, $pack->id, 500, 'test', null, null);
    }

    private function method(string $name = 'Steadfast', string $type = 'STEADFAST'): CourierMethod
    {
        return CourierMethod::create([
            'business_id' => 1, 'name' => $name, 'courier_type' => $type,
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
        ]);
    }

    private function parcel(array $attrs = []): Order
    {
        static $n = 0;
        $n++;

        return Order::create(array_merge([
            'business_id' => 1, 'invoice_no' => 'OB9'.$n, 'customer_name' => 'Buyer',
            'customer_phone' => '01712345678', 'district' => 'Dhaka', 'source' => 'WEB',
            'status' => 'Delivered', 'subtotal' => 1000, 'discount' => 0,
            'delivery_charge' => 60, 'advance' => 0, 'grand_total' => 1060,
            'shipped_at' => now()->subDays(2), 'delivered_at' => now()->subDay(),
        ], $attrs));
    }

    // ------------------------------------------------------------- 1
    public function test_outside_dhaka_label_is_not_inside_dhaka(): void
    {
        $this->assertFalse(CourierMethod::isInsideDhaka('Outside Dhaka'));
        $this->assertFalse(CourierMethod::isInsideDhaka('outside dhaka'));
        $this->assertTrue(CourierMethod::isInsideDhaka('Inside Dhaka'));
        $this->assertTrue(CourierMethod::isInsideDhaka('Dhaka'));

        $m = $this->method();
        $this->assertSame(120.0, $m->chargeFor('Outside Dhaka'));
        // The exact path that charged the inside rate: no district,
        // zone read back from the delivery method text.
        $order = $this->parcel(['district' => null, 'delivery_method' => 'Steadfast - Outside Dhaka']);
        $this->assertSame(120.0, $m->chargeFor($order->effectiveDistrict()));
    }

    // ------------------------------------------------------------- 2
    public function test_order_service_clamps_discount_advance_and_grand(): void
    {
        $this->fund();
        $order = app(OrderService::class)->create(1, [
            'customer_name' => 'Cap Buyer', 'customer_phone' => '01712345678',
            'customer_address' => 'House 1, Dhaka', 'district' => 'Dhaka', 'source' => 'WEB',
            'discount' => 5000, 'delivery_charge' => 60, 'advance' => 99999,
            'items' => [['name' => 'Shirt', 'qty' => 1, 'price' => 1000]],
        ], $this->seller(), 'money audit test');

        $this->assertSame(1000.0, (float) $order->discount, 'discount capped at subtotal');
        $this->assertSame(60.0, (float) $order->grand_total);
        $this->assertSame(60.0, (float) $order->advance, 'advance capped at grand total');

        $negative = app(OrderService::class)->create(1, [
            'customer_name' => 'Neg Buyer', 'customer_phone' => '01712345679',
            'customer_address' => 'House 2, Dhaka', 'district' => 'Dhaka', 'source' => 'WEB',
            'discount' => -50, 'delivery_charge' => -60, 'advance' => -10,
            'items' => [['name' => 'Shirt', 'qty' => 1, 'price' => 1000]],
        ], $this->seller(), 'money audit test');
        $this->assertSame(0.0, (float) $negative->discount);
        $this->assertSame(1000.0, (float) $negative->grand_total);
        $this->assertSame(0.0, (float) $negative->advance);
    }

    // ------------------------------------------------------------ 17
    public function test_manual_lines_book_at_offer_price(): void
    {
        $this->fund();
        $product = Product::create([
            'business_id' => 1, 'name' => 'Offer Shirt', 'sku' => 'OF-1', 'price' => 1000,
            'offer_price' => 700, 'cost' => 400, 'stock_qty' => 10, 'is_active' => true,
        ]);

        // Service intake with no explicit line price.
        $order = app(OrderService::class)->create(1, [
            'customer_name' => 'Offer Buyer', 'customer_phone' => '01712345678',
            'customer_address' => 'House 1, Dhaka', 'district' => 'Dhaka', 'source' => 'WEB',
            'items' => [['product_id' => $product->id, 'qty' => 2]],
        ], $this->seller(), 'money audit test');
        $this->assertSame(1400.0, (float) $order->grand_total);

        // New Order form: the typed price is re-read from the catalogue.
        $this->actingAs($this->seller())->post('/orders', [
            'customer_name' => 'Form Buyer', 'customer_phone' => '01712345680',
            'customer_address' => 'House 3, Dhaka', 'district' => 'Dhaka', 'source' => 'WEB',
            'mode' => 'manual', 'delivery_charge' => 60,
            'items' => [['product_id' => $product->id, 'name' => 'Offer Shirt', 'qty' => 1, 'price' => 1000]],
        ])->assertRedirect();
        $form = Order::where('customer_phone', '01712345680')->firstOrFail();
        $this->assertSame(700.0, (float) $form->subtotal);
        $this->assertSame(760.0, (float) $form->grand_total);

        // Add Item on the detail page.
        $this->actingAs($this->seller())
            ->post("/orders/{$form->id}/items", ['product_id' => $product->id, 'qty' => 1])
            ->assertRedirect();
        $this->assertSame(1400.0, (float) $form->fresh()->subtotal);
    }

    // ----------------------------------------------------------- 3+4
    public function test_order_update_money_guards_and_terminal_lock(): void
    {
        $seller = $this->seller();
        $order = $this->parcel(['status' => 'Pending', 'advance' => 500, 'delivered_at' => null, 'shipped_at' => null]);

        // Discount edit that would push grand below the advance taken.
        $this->actingAs($seller)->patch("/orders/{$order->id}", ['discount' => 800])
            ->assertSessionHas('error');
        $this->assertSame(0.0, (float) $order->fresh()->discount);

        // Advance + discount in ONE submit judged against the new grand:
        // new grand 1000-400+60=660, advance 500+200=700 > 660.
        $this->actingAs($seller)->patch("/orders/{$order->id}", ['discount' => 400, 'advance_payment' => 200])
            ->assertSessionHas('error');
        $this->assertSame(500.0, (float) $order->fresh()->advance);

        // A consistent edit still saves.
        $this->actingAs($seller)->patch("/orders/{$order->id}", ['discount' => 400])
            ->assertSessionHas('success');
        $this->assertSame(660.0, (float) $order->fresh()->grand_total);

        // Money on a finished order is locked for the seller.
        $delivered = $this->parcel();
        $this->actingAs($seller)->patch("/orders/{$delivered->id}", ['discount' => 100])
            ->assertSessionHas('error');
        $this->assertSame(0.0, (float) $delivered->fresh()->discount);
        $this->actingAs($seller)->patch("/orders/{$delivered->id}", ['advance_payment' => 100])
            ->assertSessionHas('error');
        $this->assertSame(0.0, (float) $delivered->fresh()->advance);
    }

    public function test_item_recompute_clamps_discount_and_advance(): void
    {
        $seller = $this->seller();
        $order = $this->parcel([
            'status' => 'Pending', 'discount' => 400, 'advance' => 500,
            'grand_total' => 660, 'delivered_at' => null, 'shipped_at' => null,
        ]);
        $item = $order->items()->create(['name' => 'Shirt', 'qty' => 1, 'price' => 1000, 'cost' => 400]);

        // Price cut to 300: discount clamps so grand stays >= advance
        // where possible; here subtotal+delivery=360 < advance 500,
        // so discount goes to 0 and advance caps at the new grand.
        $this->actingAs($seller)->patch("/orders/{$order->id}/items/{$item->id}", ['qty' => 1, 'price' => 300])
            ->assertRedirect();
        $fresh = $order->fresh();
        $this->assertSame(300.0, (float) $fresh->subtotal);
        $this->assertSame(0.0, (float) $fresh->discount);
        $this->assertSame(360.0, (float) $fresh->grand_total);
        $this->assertSame(360.0, (float) $fresh->advance);
    }

    // ------------------------------------------------------------- 5
    public function test_record_payment_allocation_guards(): void
    {
        $seller = $this->seller();
        $method = $this->method();
        $other = $this->method('Pathao', 'PATHAO');
        // Expected net: COD 1060 - inside charge 60 = 1000.
        $delivered = $this->parcel(['courier_method_id' => $method->id]);
        $shipped = $this->parcel(['courier_method_id' => $method->id, 'status' => 'Shipped', 'delivered_at' => null]);
        $wrongCourier = $this->parcel(['courier_method_id' => $other->id]);

        $payment = app(SettlementService::class)->recordPayment(
            $method, 800, now()->toDateString(), 'REF1', null,
            [
                ['order_id' => $delivered->id, 'amount' => 600],
                ['order_id' => $delivered->id, 'amount' => 600], // duplicate: merged, capped
                ['order_id' => $shipped->id, 'amount' => 500],   // not delivered
                ['order_id' => $wrongCourier->id, 'amount' => 500], // other courier
            ],
            $seller,
        );

        // One allocation, capped by the payment itself (800 < 1000 owed).
        $allocs = CourierSettlementAllocation::all();
        $this->assertCount(1, $allocs);
        $this->assertSame(800.0, (float) $allocs->first()->amount);
        $this->assertSame('allocated', $payment->status);

        // A second payment cannot allocate past what is still owed (200).
        $payment2 = app(SettlementService::class)->recordPayment(
            $method, 500, now()->toDateString(), 'REF2', null,
            [['order_id' => $delivered->id, 'amount' => 500]],
            $seller,
        );
        $this->assertSame(1000.0, (float) CourierSettlementAllocation::sum('amount'));
        $this->assertSame('difference', $payment2->status);
    }

    // ------------------------------------------------------------- 6
    public function test_match_upload_guards_cap_and_finance_sync(): void
    {
        $seller = $this->seller();
        $this->actingAs($seller);
        $method = $this->method();
        FinanceAccount::create(['business_id' => 1, 'name' => 'bKash', 'type' => 'mobile', 'active' => true]);
        $delivered = $this->parcel(['courier_method_id' => $method->id]); // expected 1000
        $shipped = $this->parcel(['courier_method_id' => $method->id, 'status' => 'Shipped', 'delivered_at' => null]);

        $svc = app(SettlementService::class);
        $preview = $svc->matchUpload(1, [
            ['invoice' => $delivered->invoice_no, 'paid_amount' => 1500], // overpay: capped at 1000
            ['invoice' => $shipped->invoice_no, 'paid_amount' => 1000],   // not delivered
            ['invoice' => $delivered->invoice_no, 'paid_amount' => 10],    // duplicate in file
        ], false, $seller);
        $this->assertCount(1, $preview['matched']);
        $this->assertSame(1000.0, $preview['matched'][0]['allocated_amount']);
        $this->assertCount(1, $preview['unmatched']);
        $this->assertCount(1, $preview['duplicates']);
        $this->assertSame(0, CourierSettlementAllocation::count(), 'preview writes nothing');

        $neg = $svc->matchUpload(1, [['invoice' => $delivered->invoice_no, 'paid_amount' => -5]], false, $seller);
        $this->assertCount(1, $neg['unmatched']);

        $svc->matchUpload(1, [['invoice' => $delivered->invoice_no, 'paid_amount' => 1500]], true, $seller, 'upload', 'Deposit: bKash');
        $this->assertSame(1000.0, (float) CourierSettlementAllocation::sum('amount'), 'allocation capped at expected');
        $payment = CourierPayment::firstOrFail();
        $this->assertSame(1500.0, (float) $payment->amount, 'payment records what actually arrived');
        $this->assertSame('difference', $payment->status);
        $this->assertSame('bKash', $payment->deposit_account);
        $txn = FinanceTransaction::where('type', 'courier_payout')->first();
        $this->assertNotNull($txn, 'statement payout mirrored into Finance');
        $this->assertSame(1500.0, (float) $txn->amount);

        // Re-confirming the same line settles nothing twice.
        $again = $svc->matchUpload(1, [['invoice' => $delivered->invoice_no, 'paid_amount' => 1500]], true, $seller, 'upload', 'Deposit: bKash');
        $this->assertCount(0, $again['matched']);
        $this->assertCount(1, $again['duplicates']);
        $this->assertSame(1000.0, (float) CourierSettlementAllocation::sum('amount'));
        $this->assertSame(1, CourierPayment::count());
    }

    // ------------------------------------------------------------- 7
    public function test_steadfast_prefers_net_amount_and_dedupes_parcel(): void
    {
        $method = $this->method();
        Http::fake(['portal.packzy.com/*' => Http::response(['consignments' => [
            ['invoice' => 'OB1', 'cod_amount' => 1060, 'net_amount' => 1000],
            ['invoice' => 'OB1', 'cod_amount' => 1060, 'net_amount' => 1000],
            ['invoice' => 'OB2', 'paid_amount' => 940, 'collectable_amount' => 1000],
            ['invoice' => 'OB3'],
        ]], 200)]);

        $rows = (new SteadfastDriver)->getPaymentConsignments($method, '77');
        $this->assertCount(3, $rows, 'same parcel twice is one row');
        $this->assertSame(1000.0, $rows[0]['amount'], 'net, not COD');
        $this->assertSame(940.0, $rows[1]['amount'], 'paid, not collectable');
        $this->assertNull($rows[2]['amount'], 'no amount stays null - never fabricated');
    }

    public function test_pull_settlements_skips_amountless_parcel(): void
    {
        $seller = $this->seller();
        $method = $this->method();
        $withAmount = $this->parcel(['courier_method_id' => $method->id]); // expected 1000
        $noAmount = $this->parcel(['courier_method_id' => $method->id]);
        Http::fake([
            'portal.packzy.com/api/v1/payments/55' => Http::response(['consignments' => [
                ['invoice' => $withAmount->invoice_no, 'net_amount' => 1000],
                ['invoice' => $withAmount->invoice_no, 'net_amount' => 1000],
                ['invoice' => $noAmount->invoice_no],
            ]], 200),
            'portal.packzy.com/api/v1/payments*' => Http::response(['data' => [
                ['payment_id' => '55', 'amount' => 1000],
            ]], 200),
        ]);

        $result = app(SettlementService::class)->pullSettlements($method, $seller);
        $this->assertSame(1, $result['payments']);
        $this->assertSame(1, $result['parcels'], 'duplicate + amountless parcels allocate nothing');
        $this->assertSame(1000.0, (float) CourierSettlementAllocation::sum('amount'));
    }

    // ------------------------------------------------------------- 8
    public function test_committed_charge_zero_when_never_shipped_without_courier(): void
    {
        $svc = app(SettlementService::class);
        $neverShipped = $this->parcel([
            'status' => 'Returned', 'courier_method_id' => null,
            'shipped_at' => null, 'delivered_at' => null, 'delivery_charge' => 120,
        ]);
        $this->assertSame(0.0, $svc->committedCharge($neverShipped), 'no RTO loss for a parcel that never went out');

        $wentOut = $this->parcel([
            'status' => 'Returned', 'courier_method_id' => null, 'delivery_charge' => 120,
        ]);
        $this->assertSame(120.0, $svc->committedCharge($wentOut), 'hand-shipped return keeps its delivery loss');
    }

    // ------------------------------------------------------------ 18
    public function test_pos_today_summary_excludes_returned_and_cancelled(): void
    {
        $this->withoutVite();
        $seller = $this->seller();
        $this->parcel(['source' => 'POS', 'status' => 'Delivered', 'grand_total' => 500]);
        $this->parcel(['source' => 'POS', 'status' => 'Returned', 'grand_total' => 700]);
        $this->parcel(['source' => 'POS', 'status' => 'Cancelled', 'grand_total' => 900]);

        $this->actingAs($seller)->get('/pos')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('today.count', 1)
                ->where('today.total', 500)
                ->has('recent', 1));
    }

    // ------------------------------------------------------- Woo total
    public function test_woo_import_reconciles_formula_to_woo_total(): void
    {
        $conn = IntegrationConnection::create([
            'business_id' => 1, 'platform' => 'woo', 'site_url' => 'https://testshop.example',
            'status' => 'active', 'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc' => 'whsec_test1234', 'webhook_secret_last4' => '1234',
            'public_token' => 'tok_'.str_repeat('a', 44), 'failure_count' => 0,
        ]);
        $importer = app(WooCommerceOrderImporter::class);
        $base = [
            'status' => 'completed', 'date_created_gmt' => '2026-11-25T10:15:00',
            'payment_method' => 'cod', 'customer_note' => '',
            'billing' => ['first_name' => 'Woo', 'last_name' => 'Buyer', 'phone' => '01722222222',
                'address_1' => 'House 9', 'city' => 'Dhaka', 'state' => ''],
            'line_items' => [['product_id' => 501, 'variation_id' => 0, 'name' => 'Cap',
                'sku' => 'CAP-1', 'quantity' => 2, 'subtotal' => '1000']],
        ];

        // Fee/tax on top: total 1000-100+60+40 = 1000.
        $id = $importer->importHistoricalOrder($conn, $base + [
            'id' => 9101, 'discount_total' => '100', 'shipping_total' => '60', 'total' => '1000',
        ]);
        $order = Order::findOrFail($id);
        $this->assertSame(1000.0, (float) $order->grand_total);
        $this->assertSame(
            (float) $order->grand_total,
            (float) $order->subtotal - (float) $order->discount + (float) $order->delivery_charge,
            'stored formula equals the Woo total',
        );
        $this->assertSame(1000.0, (float) $order->advance);

        // Total below the formula (extra discount on the store):
        // 1000-0+60=1060 vs total 800 -> discount absorbs the 260.
        $id2 = $importer->importHistoricalOrder($conn, $base + [
            'id' => 9102, 'discount_total' => '0', 'shipping_total' => '60', 'total' => '800',
        ]);
        $order2 = Order::findOrFail($id2);
        $this->assertSame(800.0, (float) $order2->grand_total);
        $this->assertSame(260.0, (float) $order2->discount);
        $this->assertSame(60.0, (float) $order2->delivery_charge);
    }
}
