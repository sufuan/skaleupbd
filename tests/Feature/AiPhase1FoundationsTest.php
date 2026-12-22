<?php

namespace Tests\Feature;

use App\Models\AiRun;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\EvalCase;
use App\Models\Handoff;
use App\Models\KnowledgeChunk;
use App\Models\Policy;
use App\Models\PromptVersion;
use App\Models\SellerSetting;
use App\Models\UsageMeter;
use App\Models\WebhookEvent;
use App\Services\Ai\AiConfigService;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\PromptLoader;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\PlatformDynamicSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 1 Foundations Verification:
 * - All 11 additive tables & additive messaging columns exist without touching orders.
 * - Sensitive columns (webhook payloads, summaries, AI context snapshots) are encrypted at rest.
 * - Seller feature flag defaults strictly to `legacy` (preserving legacy behavior 100%).
 * - PromptLoader loads versioned prompts from prompts/ and persists SHA-256 hashes.
 * - LLMClient resolves keys & model names dynamically from encrypted DB Admin Settings,
 *   supports primary -> fallback failover, and uses ONE consistent embedding model everywhere.
 * - Eval harness loads, validates, and seeds all 50 golden JSONL cases cleanly.
 */
class AiPhase1FoundationsTest extends TestCase
{
    use RefreshDatabase;

    private function makeBusiness(string $name = 'Test Shop'): Business
    {
        return Business::create([
            'name' => $name,
            'public_id' => 'shop-'.uniqid(),
            'status' => 'approved',
        ]);
    }

    public function test_all_phase1_tables_and_additive_columns_exist_and_encrypt_sensitive_data_at_rest(): void
    {
        foreach ([
            'webhook_events', 'seller_settings', 'policies', 'knowledge_chunks',
            'conversation_summaries', 'context_sources', 'prompt_versions',
            'ai_runs', 'handoffs', 'usage_meter', 'eval_cases',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table: {$table}");
        }

        // Additive columns on existing messaging tables (orders table intentionally untouched).
        $this->assertTrue(Schema::hasColumns('conversations', ['customer_id', 'last_ai_run_id', 'handoff_reason']));
        $this->assertTrue(Schema::hasColumns('chat_messages', ['normalized_text', 'ai_run_id', 'delivery_status']));
        $this->assertTrue(Schema::hasColumns('channel_connections', ['token_expires_at', 'scopes_json', 'disconnected_at', 'zernio_delete_after_at', 'last_health_check_at']));
        $this->assertFalse(Schema::hasColumn('orders', 'conversation_id'), 'orders table must remain untouched');

        $biz = $this->makeBusiness();
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-enc-1',
            'customer_name' => 'Rahim',
        ]);

        $secretPhone = '01799887766';
        $event = WebhookEvent::create([
            'provider' => 'zernio',
            'event_id' => 'evt-enc-1',
            'event_type' => 'message.received',
            'business_id' => $biz->id,
            'payload_enc' => ['sender_phone' => $secretPhone, 'text' => 'dam koto?'],
            'status' => 'pending',
        ]);
        $summary = ConversationSummary::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'version' => 1,
            'summary_json_enc' => ['contact_details_collected' => ['phone' => $secretPhone]],
            'turn_count' => 3,
        ]);
        $run = AiRun::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'pipeline_mode' => 'shadow',
            'context_snapshot_enc' => ['customer_phone' => $secretPhone],
            'final_action' => 'shadow',
        ]);

        // Raw DB columns must NOT contain plaintext PII.
        $rawEvent = (string) DB::table('webhook_events')->where('id', $event->id)->value('payload_enc');
        $rawSummary = (string) DB::table('conversation_summaries')->where('id', $summary->id)->value('summary_json_enc');
        $rawRun = (string) DB::table('ai_runs')->where('id', $run->id)->value('context_snapshot_enc');

        $this->assertStringNotContainsString($secretPhone, $rawEvent);
        $this->assertStringNotContainsString($secretPhone, $rawSummary);
        $this->assertStringNotContainsString($secretPhone, $rawRun);

        // Decrypted through Eloquent casts cleanly.
        $this->assertSame($secretPhone, $event->fresh()->payload_enc['sender_phone']);
        $this->assertSame($secretPhone, $summary->fresh()->summary_json_enc['contact_details_collected']['phone']);
        $this->assertSame($secretPhone, $run->fresh()->context_snapshot_enc['customer_phone']);

        // Supporting models persist cleanly with tenant scoping.
        Policy::factory()->create(['business_id' => $biz->id]);
        KnowledgeChunk::factory()->create(['business_id' => $biz->id]);
        Handoff::create(['business_id' => $biz->id, 'conversation_id' => $conv->id, 'reason_code' => 'angry']);
        UsageMeter::create(['business_id' => $biz->id, 'period_date' => '2026-12-22', 'ai_runs_count' => 1]);

        $this->assertSame(1, Policy::forBusiness($biz->id)->count());
        $this->assertSame(1, KnowledgeChunk::forBusiness($biz->id)->count());
        $this->assertSame(1, Handoff::forBusiness($biz->id)->count());
        $this->assertSame(1, UsageMeter::forBusiness($biz->id)->count());
    }

    public function test_seller_feature_flag_defaults_to_legacy_with_approved_retention_days(): void
    {
        $biz = $this->makeBusiness('Legacy Shop');
        $svc = app(SellerAiSettingsService::class);

        $setting = $svc->forBusiness($biz->id);
        $this->assertSame(SellerSetting::PIPELINE_LEGACY, $setting->ai_pipeline_mode);
        $this->assertTrue($svc->isLegacy($biz->id));
        $this->assertFalse($svc->isShadow($biz->id));
        $this->assertFalse($svc->isAiFirst($biz->id));
        $this->assertSame(30, $setting->webhook_retention_days);
        $this->assertSame(90, $setting->snapshot_retention_days);

        $svc->setPipelineMode($biz->id, SellerSetting::PIPELINE_SHADOW);
        $this->assertTrue($svc->isShadow($biz->id));

        $svc->setPipelineMode($biz->id, SellerSetting::PIPELINE_AI_FIRST);
        $this->assertTrue($svc->isAiFirst($biz->id));
    }

    public function test_prompt_loader_loads_all_versioned_prompts_and_records_hashes(): void
    {
        $loader = app(PromptLoader::class);
        foreach (['understanding', 'reply_generator', 'summary_updater', 'comment_reply'] as $name) {
            $pv = $loader->load($name, 'v1');
            $this->assertInstanceOf(PromptVersion::class, $pv);
            $this->assertSame($name, $pv->name);
            $this->assertSame('v1', $pv->version);
            $this->assertSame(64, strlen($pv->sha256));
            $this->assertNotEmpty($pv->body);
        }

        $this->assertSame(4, PromptVersion::count());
    }

    public function test_llm_client_reads_models_and_encrypted_keys_from_admin_settings_with_fallback(): void
    {
        $pds = app(PlatformDynamicSettings::class);
        $pds->save('ai_integration', array_merge(
            PlatformDynamicSettings::encryptNamedApiKey('gemini', 'fake-gemini-key-9999'),
            [
                'enabled' => true,
                'provider' => 'gemini',
                'heavy_model' => 'gemini-4-hydrogen',
                'heavy_fallback' => 'gemini-3.5-flash-lite',
                'light_model' => 'gemini-3.5-flash-lite',
                'embedding_model' => 'gemini-embedding-001',
            ]
        ));

        $cfg = app(AiConfigService::class);
        $this->assertSame('gemini-4-hydrogen', $cfg->modelFor('heavy'));
        $this->assertSame('gemini-3.5-flash-lite', $cfg->modelFor('light'));
        $this->assertSame('gemini-embedding-001', $cfg->embeddingModel());

        // 1. Primary heavy model succeeds via Interactions API.
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::sequence()
                ->push([
                    'outputs' => [['type' => 'text', 'text' => '{"intent":"price","language":"banglish"}']],
                    'usage' => ['total_input_tokens' => 120, 'total_output_tokens' => 30],
                ], 200)
                // 2. Next call fails on primary and falls back automatically.
                ->push(['error' => 'overloaded'], 503)
                ->push([
                    'outputs' => [['type' => 'text', 'text' => 'Fallback answer']],
                    'usage' => ['total_input_tokens' => 80, 'total_output_tokens' => 15],
                ], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent' => Http::response([
                'embedding' => ['values' => [0.1, 0.2, 0.3]],
            ], 200),
        ]);

        $client = app(LLMClient::class);

        $jsonRes = $client->generateJson(new LLMRequest(taskType: 'heavy', prompt: 'Analyze: dam koto?'));
        $this->assertTrue($jsonRes->ok);
        $this->assertSame('gemini-4-hydrogen', $jsonRes->model);
        $this->assertFalse($jsonRes->fallbackUsed);
        $this->assertSame('price', $jsonRes->json['intent']);
        $this->assertSame(120, $jsonRes->inputTokens);

        $fbRes = $client->generateText(new LLMRequest(taskType: 'heavy', prompt: 'Try fallback'));
        $this->assertTrue($fbRes->ok);
        $this->assertSame('gemini-3.5-flash-lite', $fbRes->model);
        $this->assertTrue($fbRes->fallbackUsed);
        $this->assertSame('Fallback answer', $fbRes->text);

        $emb = $client->embedText('Cotton Panjabi 1250 taka');
        $this->assertTrue($emb->ok);
        $this->assertSame('gemini-embedding-001', $emb->model);
        $this->assertCount(3, $emb->vector);

        // Changing model in Admin Settings takes effect on the very next call.
        $pds->save('ai_integration', ['light_model' => 'custom-next-model-v2']);
        $this->assertSame('custom-next-model-v2', $cfg->modelFor('light'));

        Http::assertSent(function (HttpRequest $r) {
            return str_contains($r->url(), 'v1beta/interactions')
                && $r->header('x-goog-api-key')[0] === 'fake-gemini-key-9999';
        });
    }

    public function test_eval_harness_validates_and_seeds_all_50_golden_cases(): void
    {
        $exit = Artisan::call('ai:eval', [
            '--seed' => true,
            '--validate' => true,
            '--json' => true,
        ]);

        $this->assertSame(0, $exit);
        $report = json_decode(Artisan::output(), true);
        $this->assertIsArray($report);
        $this->assertSame('ok', $report['status']);
        $this->assertGreaterThanOrEqual(50, $report['total_cases']);
        $this->assertSame($report['total_cases'], $report['golden_cases']);
        $this->assertSame($report['total_cases'], $report['seeded_to_db']);
        $this->assertSame([], $report['schema_errors']);
        $this->assertSame($report['total_cases'], EvalCase::count());
    }
}
