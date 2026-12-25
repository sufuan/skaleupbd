<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SmsCampaign;
use App\Models\SmsLog;
use App\Models\Storefront;
use App\Models\User;
use App\Services\AutomationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Module10MarketingStep5Test extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Extra Shop', 'public_id' => 'extra-shop', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $this->biz->id, 'subdomain' => 'extra-shop', 'status' => 'published']);
        $this->seller = User::factory()->create(['business_id' => $this->biz->id, 'is_owner' => true, 'role' => 'admin', 'email_verified_at' => now()]);
    }

    public function test_reorder_reminder_and_review_request_respect_guards(): void
    {
        $auto = app(AutomationService::class);
        $cfg = $auto->config($this->biz->id);
        $cfg['reorder_reminder']['enabled'] = true;
        $cfg['review_request']['enabled'] = true;
        $cfg['review_request']['timing']['days'] = 2;
        $auto->saveConfig($this->biz->id, $cfg);

        $oil = Product::create(['business_id' => $this->biz->id, 'name' => 'Hair Oil', 'sku' => 'OIL-1', 'price' => 450, 'reorder_cycle_days' => 20]);

        // Eligible for reorder + review
        $o1 = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'OB-R1', 'customer_name' => 'Amina',
            'customer_phone' => '01788000001', 'status' => 'Delivered', 'subtotal' => 450, 'delivery_charge' => 60, 'grand_total' => 510,
            'delivered_at' => Carbon::now()->subDays(25), 'created_at' => Carbon::now()->subDays(26),
        ]);
        OrderItem::create(['order_id' => $o1->id, 'product_id' => $oil->id, 'name' => 'Hair Oil', 'qty' => 1, 'price' => 450]);

        // Already reordered -> MUST skip reorder_reminder
        $o2 = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'OB-R2', 'customer_name' => 'Bina',
            'customer_phone' => '01788000002', 'status' => 'Delivered', 'subtotal' => 450, 'delivery_charge' => 60, 'grand_total' => 510,
            'delivered_at' => Carbon::now()->subDays(25), 'created_at' => Carbon::now()->subDays(26),
        ]);
        OrderItem::create(['order_id' => $o2->id, 'product_id' => $oil->id, 'name' => 'Hair Oil', 'qty' => 1, 'price' => 450]);
        $o2New = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'OB-R2-NEW', 'customer_name' => 'Bina',
            'customer_phone' => '01788000002', 'status' => 'Pending', 'subtotal' => 450, 'delivery_charge' => 60, 'grand_total' => 510,
            'created_at' => Carbon::now()->subDays(5),
        ]);
        OrderItem::create(['order_id' => $o2New->id, 'product_id' => $oil->id, 'name' => 'Hair Oil', 'qty' => 1, 'price' => 450]);

        // Customer #3 has a recent Return -> MUST skip review_request
        Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'OB-R3', 'customer_name' => 'Rina',
            'customer_phone' => '01788000003', 'status' => 'Delivered', 'subtotal' => 400, 'delivery_charge' => 60, 'grand_total' => 460,
            'delivered_at' => Carbon::now()->subDays(4), 'created_at' => Carbon::now()->subDays(5),
        ]);
        Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'OB-R3-RET', 'customer_name' => 'Rina',
            'customer_phone' => '01788000003', 'status' => 'Returned', 'subtotal' => 400, 'delivery_charge' => 60, 'grand_total' => 460,
            'created_at' => Carbon::now()->subDays(3),
        ]);

        // Raise marketing cap so both flows can fire in test
        app(\App\Services\SmsService::class)->setSetting($this->biz->id, 'cap_day', 5);
        app(\App\Services\SmsService::class)->setSetting($this->biz->id, 'cap_week', 10);

        $stats = $auto->runDue();
        $this->assertSame(1, $stats['reorder_reminder']);
        $this->assertDatabaseHas('sms_logs', ['business_id' => $this->biz->id, 'source_key' => 'reorder_reminder', 'ref' => 'OB-R1']);
        $this->assertDatabaseMissing('sms_logs', ['business_id' => $this->biz->id, 'source_key' => 'reorder_reminder', 'ref' => 'OB-R2']);
        $this->assertDatabaseMissing('sms_logs', ['business_id' => $this->biz->id, 'source_key' => 'review_request', 'ref' => 'OB-R3']);
    }

    public function test_festival_drafts_are_draft_only_and_suggest_copy_never_invents_discounts(): void
    {
        $this->actingAs($this->seller)->post('/marketing/sms/festival-drafts')->assertSessionHas('success');
        $this->assertSame(5, SmsCampaign::where('business_id', $this->biz->id)->where('is_draft', true)->where('status', 'draft')->count());
        // Calling twice is idempotent
        $this->actingAs($this->seller)->post('/marketing/sms/festival-drafts')->assertSessionHas('success');
        $this->assertSame(5, SmsCampaign::where('business_id', $this->biz->id)->count());

        // Fake coupon code NOT in DB -> must NOT invent discount
        $res1 = $this->actingAs($this->seller)->postJson('/marketing/sms/suggest-copy', [
            'goal' => 'promo',
            'product_name' => 'কটন পাঞ্জাবি',
            'coupon_code' => 'FAKE99',
        ])->assertOk();
        $res1->assertJsonPath('verified_coupon', null);
        $this->assertCount(3, $res1->json('options'));
        $this->assertStringNotContainsString('FAKE99', json_encode($res1->json('options')));

        // Verified coupon in DB -> included accurately
        Coupon::create(['business_id' => $this->biz->id, 'code' => 'EID2026', 'type' => 'percent', 'value' => 10, 'active' => true]);
        $res2 = $this->actingAs($this->seller)->postJson('/marketing/sms/suggest-copy', [
            'goal' => 'promo',
            'product_name' => 'কটন পাঞ্জাবি',
            'coupon_code' => 'EID2026',
        ])->assertOk();
        $res2->assertJsonPath('verified_coupon', 'EID2026');
        $this->assertStringContainsString('EID2026', $res2->json('options.0.text'));
    }
}
