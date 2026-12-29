<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\MessageTemplate;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\AutomationService;
use App\Services\BusinessProvisioner;
use App\Services\PosService;
use App\Services\SettingsService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Module4PosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);
    }

    private function makeShop(string $name, int $balance = 500): array
    {
        $biz = Business::create([
            'name' => $name,
            'owner_name' => $name.' Owner',
            'phone' => '01712000111',
            'public_id' => 'pos-'.uniqid(),
            'status' => 'approved',
        ]);
        DB::table('storefronts')->insert([
            'business_id' => $biz->id,
            'subdomain' => 'pos-'.uniqid(),
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pack = PointPack::create([
            'name' => 'Pack '.uniqid(),
            'price_bdt' => 1000,
            'credits' => 500,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => ['call_center'],
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => $balance,
            'status' => 'active',
            'pack_id' => $pack->id,
            'pack_snapshot' => ['features' => ['call_center']],
            'first_purchase_at' => now(),
        ]);
        // Give the shop prepaid SMS balance in demo mode so SmsService records sent logs cleanly
        app(SettingsService::class)->set("marketing.{$biz->id}.sms_balance", 500);

        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
        ]);

        return [$biz, $owner];
    }

    private function makeProduct(int $bizId, string $name = 'Cotton Shirt', float $price = 1000, int $stock = 20): Product
    {
        return Product::create([
            'business_id' => $bizId,
            'name' => $name,
            'sku' => 'POS-'.uniqid(),
            'price' => $price,
            'cost' => $price * 0.5,
            'stock_qty' => $stock,
            'reserved_qty' => 0,
            'is_active' => true,
        ]);
    }

    public function test_pos_three_payment_modes_full_paid_partially_paid_unpaid_and_collect_due_crud(): void
    {
        [$shop, $owner] = $this->makeShop('Counter Shop');
        $shirt = $this->makeProduct($shop->id, 'Polo Shirt', 1000, 15);

        // 1. FULL PAID (with cash tendered > bill -> change given back, advance capped to grand_total)
        $fullRes = $this->actingAs($owner)->postJson('/pos', [
            'items' => [['product_id' => $shirt->id, 'qty' => 1]],
            'discount' => 0,
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 1500]],
            'customer_name' => 'Walk-in Full',
        ])->assertStatus(201);
        $fullSale = $fullRes->json('sale');
        $this->assertEquals(1000.0, (float) $fullSale['total']);
        $this->assertEquals(1000.0, (float) $fullSale['paid']);
        $this->assertEquals(0.0, (float) $fullSale['due']);

        // 2. PARTIALLY PAID without phone -> rejected (must have mobile number to chase due)
        $this->actingAs($owner)->postJson('/pos', [
            'items' => [['product_id' => $shirt->id, 'qty' => 1]],
            'discount' => 0,
            'payment_method' => 'bKash',
            'payments' => [['method' => 'bKash', 'amount' => 400, 'reference' => 'TRX1']],
            'customer_name' => 'No Phone Buyer',
            'customer_phone' => '',
        ])->assertStatus(422);

        // PARTIALLY PAID with valid phone -> succeeds with 400 paid & 600 due
        $partialRes = $this->actingAs($owner)->postJson('/pos', [
            'items' => [['product_id' => $shirt->id, 'qty' => 1]],
            'discount' => 0,
            'payment_method' => 'bKash',
            'payments' => [['method' => 'bKash', 'amount' => 400, 'reference' => 'TRX1']],
            'customer_name' => 'Karim Partial',
            'customer_phone' => '01715550001',
        ])->assertStatus(201);
        $partialId = $partialRes->json('sale.id');
        $this->assertEquals(400.0, (float) $partialRes->json('sale.paid'));
        $this->assertEquals(600.0, (float) $partialRes->json('sale.due'));

        // 3. UNPAID (0 paid, full 1000 due) with valid phone -> payment_method = Due, paid = 0, due = 1000
        $unpaidRes = $this->actingAs($owner)->postJson('/pos', [
            'items' => [['product_id' => $shirt->id, 'qty' => 1]],
            'discount' => 0,
            'payment_method' => 'Due',
            'payments' => [],
            'customer_name' => 'Salma Unpaid',
            'customer_phone' => '01715550002',
        ])->assertStatus(201);
        $unpaidId = $unpaidRes->json('sale.id');
        $this->assertEquals(0.0, (float) $unpaidRes->json('sale.paid'));
        $this->assertEquals(1000.0, (float) $unpaidRes->json('sale.due'));
        $this->assertSame('Due', Order::findOrFail($unpaidId)->payment_method);

        // Verify stock deducted (15 - 3 = 12) and points untouched (POS sales do not spend points)
        $this->assertSame(12, (int) $shirt->fresh()->stock_qty);
        $this->assertSame(500, (int) BusinessWallet::where('business_id', $shop->id)->value('balance'));

        // Verify /orders/pos status filters & payment_status props
        $allPos = $this->actingAs($owner)->get('/orders/pos')->assertOk()->viewData('page')['props'];
        $this->assertSame(2, $allPos['summary']['due_orders_count']);
        $this->assertSame(1, $allPos['summary']['partially_paid_count']);
        $this->assertSame(1, $allPos['summary']['unpaid_count']);
        $this->assertEquals(1600.0, (float) $allPos['summary']['total_due']);

        $onlyUnpaid = $this->actingAs($owner)->get('/orders/pos?status=unpaid')->assertOk()->viewData('page')['props']['rows'];
        $this->assertCount(1, $onlyUnpaid);
        $this->assertSame('unpaid', $onlyUnpaid[0]['payment_status']);

        $onlyPartial = $this->actingAs($owner)->get('/orders/pos?status=partially_paid')->assertOk()->viewData('page')['props']['rows'];
        $this->assertCount(1, $onlyPartial);
        $this->assertSame('partially_paid', $onlyPartial[0]['payment_status']);

        $onlyFull = $this->actingAs($owner)->get('/orders/pos?status=full_paid')->assertOk()->viewData('page')['props']['rows'];
        $this->assertCount(1, $onlyFull);
        $this->assertSame('full_paid', $onlyFull[0]['payment_status']);

        // Customer due lookup endpoint reports accurate due_total
        $custLookup = $this->actingAs($owner)->getJson('/pos/customer?phone=01715550002')->assertOk()->json();
        $this->assertEquals(1000.0, (float) $custLookup['due_total']);

        // Collect Due on Unpaid order (400 now -> Partially Paid, then 600 -> Full Paid)
        $this->actingAs($owner)->postJson("/pos/orders/{$unpaidId}/payments", ['method' => 'Cash', 'amount' => 400])->assertOk();
        $this->assertEquals(600.0, PosService::due(Order::findOrFail($unpaidId)));
        $this->actingAs($owner)->postJson("/pos/orders/{$unpaidId}/payments", ['method' => 'Nagad', 'amount' => 600])->assertOk();
        $this->assertEquals(0.0, PosService::due(Order::findOrFail($unpaidId)));

        // Lookup receipt & Return 1 unit on partial order -> restocks 1 unit cleanly
        $partialOrder = Order::findOrFail($partialId);
        $this->actingAs($owner)->getJson('/pos/lookup?invoice='.$partialOrder->invoice_no)->assertOk()->assertJsonPath('found', true);
        $itemRow = $partialOrder->items()->firstOrFail();
        $this->actingAs($owner)->postJson("/pos/orders/{$partialId}/return", [
            'items' => [['order_item_id' => $itemRow->id, 'qty' => 1, 'restock' => true]],
            'refund_method' => 'Cash',
        ])->assertStatus(201);
        $this->assertSame(13, (int) $shirt->fresh()->stock_qty);
    }

    public function test_pos_due_reminder_template_and_single_and_bulk_sms_with_24h_dedupe_and_tenancy(): void
    {
        [$shopA, $sellerA] = $this->makeShop('Sms Shop A');
        [$shopB, $sellerB] = $this->makeShop('Sms Shop B');
        $admin = User::factory()->platformAdmin()->create();

        // BusinessProvisioner installs pos_due_reminder by default
        app(BusinessProvisioner::class)->ensureSeeds($shopA);
        $this->assertDatabaseHas('message_templates', [
            'business_id' => $shopA->id,
            'key' => 'pos_due_reminder',
        ]);

        // Seller can update pos_due_reminder from Settings -> Templates
        $customBody = 'হ্যালো {name}, {shop}-এ ইনভয়েস {invoice}-এ আপনার ৳{due} বাকি আছে। কল করুন: {phone}';
        $this->actingAs($sellerA)->post('/settings/templates', [
            'reminder' => '',
            'advance' => '',
            'pos_due_reminder' => $customBody,
            'invoice_template' => 'a4',
            'slip_template' => 'a4',
        ])->assertRedirect();

        $settingsProps = $this->actingAs($sellerA)->get('/settings')->assertOk()->viewData('page')['props'];
        $this->assertSame($customBody, $settingsProps['m2']['templates']['pos_due_reminder']);

        $prodA = $this->makeProduct($shopA->id, 'Saree', 2000, 10);
        $prodB = $this->makeProduct($shopB->id, 'Panjabi', 1500, 10);

        // Create 1 full paid, 1 partially paid, 1 unpaid in Shop A + 1 unpaid in Shop B
        $fullA = $this->actingAs($sellerA)->postJson('/pos', [
            'items' => [['product_id' => $prodA->id, 'qty' => 1]],
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 2000]],
            'customer_name' => 'Paid A',
            'customer_phone' => '01716000001',
        ])->assertStatus(201)->json('sale.id');

        $partialA = $this->actingAs($sellerA)->postJson('/pos', [
            'items' => [['product_id' => $prodA->id, 'qty' => 1]],
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 700]],
            'customer_name' => 'Partial A',
            'customer_phone' => '01716000002',
        ])->assertStatus(201)->json('sale.id');

        $unpaidA = $this->actingAs($sellerA)->postJson('/pos', [
            'items' => [['product_id' => $prodA->id, 'qty' => 1]],
            'payment_method' => 'Due',
            'payments' => [],
            'customer_name' => 'Unpaid A',
            'customer_phone' => '01716000003',
        ])->assertStatus(201)->json('sale.id');

        $this->flushSession();
        $unpaidB = $this->actingAs($sellerB)->postJson('/pos', [
            'items' => [['product_id' => $prodB->id, 'qty' => 1]],
            'payment_method' => 'Due',
            'payments' => [],
            'customer_name' => 'Unpaid B',
            'customer_phone' => '01716000099',
        ])->assertStatus(201)->json('sale.id');

        // Seller A cannot send SMS for fully paid order (422) or Shop B's order (404)
        $this->flushSession();
        $this->actingAs($sellerA)->postJson("/pos/orders/{$fullA}/due-sms")->assertStatus(422);
        $this->actingAs($sellerA)->postJson("/pos/orders/{$unpaidB}/due-sms")->assertNotFound();

        // Single Due SMS uses seller's custom template with real substituted values
        $this->actingAs($sellerA)->postJson("/pos/orders/{$partialA}/due-sms")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'sent');

        $log = SmsLog::where('business_id', $shopA->id)->where('source_key', 'pos_due_reminder')->firstOrFail();
        $this->assertStringContainsString('Partial A', $log->body);
        $this->assertStringContainsString('1,300', $log->body);
        $this->assertStringContainsString('Sms Shop A', $log->body);
        $this->assertStringContainsString('01712000111', $log->body);

        // Bulk Due SMS: partialA was just reminded (<24h -> skipped_recent=1), unpaidA sent=1, Shop B untouched!
        $bulk1 = $this->actingAs($sellerA)->postJson('/pos/orders/due-sms/bulk')->assertOk()->json();
        $this->assertSame(1, $bulk1['sent']);
        $this->assertSame(1, $bulk1['skipped_recent']);
        $this->assertSame(0, SmsLog::where('business_id', $shopB->id)->where('source_key', 'pos_due_reminder')->count());

        // Second Bulk run within 24h: skips BOTH (sent=0, skipped_recent=2)
        $bulk2 = $this->actingAs($sellerA)->postJson('/pos/orders/due-sms/bulk')->assertOk()->json();
        $this->assertSame(0, $bulk2['sent']);
        $this->assertSame(2, $bulk2['skipped_recent']);

        // Seller /pos & /orders/pos props contain zero "zernio"
        foreach (['/pos', '/orders/pos'] as $uri) {
            $props = $this->actingAs($sellerA)->get($uri)->assertOk()->viewData('page')['props'];
            unset($props['translations']);
            $this->assertStringNotContainsString('zernio', strtolower(json_encode($props)));
        }

        // Platform Admin & View-as-Seller both open /pos and /orders/pos cleanly (200 OK)
        $this->flushSession();
        $this->actingAs($admin)->get('/pos')->assertOk();
        $this->actingAs($admin)->get('/orders/pos')->assertOk();
        $this->actingAs($admin)->withSession([
            ShopContext::SESSION_BUSINESS => $shopA->id,
            ShopContext::SESSION_ADMIN => $admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp,
        ])->get('/orders/pos')->assertOk();
    }
}
