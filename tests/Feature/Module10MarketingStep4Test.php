<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Conversation;
use App\Models\ConversationStage;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\SmsCampaign;
use App\Models\SmsDoNotSend;
use App\Models\SmsOutbox;
use App\Models\Storefront;
use App\Models\User;
use App\Support\CsvSafe;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Module10MarketingStep4Test extends TestCase
{
    use RefreshDatabase;

    private Business $bizA;
    private Business $bizB;
    private User $sellerA;
    private User $sellerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bizA = Business::create(['name' => 'Studio A', 'public_id' => 'studio-a', 'status' => 'approved']);
        $this->bizB = Business::create(['name' => 'Studio B', 'public_id' => 'studio-b', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->bizA->id, 'balance' => 500, 'first_purchase_at' => now()]);
        BusinessWallet::create(['business_id' => $this->bizB->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $this->bizA->id, 'subdomain' => 'studio-a', 'status' => 'published']);
        Storefront::create(['business_id' => $this->bizB->id, 'subdomain' => 'studio-b', 'status' => 'published']);
        $this->sellerA = User::factory()->create(['business_id' => $this->bizA->id, 'is_owner' => true, 'role' => 'admin', 'email_verified_at' => now()]);
        $this->sellerB = User::factory()->create(['business_id' => $this->bizB->id, 'is_owner' => true, 'role' => 'admin', 'email_verified_at' => now()]);
    }

    public function test_csv_safe_neutralizes_formula_injection(): void
    {
        $this->assertSame("'=cmd|'/C calc'!A0", CsvSafe::cell("=cmd|'/C calc'!A0"));
        $this->assertSame("'+SUM(A1:A2)", CsvSafe::cell('+SUM(A1:A2)'));
        $this->assertSame("'-100", CsvSafe::cell('-100'));
        $this->assertSame("'@evil", CsvSafe::cell('@evil'));
        $this->assertSame('Normal Text', CsvSafe::cell('Normal Text'));
        $this->assertSame('42', CsvSafe::cell(42));
    }

    public function test_studio_pages_coupons_crud_optout_crud_and_isolation(): void
    {
        Customer::create(['business_id' => $this->bizA->id, 'name' => 'VIP Buyer', 'phone' => '01766000001', 'district' => 'Barishal']);

        // Redundant overview/customers pages removed -> clean redirects
        $this->actingAs($this->sellerA)->get('/marketing/overview')->assertRedirect('/marketing/sms');
        $this->actingAs($this->sellerA)->get('/marketing/customers')->assertRedirect('/customers');
        $this->actingAs($this->sellerA)->get('/marketing/sms?audience=dormant_60d')->assertOk();
        $this->actingAs($this->sellerA)->get('/marketing/coupons')->assertOk();
        $this->actingAs($this->sellerA)->get('/marketing/growth')->assertOk();

        // Winback ("ঘুমন্ত কাস্টমারদের অফার") NEVER auto-sends even if enabled in saved settings
        $auto = app(\App\Services\AutomationService::class);
        $cfg = $auto->config($this->bizA->id);
        $cfg['winback']['enabled'] = true;
        $auto->saveConfig($this->bizA->id, $cfg);
        \App\Models\Order::create([
            'business_id' => $this->bizA->id, 'invoice_no' => 'OB-DORM-1', 'customer_name' => 'Dormant Buyer',
            'customer_phone' => '01766000001', 'status' => 'Delivered', 'subtotal' => 500, 'delivery_charge' => 60, 'grand_total' => 560,
            'created_at' => Carbon::now()->subDays(90),
        ]);
        $stats = $auto->runDue();
        $this->assertSame(0, $stats['winback']);
        $this->assertDatabaseMissing('sms_logs', ['business_id' => $this->bizA->id, 'source_key' => 'winback']);

        // Real Coupons CRUD
        $this->actingAs($this->sellerA)->post('/marketing/coupons', [
            'code' => 'eid15',
            'type' => 'percent',
            'value' => 15,
            'min_order' => 500,
        ])->assertSessionHas('success');
        $coupon = Coupon::where('business_id', $this->bizA->id)->where('code', 'EID15')->first();
        $this->assertNotNull($coupon);

        // Shop B cannot mutate Shop A's coupon
        $this->actingAs($this->sellerB)->patch("/marketing/coupons/{$coupon->id}", ['active' => false])->assertForbidden();
        $this->actingAs($this->sellerB)->delete("/marketing/coupons/{$coupon->id}")->assertForbidden();

        // Toggle & delete by Shop A
        $this->actingAs($this->sellerA)->patch("/marketing/coupons/{$coupon->id}", ['active' => false])->assertSessionHas('success');
        $this->assertFalse($coupon->fresh()->active);
        $this->actingAs($this->sellerA)->delete("/marketing/coupons/{$coupon->id}")->assertSessionHas('success');
        $this->assertNull($coupon->fresh());

        // Opt-out CRUD stored in canonical 880 format + dual-format dedupe
        $this->actingAs($this->sellerA)->post('/marketing/opt-out', [
            'phone' => '01766000009',
            'reason' => 'Customer asked to stop',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('sms_do_not_send', [
            'business_id' => $this->bizA->id,
            'phone' => '8801766000009',
        ]);
        // Adding again in 880 format does not duplicate
        $this->actingAs($this->sellerA)->post('/marketing/opt-out', ['phone' => '8801766000009'])->assertSessionHas('success');
        $this->assertSame(1, SmsDoNotSend::where('business_id', $this->bizA->id)->count());

        $oo = SmsDoNotSend::where('business_id', $this->bizA->id)->first();
        $this->actingAs($this->sellerB)->delete("/marketing/opt-out/{$oo->id}")->assertForbidden();
        $this->actingAs($this->sellerA)->delete("/marketing/opt-out/{$oo->id}")->assertSessionHas('success');
    }

    public function test_report_export_is_formula_safe_and_growth_audit_persists(): void
    {
        $camp = SmsCampaign::create([
            'business_id' => $this->bizA->id,
            'name' => '=HYPERLINK("http://evil")',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Test',
            'parts' => 1,
            'status' => 'sent',
            'created_at' => Carbon::now(),
        ]);
        SmsOutbox::create([
            'business_id' => $this->bizA->id,
            'campaign_id' => $camp->id,
            'source_type' => 'campaign',
            'source_label' => '=HYPERLINK("http://evil")',
            'phone' => '8801777000001',
            'final_text' => 'Test',
            'encoding' => 'gsm7',
            'units' => 4,
            'parts' => 1,
            'mode' => 'own',
            'status' => 'sent',
            'sent_at' => Carbon::now(),
        ]);

        $res = $this->actingAs($this->sellerA)->get('/marketing/report/export?preset=month');
        $res->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);

        // Growth Phase 2 audit endpoint
        $conv = Conversation::create([
            'business_id' => $this->bizA->id,
            'channel' => 'messenger',
            'external_id' => 'ext-audit-1',
            'customer_name' => 'Audit Buyer',
            'first_inbound_at' => Carbon::now()->subHour(),
        ]);
        ConversationStage::create([
            'business_id' => $this->bizA->id,
            'conversation_id' => $conv->id,
            'stage_current' => 1,
            'stage_reached' => 1,
        ]);

        $auditRes = $this->actingAs($this->sellerA)->postJson('/marketing/growth/audits', [
            'conversation_id' => $conv->id,
            'expected_stage' => 1,
        ]);
        $auditRes->assertOk()->assertJsonPath('audit.total', 1)->assertJsonPath('audit.correct', 1)->assertJsonPath('audit.passed', false);
    }
}
