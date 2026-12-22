<?php

namespace Tests\Feature;

use App\Models\AiRun;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Order;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\MetaGraphService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Phase 6 Task G — Security & Hygiene Hardening Tests (G1, G3, G4, G5).
 */
class Phase6SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $shopA;

    private Business $shopB;

    private User $sellerA;

    private User $sellerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shopA = Business::create([
            'public_id' => 'sec-shop-a',
            'name' => 'Security Shop A',
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        $this->shopB = Business::create([
            'public_id' => 'sec-shop-b',
            'name' => 'Security Shop B',
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        Storefront::create(['business_id' => $this->shopA->id, 'subdomain' => 'sec-a', 'status' => 'published', 'published_at' => now()]);
        Storefront::create(['business_id' => $this->shopB->id, 'subdomain' => 'sec-b', 'status' => 'published', 'published_at' => now()]);

        $this->sellerA = User::factory()->create([
            'business_id' => $this->shopA->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $this->sellerB = User::factory()->create([
            'business_id' => $this->shopB->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
    }

    public function test_g1_dev_routes_return_404_under_production_env_and_dev_autofill_is_removed(): void
    {
        $this->assertFileDoesNotExist(public_path('dev-autofill.js'));
        $this->get('/dev-autofill.js')->assertStatus(404);

        // Force APP_ENV=production in container and verify /dev-login returns 404 even on localhost or simulation host!
        $origEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->get('https://localhost/dev-login/admin')->assertStatus(404);
            $this->get('https://localhost/dev-login/seller')->assertStatus(404);
            $this->get('https://simulation.scalenowbd.com/dev-login/admin')->assertStatus(404);
            $this->get('https://scalenowbd.com/dev-login/seller')->assertStatus(404);

            // SimulationController::switch also refuses under production even if config enabled!
            config(['simulation.enabled' => true]);
            $ctrl = app(\App\Http\Controllers\SimulationController::class);
            $req = \Illuminate\Http\Request::create('/simulation/switch', 'POST', ['account' => 'admin']);
            $req->setUserResolver(fn () => $this->sellerA);
            try {
                $ctrl->switch($req);
                $this->fail('Expected 404 under production env');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        } finally {
            $this->app['env'] = $origEnv;
        }
    }

    public function test_g3_delete_contact_data_requires_explicit_confirmation_and_enforces_tenant_isolation(): void
    {
        $conv = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'ext_del_1',
            'customer_name' => 'Delete Target',
        ]);
        $msg = ChatMessage::create([
            'business_id' => $this->shopA->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Private text to keep until confirmed',
            'status' => 'sent',
        ]);

        // 1. Missing confirmation -> rejected, message untouched!
        $this->actingAs($this->sellerA)
            ->postJson("/messages/conversations/{$conv->id}/delete-contact-data", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirmed']);
        $this->assertSame('Private text to keep until confirmed', $msg->fresh()->body);

        // 2. Cross-tenant seller B even with confirmed=true -> 403!
        $this->actingAs($this->sellerB)
            ->post("/messages/conversations/{$conv->id}/delete-contact-data", ['confirmed' => true])
            ->assertStatus(403);
        $this->assertSame('Private text to keep until confirmed', $msg->fresh()->body);

        // 3. Owner with explicit confirmed=true -> succeeds and wipes message!
        $this->actingAs($this->sellerA)
            ->post("/messages/conversations/{$conv->id}/delete-contact-data", ['confirmed' => true])
            ->assertRedirect();
        $this->assertNotSame('Private text to keep until confirmed', (string) ($msg->fresh()?->body ?? ''));
    }

    public function test_g3_rate_limit_middleware_present_on_ai_and_admin_mutation_routes(): void
    {
        $mustBeThrottled = [
            'messages.conversations.deleteContact',
            'platform.settings.aiIntegration',
            'platform.settings.aiIntegration.test',
            'platform.settings.aiIntegration.pipelineMode',
            'platform.settings.aiIntegration.sellerControls',
            'platform.settings.aiIntegration.forceLegacy',
            'platform.settings.zernio',
            'settings.aiTalker.test',
        ];

        foreach ($mustBeThrottled as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Route {$routeName} must exist");
            $mw = implode(',', $route->gatherMiddleware());
            $this->assertStringContainsString('throttle:', $mw, "Route {$routeName} must have throttle middleware (got: {$mw})");
        }
    }

    public function test_g4_encrypted_columns_unreadable_in_raw_database_and_retention_purges_safely(): void
    {
        $secretToken = 'SUPER_SECRET_SENTINEL_99887766';
        $conv = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'enc_user_1',
            'customer_name' => 'Enc Customer',
        ]);
        $msg = ChatMessage::create([
            'business_id' => $this->shopA->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Keep my conversation message forever',
            'status' => 'sent',
        ]);
        $order = Order::create([
            'business_id' => $this->shopA->id,
            'invoice_no' => 'INV-RET-001',
            'customer_name' => 'Enc Customer',
            'customer_phone' => '01711223344',
            'grand_total' => 1250,
            'status' => 'Pending',
        ]);

        $wh = WebhookEvent::create([
            'provider' => 'zernio',
            'event_id' => 'evt_old_ret_1',
            'business_id' => $this->shopA->id,
            'event_type' => 'message.received',
            'payload_enc' => ['secret_field' => $secretToken],
            'status' => 'processed',
            'received_at' => now()->subDays(45),
        ]);
        DB::table('webhook_events')->where('id', $wh->id)->update(['created_at' => now()->subDays(45)]);

        $run = AiRun::create([
            'business_id' => $this->shopA->id,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $msg->id,
            'pipeline_mode' => 'ai_first',
            'context_snapshot_enc' => ['snapshot_secret' => $secretToken],
            'final_action' => 'draft',
            'fallback_level' => 1,
        ]);
        DB::table('ai_runs')->where('id', $run->id)->update(['created_at' => now()->subDays(100)]);

        $sum = ConversationSummary::create([
            'business_id' => $this->shopA->id,
            'conversation_id' => $conv->id,
            'version' => 1,
            'summary_json_enc' => ['notes' => $secretToken],
            'turn_count' => 1,
        ]);

        $conn = ChannelConnection::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'page_enc_1',
            'display_name' => 'Enc Page',
            'status' => 'connected',
            'app_secret_enc' => MetaGraphService::encrypt($secretToken),
        ]);

        // Verify raw DB columns NEVER store plaintext!
        $this->assertStringNotContainsString($secretToken, (string) DB::table('webhook_events')->where('id', $wh->id)->value('payload_enc'));
        $this->assertStringNotContainsString($secretToken, (string) DB::table('ai_runs')->where('id', $run->id)->value('context_snapshot_enc'));
        $this->assertStringNotContainsString($secretToken, (string) DB::table('conversation_summaries')->where('id', $sum->id)->value('summary_json_enc'));
        $this->assertStringNotContainsString($secretToken, (string) DB::table('channel_connections')->where('id', $conn->id)->value('app_secret_enc'));

        // Retention dry-run must NOT mutate rows
        $this->assertSame(0, Artisan::call('ai:purge-retention', ['--dry-run' => true]));
        $this->assertNotNull(DB::table('webhook_events')->where('id', $wh->id)->value('payload_enc'));
        $this->assertNotNull(DB::table('ai_runs')->where('id', $run->id)->value('context_snapshot_enc'));

        // Real retention purge clears >30d webhook payload & >90d snapshot, while preserving conversations, messages, orders!
        $this->assertSame(0, Artisan::call('ai:purge-retention'));
        $this->assertNull(DB::table('webhook_events')->where('id', $wh->id)->value('payload_enc'));
        $this->assertNull(DB::table('ai_runs')->where('id', $run->id)->value('context_snapshot_enc'));
        $this->assertNotNull(Conversation::find($conv->id));
        $this->assertNotNull(ChatMessage::find($msg->id));
        $this->assertNotNull(Order::find($order->id));
    }

    public function test_g5_prune_backups_dry_run_lists_old_backups_without_deleting_and_refuses_web_root(): void
    {
        // Refuses public web root
        $this->assertSame(1, Artisan::call('app:prune-backups', ['--dir' => public_path(), '--dry-run' => true]));

        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'scalenow_p6_bak_'.uniqid();
        File::makeDirectory($tmpDir, 0755, true);
        try {
            $oldFile = $tmpDir.DIRECTORY_SEPARATOR.'old_backup.sql.gz';
            $newFile = $tmpDir.DIRECTORY_SEPARATOR.'recent_backup.sql.gz';
            file_put_contents($oldFile, 'old-dump');
            file_put_contents($newFile, 'new-dump');
            touch($oldFile, now()->subDays(20)->getTimestamp());

            $exit = Artisan::call('app:prune-backups', ['--dir' => $tmpDir, '--days' => 14, '--dry-run' => true]);
            $this->assertSame(0, $exit);
            $out = Artisan::output();
            $this->assertStringContainsString('old_backup.sql.gz', $out);
            $this->assertStringContainsString('would delete', $out);
            $this->assertFileExists($oldFile);
            $this->assertFileExists($newFile);
        } finally {
            File::deleteDirectory($tmpDir);
        }
    }
}
