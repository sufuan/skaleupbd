<?php

namespace Tests\Feature;

use App\Models\BusinessWallet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StorefrontWizardNoOtpTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            'id' => 1, 'name' => 'No OTP Shop', 'public_id' => 'biz_no_otp',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        BusinessWallet::create([
            'business_id' => 1, 'balance' => 100, 'first_purchase_at' => now(),
        ]);
        $this->seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    public function test_wizard_publishes_without_phone_otp(): void
    {
        $this->actingAs($this->seller)
            ->post('/storefront/wizard/publish', [
                'template' => 'store', 'name' => 'No OTP Shop', 'color' => '#411550',
                'slug' => 'no-otp-shop', 'agree' => true,
            ])
            ->assertRedirect('/storefront/published');

        $this->assertDatabaseHas('storefronts', [
            'business_id' => 1, 'subdomain' => 'no-otp-shop',
            'status' => 'published', 'phone_verified_at' => null,
        ]);
    }

    public function test_storefront_otp_endpoints_are_gone(): void
    {
        $this->actingAs($this->seller)->post('/storefront/otp/send', ['phone' => '01700000000'])->assertNotFound();
        $this->actingAs($this->seller)->post('/storefront/otp/verify', ['code' => '123456'])->assertNotFound();
    }

    public function test_wizard_steps_are_bounded(): void
    {
        $this->actingAs($this->seller)
            ->postJson('/storefront/onboarding', ['step' => 3, 'payload' => ['name' => 'No OTP Shop']])
            ->assertOk()->assertJson(['ok' => true, 'step' => 3]);
        $this->actingAs($this->seller)
            ->postJson('/storefront/onboarding', ['step' => 8, 'payload' => []])
            ->assertUnprocessable();
    }

    public function test_overview_publish_needs_no_phone_otp(): void
    {
        DB::table('storefronts')->insert([
            'business_id' => 1, 'subdomain' => 'overview-shop', 'status' => 'draft',
            'blocks' => json_encode([['type' => 'hero']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // A real published home page: since 2026-12-20 the store
        // publish refuses a shop no page of which was ever published
        // (the seeded legacy blocks used to defeat that gate and the
        // "now live" shop rendered unavailable). Still no phone OTP.
        $svc = app(\App\Services\StorefrontService::class);
        $svc->publishChanges($svc->ensureFor(1)->rootPage());

        $this->actingAs($this->seller)->post('/storefront/publish')
            ->assertSessionHas('success');
        $this->assertDatabaseHas('storefronts', [
            'business_id' => 1, 'status' => 'published', 'phone_verified_at' => null,
        ]);
    }
}
