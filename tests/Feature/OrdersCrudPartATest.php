<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\DeletionLog;
use App\Models\FinanceAccount;
use App\Models\IpPhoneBlock;
use App\Models\Order;
use App\Models\OrderSource;
use App\Models\PosPayment;
use App\Models\PosReturn;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\SmsLog;
use App\Models\TokenLedger;
use App\Models\User;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Orders core CRUD gate (Part A), payloads copied from the redesign
 * JSX as it really sends them: Create has NO mode field and sends the
 * source LABEL, Show always sends its whole 13-field form with the
 * TOTAL advance in advance_payment, Index sends every status in its
 * dropdown, PosIndex sends payment_method/status. Seller, staff,
 * cross-tenant, admin own shop and admin view-as.
 */
class OrdersCrudPartATest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $otherOwner;

    private User $admin;

    private Product $shirt;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00', 'UTC')); // 12:00 Dhaka
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Sitara Test', 'public_id' => 'sitara-test', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Other Shop', 'public_id' => 'other-shop', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([1, 2] as $biz) {
            DB::table('storefronts')->insert(['business_id' => $biz, 'subdomain' => 'sf-'.$biz.'-'.uniqid(),
                'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
            BusinessWallet::create(['business_id' => $biz, 'balance' => 50, 'status' => 'active', 'first_purchase_at' => now()]);
            FinanceAccount::create(['business_id' => $biz, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0, 'sort' => 0]);
            foreach ([['FB', 'Facebook'], ['WEB', 'Website'], ['POS', 'POS (Counter Sale)']] as $i => [$c, $l]) {
                OrderSource::create(['business_id' => $biz, 'code' => $c, 'label' => $l, 'is_visible' => true, 'sort' => $i]);
            }
        }
        $this->owner = User::factory()->create(['business_id' => 1, 'is_owner' => true, 'role' => 'staff', 'name' => 'Shop Owner']);
        $this->otherOwner = User::factory()->create(['business_id' => 2, 'is_owner' => true, 'name' => 'Other Owner']);
        $this->admin = User::factory()->platformAdmin()->create();
        $this->shirt = Product::create(['business_id' => 1, 'name' => 'Premium Shirt', 'sku' => 'SH-1',
            'price' => 1200, 'cost' => 700, 'stock_qty' => 20, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function balance(int $biz = 1): int
    {
        return (int) BusinessWallet::where('business_id', $biz)->value('balance');
    }

    /** Exactly the redesign Create useForm shape (no mode, label source). */
    private function createPayload(array $over = []): array
    {
        return array_merge([
            'customer_name' => 'Rahim Uddin', 'customer_phone' => '01712345678',
            'customer_email' => 'rahim@example.com',
            'customer_address' => 'House 5, Road 2, Mirpur 10', 'district' => 'Dhaka', 'area' => 'Mirpur',
            'source' => 'Facebook', 'delivery_method' => 'Pathao',
            'shipping_note' => 'Call before coming', 'delivery_note' => 'VIP',
            'preorder_reason' => '', 'notify_date' => '',
            'discount' => 100, 'delivery_charge' => 60, 'advance' => 200, 'txn_id' => 'TXN12345',
            'tags' => ['vip'], 'payment_method' => 'bKash', 'reference_link' => '',
            'invoice_prefix' => 'OB',
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'name' => 'Premium Shirt',
                'sku' => 'SH-1', 'qty' => 2, 'price' => 1200]],
            'attachment' => null,
        ], $over);
    }

    private function order(array $extra = [], bool $item = true): Order
    {
        $this->seq++;
        $o = Order::create(array_merge([
            'business_id' => 1, 'invoice_no' => 'OB'.(5000 + $this->seq),
            'customer_name' => 'Karim '.$this->seq, 'customer_phone' => '018123456'.str_pad((string) $this->seq, 2, '0', STR_PAD_LEFT),
            'customer_address' => 'House 1, Uttara', 'district' => 'Dhaka',
            'status' => 'Pending', 'source' => 'FB',
            'subtotal' => 1200, 'discount' => 0, 'delivery_charge' => 60, 'advance' => 0, 'grand_total' => 1260,
        ], $extra));
        if ($item) {
            $o->items()->create(['product_id' => ($extra['business_id'] ?? 1) === 1 ? $this->shirt->id : null,
                'name' => 'Premium Shirt', 'sku' => 'SH-1', 'qty' => 1, 'price' => 1200, 'cost' => 700]);
        }

        return $o;
    }

    /** The redesign Show form, whole, as every save sends it. */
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

    private function props($res): array
    {
        return $res->original->getData()['page']['props'];
    }

    // ------------------------------------------------------------- create
    public function test_redesign_create_payload_without_mode_saves_server_money_and_one_point(): void
    {
        Storage::fake('public');
        $payload = $this->createPayload([
            // Tampered line price + invented client totals must be ignored.
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'name' => 'Fake Name',
                'sku' => 'FAKE', 'qty' => 2, 'price' => 1]],
            'subtotal' => 2, 'grand_total' => 2, 'attachment' => UploadedFile::fake()->image('receipt.jpg'),
        ]);
        $this->actingAs($this->owner)->post('/orders', $payload)->assertRedirect()->assertSessionHas('success');

        $o = Order::where('business_id', 1)->firstOrFail();
        $this->assertSame('Pending', $o->status);
        $this->assertSame('FB', $o->source, 'label Facebook stored as its code');
        $this->assertSame(2400.0, (float) $o->subtotal);
        $this->assertSame(2360.0, (float) $o->grand_total); // 2400-100+60
        $this->assertSame(200.0, (float) $o->advance);
        $this->assertSame('TXN12345', $o->txn_id);
        $this->assertSame(['vip'], $o->tags);
        $this->assertNotEmpty($o->attachments);
        Storage::disk('public')->assertExists($o->attachments[0]['path']);
        $item = $o->items()->firstOrFail();
        $this->assertSame('Premium Shirt', $item->name);
        $this->assertSame(1200.0, (float) $item->price);
        $this->assertSame(49, $this->balance(), 'exactly one point');
        $this->assertSame(0, (int) $this->shirt->fresh()->reserved_qty, 'Pending reserves nothing');
    }

    public function test_create_variant_name_not_doubled_and_variant_price_wins(): void
    {
        $v = ProductVariant::create(['business_id' => 1, 'product_id' => $this->shirt->id,
            'name' => 'Red', 'price' => 1350, 'stock_qty' => 5]);
        $this->actingAs($this->owner)->post('/orders', $this->createPayload([
            'advance' => 0, 'txn_id' => '', 'discount' => 0,
            // The picker sends "Product (Red)".
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => $v->id,
                'name' => 'Premium Shirt (Red)', 'sku' => 'SH-1', 'qty' => 1, 'price' => 10]],
        ]))->assertSessionHas('success');
        $item = Order::firstOrFail()->items()->firstOrFail();
        $this->assertSame('Premium Shirt', $item->name);
        $this->assertSame('Red', $item->variant_name);
        $this->assertSame(1350.0, (float) $item->price);
    }

    public function test_create_validation_and_money_caps_spend_no_point(): void
    {
        $cases = [
            ['customer_phone' => '12345'],
            ['customer_phone' => '02712345678'],
            ['discount' => 99999],
            ['advance' => 99999],
            ['txn_id' => ''], // bKash advance needs its TrxID
            ['items' => []],
            ['customer_name' => ''],
            ['items' => [['product_id' => null, 'name' => 'X', 'qty' => 0, 'price' => 100]]],
        ];
        foreach ($cases as $over) {
            $this->actingAs($this->owner)->from('/orders/create')
                ->post('/orders', $this->createPayload($over))->assertSessionHasErrors();
        }
        // A script is not a receipt.
        $this->actingAs($this->owner)->from('/orders/create')->post('/orders', $this->createPayload([
            'attachment' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php'),
        ]))->assertSessionHasErrors('attachment');
        $this->assertSame(0, Order::count());
        $this->assertSame(50, $this->balance());
    }

    public function test_approved_mode_reserves_once_shortage_and_preorder_and_duplicate_token(): void
    {
        $this->actingAs($this->owner)->post('/orders', $this->createPayload([
            'mode' => 'approved', 'advance' => 0, 'txn_id' => '', 'discount' => 0,
            'items' => [['product_id' => $this->shirt->id, 'name' => 'Premium Shirt', 'qty' => 3, 'price' => 1200]],
        ]))->assertSessionHas('success');
        $o = Order::firstOrFail();
        $this->assertSame('Processing', $o->status);
        $this->assertNotNull($o->approved_at);
        $this->assertSame(3, (int) $this->shirt->fresh()->reserved_qty);

        // Short stock: no order, no point.
        $this->actingAs($this->owner)->from('/orders/create')->post('/orders', $this->createPayload([
            'mode' => 'approved', 'customer_phone' => '01799999999', 'advance' => 0, 'txn_id' => '',
            'items' => [['product_id' => $this->shirt->id, 'name' => 'Premium Shirt', 'qty' => 99, 'price' => 1200]],
        ]))->assertSessionHas('error');
        $this->assertSame(1, Order::count());
        $this->assertSame(49, $this->balance());

        // Preorder-only fields land as a preorder even with no mode sent.
        $this->actingAs($this->owner)->post('/orders', $this->createPayload([
            'customer_phone' => '01612345678', 'advance' => 0, 'txn_id' => '',
            'preorder_reason' => 'Stock coming', 'notify_date' => '2026-12-28',
        ]))->assertSessionHas('success');
        $pre = Order::where('customer_phone', '01612345678')->firstOrFail();
        $this->assertTrue((bool) $pre->is_preorder);
        $this->assertSame('Stock coming', $pre->preorder_reason);

        // Same submit token twice = one order, one point.
        $p = $this->createPayload(['customer_phone' => '01512345678', 'advance' => 0, 'txn_id' => '', 'submit_token' => 'tok-1']);
        $this->actingAs($this->owner)->post('/orders', $p);
        $this->actingAs($this->owner)->post('/orders', $p);
        $this->assertSame(1, Order::where('customer_phone', '01512345678')->count());
        $this->assertSame(47, $this->balance());
    }

    public function test_cross_tenant_product_is_never_linked(): void
    {
        $foreign = Product::create(['business_id' => 2, 'name' => 'Foreign', 'sku' => 'F-1',
            'price' => 5000, 'cost' => 1, 'stock_qty' => 9, 'is_active' => true]);
        $this->actingAs($this->owner)->post('/orders', $this->createPayload([
            'advance' => 0, 'txn_id' => '', 'discount' => 0,
            'items' => [['product_id' => $foreign->id, 'name' => 'Typed line', 'qty' => 1, 'price' => 300]],
        ]))->assertSessionHas('success');
        $item = Order::firstOrFail()->items()->firstOrFail();
        $this->assertNull($item->product_id);
        $this->assertSame(9, (int) $foreign->fresh()->stock_qty);
    }

    public function test_create_page_props_and_prefill_are_shop_scoped(): void
    {
        $foreign = Product::create(['business_id' => 2, 'name' => 'Foreign', 'sku' => 'F-9', 'price' => 5, 'stock_qty' => 1, 'is_active' => true]);
        $this->actingAs($this->owner)
            ->get("/orders/create?customer_name=Rahim&customer_phone=01712345678&product_id={$foreign->id}")
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Orders/Create')
                ->where('prefill.customer_name', 'Rahim')->where('prefill.product_id', null)
                ->has('products', 1)->has('sources')->has('couriers')->has('defaults')->has('toggles'));
    }

    // ------------------------------------------------------------- points
    public function test_zero_balance_is_view_only_but_existing_order_lifecycle_lives(): void
    {
        $existing = $this->order();
        BusinessWallet::where('business_id', 1)->update(['balance' => 0]);

        $this->actingAs($this->owner)->get('/orders')->assertOk();
        $this->actingAs($this->owner)->get("/orders/{$existing->id}")->assertOk();
        $this->actingAs($this->owner)->from('/orders/create')->post('/orders', $this->createPayload())
            ->assertSessionHas('error');
        $this->assertSame(1, Order::count(), 'no new order at zero');
        $this->actingAs($this->owner)->from('/orders')->delete("/orders/{$existing->id}")->assertSessionHas('error');
        $this->assertNotNull($existing->fresh());
        // Already charged: approving it still works.
        $this->actingAs($this->owner)->post("/orders/{$existing->id}/approve")->assertSessionHas('success');
        $this->assertSame('Processing', $existing->fresh()->status);
        $this->assertSame(0, $this->balance());
    }

    // ------------------------------------------------------------- index
    public function test_index_counts_search_filters_pagination_and_action_props(): void
    {
        $a = $this->order(['customer_name' => 'Alpha Buyer', 'tracking_id' => 'CN-TRACK-9',
            'status' => 'Processing', 'tags' => ['urgent'], 'processed_by' => $this->owner->id]);
        $a->items()->update(['sku' => 'SH-UNIQUE', 'name' => 'Unique Panjabi']);
        $this->order(['customer_name' => 'Beta Buyer', 'source' => 'WEB', 'status' => 'Delivered']);
        $this->order(['source' => 'POS', 'status' => 'Delivered']);
        $this->order(['business_id' => 2, 'customer_name' => 'Alpha Foreign']);
        $arch = $this->order(['status' => 'Delivered', 'archived_at' => now()]);

        $res = $this->actingAs($this->owner)->get('/orders')->assertOk();
        $props = $this->props($res);
        $this->assertSame(2, $props['counts']['All'], 'POS, foreign and archived stay out');
        $this->assertSame(1, $props['counts']['Archived']);
        $row = collect($props['rows'])->firstWhere('id', $a->id);
        $this->assertFalse($row['can_archive']);
        $this->assertTrue($row['can_delete'], 'unbooked Processing is deletable');
        $this->assertSame('Facebook', $row['source_label']);

        foreach ([
            'search=CN-TRACK-9', 'search=Alpha', 'source=Facebook',
            'tag=urg', 'product_code=SH-UNIQUE', 'search=Panjabi', 'processed_by='.urlencode('Shop Owner'),
            'status=Processing', 'call=not_called&status=Processing', 'from=2026-12-20&to=2026-12-20&status=Processing',
            'from=not-a-date&search=Alpha',
        ] as $qs) {
            $rows = $this->props($this->actingAs($this->owner)->get('/orders?'.$qs)->assertOk())['rows'];
            $this->assertSame([$a->id], collect($rows)->pluck('id')->all(), $qs);
        }
        // Dhaka day boundary: 20 Dec in Dhaka starts 19 Dec 18:00 UTC.
        $this->assertCount(0, $this->props($this->actingAs($this->owner)->get('/orders?from=2026-12-21'))['rows']);
        $this->assertSame([$arch->id], collect($this->props(
            $this->actingAs($this->owner)->get('/orders?status=Archived'))['rows'])->pluck('id')->all());

        for ($i = 0; $i < 22; $i++) {
            $this->order();
        }
        $p2 = $this->props($this->actingAs($this->owner)->get('/orders?per_page=20&page=2')->assertOk());
        $this->assertSame(2, $p2['pagination']['current']);
        $this->assertSame(24, $p2['pagination']['total']);
        $this->assertCount(4, $p2['rows']);
    }

    public function test_export_selected_and_filtered_never_leaks_other_shop(): void
    {
        $a = $this->order(['customer_name' => 'Export Alpha']);
        $b = $this->order(['customer_name' => 'Export Beta']);
        $f = $this->order(['business_id' => 2, 'customer_name' => 'Export Foreign']);

        $csv = $this->actingAs($this->owner)->get("/orders/export?ids={$a->id},{$f->id}")
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Export Alpha', $csv);
        $this->assertStringNotContainsString('Foreign', $csv);
        $this->assertStringNotContainsString('Export Beta', $csv);

        $csv = $this->actingAs($this->owner)->get('/orders/export?source=Facebook&search=Beta')->streamedContent();
        $this->assertStringContainsString('Export Beta', $csv);
        $this->assertStringNotContainsString('Export Alpha', $csv);
        $this->assertNotNull($b->fresh());
    }

    public function test_next_is_oldest_working_order_of_the_tab(): void
    {
        $old = $this->order(['created_at' => now()->subDays(2)]);
        $this->order();
        $this->order(['source' => 'POS', 'created_at' => now()->subDays(5)]);
        $this->actingAs($this->owner)->get('/orders/next?from=Pending')->assertRedirect("/orders/{$old->id}");
        $this->actingAs($this->owner)->get('/orders/next?from=Lost')->assertRedirect('/orders');
        $this->actingAs($this->owner)->get('/orders/next?from=nonsense')->assertRedirect("/orders/{$old->id}");
    }

    // ------------------------------------------------------------- show/update
    public function test_show_props_real_customer_counts_and_cross_tenant_404_everywhere(): void
    {
        $o = $this->order(['customer_phone' => '01712345678', 'advance' => 200]);
        $this->order(['customer_phone' => '01712345678', 'status' => 'Delivered']);
        $this->order(['customer_phone' => '01712345678', 'status' => 'Delivered']);
        $this->order(['business_id' => 2, 'customer_phone' => '01712345678', 'status' => 'Returned']);

        $props = $this->props($this->actingAs($this->owner)->get("/orders/{$o->id}")->assertOk());
        $this->assertSame(2, $props['customer']['status_counts']['Delivered']);
        $this->assertArrayNotHasKey('Returned', $props['customer']['status_counts']);
        $this->assertSame(200.0, (float) $props['order']['advance']);
        foreach (['couriers', 'courierMethods', 'sources', 'products', 'processingStatuses',
            'changeStatusOptions', 'cancelReasons', 'pendingCount'] as $k) {
            $this->assertArrayHasKey($k, $props);
        }

        $f = $this->order(['business_id' => 2]);
        $item = $f->items()->first();
        $this->actingAs($this->owner)->get("/orders/{$f->id}")->assertNotFound();
        $this->actingAs($this->owner)->get("/orders/{$f->id}/invoice")->assertNotFound();
        $this->actingAs($this->owner)->get("/orders/{$f->id}/packing-slip")->assertNotFound();
        $this->actingAs($this->owner)->patch("/orders/{$f->id}", ['note' => 'x'])->assertNotFound();
        $this->actingAs($this->owner)->post("/orders/{$f->id}/approve")->assertNotFound();
        $this->actingAs($this->owner)->post("/orders/{$f->id}/sms", ['type' => 'confirm'])->assertNotFound();
        $this->actingAs($this->owner)->post("/orders/{$f->id}/block", ['type' => 'phone'])->assertNotFound();
        $this->actingAs($this->owner)->post("/orders/{$f->id}/archive")->assertNotFound();
        $this->actingAs($this->owner)->post("/orders/{$f->id}/refund-advance")->assertNotFound();
        $this->actingAs($this->owner)->delete("/orders/{$f->id}")->assertNotFound();
        $this->actingAs($this->owner)->post("/orders/{$f->id}/items", ['product_id' => $this->shirt->id, 'qty' => 1])->assertNotFound();
        $this->actingAs($this->owner)->patch("/orders/{$o->id}/items/{$item->id}", ['qty' => 2, 'price' => 1])->assertNotFound();
    }

    public function test_show_full_form_never_doubles_advance_or_note_and_clears_fields(): void
    {
        $o = $this->order(['advance' => 1000, 'shipping_note' => 'Old note', 'delivery_method' => 'Pathao']);
        // Ordinary save, nothing changed (advance box = stored 1000).
        $this->actingAs($this->owner)->patch("/orders/{$o->id}", $this->showForm($o, ['note' => 'Old note']))
            ->assertSessionHas('success');
        $this->assertSame(1000.0, (float) $o->fresh()->advance);
        $this->assertSame(0, $o->activities()->where('kind', 'note')->count());

        // Absolute edit down, clear shipping note, label source, new note.
        $this->actingAs($this->owner)->patch("/orders/{$o->id}", $this->showForm($o->fresh(), [
            'advance_payment' => 300, 'shipping_note' => '', 'source' => 'Website',
            'note' => 'Customer called', 'discount' => 100, 'tags' => ['a'], 'cross_sale' => true,
        ]))->assertSessionHas('success');
        $f = $o->fresh();
        $this->assertSame(300.0, (float) $f->advance);
        $this->assertNull($f->shipping_note);
        $this->assertSame('WEB', $f->source);
        $this->assertSame(1160.0, (float) $f->grand_total);
        $this->assertTrue((bool) $f->cross_sale);
        $this->assertSame(1, $o->activities()->where('kind', 'note')->count());

        // Advance past the bill and discount past subtotal refuse whole.
        $this->actingAs($this->owner)->patch("/orders/{$o->id}", $this->showForm($f, ['advance_payment' => 9999]))
            ->assertSessionHas('error');
        $this->actingAs($this->owner)->patch("/orders/{$o->id}", $this->showForm($f, ['discount' => 9999]))
            ->assertSessionHas('error');
        $this->assertSame(300.0, (float) $o->fresh()->advance);

        // A partial legacy caller still adds a payment.
        $this->actingAs($this->owner)->patch("/orders/{$o->id}", ['advance_payment' => 100])->assertSessionHas('success');
        $this->assertSame(400.0, (float) $o->fresh()->advance);
    }

    public function test_update_current_status_noop_terminal_lock_and_cancel(): void
    {
        $d = $this->order(['status' => 'Delivered', 'advance' => 1260]);
        // Select offers "Delivered" itself; saving a note must work.
        $this->actingAs($this->owner)->patch("/orders/{$d->id}",
            $this->showForm($d, ['processing_status' => 'Delivered', 'note' => 'Delivered fine']))
            ->assertSessionHas('success');
        $this->assertSame('Delivered', $d->fresh()->status);
        // Money locked for seller, admin view-as may correct.
        $this->actingAs($this->owner)->patch("/orders/{$d->id}", $this->showForm($d->fresh(), ['discount' => 100]))
            ->assertSessionHas('error');
        $this->actingAs($this->owner)->patch("/orders/{$d->id}", ['processing_status' => 'Banana'])
            ->assertSessionHas('error');

        $o = $this->order();
        $this->actingAs($this->owner)->post("/orders/{$o->id}/approve");
        $this->assertSame(1, (int) $this->shirt->fresh()->reserved_qty);
        $this->actingAs($this->owner)->patch("/orders/{$o->id}",
            $this->showForm($o->fresh(), ['processing_status' => 'Cancel', 'cancellation_reason' => 'Wrong Number']))
            ->assertSessionHas('success');
        $this->assertSame('Cancelled', $o->fresh()->status);
        $this->assertSame(0, (int) $this->shirt->fresh()->reserved_qty, 'reservation released');
    }

    // ------------------------------------------------------------- items
    public function test_item_crud_totals_stock_and_locks(): void
    {
        $cap = Product::create(['business_id' => 1, 'name' => 'Cap', 'sku' => 'CAP-1', 'price' => 350,
            'cost' => 200, 'stock_qty' => 10, 'is_active' => true]);
        $o = $this->order(['discount' => 100, 'grand_total' => 1160]);
        $this->actingAs($this->owner)->post("/orders/{$o->id}/approve")->assertSessionHas('success');

        $this->actingAs($this->owner)->post("/orders/{$o->id}/items", ['product_id' => $cap->id, 'qty' => 2])
            ->assertSessionHas('success');
        $f = $o->fresh();
        $this->assertSame(1900.0, (float) $f->subtotal);
        $this->assertSame(1860.0, (float) $f->grand_total);
        $this->assertSame(2, (int) $cap->fresh()->reserved_qty);

        $line = $f->items()->where('product_id', $cap->id)->firstOrFail();
        $this->actingAs($this->owner)->patch("/orders/{$o->id}/items/{$line->id}", ['qty' => 99, 'price' => 350])
            ->assertSessionHasErrors('items');
        $this->actingAs($this->owner)->patch("/orders/{$o->id}/items/{$line->id}", ['qty' => 1, 'price' => 300])
            ->assertSessionHas('success');
        $this->assertSame(1500.0, (float) $o->fresh()->subtotal);
        $this->assertSame(1, (int) $cap->fresh()->reserved_qty);

        $this->actingAs($this->owner)->delete("/orders/{$o->id}/items/{$line->id}")->assertSessionHas('success');
        $this->assertSame(1200.0, (float) $o->fresh()->subtotal);
        $this->assertSame(0, (int) $cap->fresh()->reserved_qty);
        $last = $o->fresh()->items()->firstOrFail();
        $this->actingAs($this->owner)->delete("/orders/{$o->id}/items/{$last->id}")->assertSessionHasErrors('items');

        $foreign = Product::create(['business_id' => 2, 'name' => 'F', 'sku' => 'F-8', 'price' => 5, 'stock_qty' => 5, 'is_active' => true]);
        $this->actingAs($this->owner)->post("/orders/{$o->id}/items", ['product_id' => $foreign->id, 'qty' => 1])
            ->assertSessionHasErrors('items');

        $d = $this->order(['status' => 'Delivered']);
        $this->actingAs($this->owner)->post("/orders/{$d->id}/items", ['product_id' => $cap->id, 'qty' => 1])
            ->assertSessionHasErrors('items');
    }

    // ------------------------------------------------------------- lifecycle
    public function test_approve_shortage_idempotent_next_and_bulk_transitions(): void
    {
        $short = $this->order();
        $short->items()->update(['qty' => 99]);
        $this->actingAs($this->owner)->post("/orders/{$short->id}/approve")->assertSessionHas('error');
        $this->assertSame('Pending', $short->fresh()->status);

        $a = $this->order(['created_at' => now()->subHour()]);
        $b = $this->order();
        $this->actingAs($this->owner)->post("/orders/{$a->id}/approve", ['next' => true])
            ->assertRedirect("/orders/{$short->id}");
        $this->actingAs($this->owner)->post("/orders/{$a->id}/approve");
        $this->assertSame(1, (int) $this->shirt->fresh()->reserved_qty, 'no second reservation');

        // Unsupported list statuses answer plainly, change nothing.
        foreach (['Pending', 'Incomplete', 'Pending Return', 'Pending Cancel', 'Lost'] as $st) {
            $this->actingAs($this->owner)->post('/orders/bulk-status', ['ids' => [$b->id], 'status' => $st])
                ->assertSessionHas('error');
            $this->assertSame('Pending', $b->fresh()->status);
        }
        $this->actingAs($this->owner)->post('/orders/bulk-status', ['ids' => [$b->id], 'status' => 'Banana'])
            ->assertSessionHasErrors('status');

        $f = $this->order(['business_id' => 2]);
        $this->actingAs($this->owner)->post('/orders/bulk-status',
            ['ids' => [$a->id, $b->id, $f->id], 'status' => 'Shipped'])->assertSessionHas('success');
        $this->assertSame('Shipped', $a->fresh()->status);
        $this->assertSame('Pending', $b->fresh()->status, 'Pending cannot jump to Shipped');
        $this->assertSame('Pending', $f->fresh()->status);
        $this->assertSame(19, (int) $this->shirt->fresh()->stock_qty, 'shipped unit left');

        $this->actingAs($this->owner)->post('/orders/bulk-status', ['ids' => [$a->id], 'status' => 'Returned'])
            ->assertSessionHas('success');
        $this->assertSame(20, (int) $this->shirt->fresh()->stock_qty, 'returned unit restocked');
        $this->actingAs($this->owner)->post('/orders/bulk-status', ['ids' => [$a->id], 'status' => 'Cancelled'])
            ->assertSessionHas('error');
    }

    public function test_sms_types_fail_safely_without_balance_and_block_rules(): void
    {
        $o = $this->order(['ip' => null, 'device' => null]);
        foreach (['reminder', 'advance', 'confirm'] as $type) {
            $this->actingAs($this->owner)->post("/orders/{$o->id}/sms", ['type' => $type])
                ->assertSessionHas('error'); // no SMS balance: never a fake sent
        }
        $this->assertSame(3, SmsLog::where('business_id', 1)->count());
        $confirm = SmsLog::where('source_key', 'confirm')->firstOrFail();
        $this->assertStringContainsString($o->invoice_no, $confirm->body);
        $this->assertStringNotContainsString('{', $confirm->body);
        $this->assertSame('failed', $confirm->status);

        $this->actingAs($this->owner)->post("/orders/{$o->id}/block", ['type' => 'ip'])->assertSessionHas('error');
        $this->assertSame(0, IpPhoneBlock::count());
        $this->actingAs($this->owner)->post("/orders/{$o->id}/block", ['type' => 'phone'])->assertSessionHas('success');
        $this->actingAs($this->owner)->post("/orders/{$o->id}/block", ['type' => 'phone']);
        $this->assertSame(1, IpPhoneBlock::where('business_id', 1)->count());
    }

    public function test_refund_advance_archive_and_delete_rules_points_never_back(): void
    {
        $this->actingAs($this->owner)->post('/orders', $this->createPayload())->assertSessionHas('success');
        $o = Order::firstOrFail();
        $this->assertSame(49, $this->balance());
        $this->actingAs($this->owner)->post("/orders/{$o->id}/refund-advance")->assertSessionHas('error');
        $this->actingAs($this->owner)->patch("/orders/{$o->id}",
            ['processing_status' => 'Cancel', 'cancellation_reason' => 'Customer Request']);
        $this->actingAs($this->owner)->post("/orders/{$o->id}/refund-advance")->assertSessionHas('success');
        $this->actingAs($this->owner)->post("/orders/{$o->id}/refund-advance")->assertSessionHas('success');
        $this->assertSame(1, $o->activities()->where('text', 'like', 'Advance refunded%')->count(), 'idempotent');

        $p = $this->order();
        $this->actingAs($this->owner)->post("/orders/{$p->id}/archive")->assertSessionHas('error');
        $d = $this->order(['status' => 'Delivered']);
        $this->actingAs($this->owner)->post("/orders/{$d->id}/archive")->assertSessionHas('success');
        $this->assertNotNull($d->fresh()->archived_at);
        $this->actingAs($this->owner)->post("/orders/{$d->id}/unarchive")->assertSessionHas('success');
        $this->assertNull($d->fresh()->archived_at);

        foreach (['Shipped', 'Delivered', 'Returned', 'Lost', 'Pending Return'] as $st) {
            $x = $this->order(['status' => $st]);
            $this->actingAs($this->owner)->delete("/orders/{$x->id}")->assertSessionHas('error');
            $this->assertNotNull($x->fresh(), $st);
        }
        $booked = $this->order(['status' => 'Processing', 'booking_status' => 'booked']);
        $this->actingAs($this->owner)->delete("/orders/{$booked->id}")->assertSessionHas('error');

        $proc = $this->order();
        $this->actingAs($this->owner)->post("/orders/{$proc->id}/approve");
        $this->assertSame(1, (int) $this->shirt->fresh()->reserved_qty);
        foreach ([$proc, $this->order(), $this->order(['status' => 'Incomplete']), $o] as $x) {
            $this->actingAs($this->owner)->delete("/orders/{$x->id}", ['reason' => 'Duplicate'])
                ->assertSessionHas('success');
            $this->assertNull($x->fresh());
        }
        $this->assertSame(0, (int) $this->shirt->fresh()->reserved_qty);
        $this->assertSame(49, $this->balance(), 'point never refunded');
        $this->assertSame(4, DeletionLog::where('business_id', 1)->count());
    }

    public function test_invoice_and_packing_slip_props(): void
    {
        $o = $this->order(['advance' => 260, 'tracking_id' => 'CN-77', 'delivery_method' => 'Pathao',
            'delivery_note' => 'Fragile']);
        $this->actingAs($this->owner)->get("/orders/{$o->id}/invoice")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Orders/Invoice')
                ->where('order.invoice', $o->invoice_no)->where('order.subtotal', 1200)
                ->where('order.due', 1000)->has('order.items', 1)->has('business.name')->has('template'));
        $this->actingAs($this->owner)->get("/orders/{$o->id}/packing-slip")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Orders/PackingSlip')
                ->where('order.tracking_id', 'CN-77')->where('order.cod', 1000)
                ->where('order.delivery_note', 'Fragile')->has('order.items', 1)->has('shop.name'));
        $this->actingAs($this->owner)->get("/orders/{$o->id}/packing-slip?doc=shipping-label")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('doc', 'shipping-label'));
    }

    // ------------------------------------------------------------- POS page
    public function test_pos_index_server_filters_split_due_exchange_and_real_kpis(): void
    {
        $split = $this->order(['source' => 'POS', 'status' => 'Delivered', 'payment_method' => 'Split',
            'grand_total' => 1000, 'subtotal' => 1000, 'delivery_charge' => 0, 'advance' => 700,
            'taken_by' => 'Counter Rina']);
        PosPayment::create(['business_id' => 1, 'order_id' => $split->id, 'kind' => 'payment', 'method' => 'Cash', 'amount' => 400]);
        PosPayment::create(['business_id' => 1, 'order_id' => $split->id, 'kind' => 'payment', 'method' => 'bKash', 'amount' => 300]);
        $cash = $this->order(['source' => 'POS', 'status' => 'Delivered', 'payment_method' => 'Cash',
            'grand_total' => 500, 'subtotal' => 500, 'delivery_charge' => 0, 'advance' => 500]);
        PosPayment::create(['business_id' => 1, 'order_id' => $cash->id, 'kind' => 'payment', 'method' => 'Cash', 'amount' => 500]);
        $ex = $this->order(['source' => 'POS', 'status' => 'Delivered', 'payment_method' => 'Cash',
            'grand_total' => 800, 'subtotal' => 800, 'delivery_charge' => 0, 'advance' => 800]);
        PosReturn::create(['business_id' => 1, 'order_id' => $ex->id, 'type' => 'exchange',
            'returned_value' => 800, 'refund_amount' => 0, 'credit_amount' => 800]);
        $this->order(['business_id' => 2, 'source' => 'POS', 'status' => 'Delivered', 'grand_total' => 9999]);

        $props = $this->props($this->actingAs($this->owner)->get('/orders/pos')->assertOk());
        $this->assertSame(1700.0, (float) $props['summary']['cash_in_hand'], 'split 400 + cash 500 + legacy 800');
        $this->assertSame(300.0, (float) $props['summary']['bkash_sales']);
        $this->assertSame(300.0, (float) $props['summary']['total_due']);
        $row = collect($props['rows'])->firstWhere('id', $split->id);
        $this->assertCount(2, $row['payments']);
        $this->assertSame('Counter Rina', $row['staff_name']);

        foreach ([
            'payment_method=bKash' => [$split->id], 'payment_method=Split' => [$split->id],
            'status=due' => [$split->id], 'status=Exchanged' => [$ex->id],
            'search=Rina' => [$split->id], 'from=garbage&status=due' => [$split->id],
        ] as $qs => $ids) {
            $rows = $this->props($this->actingAs($this->owner)->get('/orders/pos?'.$qs)->assertOk())['rows'];
            $this->assertSame($ids, collect($rows)->pluck('id')->all(), $qs);
        }
        $rows = $this->props($this->actingAs($this->owner)->get('/orders/pos?status=Delivered'))['rows'];
        $this->assertNotContains($ex->id, collect($rows)->pluck('id')->all());
    }

    // ------------------------------------------------------------- people
    public function test_staff_ticks_view_edit_but_no_delete_export_or_other_shop(): void
    {
        $role = Role::create(['business_id' => 1, 'name' => 'Orders staff', 'permissions' => [
            'dashboard' => ['view' => true, 'edit' => false, 'delete' => false, 'export' => false],
            'orders' => ['view' => true, 'edit' => true, 'delete' => false, 'export' => false],
        ]]);
        $staff = User::factory()->create(['business_id' => 1, 'role' => 'staff', 'role_id' => $role->id, 'staff_active' => true]);
        $o = $this->order();
        $this->actingAs($staff)->get('/orders')->assertOk();
        $this->actingAs($staff)->post("/orders/{$o->id}/approve")->assertSessionHas('success');
        $this->actingAs($staff)->delete("/orders/{$o->id}")->assertForbidden();
        $this->actingAs($staff)->get('/orders/export')->assertForbidden();
        $this->actingAs($staff)->get('/orders/'.$this->order(['business_id' => 2])->id)->assertNotFound();

        $noRole = Role::create(['business_id' => 1, 'name' => 'No orders', 'permissions' => [
            'dashboard' => ['view' => true, 'edit' => false, 'delete' => false, 'export' => false],
        ]]);
        $blocked = User::factory()->create(['business_id' => 1, 'role' => 'staff', 'role_id' => $noRole->id, 'staff_active' => true]);
        $this->actingAs($blocked)->get('/orders')->assertForbidden();
    }

    public function test_admin_own_shop_every_page_at_zero_no_deduction(): void
    {
        $biz = ShopContext::adminShopId();
        BusinessWallet::updateOrCreate(['business_id' => $biz], ['balance' => 0, 'status' => 'active']);
        $p = Product::create(['business_id' => $biz, 'name' => 'Admin Cap', 'sku' => 'A-1', 'price' => 400,
            'cost' => 200, 'stock_qty' => 10, 'is_active' => true]);
        foreach (['/orders', '/orders/pos', '/orders/create', '/orders/export'] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
        }
        $payload = $this->createPayload(['advance' => 0, 'txn_id' => '', 'discount' => 0,
            'items' => [['product_id' => $p->id, 'name' => 'Admin Cap', 'qty' => 1, 'price' => 1]]]);
        $this->actingAs($this->admin)->post('/orders', $payload)->assertSessionHas('success');
        $o = Order::where('business_id', $biz)->firstOrFail();
        $this->assertSame(400.0, (float) $o->subtotal);
        foreach (["/orders/{$o->id}", "/orders/{$o->id}/invoice", "/orders/{$o->id}/packing-slip"] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
        }
        $this->actingAs($this->admin)->post("/orders/{$o->id}/approve")->assertSessionHas('success');
        $this->assertSame(0, $this->balance($biz));
        $this->assertSame(0, TokenLedger::where('business_id', $biz)->count());
        // A seller's order is not in the admin's own shop.
        $this->actingAs($this->admin)->get('/orders/'.$this->order()->id)->assertNotFound();
    }

    public function test_admin_view_as_full_power_spends_seller_point_only(): void
    {
        $this->actingAs($this->admin)->post(route('platform.viewAs.enter', Business::findOrFail(1)))
            ->assertRedirect('/dashboard');
        $this->actingAs($this->admin)->get('/orders')->assertOk();
        $this->actingAs($this->admin)->post('/orders', $this->createPayload())->assertSessionHas('success');
        $o = Order::where('business_id', 1)->firstOrFail();
        $this->assertSame(49, $this->balance(1), 'order in seller shop spends seller point');
        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertOk();
        $this->actingAs($this->admin)->patch("/orders/{$o->id}", $this->showForm($o, ['note' => 'Admin checked']))
            ->assertSessionHas('success');
        $this->actingAs($this->admin)->post("/orders/{$o->id}/approve")->assertSessionHas('success');
        $this->actingAs($this->admin)->get("/orders/{$o->id}/invoice")->assertOk();
        $this->actingAs($this->admin)->delete("/orders/{$o->id}")->assertSessionHas('success');
        $this->assertSame(49, $this->balance(1));
    }
}
