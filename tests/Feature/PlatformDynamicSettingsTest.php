<?php

namespace Tests\Feature;

use App\Models\CallMinutePack;
use App\Models\CallPackage;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\PlatformDynamicSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Platform-dynamic Settings (2026-12-19): the six admin sections save
 * and read back through the real routes and props, sellers and guests
 * are refused, the SMS key is encrypted/masked/blank-kept, maintenance
 * and registration switches are really enforced (with the sign-in road,
 * /up and machine endpoints always open), the public landing prop
 * carries no admin section, and a missing table serves defaults.
 */
class PlatformDynamicSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URLS = [
        '/admin/settings/branding',
        '/admin/settings/landing',
        '/admin/settings/sms-otp',
        '/admin/settings/courier-platform',
        '/admin/settings/call-center-pricing',
        '/admin/settings/ai-limits',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Pass the store-setup gate + fund the shop (SettingsCompletion
        // precedent) so the seller really reaches /settings.
        \App\Models\IntegrationConnection::create([
            'business_id' => 1, 'platform' => 'woo', 'site_url' => 'https://shop1.example',
            'status' => 'pending', 'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc' => 'whsec_test1234', 'webhook_secret_last4' => '1234',
            'public_token' => 'tok_'.str_repeat('1', 44), 'failure_count' => 0,
        ]);
        $pack = \App\Models\PointPack::create([
            'name' => 'Fund Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => [],
        ]);
        app(\App\Services\TokenService::class)->purchase(1, $pack->id, 500, 'test', null, null);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_platform_admin' => true, 'business_id' => null]);
    }

    private function seller(int $biz = 1): User
    {
        return User::factory()->create(['business_id' => $biz, 'is_owner' => true]);
    }

    public function test_defaults_are_the_current_site_and_change_nothing(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/settings')->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('platformDynamic.branding.site_name', 'Scalenow Bd')
                ->where('platformDynamic.branding.registration_open', true)
                ->where('platformDynamic.branding.maintenance_mode', false)
                ->where('platformDynamic.branding.announcement_enabled', false)
                ->where('platformDynamic.landing.hero_title', 'Order, call, courier আর হিসাব, পুরো ব্যবসা এক dashboard-এ')
                ->where('platformDynamic.landing.hero_cta', 'দোকান খুলুন')
                ->where('platformDynamic.landing.footer_copyright', '© 2026 Scalenow Bd')
                ->where('platformDynamic.landing.contact.phone', '+8801410033782')
                ->where('platformDynamic.landing.features', [])
                ->where('platformDynamic.landing.faqs', [])
                ->where('platformDynamic.landing.sync_pricing_from_packages', true)
                ->where('platformDynamic.sms_otp.otp_length', 6)
                ->where('platformDynamic.sms_otp.api_key', '')
                ->where('platformDynamic.sms_otp.api_key_set', false)
                ->where('platformDynamic.courier_platform.sandbox_mode', false)
                ->where('platformDynamic.call_center_pricing.packages', [])
                ->where('platformDynamic.ai_limits.allow_custom_seller_prompts', true)
                ->etc());
        $this->assertSame(0, PlatformSetting::count());
    }

    public function test_all_six_sections_save_read_back_and_merge_partials(): void
    {
        $admin = $this->admin();
        $callPackages = CallPackage::count();
        $callPacks = CallMinutePack::count();

        $this->actingAs($admin)->post('/admin/settings/branding', [
            'site_name' => 'Scalenow Bd', 'tagline' => 'New tagline',
            'logo_url' => '/storage/logo.png', 'favicon_url' => 'https://example.com/f.ico',
            'announcement_enabled' => true, 'announcement_text' => 'Eid offer',
            'announcement_link' => '/pricing', 'registration_open' => true,
            'maintenance_mode' => false, 'maintenance_message' => 'Back soon',
            'hacker_field' => 'dropped',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->actingAs($admin)->post('/admin/settings/landing', [
            'hero_badge' => 'Badge', 'hero_title' => 'Title', 'hero_subtitle' => 'Sub',
            'hero_cta' => 'Start', 'hero_secondary_cta' => 'Prices',
            'features' => [['title' => 'Orders', 'text' => 'All orders', 'icon' => 'box'], ['title' => 'Calls', 'text' => 'Browser calls']],
            'how_it_works' => [['step' => 1, 'title' => 'Register']],
            'faqs' => [['question' => 'Card?', 'answer' => 'No card.']],
            'footer_about' => 'About us', 'footer_copyright' => '© 2026 Scalenow Bd',
            'contact' => ['phone' => '01700000000', 'whatsapp' => '01700000000', 'email' => 'hi@example.com', 'address' => 'Narsingdi'],
            'sync_pricing_from_packages' => false,
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post('/admin/settings/sms-otp', [
            'provider' => 'amarsms', 'sender_id' => 'Scalenow', 'mode' => 'live',
            'otp_length' => 6, 'otp_expiry_minutes' => 10, 'max_otp_per_hour' => 5,
            'admin_alert_phone' => '01700000000',
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post('/admin/settings/courier-platform', [
            'enabled_couriers' => ['STEADFAST', 'PATHAO', 'STEADFAST'],
            'sandbox_mode' => true, 'webhook_base_url' => 'https://scalenowbd.com',
            'auto_sync_interval_minutes' => 15,
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post('/admin/settings/call-center-pricing', [
            'rate_per_minute_bdt' => '2.50', 'minimum_recharge_bdt' => 200,
            'free_trial_minutes' => 30, 'included_agent_seats' => 3,
            'packages' => [['name' => 'Starter', 'price_bdt' => 999, 'minutes' => 500]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post('/admin/settings/ai-limits', [
            'default_daily_shop_cap' => 500, 'max_shops_free_tier' => 100,
            'allow_custom_seller_prompts' => false,
        ])->assertSessionHasNoErrors();

        // Partial saves merge: one contact key and one branding switch
        // change, everything else in the section stays. A shorter list
        // replaces whole (the removed feature is really gone).
        $this->actingAs($admin)->post('/admin/settings/landing', [
            'contact' => ['email' => 'new@example.com'],
            'features' => [['title' => 'Orders', 'text' => 'All orders', 'icon' => 'box']],
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('/admin/settings/branding', ['announcement_enabled' => false])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->get('/settings')->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('platformDynamic.branding.tagline', 'New tagline')
                ->where('platformDynamic.branding.announcement_enabled', false)
                ->where('platformDynamic.branding.announcement_text', 'Eid offer')
                ->missing('platformDynamic.branding.hacker_field')
                ->where('platformDynamic.landing.hero_title', 'Title')
                ->has('platformDynamic.landing.features', 1)
                ->where('platformDynamic.landing.faqs.0.answer', 'No card.')
                ->where('platformDynamic.landing.contact.email', 'new@example.com')
                ->where('platformDynamic.landing.contact.phone', '01700000000')
                ->where('platformDynamic.landing.sync_pricing_from_packages', false)
                ->where('platformDynamic.sms_otp.provider', 'amarsms')
                ->where('platformDynamic.courier_platform.enabled_couriers', ['STEADFAST', 'PATHAO'])
                ->where('platformDynamic.courier_platform.auto_sync_interval_minutes', 15)
                ->where('platformDynamic.call_center_pricing.rate_per_minute_bdt', 2.5)
                ->where('platformDynamic.call_center_pricing.packages.0.name', 'Starter')
                ->where('platformDynamic.ai_limits.default_daily_shop_cap', 500)
                ->where('platformDynamic.ai_limits.allow_custom_seller_prompts', false)
                ->etc());

        $this->assertSame(6, PlatformSetting::count());
        $this->assertSame($admin->id, PlatformSetting::where('key', 'branding')->value('updated_by'));
        // The real call-center tables are untouched by the pricing form.
        $this->assertSame($callPackages, CallPackage::count());
        $this->assertSame($callPacks, CallMinutePack::count());

        // JSON callers get the saved section back.
        $this->actingAs($admin)->postJson('/admin/settings/ai-limits', ['default_daily_shop_cap' => 700])
            ->assertOk()->assertJsonPath('settings.default_daily_shop_cap', 700)
            ->assertJsonPath('settings.max_shops_free_tier', 100);
    }

    public function test_sellers_pending_sellers_and_guests_are_refused_and_see_no_prop(): void
    {
        foreach (self::URLS as $url) {
            $this->post($url, ['site_name' => 'Hacked'])->assertRedirect();
        }

        $seller = $this->seller();
        foreach (self::URLS as $url) {
            $this->actingAs($seller)->post($url, ['site_name' => 'Hacked', 'default_daily_shop_cap' => 1])
                ->assertForbidden();
        }
        // A pending shop's owner (the PermissionGate steps aside for
        // him) still never lands a save.
        $this->actingAs($this->seller(2))->postJson('/admin/settings/branding', ['site_name' => 'Hacked'])
            ->assertForbidden();
        // A business-less non-admin too.
        $this->actingAs(User::factory()->create())->post('/admin/settings/branding', ['site_name' => 'Hacked'])
            ->assertForbidden();

        $this->assertSame(0, PlatformSetting::count());
        $this->actingAs($seller)->get('/settings')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('platformDynamic', null)->etc());
    }

    public function test_admin_inside_view_as_seller_keeps_full_power(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->withSession([
            \App\Support\ShopContext::SESSION_BUSINESS => 1,
            \App\Support\ShopContext::SESSION_STARTED => now()->timestamp,
            \App\Support\ShopContext::SESSION_ADMIN => $admin->id,
        ])->post('/admin/settings/ai-limits', ['default_daily_shop_cap' => 42])
            ->assertSessionHasNoErrors();

        $this->assertSame(42, app(PlatformDynamicSettings::class)->section('ai_limits')['default_daily_shop_cap']);
    }

    public function test_sms_api_key_is_encrypted_masked_and_blank_save_keeps_it(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/settings/sms-otp', [
            'provider' => 'amarsms', 'api_key' => 'super-secret-key-9876',
        ])->assertSessionHasNoErrors();

        $raw = (string) DB::table('platform_settings')->where('key', 'sms_otp')->value('value');
        $this->assertStringNotContainsString('super-secret-key-9876', $raw);
        $stored = PlatformSetting::where('key', 'sms_otp')->firstOrFail()->value;
        $this->assertSame('super-secret-key-9876', Crypt::decryptString($stored['api_key_enc']));

        $this->actingAs($admin)->get('/settings')->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('platformDynamic.sms_otp.api_key', '')
                ->where('platformDynamic.sms_otp.api_key_set', true)
                ->where('platformDynamic.sms_otp.api_key_last4', '9876')
                ->where('platformDynamic.sms_otp.api_key_masked', '••••9876')
                ->missing('platformDynamic.sms_otp.api_key_enc')
                ->etc())
            ->assertDontSee('super-secret-key-9876', false);

        // Saving the form again with the key blank keeps the stored key.
        $this->actingAs($admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit', 'api_key' => '',
        ])->assertSessionHasNoErrors();
        $stored = PlatformSetting::where('key', 'sms_otp')->firstOrFail()->value;
        $this->assertSame('super-secret-key-9876', Crypt::decryptString($stored['api_key_enc']));
        $this->assertSame('nishchit', $stored['provider']);
    }

    public function test_validation_rejects_unsafe_links_and_out_of_range_numbers(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/settings/branding', ['announcement_link' => 'javascript:alert(1)'])
            ->assertSessionHasErrors('announcement_link');
        $this->actingAs($admin)->post('/admin/settings/sms-otp', ['otp_length' => 99])
            ->assertSessionHasErrors('otp_length');
        $this->actingAs($admin)->post('/admin/settings/call-center-pricing', ['rate_per_minute_bdt' => -5])
            ->assertSessionHasErrors('rate_per_minute_bdt');
        $this->actingAs($admin)->post('/admin/settings/landing', ['faqs' => 'not-a-list'])
            ->assertSessionHasErrors('faqs');
        $this->assertSame(0, PlatformSetting::count());
    }

    public function test_maintenance_blocks_guests_and_sellers_but_never_admin_login_up_or_machines(): void
    {
        app(PlatformDynamicSettings::class)->save('branding', [
            'maintenance_mode' => true, 'maintenance_message' => 'কাজ চলছে, এক ঘণ্টা পরে আসুন।',
        ]);

        $this->get('/')->assertStatus(503)->assertSee('কাজ চলছে, এক ঘণ্টা পরে আসুন।', false);
        $this->get('/pricing')->assertStatus(503);
        $this->get('/register')->assertStatus(503);
        // The sign-in road, health and machine endpoints stay open: an
        // admin can get in, and no order/call webhook is ever lost
        // (401/403 here are those endpoints' own credential checks).
        $this->get('/admin/login')->assertOk();
        $this->get('/forgot-password')->assertOk();
        $this->get('/up')->assertOk();
        $this->postJson('/api/pbx/events', [])->assertStatus(401);
        $this->get('/api/webhooks/meta')->assertStatus(403);

        $this->actingAs($this->seller())->get('/dashboard')->assertStatus(503);

        // The platform admin passes everywhere and can turn it off.
        $admin = $this->admin();
        $this->actingAs($admin)->get('/settings')->assertOk();
        $this->actingAs($admin)->post('/admin/settings/branding', ['maintenance_mode' => false])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->seller())->get('/dashboard')->assertOk();
    }

    public function test_registration_closed_blocks_register_only(): void
    {
        app(PlatformDynamicSettings::class)->save('branding', ['registration_open' => false]);
        $users = User::count();

        $this->get('/register')->assertStatus(403)->assertSee('নতুন দোকান খোলা আপাতত বন্ধ আছে', false);
        $this->post('/register', [
            'name' => 'New Seller', 'email' => 'new@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertStatus(403);
        $this->assertSame($users, User::count());

        // The rest of the site is untouched, and an admin is never
        // refused by the switch (the guest middleware sends a signed-in
        // admin to the dashboard instead of the register form).
        $this->get('/')->assertOk();
        $this->get('/admin/login')->assertOk();
        $this->actingAs($this->admin())->get('/register')->assertRedirect();

        app(PlatformDynamicSettings::class)->save('branding', ['registration_open' => true]);
        $this->post('/logout');
        $this->get('/register')->assertOk();
    }

    public function test_landing_prop_is_public_safe_and_reflects_saves(): void
    {
        $settings = app(PlatformDynamicSettings::class);
        $settings->save('branding', ['announcement_enabled' => true, 'announcement_text' => 'Eid offer']);
        $settings->save('landing', ['hero_title' => 'Saved title']);
        $settings->save('sms_otp', array_merge(
            ['provider' => 'amarsms'], PlatformDynamicSettings::encryptApiKey('super-secret-key-9876'),
        ));
        $settings->save('ai_limits', ['default_daily_shop_cap' => 500]);

        $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->component('Landing')
                ->where('platformDynamic.branding.announcement_text', 'Eid offer')
                ->where('platformDynamic.landing.hero_title', 'Saved title')
                ->missing('platformDynamic.sms_otp')
                ->missing('platformDynamic.courier_platform')
                ->missing('platformDynamic.call_center_pricing')
                ->missing('platformDynamic.ai_limits')
                ->etc())
            ->assertDontSee('super-secret-key-9876', false)
            ->assertDontSee('api_key_enc', false);
    }

    public function test_missing_table_serves_defaults_and_never_breaks_the_site(): void
    {
        Schema::drop('platform_settings');
        Cache::flush();

        $this->assertFalse(app(PlatformDynamicSettings::class)->section('branding')['maintenance_mode']);
        $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('platformDynamic.branding.site_name', 'Scalenow Bd')->etc());
        $this->get('/register')->assertOk();
        $this->actingAs($this->admin())->get('/settings')->assertOk();
    }
}
