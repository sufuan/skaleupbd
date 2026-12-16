<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallAccount;
use App\Models\CallAdminAuditLog;
use App\Models\CallMinutePack;
use App\Models\CallNumber;
use App\Models\CallPackage;
use App\Models\CallPackageLead;
use App\Models\CallPayment;
use App\Models\Setting;
use App\Models\User;
use App\Services\CallCenter\CallBalanceService;
use Database\Seeders\CallCenterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Call Center ADMIN: approvals, number stock, pricing, sellers, leads, audit, permissions. */
class CallCenterAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private Business $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CallCenterSeeder::class);
        Setting::updateOrCreate(['key' => 'callcenter.pay.bkash'], ['value' => '01410033782', 'type' => 'string', 'group' => 'callcenter']);
        $this->admin = User::create(['name' => 'Platform Admin', 'email' => 'admin-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'is_platform_admin' => true]);
        $this->shop = Business::create(['name' => 'Sitara Fashion', 'public_id' => 'cc-admin-'.uniqid(),
            'status' => 'approved', 'owner_name' => 'Tamim', 'phone' => '01710000001']);
        $this->seller = User::create(['name' => 'Tamim', 'email' => 'seller-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $this->shop->id,
            'is_owner' => true, 'staff_active' => true]);
    }

    private function payment(array $over = []): CallPayment
    {
        return CallPayment::create(array_merge([
            'business_id' => $this->shop->id, 'kind' => 'minutes', 'amount' => 500,
            'method' => 'bKash', 'from_number' => '01710000001',
            'trx_id' => 'TRX'.strtoupper(uniqid()), 'status' => 'pending',
            'meta' => ['minutes' => 500, 'title' => 'Starter pack (500 min)'],
        ], $over));
    }

    public function test_admin_pages_load_and_seller_is_denied(): void
    {
        foreach (['/admin/call-center', '/admin/call-center/approvals', '/admin/call-center/sellers',
            '/admin/call-center/number-stock', '/admin/call-center/packages-pricing',
            '/admin/call-center/usage-reports', '/admin/call-center/contact-leads',
            '/admin/call-center/activity-log'] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
            $this->actingAs($this->seller)->get($url)->assertStatus(302); // permission gate redirects non-admins away
        }
    }

    public function test_approve_minutes_with_bonus_is_idempotent_and_audited(): void
    {
        $p = $this->payment();
        $this->actingAs($this->admin)
            ->post("/admin/call-center/approvals/{$p->id}/approve", ['bonus_minutes' => 50])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(550, app(CallBalanceService::class)->minutes($this->shop->id));
        $this->assertTrue(CallAccount::where('business_id', $this->shop->id)->value('ever_had_minutes'));
        $this->assertDatabaseHas('call_admin_audit_logs', ['action' => 'approve_payment', 'admin_user_id' => $this->admin->id]);

        // Second approve: already handled, no double credit.
        $this->actingAs($this->admin)
            ->post("/admin/call-center/approvals/{$p->id}/approve", ['bonus_minutes' => 50])
            ->assertSessionHas('error');
        $this->assertSame(550, app(CallBalanceService::class)->minutes($this->shop->id));
    }

    public function test_approve_number_assigns_extension_and_reject_releases(): void
    {
        $number = CallNumber::where('status', 'available')->firstOrFail();
        $number->update(['status' => 'requested', 'business_id' => $this->shop->id, 'requested_at' => now()]);
        CallAccount::forBusiness($this->shop->id)->update(['number_mode' => 'own']);
        $p = $this->payment(['kind' => 'number', 'amount' => (float) $number->fee + 300,
            'meta' => ['number_id' => $number->id, 'number' => $number->number, 'title' => 'Own number '.$number->number]]);

        // Bad extension rejected by validation.
        $this->actingAs($this->admin)
            ->post("/admin/call-center/approvals/{$p->id}/approve", ['extension' => '12'])
            ->assertSessionHasErrors('extension');

        $this->actingAs($this->admin)
            ->post("/admin/call-center/approvals/{$p->id}/approve", ['extension' => '1003'])
            ->assertSessionHasNoErrors();
        $number->refresh();
        $this->assertSame('assigned', $number->status);
        $this->assertSame('1003', $number->sip_extension);
        $this->assertSame($number->id, CallAccount::where('business_id', $this->shop->id)->value('call_number_id'));

        // Release from seller accounts.
        $this->actingAs($this->admin)
            ->post("/admin/call-center/sellers/{$this->shop->id}/release-number")
            ->assertSessionHasNoErrors();
        $number->refresh();
        $this->assertSame('available', $number->status);
        $this->assertNull($number->business_id);
        $this->assertNull($number->sip_extension);
    }

    public function test_reject_requires_reason_and_releases_requested_number(): void
    {
        $number = CallNumber::where('status', 'available')->firstOrFail();
        $number->update(['status' => 'requested', 'business_id' => $this->shop->id]);
        $p = $this->payment(['kind' => 'number', 'meta' => ['number_id' => $number->id, 'title' => 'Own number']]);

        $this->actingAs($this->admin)
            ->post("/admin/call-center/approvals/{$p->id}/reject", ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)
            ->post("/admin/call-center/approvals/{$p->id}/reject", ['reason' => 'TrxID মেলেনি'])
            ->assertSessionHasNoErrors();
        $this->assertSame('available', $number->fresh()->status);
        $this->assertSame('TrxID মেলেনি', $p->fresh()->reject_reason);
    }

    public function test_number_stock_crud_encrypts_sip_password_and_delete_guard(): void
    {
        $this->actingAs($this->admin)->post('/admin/call-center/number-stock', [
            'number' => '09639224999', 'provider' => 'HostServerBD', 'host' => 'sip.example.com',
            'username' => 'u99', 'password' => 's3cret-pass', 'cost' => 400, 'sale' => 500,
        ])->assertSessionHasNoErrors();
        $n = CallNumber::where('number', '09639224999')->firstOrFail();
        $this->assertSame('s3cret-pass', $n->sip_password);
        $this->assertNotSame('s3cret-pass', $n->getRawOriginal('sip_password'));

        // Duplicate number refused.
        $this->actingAs($this->admin)->post('/admin/call-center/number-stock', [
            'number' => '09639224999', 'provider' => 'X', 'host' => 'h', 'username' => 'u',
            'password' => 'p', 'cost' => 1, 'sale' => 2,
        ])->assertSessionHasErrors('number');

        // Edit keeps password when blank.
        $this->actingAs($this->admin)->put("/admin/call-center/number-stock/{$n->id}", [
            'number' => '09639224999', 'provider' => 'HostServerBD', 'host' => 'sip2.example.com',
            'username' => 'u99', 'password' => '', 'cost' => 450, 'sale' => 600,
        ])->assertSessionHasNoErrors();
        $this->assertSame('s3cret-pass', $n->fresh()->sip_password);
        $this->assertSame(600.0, (float) $n->fresh()->fee);

        // Assigned number cannot be deleted; available can.
        $n->update(['status' => 'assigned', 'business_id' => $this->shop->id]);
        $this->actingAs($this->admin)->delete("/admin/call-center/number-stock/{$n->id}")
            ->assertSessionHas('error');
        $this->assertDatabaseHas('call_numbers', ['id' => $n->id]);
        $n->update(['status' => 'available', 'business_id' => null]);
        $this->actingAs($this->admin)->delete("/admin/call-center/number-stock/{$n->id}")
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('call_numbers', ['id' => $n->id]);
    }

    public function test_pricing_settings_package_and_pack_are_dynamic(): void
    {
        $this->actingAs($this->admin)->put('/admin/call-center/packages-pricing/settings', [
            'numFee' => 600, 'install' => 350, 'rate' => 1, 'vat' => 15, 'minRech' => 100,
            'bkash' => '01410033782', 'nagad' => '01910000000', 'shared' => '09639224864', 'late' => 30,
        ])->assertSessionHasNoErrors();
        $config = app(\App\Services\CallCenter\CallConfigService::class);
        $this->assertSame(600.0, $config->numberFee());
        $this->assertSame(350.0, $config->installFee());
        $this->assertSame('01910000000', $config->paymentNumbers()['Nagad']);

        // Invalid shared number refused.
        $this->actingAs($this->admin)->put('/admin/call-center/packages-pricing/settings', [
            'numFee' => 600, 'install' => 350, 'rate' => 1, 'vat' => 15, 'minRech' => 100,
            'bkash' => '', 'nagad' => '', 'shared' => '01710000001', 'late' => 30,
        ])->assertSessionHasErrors('shared');

        $pkg = CallPackage::where('key', 'small')->firstOrFail();
        $this->actingAs($this->admin)->put("/admin/call-center/packages-pricing/packages/{$pkg->id}", [
            'price' => 900, 'staffLimit' => 4, 'isActive' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(900.0, (float) $pkg->fresh()->price_monthly);
        // Seller setup sees the new price immediately.
        $this->assertSame(900.0, collect($config->packages())->firstWhere('id', $pkg->id)['price_monthly']);

        $pack = CallMinutePack::firstOrFail();
        $other = CallMinutePack::whereKeyNot($pack->id)->firstOrFail();
        $other->update(['is_featured' => true]);
        $this->actingAs($this->admin)->put("/admin/call-center/packages-pricing/packs/{$pack->id}", [
            'amount' => 400, 'isFeatured' => true, 'isActive' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $pack->fresh()->is_featured);
        $this->assertFalse((bool) $other->fresh()->is_featured);
    }

    public function test_seller_actions_adjust_fee_suspend_package_and_audit(): void
    {
        $pkg = CallPackage::where('key', 'small')->firstOrFail();
        CallAccount::forBusiness($this->shop->id)->update(['call_package_id' => $pkg->id, 'ever_had_minutes' => true]);

        $this->actingAs($this->admin)
            ->post("/admin/call-center/sellers/{$this->shop->id}/adjust-minutes", ['minutes' => 100, 'reason' => 'নগদ পেমেন্ট'])
            ->assertSessionHasNoErrors();
        $this->assertSame(100, app(CallBalanceService::class)->minutes($this->shop->id));

        // Negative beyond balance refused.
        $this->actingAs($this->admin)
            ->post("/admin/call-center/sellers/{$this->shop->id}/adjust-minutes", ['minutes' => -200, 'reason' => 'x'])
            ->assertSessionHasErrors('minutes');

        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$this->shop->id}/fee-due")->assertSessionHasNoErrors();
        $this->assertTrue((bool) CallAccount::where('business_id', $this->shop->id)->value('fee_overdue'));
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$this->shop->id}/fee-paid")->assertSessionHasNoErrors();
        $this->assertFalse((bool) CallAccount::where('business_id', $this->shop->id)->value('fee_overdue'));

        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$this->shop->id}/suspend")->assertSessionHasNoErrors();
        $block = app(\App\Services\CallCenter\CallBlockReason::class)->forBusiness($this->shop->id);
        $this->assertNotNull($block);
        $this->actingAs($this->admin)->post("/admin/call-center/sellers/{$this->shop->id}/activate")->assertSessionHasNoErrors();
        $this->assertNull(CallAccount::where('business_id', $this->shop->id)->value('suspended_at'));

        $medium = CallPackage::where('key', 'medium')->firstOrFail();
        $this->actingAs($this->admin)
            ->post("/admin/call-center/sellers/{$this->shop->id}/change-package", ['package_id' => $medium->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($medium->id, CallAccount::where('business_id', $this->shop->id)->value('call_package_id'));

        $this->assertGreaterThanOrEqual(6, CallAdminAuditLog::count());
    }

    public function test_leads_status_note_and_counts(): void
    {
        $lead = CallPackageLead::create(['business_id' => $this->shop->id, 'phone' => '01710000009', 'status' => 'new']);
        $this->actingAs($this->admin)
            ->post("/admin/call-center/contact-leads/{$lead->id}/status", ['status' => 'contacted'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)
            ->put("/admin/call-center/contact-leads/{$lead->id}/note", ['note' => 'কাল ফোন দিতে হবে'])
            ->assertSessionHasNoErrors();
        $this->assertSame('contacted', $lead->fresh()->status);
        $this->assertSame('কাল ফোন দিতে হবে', $lead->fresh()->note);
        $this->assertDatabaseHas('call_admin_audit_logs', ['action' => 'lead_status']);
    }
}
