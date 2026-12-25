<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SmsAttribution;
use App\Models\SmsCampaign;
use App\Models\SmsControlMember;
use App\Models\SmsOutbox;
use App\Models\Storefront;
use App\Models\User;
use App\Services\Sms\SmsAttributionService;
use App\Services\Sms\SmsControlGroupService;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Module10MarketingStep2Test extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Attr Shop', 'public_id' => 'attr-shop', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $this->biz->id, 'subdomain' => 'attr-shop', 'status' => 'published']);
        $this->seller = User::factory()->create([
            'business_id' => $this->biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
    }

    public function test_coupon_beats_last_touch_even_from_another_phone_and_only_one_attribution_per_order(): void
    {
        $campCoupon = SmsCampaign::create([
            'business_id' => $this->biz->id,
            'name' => 'Eid Coupon Campaign',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Use EID20',
            'coupon' => 'EID20',
            'parts' => 1,
            'status' => 'sent',
            'created_at' => Carbon::now()->subDays(5),
        ]);
        $campRecent = SmsCampaign::create([
            'business_id' => $this->biz->id,
            'name' => 'Recent Push',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Buy now',
            'parts' => 1,
            'status' => 'sent',
            'created_at' => Carbon::now()->subDay(),
        ]);

        // Recent SMS went to 01711000099 (stored as 8801711000099)
        SmsOutbox::create([
            'business_id' => $this->biz->id,
            'campaign_id' => $campRecent->id,
            'source_type' => 'campaign',
            'source_label' => 'Recent Push',
            'phone' => '8801711000099',
            'final_text' => 'Buy now',
            'encoding' => 'gsm7',
            'units' => 7,
            'parts' => 1,
            'mode' => 'platform',
            'rate_paisa' => 50,
            'cost_paisa' => 50,
            'status' => 'sent',
            'sent_at' => Carbon::now()->subDay(),
        ]);

        // Order placed from ANOTHER phone using coupon EID20 -> coupon campaign wins!
        $order = Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'OB-ATTR-1',
            'customer_name' => 'Friend Buyer',
            'customer_phone' => '01899887766',
            'coupon_code' => 'eid20',
            'status' => 'Delivered',
            'subtotal' => 1000,
            'delivery_charge' => 60,
            'grand_total' => 1060,
            'created_at' => Carbon::now(),
        ]);

        $attr = app(SmsAttributionService::class)->recomputeOrder($order);
        $this->assertNotNull($attr);
        $this->assertSame('coupon', $attr->rule);
        $this->assertSame($campCoupon->id, $attr->campaign_id);
        $this->assertSame(1, SmsAttribution::where('order_id', $order->id)->count());

        // Without coupon, same buyer who got SMS in 880 format matches 01 format order (dual phone!)
        $order2 = Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'OB-ATTR-2',
            'customer_name' => 'SMS Recipient',
            'customer_phone' => '01711000099',
            'status' => 'Delivered',
            'subtotal' => 500,
            'delivery_charge' => 60,
            'grand_total' => 560,
            'created_at' => Carbon::now(),
        ]);
        $attr2 = app(SmsAttributionService::class)->recomputeOrder($order2);
        $this->assertNotNull($attr2);
        $this->assertSame('last_touch', $attr2->rule);
        $this->assertSame($campRecent->id, $attr2->campaign_id);
    }

    public function test_returned_pending_excluded_from_delivered_sales_and_missing_cost_hides_profit(): void
    {
        $camp = SmsCampaign::create([
            'business_id' => $this->biz->id,
            'name' => 'Honest Report Test',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Offer',
            'parts' => 1,
            'status' => 'sent',
            'created_at' => Carbon::now()->subDays(2),
        ]);
        SmsOutbox::create([
            'business_id' => $this->biz->id,
            'campaign_id' => $camp->id,
            'source_type' => 'campaign',
            'source_label' => 'Honest Report Test',
            'phone' => '8801722000001',
            'final_text' => 'Offer',
            'encoding' => 'gsm7',
            'units' => 5,
            'parts' => 1,
            'mode' => 'platform',
            'rate_paisa' => 100,
            'cost_paisa' => 100,
            'status' => 'sent',
            'sent_at' => Carbon::now()->subDays(2),
        ]);
        // Transactional thank-you SMS MUST NOT earn attribution
        SmsOutbox::create([
            'business_id' => $this->biz->id,
            'flow_key' => 'thankyou',
            'source_type' => 'automation',
            'source_label' => 'Thank you',
            'phone' => '8801722000002',
            'final_text' => 'Thanks',
            'encoding' => 'gsm7',
            'units' => 6,
            'parts' => 1,
            'mode' => 'own',
            'rate_paisa' => 0,
            'cost_paisa' => 0,
            'status' => 'sent',
            'sent_at' => Carbon::now()->subHour(),
        ]);

        $noCostProduct = Product::create(['business_id' => $this->biz->id, 'name' => 'No Cost Item', 'sku' => 'NC-1', 'price' => 1000, 'cost' => 0]);

        $delivered = Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'OB-DEL-1',
            'customer_name' => 'Delivered Buyer',
            'customer_phone' => '01722000001',
            'status' => 'Delivered',
            'subtotal' => 1000,
            'delivery_charge' => 60,
            'grand_total' => 1060,
            'created_at' => Carbon::now()->subDay(),
        ]);
        OrderItem::create(['order_id' => $delivered->id, 'product_id' => $noCostProduct->id, 'name' => 'No Cost Item', 'qty' => 1, 'price' => 1000]);

        // Returned & Pending orders must NOT inflate delivered sales
        Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'OB-RET-1',
            'customer_name' => 'Returned Buyer',
            'customer_phone' => '01722000001',
            'status' => 'Returned',
            'subtotal' => 9999,
            'delivery_charge' => 60,
            'grand_total' => 10059,
            'created_at' => Carbon::now()->subDay(),
        ]);
        Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'OB-PND-1',
            'customer_name' => 'Pending Buyer',
            'customer_phone' => '01722000001',
            'status' => 'Pending',
            'subtotal' => 5000,
            'delivery_charge' => 60,
            'grand_total' => 5060,
            'created_at' => Carbon::now()->subHours(12),
        ]);
        // Buyer who only got thank-you SMS -> zero attribution
        Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'OB-TX-1',
            'customer_name' => 'Tx Buyer',
            'customer_phone' => '01722000002',
            'status' => 'Delivered',
            'subtotal' => 400,
            'delivery_charge' => 60,
            'grand_total' => 460,
            'created_at' => Carbon::now(),
        ]);

        $rows = app(SmsAttributionService::class)->report($this->biz->id, Carbon::now()->subDays(10), Carbon::now()->endOfDay());
        $this->assertCount(1, $rows);
        $r = $rows[0];
        $this->assertSame(1, $r['orders']);
        $this->assertSame(1, $r['pending_orders']);
        $this->assertSame(1, $r['cancelled_returned_orders']);
        $this->assertSame(1060.0, $r['sales']);
        $this->assertSame(1.0, $r['sms_cost']);
        $this->assertSame(1059.0, $r['sales_minus_sms']);
        $this->assertFalse($r['has_complete_cost']);
        $this->assertNull($r['profit']);
    }

    public function test_window_change_recomputes_persisted_attributions(): void
    {
        $camp = SmsCampaign::create([
            'business_id' => $this->biz->id,
            'name' => 'Window Test',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Old offer',
            'parts' => 1,
            'status' => 'sent',
            'created_at' => Carbon::now()->subDays(10),
        ]);
        SmsOutbox::create([
            'business_id' => $this->biz->id,
            'campaign_id' => $camp->id,
            'source_type' => 'campaign',
            'source_label' => 'Window Test',
            'phone' => '8801733000001',
            'final_text' => 'Old offer',
            'encoding' => 'gsm7',
            'units' => 9,
            'parts' => 1,
            'mode' => 'own',
            'rate_paisa' => 0,
            'cost_paisa' => 0,
            'status' => 'sent',
            'sent_at' => Carbon::now()->subDays(10),
        ]);
        $order = Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'OB-WIN-1',
            'customer_name' => 'Late Buyer',
            'customer_phone' => '01733000001',
            'status' => 'Delivered',
            'subtotal' => 700,
            'delivery_charge' => 60,
            'grand_total' => 760,
            'created_at' => Carbon::now(),
        ]);

        // Default 7 days window -> NOT attributed (10 days gap)
        $this->assertNull(app(SmsAttributionService::class)->recomputeOrder($order));

        // Change window to 14 days via endpoint -> recomputes and attributes!
        $this->actingAs($this->seller)->post('/marketing/report/window', ['days' => 14])->assertSessionHas('success');
        $this->assertDatabaseHas('sms_attributions', ['order_id' => $order->id, 'campaign_id' => $camp->id, 'window_days' => 14]);
    }

    public function test_control_group_excludes_from_other_marketing_sms_and_flags_small_sample(): void
    {
        $camp = SmsCampaign::create([
            'business_id' => $this->biz->id,
            'name' => 'Control Split Test',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Test',
            'parts' => 1,
            'status' => 'queued',
            'started_at' => Carbon::now(),
        ]);

        $recipients = [];
        for ($i = 1; $i <= 20; $i++) {
            $recipients[] = ['phone' => sprintf('0174400%04d', $i), 'name' => "User {$i}", 'customer_id' => null];
        }

        $ctrlSvc = app(SmsControlGroupService::class);
        $split = $ctrlSvc->split($this->biz->id, $camp, $recipients, enabled: true, pct: 10, holdDays: 7);
        $this->assertCount(2, $split['control_phones']);
        $this->assertCount(18, $split['send_recipients']);

        $heldPhone = $split['control_phones'][0];
        $this->assertSame('control', app(SmsService::class)->marketingSkipReason($this->biz->id, $heldPhone));
        $this->assertDatabaseHas('sms_control_members', ['campaign_id' => $camp->id, 'phone' => $heldPhone]);

        $stats = $ctrlSvc->stats($camp->fresh(), 18, 2, 100000);
        $this->assertFalse($stats['reliable']);
        $this->assertSame('ফল ভরসাযোগ্য হওয়ার মতো যথেষ্ট customer নেই', $stats['note']);
    }
}
