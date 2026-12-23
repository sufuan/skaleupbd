<?php

namespace Tests\Feature;

use App\Models\AiAuditLog;
use App\Models\Business;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppNotificationLog;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsAppStep1SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_account_secrets_are_encrypted_at_rest_and_never_serialized(): void
    {
        $biz = Business::create(['name' => 'WA Encrypt Shop', 'public_id' => 'wa-enc-'.uniqid()]);
        $plainToken = 'FAKE_SYSTEM_USER_TOKEN_XYZ_9876';
        $plainSecret = 'FAKE_APP_SECRET_ABCD_4321';
        $plainVerify = 'FAKE_VERIFY_TOKEN_5555';

        $account = WhatsAppAccount::factory()->create([
            'business_id' => $biz->id,
            'access_token_enc' => $plainToken,
            'app_secret_enc' => $plainSecret,
            'verify_token_enc' => $plainVerify,
        ]);

        // Raw DB row must NOT contain plaintext secrets
        $raw = DB::table('whatsapp_accounts')->where('id', $account->id)->first();
        $this->assertNotSame($plainToken, $raw->access_token_enc);
        $this->assertNotSame($plainSecret, $raw->app_secret_enc);
        $this->assertNotSame($plainVerify, $raw->verify_token_enc);
        $this->assertStringNotContainsString($plainToken, (string) $raw->access_token_enc);

        // Model decrypts cleanly in PHP
        $fresh = WhatsAppAccount::findOrFail($account->id);
        $this->assertSame($plainToken, $fresh->access_token_enc);
        $this->assertSame('9876', $fresh->maskedTokenTail());
        $this->assertSame('4321', $fresh->maskedSecretTail());

        // Serialization (array/JSON) must NEVER leak any secret
        $json = json_encode($fresh->toArray());
        $this->assertStringNotContainsString($plainToken, $json);
        $this->assertStringNotContainsString($plainSecret, $json);
        $this->assertStringNotContainsString($plainVerify, $json);
        $this->assertArrayNotHasKey('access_token_enc', $fresh->toArray());
        $this->assertArrayNotHasKey('app_secret_enc', $fresh->toArray());
        $this->assertArrayNotHasKey('verify_token_enc', $fresh->toArray());
    }

    public function test_unique_constraints_enforce_integrity(): void
    {
        $biz = Business::create(['name' => 'WA Constraints Shop', 'public_id' => 'wa-uniq-'.uniqid()]);
        $acc = WhatsAppAccount::factory()->create([
            'business_id' => $biz->id,
            'phone_number_id' => '999000111222',
            'webhook_key' => 'wh_unique_key_'.str_repeat('a', 36),
        ]);

        // Duplicate phone_number_id rejected
        $threwPhone = false;
        try {
            WhatsAppAccount::factory()->create([
                'business_id' => $biz->id,
                'phone_number_id' => '999000111222',
            ]);
        } catch (QueryException) {
            $threwPhone = true;
        }
        $this->assertTrue($threwPhone, 'Duplicate phone_number_id must fail unique constraint');

        // Duplicate (whatsapp_account_id, name, language) template rejected
        WhatsAppTemplate::factory()->create([
            'business_id' => $biz->id,
            'whatsapp_account_id' => $acc->id,
            'name' => 'order_update',
            'language' => 'bn',
        ]);
        $threwTpl = false;
        try {
            WhatsAppTemplate::factory()->create([
                'business_id' => $biz->id,
                'whatsapp_account_id' => $acc->id,
                'name' => 'order_update',
                'language' => 'bn',
            ]);
        } catch (QueryException) {
            $threwTpl = true;
        }
        $this->assertTrue($threwTpl, 'Duplicate (account, name, language) template must fail unique constraint');

        // Duplicate (order_id, status_event) notification log rejected
        WhatsAppNotificationLog::factory()->create([
            'business_id' => $biz->id,
            'order_id' => 7777,
            'status_event' => 'Shipped',
        ]);
        $threwNotif = false;
        try {
            WhatsAppNotificationLog::factory()->create([
                'business_id' => $biz->id,
                'order_id' => 7777,
                'status_event' => 'Shipped',
            ]);
        } catch (QueryException) {
            $threwNotif = true;
        }
        $this->assertTrue($threwNotif, 'Duplicate (order_id, status_event) log must fail unique constraint');
    }

    public function test_whatsapp_direct_enabled_flag_defaults_false_and_writes_admin_audit_log(): void
    {
        $biz = Business::create(['name' => 'WA Flag Shop', 'public_id' => 'wa-flag-'.uniqid()]);
        $admin = User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        $svc = app(SellerAiSettingsService::class);
        $this->assertFalse($svc->whatsappDirectEnabled($biz->id));
        $this->assertFalse($svc->whatsappOrderUpdatesEnabled($biz->id));

        $svc->setWhatsappDirectEnabled($biz->id, true, $admin);
        $this->assertTrue($svc->whatsappDirectEnabled($biz->id));

        $audit = AiAuditLog::where('action', 'whatsapp_direct_enabled_changed')
            ->where('business_id', $biz->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('disabled', $audit->from_value);
        $this->assertSame('enabled', $audit->to_value);
    }

    public function test_settings_and_inbox_survive_when_whatsapp_tables_and_columns_are_missing(): void
    {
        $biz = Business::create(['name' => 'WA Unmigrated Shop', 'public_id' => 'wa-unmig-'.uniqid()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'wa-unmig-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        try {
            Schema::dropIfExists('whatsapp_notification_log');
            Schema::dropIfExists('whatsapp_templates');
            Schema::dropIfExists('whatsapp_accounts');
            Schema::table('seller_settings', function ($table) {
                if (Schema::hasColumn('seller_settings', 'whatsapp_direct_enabled')) {
                    $table->dropColumn(['whatsapp_direct_enabled', 'whatsapp_order_updates_enabled']);
                }
            });
            SchemaGuard::reset();

            $svc = app(SellerAiSettingsService::class);
            $this->assertFalse($svc->whatsappDirectEnabled($biz->id));
            $this->assertFalse($svc->whatsappOrderUpdatesEnabled($biz->id));

            $this->actingAs($seller)->get('/settings')->assertOk();
            $this->actingAs($seller)->get('/messages/inbox')->assertOk();
        } finally {
            SchemaGuard::reset();
        }
    }

    public function test_step1_migrations_rollback_and_reapply_cleanly(): void
    {
        $m1 = require base_path('database/migrations/2026_12_23_000135_create_whatsapp_accounts_table.php');
        $m2 = require base_path('database/migrations/2026_12_23_000136_create_whatsapp_templates_table.php');
        $m3 = require base_path('database/migrations/2026_12_23_000137_create_whatsapp_notification_log_table.php');
        $m4 = require base_path('database/migrations/2026_12_23_000138_add_whatsapp_columns_to_customers_and_seller_settings.php');

        $m4->down();
        $m3->down();
        $m2->down();
        $m1->down();

        $this->assertFalse(Schema::hasTable('whatsapp_accounts'));
        $this->assertFalse(Schema::hasTable('whatsapp_templates'));
        $this->assertFalse(Schema::hasTable('whatsapp_notification_log'));
        $this->assertFalse(Schema::hasColumn('customers', 'whatsapp_opt_in_at'));
        $this->assertFalse(Schema::hasColumn('seller_settings', 'whatsapp_direct_enabled'));

        $m1->up();
        $m2->up();
        $m3->up();
        $m4->up();

        $this->assertTrue(Schema::hasTable('whatsapp_accounts'));
        $this->assertTrue(Schema::hasTable('whatsapp_templates'));
        $this->assertTrue(Schema::hasTable('whatsapp_notification_log'));
        $this->assertTrue(Schema::hasColumn('customers', 'whatsapp_opt_in_at'));
        $this->assertTrue(Schema::hasColumn('seller_settings', 'whatsapp_direct_enabled'));
        $this->assertSame('v27.0', config('whatsapp.graph_version'));
        $this->assertContains('8801315775550', config('whatsapp.simulation_allowlist'));
    }
}
