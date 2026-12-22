<?php

namespace Tests\Feature;

use App\Models\AiRun;
use App\Models\AppNotification;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Policy;
use App\Models\SellerSetting;
use App\Models\UsageMeter;
use App\Models\User;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class Phase6L7AndFallbackTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Services\Ai\SchemaGuard::reset();

        $this->shop = Business::create([
            'public_id' => 'p6-shop-a',
            'name' => 'Demo Shop',
            'owner_name' => 'Seller A',
            'phone' => '01711000001',
            'status' => 'approved',
            'approved_at' => now(),
        ]);

        $this->seller = User::factory()->create([
            'business_id' => $this->shop->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        $this->admin = User::factory()->create([
            'business_id' => null,
            'is_owner' => false,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);

        \App\Models\Storefront::create([
            'business_id' => $this->shop->id,
            'subdomain' => 'demo-shop-p6',
            'status' => 'published',
            'published_at' => now(),
        ]);

        SellerSetting::create([
            'business_id' => $this->shop->id,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
            'ai_mode' => 'draft',
            'tone' => 'friendly',
            'daily_llm_cap' => 0,
            'shadow_generate_replies' => true,
        ]);

        app(SettingsService::class)->set('ai.integration', [
            'enabled' => true,
            'light_model' => 'gemini-flash-lite-latest',
            'heavy_model' => 'gemini-4-hydrogen',
            'embedding_model' => 'gemini-embedding-001',
        ]);
        app(SettingsService::class)->set("ai.{$this->shop->id}.autonomy", [
            'facebook' => 'draft',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'comment' => 'draft',
        ]);
    }

    private function bindFixtureLlm(callable $handler): void
    {
        $fake = new class($handler) implements LLMClient
        {
            public function __construct(private $handler) {}

            public function generateText(LLMRequest $req): LLMResponse
            {
                return ($this->handler)($req);
            }

            public function generateJson(LLMRequest $req): LLMResponse
            {
                return ($this->handler)($req);
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, text: 'voice text', provider: 'fixture', model: 'fixture');
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, text: 'image text', provider: 'fixture', model: 'fixture');
            }

            public function embedText(string $text, ?int $businessId = null): \App\Services\Ai\DTO\EmbeddingResponse
            {
                return new \App\Services\Ai\DTO\EmbeddingResponse(ok: true, model: 'fixture', vector: [0.5, 0.5, 0.5]);
            }
        };

        $this->app->instance(LLMClient::class, $fake);
    }

    private function seedDeliveryPolicy(float $inside = 75, float $outside = 145): void
    {
        Policy::create([
            'business_id' => $this->shop->id,
            'type' => 'delivery',
            'title' => 'Delivery Charge Policy',
            'content' => "Inside Dhaka {$inside} taka, outside Dhaka {$outside} taka. Express fee 200 taka.",
            'structured_json' => [
                'inside_dhaka' => $inside,
                'outside_dhaka' => $outside,
            ],
            'is_active' => true,
        ]);
    }

    public function test_delivery_question_after_policy_edit_answers_exact_numbers_in_bn_banglish_and_english(): void
    {
        $this->seedDeliveryPolicy(75, 145);

        $cases = [
            'bn' => [
                'question' => 'ডেলিভারি চার্জ কত টাকা?',
                'reply' => 'ঢাকার ভিতরে ডেলিভারি চার্জ ৭৫ টাকা এবং ঢাকার বাইরে ১৪৫ টাকা।',
                'expect_substrings' => ['৭৫', '১৪৫'],
            ],
            'banglish' => [
                'question' => 'vai delivery charge koto?',
                'reply' => 'Dhakar vitore delivery charge 75 taka ebong Dhakar baire 145 taka.',
                'expect_substrings' => ['75', '145'],
            ],
            'en' => [
                'question' => 'What is the delivery charge?',
                'reply' => 'Delivery charge is 75 tk inside Dhaka and 145 BDT outside Dhaka.',
                'expect_substrings' => ['75', '145'],
            ],
        ];

        foreach ($cases as $lang => $case) {
            $this->bindFixtureLlm(function (LLMRequest $req) use ($lang, $case) {
                if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                    return new LLMResponse(
                        ok: true,
                        text: '{}',
                        json: [
                            'intents' => ['delivery'],
                            'language' => $lang,
                            'normalized_text' => $case['question'],
                            'product_refs' => [],
                            'sentiment' => 'calm',
                            'confidence' => 0.96,
                            'entities' => [
                                'size' => null, 'color' => null, 'quantity' => null, 'phone' => null,
                                'address' => null, 'area' => null, 'order_id' => null, 'budget' => null,
                            ],
                            'topic_changed' => false,
                            'customer_changed_mind' => false,
                            'needs_clarification' => false,
                            'clarification_question' => null,
                            'wants_human' => false,
                            'is_follow_up_to_previous' => false,
                            'refers_to_message_id' => null,
                            'risk_flags' => [],
                            'reasoning_notes' => 'fixture',
                        ],
                        provider: 'fixture',
                        model: 'fixture-light',
                        inputTokens: 80,
                        outputTokens: 30,
                    );
                }

                return new LLMResponse(
                    ok: true,
                    text: $case['reply'],
                    json: ['action' => 'reply', 'text' => $case['reply'], 'quick_replies' => []],
                    provider: 'fixture',
                    model: 'fixture-light',
                    inputTokens: 120,
                    outputTokens: 40,
                );
            });

            $conv = Conversation::create([
                'business_id' => $this->shop->id,
                'channel' => 'facebook',
                'external_id' => 'p6_l7_'.$lang,
                'customer_name' => '[AI-TEST] Customer '.$lang,
                'window_expires_at' => now()->addHours(20),
                'last_inbound_at' => now(),
                'last_message_at' => now(),
            ]);

            $msg = ChatMessage::create([
                'business_id' => $this->shop->id,
                'conversation_id' => $conv->id,
                'direction' => 'in',
                'sender' => 'customer',
                'body' => $case['question'],
                'status' => 'sent',
            ]);

            $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
            $this->assertNotNull($run, "Run failed for {$lang}");
            $this->assertSame(1, (int) $run->fallback_level, "Expected L1 for {$lang}, got L{$run->fallback_level}: ".json_encode($run->validator_result_json));
            $this->assertSame('draft', (string) $run->final_action);
            $this->assertTrue((bool) ($run->validator_result_json['validator']['passed'] ?? false));
            foreach ($case['expect_substrings'] as $sub) {
                $this->assertStringContainsString($sub, (string) $run->draft_text);
            }
        }
    }

    public function test_validator_accepts_equivalent_number_formats_and_policy_tool_figures(): void
    {
        $validator = app(ReplyValidator::class);
        $toolTraces = [
            [
                'tool' => 'GetDeliveryInfoTool',
                'ok' => true,
                'result' => [
                    'business_id' => $this->shop->id,
                    'inside_dhaka_charge' => 75.0,
                    'outside_dhaka_charge' => 145.0,
                    'free_delivery_min_order' => 0.0,
                    'delivery_policy_note' => 'Express courier 200 taka',
                ],
            ],
            [
                'tool' => 'GetShopPolicyTool',
                'ok' => true,
                'result' => [
                    'business_id' => $this->shop->id,
                    'policies' => [
                        ['id' => 1, 'type' => 'delivery', 'title' => 'Delivery', 'content' => 'Express fee 200 taka, urgent 250 টাকা'],
                    ],
                    'knowledge_entries' => [],
                ],
            ],
        ];

        $formats = [
            ['bn', 'ঢাকার ভিতরে ৭৫ টাকা আর বাইরে ১৪৫ টাকা।'],
            ['bn', 'ডেলিভারি চার্জ ৳৭৫ (ঢাকা) এবং ৳১৪৫ (বাইরে)।'],
            ['bn', 'ডেলিভারি চার্জ ৭৫ এবং জরুরি ২৫০ টাকা।'],
            ['banglish', 'Dhakar vitore 75 taka ar baire 145 taka, express 200 tk.'],
            ['en', 'Delivery is 75 BDT inside Dhaka and 145 taka outside Dhaka.'],
            ['en', 'Inside Dhaka 75 tk, outside Dhaka 145 tk, express 200 BDT.'],
        ];

        foreach ($formats as [$lang, $text]) {
            $res = $validator->validate($this->shop->id, $text, ['language' => $lang], $toolTraces, []);
            $this->assertTrue($res['passed'], "Validator failed for [{$lang}] {$text}: ".implode(',', $res['violations']));
        }

        // Fabricated figure MUST still be rejected!
        $bad = $validator->validate($this->shop->id, 'Dhakar vitore 999 taka delivery charge.', ['language' => 'banglish'], $toolTraces, []);
        $this->assertFalse($bad['passed']);
        $this->assertContains('ungrounded_money_figure:999', $bad['violations']);
    }

    public function test_explicit_zero_seller_cap_overrides_stale_cached_behavior_cap(): void
    {
        $this->seedDeliveryPolicy(75, 145);

        // Simulate stale cached ai.{biz}.behavior cap=1 while seller_settings.daily_llm_cap is explicitly 0 (unlimited)
        app(SettingsService::class)->set("ai.{$this->shop->id}.behavior", ['daily_llm_cap' => 1]);
        UsageMeter::where('business_id', $this->shop->id)->delete();
        UsageMeter::create([
            'business_id' => $this->shop->id,
            'period_date' => Carbon::now('Asia/Dhaka')->toDateString(),
            'ai_runs_count' => 10,
        ]);

        $budget = app(\App\Services\Ai\UsageMeterService::class)->checkBudget($this->shop->id);
        $this->assertTrue($budget['allowed'], 'Explicit seller_settings.daily_llm_cap=0 must not be blocked by stale ai.{biz}.behavior');
    }

    public function test_leaked_budget_cap_records_budget_cap_fallback_reason_fires_alert_and_shows_in_trace_and_shadow_report(): void
    {
        SellerSetting::where('business_id', $this->shop->id)->update(['daily_llm_cap' => 1]);
        UsageMeter::where('business_id', $this->shop->id)->delete();
        UsageMeter::create([
            'business_id' => $this->shop->id,
            'period_date' => Carbon::now('Asia/Dhaka')->toDateString(),
            'ai_runs_count' => 5,
        ]);

        $conv = Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => 'facebook',
            'external_id' => 'p6_cap_conv',
            'customer_name' => '[AI-TEST] Cap Customer',
            'window_expires_at' => now()->addHours(20),
            'last_inbound_at' => now(),
            'last_message_at' => now(),
        ]);

        $msg = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'delivery charge koto?',
            'status' => 'sent',
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $this->assertNotNull($run);
        $this->assertSame(4, (int) $run->fallback_level);
        $this->assertSame('budget_cap', $run->validator_result_json['fallback_reason'] ?? null);
        $this->assertSame(0, (int) $run->input_tokens);

        $this->assertTrue(
            AppNotification::where('business_id', $this->shop->id)->where('kind', 'ai_budget_cap')->exists(),
            'Expected ai_budget_cap notification alert'
        );

        // Admin Inbox AI Run Trace (in view-as-seller mode) exposes fallback_reason
        $resp = $this->actingAs($this->admin)
            ->withSession([
                'view_as.business_id' => $this->shop->id,
                'view_as.admin_id' => $this->admin->id,
                'view_as.started_at' => time(),
            ])
            ->get('/messages/inbox?c='.$conv->id);
        $resp->assertOk();
        $props = $resp->viewData('page')['props'];
        $this->assertSame('budget_cap', $props['selected']['ai_run_trace']['fallback_reason'] ?? null);

        // Seller Inbox simple AI Run Trace also exposes fallback_reason
        $sellerResp = $this->actingAs($this->seller)->get('/messages/inbox?c='.$conv->id);
        $sellerResp->assertOk();
        $sellerProps = $sellerResp->viewData('page')['props'];
        $this->assertSame('budget_cap', $sellerProps['selected']['ai_run_trace']['fallback_reason'] ?? null);

        // ai:shadow-report surfaces fallback_reason in both text and CSV
        $exit = Artisan::call('ai:shadow-report', ['--business' => $this->shop->id, '--days' => 1]);
        $this->assertSame(0, $exit);
        $out = Artisan::output();
        $this->assertStringContainsString('budget_cap', $out);

        Artisan::call('ai:shadow-report', ['--business' => $this->shop->id, '--days' => 1, '--format' => 'csv']);
        $csvOut = Artisan::output();
        $this->assertStringContainsString('fallback_reason', $csvOut);
        $this->assertStringContainsString('budget_cap', $csvOut);
    }

    public function test_level4_records_machine_readable_reasons_for_timeout_llm_error_and_validator_fail(): void
    {
        $scenarios = [
            'timeout' => ['error' => 'cURL error 28: Operation timed out', 'expected' => 'timeout'],
            'llm_error' => ['error' => 'http_503_provider_down', 'expected' => 'llm_error'],
        ];

        foreach ($scenarios as $key => $cfg) {
            $this->bindFixtureLlm(function (LLMRequest $req) use ($cfg) {
                if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                    return new LLMResponse(
                        ok: true,
                        text: '{}',
                        json: [
                            'intents' => ['delivery'],
                            'language' => 'banglish',
                            'normalized_text' => 'delivery charge koto?',
                            'product_refs' => [],
                            'sentiment' => 'calm',
                            'confidence' => 0.9,
                            'entities' => [
                                'size' => null, 'color' => null, 'quantity' => null, 'phone' => null,
                                'address' => null, 'area' => null, 'order_id' => null, 'budget' => null,
                            ],
                            'topic_changed' => false,
                            'customer_changed_mind' => false,
                            'needs_clarification' => false,
                            'clarification_question' => null,
                            'wants_human' => false,
                            'is_follow_up_to_previous' => false,
                            'refers_to_message_id' => null,
                            'risk_flags' => [],
                            'reasoning_notes' => 'fixture',
                        ],
                        provider: 'fixture',
                        model: 'fixture-light',
                    );
                }

                return new LLMResponse(ok: false, text: '', errorReason: $cfg['error'], provider: 'fixture', model: 'fixture-light');
            });

            $conv = Conversation::create([
                'business_id' => $this->shop->id,
                'channel' => 'facebook',
                'external_id' => 'p6_err_'.$key,
                'customer_name' => '[AI-TEST] '.$key,
                'window_expires_at' => now()->addHours(20),
                'last_inbound_at' => now(),
                'last_message_at' => now(),
            ]);
            $msg = ChatMessage::create([
                'business_id' => $this->shop->id,
                'conversation_id' => $conv->id,
                'direction' => 'in',
                'sender' => 'customer',
                'body' => 'delivery charge koto?',
                'status' => 'sent',
            ]);

            $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
            $this->assertNotNull($run);
            $this->assertSame(4, (int) $run->fallback_level);
            $this->assertSame($cfg['expected'], $run->validator_result_json['fallback_reason'] ?? null);
        }

        // Validator fail twice -> fallback_reason = validator_fail
        $this->bindFixtureLlm(function (LLMRequest $req) {
            if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                return new LLMResponse(
                    ok: true,
                    text: '{}',
                    json: [
                        'intents' => ['delivery'],
                        'language' => 'banglish',
                        'normalized_text' => 'delivery charge koto?',
                        'product_refs' => [],
                        'sentiment' => 'calm',
                        'confidence' => 0.95,
                        'entities' => [
                            'size' => null, 'color' => null, 'quantity' => null, 'phone' => null,
                            'address' => null, 'area' => null, 'order_id' => null, 'budget' => null,
                        ],
                        'topic_changed' => false,
                        'customer_changed_mind' => false,
                        'needs_clarification' => false,
                        'clarification_question' => null,
                        'wants_human' => false,
                        'is_follow_up_to_previous' => false,
                        'refers_to_message_id' => null,
                        'risk_flags' => [],
                        'reasoning_notes' => 'fixture',
                    ],
                    provider: 'fixture',
                    model: 'fixture-light',
                );
            }

            // Hallucinated delivery charge 9999 taka twice!
            return new LLMResponse(
                ok: true,
                text: 'Dhakar vitore 9999 taka.',
                json: ['action' => 'reply', 'text' => 'Dhakar vitore 9999 taka.', 'quick_replies' => []],
                provider: 'fixture',
                model: 'fixture-light',
            );
        });

        $convVal = Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => 'facebook',
            'external_id' => 'p6_err_val',
            'customer_name' => '[AI-TEST] val',
            'window_expires_at' => now()->addHours(20),
            'last_inbound_at' => now(),
            'last_message_at' => now(),
        ]);
        $msgVal = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $convVal->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'delivery charge koto?',
            'status' => 'sent',
        ]);

        $runVal = app(AiPipelineOrchestrator::class)->runForConversation($convVal->id, $msgVal->id);
        $this->assertNotNull($runVal);
        $this->assertSame(4, (int) $runVal->fallback_level);
        $this->assertSame('validator_fail', $runVal->validator_result_json['fallback_reason'] ?? null);
    }
}
