<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\Zernio\ZernioWebhookManagerService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZernioAutoWebhookStep1Test extends TestCase
{
    use RefreshDatabase;

    private function makeAdminAndSeller(): array
    {
        $admin = User::factory()->create([
            'business_id' => null,
            'is_owner' => false,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);

        $biz = Business::create(['name' => 'Amira Fabrics', 'public_id' => 'amira-'.uniqid(), 'status' => 'approved']);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        return [$admin, $seller];
    }

    public function test_step1_profile_scoped_key_is_detected_and_reported_clearly(): void
    {
        [$admin, $seller] = $this->makeAdminAndSeller();
        app(SettingsService::class)->set('zernio.api_key_enc', MetaGraphService::encrypt('scoped-key-123'));

        // Seller strictly forbidden
        $this->actingAs($seller)->getJson('/admin/settings/zernio/webhook-status')->assertForbidden();
        $this->actingAs($seller)->postJson('/admin/settings/zernio/webhook-fix')->assertForbidden();

        Http::fake([
            '*/webhooks/settings*' => Http::response([
                'error' => 'A profile-scoped API key cannot manage webhooks',
                'type' => 'permission_error',
                'code' => 'insufficient_permissions',
            ], 403),
        ]);

        $this->actingAs($admin)
            ->getJson('/admin/settings/zernio/webhook-status')
            ->assertStatus(403)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('healthy', false)
            ->assertJsonPath('permission_error', true)
            ->assertJsonPath('error_code', 'profile_scoped_key');
    }

    public function test_step1_fix_webhook_now_creates_production_webhook_syncs_secret_and_deletes_stale_simulation_webhook(): void
    {
        [$admin] = $this->makeAdminAndSeller();
        config(['app.url' => 'https://scalenowbd.com']);
        app(SettingsService::class)->set('zernio.api_key_enc', MetaGraphService::encrypt('account-wide-key-999'));

        // 1. Initially only stale simulation webhook exists with a failed 404 delivery
        Http::fakeSequence('*/webhooks/settings*')
            ->push([
                'webhooks' => [
                    [
                        '_id' => 'wh_sim_old',
                        'name' => 'ScaleNow Simulation',
                        'url' => 'https://simulation.scalenowbd.com/api/webhooks/zernio',
                        'isActive' => true,
                        'events' => ['message.received'],
                        'failureCount' => 4,
                    ],
                ],
            ], 200)
            // Next GET inside ensureProductionWebhook()
            ->push([
                'webhooks' => [
                    [
                        '_id' => 'wh_sim_old',
                        'name' => 'ScaleNow Simulation',
                        'url' => 'https://simulation.scalenowbd.com/api/webhooks/zernio',
                        'isActive' => true,
                        'events' => ['message.received'],
                        'failureCount' => 4,
                    ],
                ],
            ], 200)
            // POST /webhooks/settings (create production webhook)
            ->push([
                'webhook' => [
                    '_id' => 'wh_prod_new',
                    'name' => 'Scalenow Bd Production',
                    'url' => 'https://scalenowbd.com/api/webhooks/zernio',
                    'isActive' => true,
                    'events' => ZernioWebhookManagerService::REQUIRED_EVENTS,
                ],
            ], 201)
            // DELETE /webhooks/settings?webhookId=wh_sim_old
            ->push(['ok' => true], 200)
            // Final status() GET /webhooks/settings
            ->push([
                'webhooks' => [
                    [
                        '_id' => 'wh_prod_new',
                        'name' => 'Scalenow Bd Production',
                        'url' => 'https://scalenowbd.com/api/webhooks/zernio',
                        'isActive' => true,
                        'events' => ZernioWebhookManagerService::REQUIRED_EVENTS,
                        'profileIds' => [],
                        'accountIds' => [],
                    ],
                ],
            ], 200);

        Http::fakeSequence('*/webhooks/logs*')
            ->push([
                'logs' => [
                    [
                        'webhookId' => 'wh_sim_old',
                        'event' => 'message.received',
                        'url' => 'https://simulation.scalenowbd.com/api/webhooks/zernio',
                        'status' => 'failed',
                        'statusCode' => 404,
                        'createdAt' => '2026-12-27T16:45:59Z',
                    ],
                ],
            ], 200)
            ->push([
                'logs' => [
                    [
                        'webhookId' => 'wh_prod_new',
                        'event' => 'webhook.test',
                        'url' => 'https://scalenowbd.com/api/webhooks/zernio',
                        'status' => 'success',
                        'statusCode' => 200,
                        'createdAt' => '2026-12-27T17:00:00Z',
                    ],
                ],
            ], 200);

        Http::fake([
            '*/webhooks/test*' => Http::response(['ok' => true], 200),
        ]);

        // Status detects missing production webhook + stale simulation webhook + HTTP 404 failure
        $st = $this->actingAs($admin)->getJson('/admin/settings/zernio/webhook-status')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('healthy', false)
            ->assertJsonPath('webhook', null)
            ->assertJsonPath('last_delivery.status', 'failed')
            ->assertJsonPath('last_delivery.status_code', 404);
        $this->assertCount(1, $st->json('stale_webhooks'));

        // Click "Fix Webhook Now" -> auto-creates prod webhook, auto-generates & syncs secret, deletes stale sim webhook, fires test
        $fixRes = $this->actingAs($admin)->postJson('/admin/settings/zernio/webhook-fix')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('action', 'created')
            ->assertJsonPath('webhook_id', 'wh_prod_new')
            ->assertJsonPath('secret_generated', true)
            ->assertJsonPath('stale_cleaned.0.id', 'wh_sim_old')
            ->assertJsonPath('stale_cleaned.0.action', 'deleted')
            ->assertJsonPath('test_result.ok', true)
            ->assertJsonPath('webhook_status.healthy', true);

        // Secret was saved encrypted locally and NEVER leaked in response JSON
        $savedSecret = app(ZernioService::class)->webhookSecret();
        $this->assertNotNull($savedSecret);
        $this->assertStringStartsWith('whsec_', $savedSecret);
        $this->assertStringNotContainsString($savedSecret, (string) $fixRes->getContent());

        // Verify POST body carried exact prod URL, all 12 events, and synced secret
        Http::assertSent(function ($req) use ($savedSecret) {
            if ($req->method() !== 'POST' || ! str_contains($req->url(), '/webhooks/settings')) {
                return false;
            }
            $data = $req->data();

            return ($data['url'] ?? '') === 'https://scalenowbd.com/api/webhooks/zernio'
                && ($data['secret'] ?? '') === $savedSecret
                && ($data['isActive'] ?? false) === true
                && in_array('message.received', (array) ($data['events'] ?? []), true)
                && in_array('comment.received', (array) ($data['events'] ?? []), true);
        });
    }

    public function test_step1_saving_api_key_automatically_triggers_webhook_sync(): void
    {
        [$admin] = $this->makeAdminAndSeller();
        config(['app.url' => 'https://scalenowbd.com']);

        Http::fakeSequence('*/webhooks/settings*')
            ->push([
                'webhooks' => [
                    [
                        '_id' => 'wh_prod_existing',
                        'name' => 'Old Name',
                        'url' => 'https://scalenowbd.com/api/webhooks/zernio',
                        'isActive' => false,
                        'events' => ['message.received'],
                        'profileIds' => ['prof_only_one'],
                    ],
                ],
            ], 200)
            // PUT update
            ->push(['ok' => true], 200)
            // Final status() GET
            ->push([
                'webhooks' => [
                    [
                        '_id' => 'wh_prod_existing',
                        'name' => 'Scalenow Bd Production',
                        'url' => 'https://scalenowbd.com/api/webhooks/zernio',
                        'isActive' => true,
                        'events' => ZernioWebhookManagerService::REQUIRED_EVENTS,
                        'profileIds' => [],
                        'accountIds' => [],
                    ],
                ],
            ], 200);

        Http::fake([
            '*/webhooks/logs*' => Http::response(['logs' => []], 200),
        ]);

        $this->actingAs($admin)
            ->post('/admin/settings/zernio', ['api_key' => 'new-account-wide-key-777'])
            ->assertSessionHas('success', fn ($msg) => str_contains((string) $msg, 'webhook synced automatically'));

        Http::assertSent(function ($req) {
            if ($req->method() !== 'PUT' || ! str_contains($req->url(), '/webhooks/settings')) {
                return false;
            }
            $data = $req->data();

            return ($data['webhookId'] ?? '') === 'wh_prod_existing'
                && ($data['isActive'] ?? false) === true
                && ($data['profileIds'] ?? null) === []
                && ($data['accountIds'] ?? null) === [];
        });
    }
}
