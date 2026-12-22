<?php

namespace Tests\Feature;

use App\Models\AiAuditLog;
use App\Models\AiRuleProposal;
use App\Models\AiRun;
use App\Models\AppNotification;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\DataDeletionRequest;
use App\Models\Handoff;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\Policy;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\UsageMeter;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\MetaComplianceService;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\Ai\Tools\GetDeliveryInfoTool;
use App\Services\MetaGraphService;
use App\Services\PlatformDynamicSettings;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase5UiControlsComplianceTest extends TestCase
{
    use RefreshDatabase;

    private Business $demoShop;

    private Business $otherShop;

    private User $demoSeller;

    private User $otherSeller;

    private User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        SchemaGuard::reset();

        $this->demoShop = Business::create([
            'public_id' => 'demo-shop',
            'name' => 'Demo Shop',
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        $this->otherShop = Business::create([
            'public_id' => 'other-shop',
            'name' => 'Other Fashion House',
            'status' => 'approved',
            'approved_at' => now(),
        ]);

        $this->demoSeller = User::factory()->create([
            'name' => 'Demo Seller',
            'business_id' => $this->demoShop->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $this->otherSeller = User::factory()->create([
            'name' => 'Other Seller',
            'business_id' => $this->otherShop->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $this->platformAdmin = User::factory()->create([
            'name' => 'Platform Admin',
            'business_id' => null,
            'is_owner' => false,
            'is_platform_admin' => true,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        // Ensure store setup gate passes cleanly for both sellers (just like seeded shops)
        \App\Models\Storefront::create([
            'business_id' => $this->demoShop->id,
            'subdomain' => 'demo-shop',
            'status' => 'published',
            'published_at' => now(),
        ]);
        \App\Models\Storefront::create([
            'business_id' => $this->otherShop->id,
            'subdomain' => 'other-shop',
            'status' => 'published',
            'published_at' => now(),
        ]);
        app(PlatformDynamicSettings::class)->save('ai_integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'light_model' => 'gemini-3.5-flash-lite',
            'heavy_model' => 'gemini-4-hydrogen',
            'embedding_model' => 'gemini-embedding-001',
        ]);
    }

    private function bindFakeLlm(callable $handler): void
    {
        $fake = new class($handler) implements LLMClient
        {
            public int $calls = 0;

            public function __construct(private $handler) {}

            public function generateText(LLMRequest $request): LLMResponse
            {
                $this->calls++;

                return ($this->handler)($request, 'text', $this->calls);
            }

            public function generateJson(LLMRequest $request): LLMResponse
            {
                $this->calls++;

                return ($this->handler)($request, 'json', $this->calls);
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                $this->calls++;

                return new LLMResponse(ok: true, provider: 'gemini', model: 'fake-vision', text: 'photo');
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                $this->calls++;

                return new LLMResponse(ok: true, provider: 'gemini', model: 'fake-stt', text: 'voice text');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: true, model: 'gemini-embedding-001', vector: [0.1, 0.2, 0.3]);
            }
        };
        app()->instance(LLMClient::class, $fake);
    }

    private function bindStubGraph(): void
    {
        $stub = new class extends MetaGraphService
        {
            public function __construct() {}

            public function dispatch(ChatMessage $message): array
            {
                return [true, null];
            }

            public function dispatchQuickReplies(ChatMessage $message, array $quickReplies): array
            {
                return [true, null];
            }
        };
        app()->instance(MetaGraphService::class, $stub);
    }

    public function test_inbox_controls_trace_scoping_summary_versioning_and_three_contexts(): void
    {
        $staff = User::factory()->create([
            'name' => 'Shop Staff',
            'business_id' => $this->demoShop->id,
            'is_owner' => false,
            'is_platform_admin' => false,
            'role' => 'staff',
            'email_verified_at' => now(),
        ]);
        $prod = Product::create([
            'business_id' => $this->demoShop->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'CP-01',
            'price' => 1450,
            'stock_qty' => 10,
            'reserved_qty' => 0,
        ]);
        $conv = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => 'psid-demo-1',
            'customer_name' => '[AI-TEST] Rahim',
            'customer_phone' => '01711112222',
            'product_id' => $prod->id,
            'last_message_at' => now(),
        ]);
        $inMsg = ChatMessage::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Cotton panjabi dam koto?',
            'status' => 'sent',
        ]);
        AiRun::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $inMsg->id,
            'pipeline_mode' => 'ai_first',
            'model_understanding' => 'gemini-3.5-flash-lite',
            'model_generation' => 'gemini-3.5-flash-lite',
            'understanding_json' => ['intents' => ['price'], 'language' => 'banglish', 'resolved_product_id' => $prod->id],
            'tool_calls_json' => [['tool' => 'GetProductDetailsTool', 'ok' => true, 'result' => ['price' => 1450]]],
            'context_snapshot_enc' => ['sections' => ['seller' => 'Demo Shop', 'policies' => 'COD']],
            'validator_result_json' => ['trimmed_sections' => [], 'validator' => ['passed' => true]],
            'final_action' => 'draft',
            'fallback_level' => 1,
            'cost_usd' => 0.00042,
            'cost_bdt' => 0.0512,
            'latency_ms' => 840,
        ]);

        // 1. Seller sees SIMPLE AI trace (NO cost/understanding_json/validator_result leaked)
        $sellerRes = $this->actingAs($this->demoSeller)
            ->get("/messages/inbox?c={$conv->id}");
        $sellerRes->assertStatus(200);
        $props = $sellerRes->original->getData()['page']['props'];
        $this->assertFalse($props['selected']['ai_run_trace']['is_full']);
        $this->assertSame('Cotton Panjabi', $props['selected']['ai_run_trace']['product_used']);
        $this->assertArrayNotHasKey('cost_bdt', $props['selected']['ai_run_trace']);
        $this->assertArrayNotHasKey('understanding_json', $props['selected']['ai_run_trace']);

        // Seller wires /note, /assign, /block (+ unblock), /ai-mode, /toggle-ai, /summary
        $this->actingAs($this->demoSeller)
            ->post("/messages/conversations/{$conv->id}/note", ['note' => 'VIP buyer'])
            ->assertRedirect();
        $this->assertSame('VIP buyer', $conv->fresh()->staff_note);

        $this->actingAs($this->demoSeller)
            ->post("/messages/conversations/{$conv->id}/assign", ['user_id' => $staff->id])
            ->assertRedirect();
        $this->assertSame($staff->id, (int) $conv->fresh()->assigned_to);
        $this->assertTrue((bool) $conv->fresh()->ai_paused);

        $this->actingAs($this->demoSeller)
            ->post("/messages/conversations/{$conv->id}/ai-mode", ['ai_mode_override' => 'auto'])
            ->assertRedirect();
        $this->assertSame('auto', $conv->fresh()->ai_mode_override);

        $this->actingAs($this->demoSeller)
            ->post("/messages/conversations/{$conv->id}/block")
            ->assertRedirect();
        $this->actingAs($this->demoSeller)
            ->post("/messages/conversations/{$conv->id}/block")
            ->assertRedirect(); // unblock

        $this->actingAs($this->demoSeller)
            ->post("/messages/conversations/{$conv->id}/summary", ['summary_text' => 'Interested in Cotton Panjabi size L'])
            ->assertRedirect();
        $sum1 = ConversationSummary::where('conversation_id', $conv->id)->first();
        $this->assertNotNull($sum1);
        $this->assertSame(1, (int) $sum1->version);

        $this->actingAs($this->demoSeller)
            ->post("/messages/conversations/{$conv->id}/summary", ['summary_text' => 'Confirmed Cotton Panjabi size XL'])
            ->assertRedirect();
        $this->assertSame(2, (int) $sum1->fresh()->version);
        $this->assertDatabaseHas('ai_audit_logs', [
            'business_id' => $this->demoShop->id,
            'action' => 'summary_edited',
            'to_value' => 'Confirmed Cotton Panjabi size XL',
        ]);

        // 2. Admin in view-as-seller sees FULL trace (cost, understanding_json, tool_calls) & can edit summary
        $this->actingAs($this->platformAdmin)
            ->post("/admin/sellers/{$this->demoShop->id}/view")
            ->assertRedirect();

        $viewAsRes = $this->actingAs($this->platformAdmin)
            ->get("/messages/inbox?c={$conv->id}");
        $viewAsRes->assertStatus(200);
        $viewAsProps = $viewAsRes->original->getData()['page']['props'];
        $this->assertTrue($viewAsProps['selected']['ai_run_trace']['is_full']);
        $this->assertSame(840, $viewAsProps['selected']['ai_run_trace']['latency_ms']);
        $this->assertArrayHasKey('understanding_json', $viewAsProps['selected']['ai_run_trace']);
        $this->assertArrayHasKey('cost_bdt', $viewAsProps['selected']['ai_run_trace']);

        // 3. Second seller CANNOT access Demo Shop's conversation controls (403!)
        $this->actingAs($this->otherSeller)
            ->post("/messages/conversations/{$conv->id}/summary", ['summary_text' => 'hack'])
            ->assertStatus(403);
        $this->actingAs($this->otherSeller)
            ->post("/messages/conversations/{$conv->id}/note", ['note' => 'hack'])
            ->assertStatus(403);
        $this->actingAs($this->otherSeller)
            ->post("/messages/conversations/{$conv->id}/ai-mode", ['ai_mode_override' => 'off'])
            ->assertStatus(403);
    }

    public function test_handoff_queue_claim_resolve_and_teach_the_ai_reindexes_knowledge(): void
    {
        $this->bindStubGraph();
        app(SellerAiSettingsService::class)->setPipelineMode($this->demoShop->id, SellerSetting::PIPELINE_AI_FIRST);
        SellerSetting::where('business_id', $this->demoShop->id)->update(['ai_mode' => 'auto']);

        // Fake LLM returns refund intent so PolicyEngine triggers hard_handoff
        $this->bindFakeLlm(function (LLMRequest $req) {
            $payload = [
                'language' => 'banglish',
                'normalized_text' => 'refund chai',
                'intents' => ['return_refund'],
                'sentiment' => 'calm',
                'is_follow_up_to_previous' => false,
                'risk_flags' => ['refund'],
                'wants_human' => false,
                'needs_clarification' => false,
                'confidence' => 0.96,
                'entities' => [],
                'product_refs' => [],
            ];

            return new LLMResponse(
                ok: true,
                provider: 'gemini',
                model: 'gemini-3.5-flash-lite',
                text: json_encode($payload),
                json: $payload,
            );
        });

        $exit = Artisan::call('ai:simulate-inbound', [
            '--business' => $this->demoShop->id,
            '--contact' => '[AI-TEST] Refund Buyer',
            '--text' => 'refund chai',
            '--sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $handoff = Handoff::forBusiness($this->demoShop->id)->latest('id')->first();
        $this->assertNotNull($handoff);
        $this->assertSame('refund', $handoff->reason_code);
        $this->assertNotNull($handoff->sla_due_at);

        // Handoffs page renders for seller with the open handoff
        $page = $this->actingAs($this->demoSeller)->get('/messages/handoffs');
        $page->assertStatus(200);
        $props = $page->original->getData()['page']['props'];
        $this->assertSame('handoffs', $props['initialView']);
        $this->assertNotEmpty($props['handoffs']);

        // Second seller cannot claim or resolve Demo Shop's handoff
        $this->actingAs($this->otherSeller)
            ->post("/messages/handoffs/{$handoff->id}/claim")
            ->assertStatus(403);

        // Demo seller claims, then resolves with Teach the AI
        $this->actingAs($this->demoSeller)
            ->post("/messages/handoffs/{$handoff->id}/claim")
            ->assertRedirect();
        $this->assertSame('claimed', $handoff->fresh()->status);

        $this->actingAs($this->demoSeller)
            ->post("/messages/handoffs/{$handoff->id}/resolve", [
                'resolution_note' => 'Unused items can be refunded via bKash within 7 days.',
                'teach_ai' => true,
                'teach_question' => 'refund policy koto din',
                'teach_answer' => 'Unused items can be refunded via bKash within 7 days with invoice.',
            ])
            ->assertRedirect();

        $this->assertSame('resolved', $handoff->fresh()->status);
        $this->assertDatabaseHas('knowledge_entries', [
            'business_id' => $this->demoShop->id,
            'title' => 'refund policy koto din',
        ]);
        $this->assertTrue(
            KnowledgeChunk::forBusiness($this->demoShop->id)
                ->where('source_type', 'knowledge_entry')
                ->where('content', 'like', '%bKash within 7 days%')
                ->exists()
        );
    }

    public function test_ai_activity_draft_edit_reject_stock0_guard_and_persistent_dismiss(): void
    {
        $this->bindStubGraph();
        $oosProduct = Product::create([
            'business_id' => $this->demoShop->id,
            'name' => 'Sold Out Saree',
            'sku' => 'SO-01',
            'price' => 2200,
            'stock_qty' => 0,
            'reserved_qty' => 0,
        ]);
        $conv = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => 'psid-act-1',
            'customer_name' => '[AI-TEST] Activity Buyer',
            'customer_phone' => '01712345678',
            'product_id' => $oosProduct->id,
            'last_message_at' => now(),
        ]);

        $orderDraft = ChatMessage::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Order summary for Sold Out Saree',
            'status' => 'draft',
            'meta' => ['kind' => 'order_summary', 'product_id' => $oosProduct->id, 'qty' => 1, 'unit_price' => 2200, 'delivery' => 60, 'total' => 2260],
        ]);
        $textDraft = ChatMessage::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Original AI reply',
            'status' => 'draft',
        ]);
        $rejectDraft = ChatMessage::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Draft to reject',
            'status' => 'draft',
        ]);
        $proposal = AiRuleProposal::create([
            'business_id' => $this->demoShop->id,
            'title' => 'Delivery question rule',
            'detail' => 'Customer asked delivery charge',
            'rule_data' => ['customer_message' => 'delivery koto?', 'edited_body' => '60 tk'],
            'status' => 'pending',
        ]);

        // Activity page includes product.available = 0 for stock-0 guard & shows pending proposal
        $res = $this->actingAs($this->demoSeller)->get('/messages/activity');
        $res->assertStatus(200);
        $props = $res->original->getData()['page']['props'];
        $orderRow = collect($props['draftQueue'])->firstWhere('id', $orderDraft->id);
        $this->assertSame(0, $orderRow['product']['available']);
        $this->assertCount(1, $props['suggestedRules']);

        // Approving stock-0 order draft is refused by server
        $this->actingAs($this->demoSeller)
            ->post("/messages/drafts/{$orderDraft->id}/approve")
            ->assertRedirect();
        $this->assertSame('draft', $orderDraft->fresh()->status);

        // Editing & approving normal draft persists edited text
        $this->actingAs($this->demoSeller)
            ->post("/messages/drafts/{$textDraft->id}/approve", ['body' => 'Edited seller reply'])
            ->assertRedirect();
        $this->assertSame('sent', $textDraft->fresh()->status);
        $this->assertSame('Edited seller reply', $textDraft->fresh()->body);

        // Rejecting draft marks rejected
        $this->actingAs($this->demoSeller)
            ->post("/messages/drafts/{$rejectDraft->id}/reject")
            ->assertRedirect();
        $this->assertSame('rejected', $rejectDraft->fresh()->status);

        // Second seller cannot dismiss Demo Shop's proposal
        $this->actingAs($this->otherSeller)
            ->post("/settings/ai-proposals/{$proposal->id}/dismiss")
            ->assertStatus(403);

        // Dismiss persists server-side across reload
        $this->actingAs($this->demoSeller)
            ->post("/settings/ai-proposals/{$proposal->id}/dismiss")
            ->assertRedirect();
        $this->assertNotNull($proposal->fresh()->dismissed_at);

        $resAfter = $this->actingAs($this->demoSeller)->get('/messages/activity');
        $propsAfter = $resAfter->original->getData()['page']['props'];
        $this->assertFalse(collect($propsAfter['suggestedRules'])->contains('id', $proposal->id));
    }

    public function test_structured_business_hours_disclosure_policy_editor_and_post_mapping(): void
    {
        $prod = Product::create([
            'business_id' => $this->demoShop->id,
            'name' => 'Premium Linen Shirt',
            'sku' => 'PLS-9',
            'price' => 1290,
            'stock_qty' => 8,
            'reserved_qty' => 0,
        ]);

        // 1. Save structured business hours (Sun-Thu 10:00-20:00, Fri/Sat closed), tone, disclosure ON
        $this->actingAs($this->demoSeller)
            ->post('/settings/ai-reply', [
                'facebook' => 'auto',
                'whatsapp' => 'draft',
                'instagram' => 'draft',
                'comment' => 'draft',
                'working_hours' => '10 AM - 8 PM',
                'tone' => 'professional',
                'languages' => ['bn', 'banglish'],
                'outside_hours_action' => 'holding_reply',
                'handoff_sla_minutes' => 20,
                'ai_disclosure_enabled' => true,
                'business_hours' => [
                    'sun' => ['open' => true, 'start' => '10:00', 'end' => '20:00'],
                    'mon' => ['open' => true, 'start' => '10:00', 'end' => '20:00'],
                    'tue' => ['open' => true, 'start' => '10:00', 'end' => '20:00'],
                    'wed' => ['open' => true, 'start' => '10:00', 'end' => '20:00'],
                    'thu' => ['open' => true, 'start' => '10:00', 'end' => '20:00'],
                    'fri' => ['open' => false, 'start' => '10:00', 'end' => '20:00'],
                    'sat' => ['open' => false, 'start' => '10:00', 'end' => '20:00'],
                ],
            ])
            ->assertRedirect();

        $ss = SellerSetting::forBusiness($this->demoShop->id)->firstOrFail();
        $this->assertSame('professional', $ss->tone);
        $this->assertTrue((bool) $ss->ai_disclosure_enabled);
        $this->assertSame(20, (int) $ss->handoff_sla_minutes);

        $policyEngine = app(PolicyEngine::class);
        // Monday 15:00 Dhaka = OPEN
        $this->assertTrue($policyEngine->isWithinBusinessHours($this->demoShop->id, $ss, Carbon::parse('2026-12-21 15:00:00', 'Asia/Dhaka')));
        // Monday 22:00 Dhaka = CLOSED
        $this->assertFalse($policyEngine->isWithinBusinessHours($this->demoShop->id, $ss, Carbon::parse('2026-12-21 22:00:00', 'Asia/Dhaka')));
        // Friday 15:00 Dhaka = CLOSED
        $this->assertFalse($policyEngine->isWithinBusinessHours($this->demoShop->id, $ss, Carbon::parse('2026-12-25 15:00:00', 'Asia/Dhaka')));

        // 2. Policy editor updates delivery charge -> GetDeliveryInfoTool returns new value!
        $this->actingAs($this->demoSeller)
            ->post('/settings/ai-policies', [
                'type' => 'delivery',
                'title' => 'Delivery Charge Policy',
                'content' => 'Inside Dhaka 75 taka, outside Dhaka 145 taka.',
                'inside_dhaka' => 75,
                'outside_dhaka' => 145,
                'is_active' => true,
            ])
            ->assertRedirect();

        $toolRes = app(GetDeliveryInfoTool::class)->execute($this->demoShop->id, ['area' => 'Mirpur, Dhaka']);
        $this->assertSame(75.0, (float) $toolRes['inside_dhaka_charge']);
        $this->assertSame(145.0, (float) $toolRes['outside_dhaka_charge']);
        $this->assertSame(75.0, (float) $toolRes['applicable_charge']);

        // 3. Post mapping saves & cross-tenant product ID blocked (403)
        $this->actingAs($this->otherSeller)
            ->post('/settings/ai-post-mappings', ['post_id' => 'post_cross_1', 'product_id' => $prod->id])
            ->assertStatus(403);

        ContextSource::create([
            'business_id' => $this->demoShop->id,
            'source_type' => 'post_unmapped',
            'external_ref' => 'post_998877',
            'product_id' => null,
            'captured_at' => now(),
        ]);
        $this->actingAs($this->demoSeller)
            ->post('/settings/ai-post-mappings', ['post_id' => 'post_998877', 'product_id' => $prod->id])
            ->assertRedirect();

        $this->assertContains('post_998877', (array) $prod->fresh()->post_ids);
        $this->assertSame($prod->id, (int) ContextSource::where('external_ref', 'post_998877')->value('product_id'));

        // Next DM from post_998877 with "eta ache?" resolves Premium Linen Shirt!
        $this->bindStubGraph();
        app(SellerAiSettingsService::class)->setPipelineMode($this->demoShop->id, SellerSetting::PIPELINE_AI_FIRST);
        $ss->business_hours_json = []; // open now regardless of test clock
        $ss->save();

        $this->bindFakeLlm(function (LLMRequest $req, string $kind, int $call) {
            if ($call === 1) {
                $u = [
                    'language' => 'banglish',
                    'normalized_text' => 'eta ache?',
                    'intents' => ['stock'],
                    'sentiment' => 'calm',
                    'is_follow_up_to_previous' => false,
                    'risk_flags' => [],
                    'wants_human' => false,
                    'needs_clarification' => false,
                    'confidence' => 0.9,
                    'entities' => [],
                    'product_refs' => [],
                ];

                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-3.5-flash-lite', text: json_encode($u), json: $u);
            }
            $r = ['action' => 'reply', 'text' => 'Ji bhai, Premium Linen Shirt stock e ache, dam 1290 taka.'];

            return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-3.5-flash-lite', text: json_encode($r), json: $r);
        });

        Artisan::call('ai:simulate-inbound', [
            '--business' => $this->demoShop->id,
            '--contact' => '[AI-TEST] Post DM Buyer',
            '--text' => 'eta ache?',
            '--post-id' => 'post_998877',
            '--sync' => true,
        ]);

        $run = AiRun::forBusiness($this->demoShop->id)->latest('id')->first();
        $this->assertNotNull($run);
        $this->assertSame($prod->id, (int) ($run->understanding_json['resolved_product_id'] ?? 0));
        // AI disclosure line appended on first reply because ai_disclosure_enabled = true!
        $this->assertStringContainsString('(Automated shop assistant)', (string) $run->draft_text);
    }

    public function test_admin_pipeline_switch_force_legacy_within_one_request_and_budget_cap_holding_reply(): void
    {
        // Seller cannot touch admin-only pipeline routes (403)
        $this->actingAs($this->demoSeller)
            ->post("/admin/settings/ai-integration/seller/{$this->demoShop->id}/pipeline-mode", [
                'mode' => 'ai_first',
                'confirmed' => true,
            ])
            ->assertStatus(403);

        $this->actingAs($this->demoSeller)
            ->post('/admin/settings/ai-integration/force-legacy', [
                'enabled' => true,
                'confirmed' => true,
            ])
            ->assertStatus(403);

        // Confirmation required on pipeline mode switch
        $this->actingAs($this->platformAdmin)
            ->post("/admin/settings/ai-integration/seller/{$this->demoShop->id}/pipeline-mode", [
                'mode' => 'ai_first',
                'confirmed' => false,
            ])
            ->assertSessionHasErrors('confirmed');

        // Confirmed switch succeeds & writes audit log
        $this->actingAs($this->platformAdmin)
            ->post("/admin/settings/ai-integration/seller/{$this->demoShop->id}/pipeline-mode", [
                'mode' => 'ai_first',
                'confirmed' => true,
            ])
            ->assertRedirect();

        $svc = app(SellerAiSettingsService::class);
        $this->assertSame('ai_first', $svc->pipelineMode($this->demoShop->id));
        $this->assertDatabaseHas('ai_audit_logs', [
            'business_id' => $this->demoShop->id,
            'action' => 'pipeline_mode_changed',
            'from_value' => 'legacy',
            'to_value' => 'ai_first',
        ]);

        // Global emergency switch: "Force legacy for all shops" takes effect IMMEDIATELY within ONE request!
        $this->actingAs($this->platformAdmin)
            ->post('/admin/settings/ai-integration/force-legacy', [
                'enabled' => true,
                'confirmed' => true,
            ])
            ->assertRedirect();

        $this->assertTrue($svc->isForceLegacyAll());
        $this->assertSame('legacy', $svc->pipelineMode($this->demoShop->id));
        $this->assertSame('ai_first', $svc->rawPipelineMode($this->demoShop->id));
        $this->assertDatabaseHas('ai_audit_logs', [
            'action' => 'force_legacy_toggled',
            'from_value' => 'off',
            'to_value' => 'on',
        ]);

        // Flip back -> restores ai_first immediately
        $this->actingAs($this->platformAdmin)
            ->post('/admin/settings/ai-integration/force-legacy', [
                'enabled' => false,
                'confirmed' => true,
            ])
            ->assertRedirect();
        $this->assertSame('ai_first', $svc->pipelineMode($this->demoShop->id));

        // Tiny daily budget cap -> stops LLM calls, STILL produces holding reply + alert notification!
        $this->actingAs($this->platformAdmin)
            ->post("/admin/settings/ai-integration/seller/{$this->demoShop->id}/controls", [
                'daily_llm_cap' => 1,
                'shadow_generate_replies' => false,
            ])
            ->assertRedirect();

        UsageMeter::create([
            'business_id' => $this->demoShop->id,
            'period_date' => Carbon::now('Asia/Dhaka')->toDateString(),
            'ai_runs_count' => 1,
        ]);
        SellerSetting::where('business_id', $this->demoShop->id)->update(['ai_mode' => 'auto']);

        $this->bindStubGraph();
        $llmCalled = false;
        $this->bindFakeLlm(function (LLMRequest $req) use (&$llmCalled) {
            $llmCalled = true;

            return new LLMResponse(ok: true, provider: 'gemini', model: 'fake', text: 'should not run');
        });

        $conv = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => 'psid-cap-1',
            'customer_name' => '[AI-TEST] Budget Cap Customer',
            'last_message_at' => now(),
            'last_inbound_at' => now(),
            'window_expires_at' => now()->addHours(24),
        ]);
        $in = ChatMessage::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Price koto?',
            'status' => 'sent',
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $in->id);
        $this->assertNotNull($run);
        $this->assertFalse($llmCalled, 'LLM must NOT be called once daily budget cap is reached');
        $this->assertSame(4, (int) $run->fallback_level);
        $this->assertNotEmpty($run->draft_text);
        $this->assertDatabaseHas('app_notifications', [
            'business_id' => $this->demoShop->id,
            'kind' => 'ai_budget_cap',
        ]);
    }

    public function test_meta_compliance_signed_request_valid_invalid_replayed_deletion_and_order_retention(): void
    {
        $extUser = 'meta-asid-555001';
        $conv = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => $extUser,
            'customer_name' => 'Privacy Test Buyer',
            'customer_phone' => '01799998888',
            'customer_address' => 'House 12, Uttara',
            'last_message_at' => now(),
        ]);
        $msg = ChatMessage::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'My secret address is House 12',
            'normalized_text' => 'my secret address is house 12',
            'status' => 'sent',
        ]);
        ConversationSummary::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'version' => 1,
            'summary_json_enc' => ['summary' => 'Buyer asked about shirt'],
            'turn_count' => 1,
        ]);
        $run = AiRun::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $msg->id,
            'pipeline_mode' => 'ai_first',
            'context_snapshot_enc' => ['sections' => ['contact' => '01799998888']],
            'understanding_json' => ['entities' => ['phone' => '01799998888']],
            'final_action' => 'sent',
        ]);
        KnowledgeEntry::create([
            'business_id' => $this->demoShop->id,
            'title' => "Note for {$extUser}",
            'body' => "Contact {$extUser} prefers evening delivery",
        ]);
        WebhookEvent::create([
            'provider' => 'meta',
            'event_id' => 'evt-meta-del-1',
            'event_type' => 'message.received',
            'business_id' => $this->demoShop->id,
            'payload_enc' => ['sender' => ['id' => $extUser], 'text' => 'hello'],
            'status' => 'processed',
            'received_at' => now(),
        ]);
        // Order MUST be retained untouched per law/accounting!
        $order = Order::create([
            'business_id' => $this->demoShop->id,
            'invoice_no' => 'INV-META-RET-1',
            'customer_name' => 'Privacy Test Buyer',
            'customer_phone' => '01799998888',
            'customer_address' => 'House 12, Uttara',
            'status' => 'Delivered',
            'source' => 'FB',
            'subtotal' => 1200,
            'delivery_charge' => 60,
            'grand_total' => 1260,
        ]);

        // 1. Fail-closed when no app secret configured
        $this->postJson('/api/meta/data-deletion', ['signed_request' => 'abc.def'])
            ->assertStatus(503);

        // Configure encrypted Meta App Secret
        $secret = 'test-meta-app-secret-value-123456';
        app(SettingsService::class)->set('meta.app_secret_enc', MetaGraphService::encrypt($secret));

        $compliance = app(MetaComplianceService::class);
        $validSr = $compliance->buildSignedRequest(['user_id' => $extUser], $secret);
        $invalidSr = 'BADSIG'.substr($validSr, 6);

        // 2. Invalid signature rejected (403)
        $this->postJson('/api/meta/data-deletion', ['signed_request' => $invalidSr])
            ->assertStatus(403);

        // 3. Valid signed_request succeeds and returns {url, confirmation_code}
        $ok = $this->postJson('/api/meta/data-deletion', ['signed_request' => $validSr]);
        $ok->assertStatus(200)->assertJsonStructure(['url', 'confirmation_code']);
        $code = (string) $ok->json('confirmation_code');
        $this->assertStringStartsWith('DEL-', $code);

        // Status lookup page works publicly & mentions retained orders without PII
        $statusPage = $this->get("/meta/data-deletion/{$code}");
        $statusPage->assertStatus(200);
        $statusPage->assertSee($code);
        $statusPage->assertDontSee('01799998888');

        // 4. Replayed identical signed_request rejected (409)
        $this->postJson('/api/meta/data-deletion', ['signed_request' => $validSr])
            ->assertStatus(409)
            ->assertJson(['error' => 'replayed_request']);

        // 5. Verify deletion removed/anonymized all listed data AND kept orders!
        $this->assertDatabaseMissing('conversation_summaries', ['conversation_id' => $conv->id]);
        $this->assertNull($run->fresh()->context_snapshot_enc);
        $this->assertDatabaseMissing('knowledge_entries', ['title' => "Note for {$extUser}"]);
        $this->assertSame(['redacted' => true, 'confirmation_code' => $code], WebhookEvent::where('event_id', 'evt-meta-del-1')->first()->payload_enc);
        $this->assertSame('Deleted User', $conv->fresh()->customer_name);
        $this->assertNull($conv->fresh()->customer_phone);
        $this->assertSame('[deleted]', $msg->fresh()->body);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'invoice_no' => 'INV-META-RET-1']);

        // 6. Deauthorize callback works and marks matching connection disconnected
        $conn = ChannelConnection::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => 'deauth-user-77',
            'status' => 'connected',
        ]);
        $deauthSr = $compliance->buildSignedRequest(['user_id' => 'deauth-user-77'], $secret);
        $this->postJson('/api/meta/deauthorize', ['signed_request' => $deauthSr])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'deauthorized']);
        $this->assertSame('disconnected', $conn->fresh()->status);

        // Privacy policy page renders 200
        $this->get('/privacy-policy')->assertStatus(200);
    }

    public function test_simulate_commands_refuse_in_production_and_on_non_demo_shops_and_never_print_secrets(): void
    {
        $secret = 'super-secret-meta-key-never-print-987654';
        app(SettingsService::class)->set('meta.app_secret_enc', MetaGraphService::encrypt($secret));

        // 1. Refuse non-Demo, non-[AI-TEST] shop
        $exitOther = Artisan::call('ai:simulate-inbound', [
            '--business' => $this->otherShop->id,
            '--contact' => 'Buyer',
            '--text' => 'hello',
        ]);
        $this->assertSame(1, $exitOther);
        $this->assertStringContainsString('REFUSED', Artisan::output());

        $exitMetaOther = Artisan::call('ai:simulate-meta-deletion', [
            '--business' => $this->otherShop->id,
            '--user-id' => 'u-1',
        ]);
        $this->assertSame(1, $exitMetaOther);
        $this->assertStringContainsString('REFUSED', Artisan::output());

        // 2. Refuse in APP_ENV=production
        $prevEnv = config('app.env');
        config(['app.env' => 'production']);
        try {
            $exitProd = Artisan::call('ai:simulate-inbound', [
                '--business' => $this->demoShop->id,
                '--contact' => 'Buyer',
                '--text' => 'hello',
            ]);
            $this->assertSame(1, $exitProd);

            $exitMetaProd = Artisan::call('ai:simulate-meta-deletion', [
                '--business' => $this->demoShop->id,
                '--user-id' => 'u-1',
            ]);
            $this->assertSame(1, $exitMetaProd);
        } finally {
            config(['app.env' => $prevEnv]);
        }

        // 3. Valid simulate-meta-deletion on Demo Shop succeeds & NEVER prints the secret
        $exitMetaOk = Artisan::call('ai:simulate-meta-deletion', [
            '--business' => $this->demoShop->id,
            '--user-id' => 'ai-test-meta-user-99',
            '--replay' => true,
        ]);
        $this->assertSame(0, $exitMetaOk);
        $out = Artisan::output();
        $this->assertStringNotContainsString($secret, $out);
        $parsed = json_decode($out, true);
        $this->assertSame(200, $parsed['first_attempt']['http_status']);
        $this->assertSame(409, $parsed['replay_attempt']['http_status']);
    }

    public function test_missing_column_resilience_settings_and_inbox_do_not_500(): void
    {
        // Drop Phase 5 additive tables/columns in SQLite test DB to simulate deploying code before migrations!
        Schema::dropIfExists('ai_audit_logs');
        Schema::dropIfExists('data_deletion_requests');
        Schema::table('conversations', function ($t) {
            if (Schema::hasColumn('conversations', 'ai_mode_override')) {
                $t->dropColumn('ai_mode_override');
            }
        });
        Schema::table('ai_rule_proposals', function ($t) {
            if (Schema::hasColumn('ai_rule_proposals', 'dismissed_at')) {
                $t->dropColumn('dismissed_at');
            }
        });
        Schema::table('seller_settings', function ($t) {
            $cols = array_values(array_filter(
                ['ai_disclosure_enabled', 'daily_llm_cap', 'channel_modes_json'],
                fn ($c) => Schema::hasColumn('seller_settings', $c)
            ));
            if ($cols !== []) {
                $t->dropColumn($cols);
            }
        });
        SchemaGuard::reset();
        try {
            $this->actingAs($this->demoSeller)->get('/settings?group=ai')->assertStatus(200);
            $this->actingAs($this->demoSeller)->get('/messages/inbox')->assertStatus(200);
            $this->actingAs($this->demoSeller)->get('/messages/activity')->assertStatus(200);
            $this->actingAs($this->platformAdmin)->get('/settings?group=platform_ai')->assertStatus(200);
        } finally {
            SchemaGuard::reset();
        }
    }
}
