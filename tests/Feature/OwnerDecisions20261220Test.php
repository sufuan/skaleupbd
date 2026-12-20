<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\Product;
use App\Models\TokenLedger;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Owner decisions 2026-12-20, the money ones:
 *  - POS: every new POS order is exactly 1 point - a counter sale,
 *    and the new order an exchange creates. Collecting a due on an
 *    existing order and a plain return create no order, so they
 *    spend nothing and can never double-deduct.
 *  - SMS: a seller cannot top his own SMS balance up without
 *    paying; the platform admin still can (team-confirmed payment,
 *    gateway later).
 *  - The pack heading says "Point Packs", not a 30-day promise
 *    custom-days packs would break (each card shows its days).
 */
class OwnerDecisions20261220Test extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->biz = Business::create(['name' => 'POS Shop', 'public_id' => 'pos-public', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 10, 'status' => 'active', 'first_purchase_at' => now()]);
        \App\Models\Storefront::create(['business_id' => $this->biz->id, 'subdomain' => 'pos-'.uniqid(), 'status' => 'published']);
        $this->seller = User::factory()->create(['business_id' => $this->biz->id, 'is_owner' => true]);
    }

    private function balance(): int
    {
        return (int) BusinessWallet::where('business_id', $this->biz->id)->value('balance');
    }

    private function product(string $name, float $price): Product
    {
        return Product::create([
            'business_id' => $this->biz->id, 'name' => $name, 'sku' => strtoupper(substr($name, 0, 3)).'-'.uniqid(),
            'price' => $price, 'cost' => $price * 0.6, 'stock_qty' => 10, 'is_active' => true,
        ]);
    }

    public function test_every_new_pos_order_is_exactly_one_point_and_due_never_double_deducts(): void
    {
        $a = $this->product('Shirt', 500);
        $b = $this->product('Panjabi', 700);

        // Sale 1, part-paid: 1 point.
        $sale = $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $a->id, 'qty' => 2]],
            'payments' => [['method' => 'Cash', 'amount' => 300]],
            'customer_name' => 'Rahim', 'customer_phone' => '01712345678',
        ])->assertCreated()->json('sale');
        $this->assertSame(9, $this->balance(), 'counter sale = 1 point');

        // Due collected in two visits on the SAME order: no point, ever.
        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/payments", [
            'payments' => [['method' => 'Cash', 'amount' => 200]],
        ])->assertOk();
        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/payments", [
            'payments' => [['method' => 'Nagad', 'amount' => 500]],
        ])->assertOk()->assertJsonPath('sale.due', 0);
        $this->assertSame(9, $this->balance(), 'due payment is not a new order');
        $this->assertSame(1, TokenLedger::where('order_id', $sale['id'])->where('kind', 'deduct')->count());

        // Sale 2: its own 1 point.
        $sale2 = $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $a->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 500]],
        ])->assertCreated()->json('sale');
        $this->assertSame(8, $this->balance());

        // Exchange: the new order it creates is exactly 1 point.
        $res = $this->actingAs($this->seller)->postJson("/pos/orders/{$sale2['id']}/return", [
            'items' => [['order_item_id' => $sale2['items'][0]['order_item_id'], 'qty' => 1]],
            'exchange_items' => [['product_id' => $b->id, 'qty' => 1]],
            'payments' => [['method' => 'bKash', 'amount' => 200]],
        ])->assertCreated()->json();
        $this->assertSame(7, $this->balance(), 'exchange new order = 1 point');
        $this->assertSame(1, TokenLedger::where('order_id', $res['exchange_sale']['id'])->where('kind', 'deduct')->count());

        // Plain return of the exchange sale: no new order, no point,
        // and the spent points are never given back.
        $ordersBefore = Order::count();
        $this->actingAs($this->seller)->postJson("/pos/orders/{$res['exchange_sale']['id']}/return", [
            'items' => [['order_item_id' => $res['exchange_sale']['items'][0]['order_item_id'], 'qty' => 1]],
        ])->assertCreated();
        $this->assertSame($ordersBefore, Order::count());
        $this->assertSame(7, $this->balance(), 'a return spends nothing and refunds no point');
        $this->assertSame(3, TokenLedger::where('business_id', $this->biz->id)->where('kind', 'deduct')->count(),
            'three new POS orders in the whole story, three points');
    }

    public function test_seller_cannot_self_top_up_sms_but_platform_admin_can(): void
    {
        $form = ['rate' => 1.2, 'cap_day' => 2, 'cap_week' => 5, 'add_balance' => 5000,
            'provider' => 'amarsms', 'mode' => 'demo', 'sender_id' => 'SHOP', 'api_key' => '', 'webhook_secret' => ''];

        $this->actingAs($this->seller)->post('/settings/marketing-sms', $form)->assertSessionHas('error');
        $this->assertSame(0.0, app(SmsService::class)->balance($this->biz->id), 'no free SMS balance');

        // Ordinary SMS settings (no balance typed) still save.
        $this->actingAs($this->seller)->post('/settings/marketing-sms', array_merge($form, ['add_balance' => '']))
            ->assertSessionHas('success');

        // The platform admin in view-as (team confirmed the payment)
        // is the one path that credits it.
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->post(route('platform.viewAs.enter', $this->biz))->assertRedirect('/dashboard');
        $this->actingAs($admin)
            ->post('/settings/marketing-sms', array_merge($form, ['add_balance' => 300]))
            ->assertSessionHas('success');
        $this->assertSame(300.0, app(SmsService::class)->balance($this->biz->id));
    }

    public function test_pack_heading_no_longer_promises_thirty_days_over_custom_packs(): void
    {
        $landing = file_get_contents(resource_path('js/Landing/components/PackagesSection.tsx'));
        $this->assertStringContainsString("'Point Packs'", $landing);
        $this->assertStringNotContainsString('Monthly Point Packs (30-day validity)', $landing);
        $this->assertStringNotContainsString('মেয়াদ ৩০ দিন', $landing);

        $pricing = file_get_contents(resource_path('js/Pages/Pricing.jsx'));
        $this->assertStringContainsString("t('Point packs')", $pricing);
        $this->assertStringNotContainsString("t('Monthly packs')", $pricing);
    }
}
