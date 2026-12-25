<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Customer;
use App\Models\Order;
use App\Models\SmsCampaign;
use App\Models\SmsOutbox;
use App\Models\Storefront;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Module10MarketingStep3Test extends TestCase
{
    use RefreshDatabase;

    private Business $bizA;
    private Business $bizB;
    private User $sellerA;
    private User $sellerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bizA = Business::create(['name' => 'Detail A', 'public_id' => 'detail-a', 'status' => 'approved']);
        $this->bizB = Business::create(['name' => 'Detail B', 'public_id' => 'detail-b', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->bizA->id, 'balance' => 500, 'first_purchase_at' => now()]);
        BusinessWallet::create(['business_id' => $this->bizB->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $this->bizA->id, 'subdomain' => 'detail-a', 'status' => 'published']);
        Storefront::create(['business_id' => $this->bizB->id, 'subdomain' => 'detail-b', 'status' => 'published']);
        $this->sellerA = User::factory()->create(['business_id' => $this->bizA->id, 'is_owner' => true, 'role' => 'admin', 'email_verified_at' => now()]);
        $this->sellerB = User::factory()->create(['business_id' => $this->bizB->id, 'is_owner' => true, 'role' => 'admin', 'email_verified_at' => now()]);
    }

    public function test_breakdown_buckets_sum_strictly_to_sent_and_isolates_shops(): void
    {
        $camp = SmsCampaign::create([
            'business_id' => $this->bizA->id,
            'name' => 'Reconcile Test',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Eid sale',
            'coupon' => 'EIDSALE',
            'parts' => 1,
            'status' => 'sent',
            'started_at' => Carbon::now()->subDays(2),
            'created_at' => Carbon::now()->subDays(2),
        ]);

        // 4 sent + 1 failed + 1 skipped
        $sentPhones = ['8801755000001', '8801755000002', '8801755000003', '8801755000004'];
        foreach ($sentPhones as $p) {
            Customer::create(['business_id' => $this->bizA->id, 'name' => 'C '.$p, 'phone' => $p]);
            SmsOutbox::create([
                'business_id' => $this->bizA->id,
                'campaign_id' => $camp->id,
                'source_type' => 'campaign',
                'source_label' => 'Reconcile Test',
                'phone' => $p,
                'final_text' => 'Eid sale',
                'encoding' => 'gsm7',
                'units' => 8,
                'parts' => 1,
                'mode' => 'own',
                'status' => 'sent',
                'sent_at' => Carbon::now()->subDays(2),
            ]);
        }
        SmsOutbox::create([
            'business_id' => $this->bizA->id,
            'campaign_id' => $camp->id,
            'source_type' => 'campaign',
            'phone' => '8801755000005',
            'final_text' => 'Eid sale',
            'encoding' => 'gsm7',
            'units' => 8,
            'parts' => 1,
            'mode' => 'own',
            'status' => 'failed',
            'error_code' => 'Invalid',
        ]);
        SmsOutbox::create([
            'business_id' => $this->bizA->id,
            'campaign_id' => $camp->id,
            'source_type' => 'campaign',
            'phone' => '8801755000006',
            'final_text' => 'Eid sale',
            'encoding' => 'gsm7',
            'units' => 8,
            'parts' => 1,
            'mode' => 'own',
            'status' => 'skipped',
            'skip_reason' => 'opt_out',
        ]);

        // #1 Delivered -> bought
        Order::create([
            'business_id' => $this->bizA->id, 'invoice_no' => 'OB-S3-1', 'customer_name' => 'B1',
            'customer_phone' => '01755000001', 'status' => 'Delivered', 'subtotal' => 500, 'delivery_charge' => 60, 'grand_total' => 560,
            'created_at' => Carbon::now()->subDay(),
        ]);
        // #2 Pending -> pending
        Order::create([
            'business_id' => $this->bizA->id, 'invoice_no' => 'OB-S3-2', 'customer_name' => 'B2',
            'customer_phone' => '01755000002', 'status' => 'Pending', 'subtotal' => 300, 'delivery_charge' => 60, 'grand_total' => 360,
            'created_at' => Carbon::now()->subDay(),
        ]);
        // #3 Returned -> cancel_return
        Order::create([
            'business_id' => $this->bizA->id, 'invoice_no' => 'OB-S3-3', 'customer_name' => 'B3',
            'customer_phone' => '01755000003', 'status' => 'Returned', 'subtotal' => 400, 'delivery_charge' => 60, 'grand_total' => 460,
            'created_at' => Carbon::now()->subDay(),
        ]);
        // Outside phone used coupon EIDSALE
        Order::create([
            'business_id' => $this->bizA->id, 'invoice_no' => 'OB-S3-OUT', 'customer_name' => 'Outside',
            'customer_phone' => '01999111222', 'coupon_code' => 'EIDSALE', 'status' => 'Delivered', 'subtotal' => 800, 'delivery_charge' => 60, 'grand_total' => 860,
            'created_at' => Carbon::now()->subDay(),
        ]);
        // #4 bought nothing -> not_bought

        // Shop B blocked
        $this->actingAs($this->sellerB)->get("/marketing/campaigns/{$camp->id}")->assertForbidden();

        // Shop A sees exact sum = sent (1 + 0 + 1 + 1 + 1 = 4)
        $resp = $this->actingAs($this->sellerA)->get("/marketing/campaigns/{$camp->id}")->assertOk();
        $props = $resp->viewData('page')['props'];
        $s = $props['summary'];
        $this->assertSame(4, $s['sent']);
        $this->assertSame(1, $s['bought']);
        $this->assertSame(0, $s['bought_other']);
        $this->assertSame(1, $s['pending']);
        $this->assertSame(1, $s['cancel_return']);
        $this->assertSame(1, $s['not_bought']);
        $this->assertTrue($s['sum_matches_sent']);
        $this->assertSame(1, $s['failed']);
        $this->assertSame(1, $s['skipped']);
        $this->assertCount(1, $props['coupon_outside']);

        // Save reason for #4
        $this->actingAs($this->sellerA)->post("/marketing/campaigns/{$camp->id}/reasons", [
            'phone' => '01755000004',
            'reason_code' => 'price_high',
            'note' => 'Asked for discount',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('sms_purchase_reasons', [
            'campaign_id' => $camp->id,
            'phone' => '8801755000004',
            'reason_code' => 'price_high',
        ]);

        // Follow-up queues ONLY #4 (non-buyer)
        $this->actingAs($this->sellerA)->post("/marketing/campaigns/{$camp->id}/follow-up", [
            'message' => 'Special reminder for {name}',
        ])->assertSessionHas('success');
        $follow = SmsCampaign::where('audience_key', 'followup_'.$camp->id)->first();
        $this->assertNotNull($follow);
        $this->assertSame(1, SmsOutbox::where('campaign_id', $follow->id)->count());
        $this->assertDatabaseHas('sms_outbox', ['campaign_id' => $follow->id, 'phone' => '8801755000004']);
    }
}
