<?php

namespace App\Services\Ai\Pipeline;

use App\Jobs\Ai\RunAiPipelineJob;
use App\Jobs\Ai\UpdateConversationSummaryJob;
use App\Models\AiRun;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\SellerSetting;
use App\Services\Ai\AiAlertService;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\Ai\Tools\QuoteNegotiationTool;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\UsageMeterService;
use App\Services\SettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Full AI-first Messaging Pipeline Orchestrator (Phases 3 + 4).
 *
 * Modes (`seller_settings.ai_pipeline_mode`):
 *   - `legacy`:   100% bypassed (existing RuleBrainService runs unchanged).
 *   - `shadow`:   Legacy sends to customer; new pipeline runs full analysis +
 *                 optional reply generation/validation (`shadow_generate_replies`),
 *                 stores candidate reply strictly in `ai_runs.draft_text` with
 *                 `final_action='shadow'` — NEVER sends to customer.
 *   - `ai_first`: New pipeline owns the turn (legacy reply path is bypassed so
 *                 zero double replies occur). Runs PolicyEngine -> ReplyGenerator
 *                 -> ReplyValidator (regenerate once on failure) -> FallbackResponder
 *                 (5-level ZERO SILENCE guarantee) -> OutboundReplySender via WindowGuard,
 *                 committing negotiation steps ONLY after send succeeds.
 */
class AiPipelineOrchestrator
{
    public function __construct(
        private readonly SellerAiSettingsService $sellerSettings,
        private readonly SettingsService $settings,
        private readonly UsageMeterService $usage,
        private readonly MessageNormalizer $normalizer,
        private readonly ContextBuilder $contextBuilder,
        private readonly UnderstandingService $understanding,
        private readonly HybridRetriever $retriever,
        private readonly ToolRegistry $tools,
        private readonly ?ProductResolver $productResolver = null,
        private readonly ?PolicyEngine $policyEngine = null,
        private readonly ?ReplyGenerator $replyGenerator = null,
        private readonly ?ReplyValidator $replyValidator = null,
        private readonly ?FallbackResponder $fallbackResponder = null,
        private readonly ?HandoffService $handoffService = null,
        private readonly ?OutboundReplySender $outboundSender = null,
        private readonly ?QuoteNegotiationTool $quoteNegotiationTool = null,
    ) {}

    /**
     * Dispatch the debounced unique pipeline job ONLY for non-legacy shops.
     * Wrapped in try/catch so it can NEVER affect legacy intake or replies.
     */
    public function dispatchIfEnabled(Conversation $conversation, ?ChatMessage $incoming = null): bool
    {
        try {
            if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasTable('ai_runs')) {
                return false;
            }
            $biz = (int) $conversation->business_id;
            if ($biz <= 0 || $this->sellerSettings->isLegacy($biz)) {
                return false;
            }

            $delay = $this->debounceSeconds($biz);
            $job = RunAiPipelineJob::dispatch($conversation->id, $incoming?->id);
            if ($delay > 0) {
                $job->delay(now()->addSeconds($delay));
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('AI-first pipeline dispatch failed safely (legacy path unaffected)', [
                'conversation_id' => $conversation->id,
                'error_class' => get_class($e),
            ]);

            return false;
        }
    }

    public function debounceSeconds(int $businessId): int
    {
        $min = max(1, (int) config('ai_retrieval.debounce.min_seconds', 5));
        $max = max($min, (int) config('ai_retrieval.debounce.max_seconds', 10));
        $default = (int) config('ai_retrieval.debounce.default_seconds', 6);

        $behavior = (array) $this->settings->bizGet($businessId, "ai.{$businessId}.behavior", 'ai.behavior', []);
        $configured = isset($behavior['ai_first_debounce_seconds'])
            ? (int) $behavior['ai_first_debounce_seconds']
            : $default;

        return max($min, min($max, $configured));
    }

    public function runForConversation(int $conversationId, ?int $triggerMessageId = null): ?AiRun
    {
        if (! SchemaGuard::hasTable('ai_runs') || ! SchemaGuard::hasTable('seller_settings')) {
            return null;
        }

        try {
            $lock = Cache::lock('ai-pipeline-conv-'.$conversationId, 120);
            if (! $lock->acquire()) {
                // Another worker is currently finishing a turn on this conversation:
                // re-queue once (deduplicated by ShouldBeUniqueUntilProcessing) so
                // newly arrived messages are NEVER dropped. Never self-dispatch on
                // SyncQueue, which executes immediately in-stack and spins until
                // the lock expires (Q9-001).
                if (! (app('queue')->connection() instanceof \Illuminate\Queue\SyncQueue)) {
                    try {
                        RunAiPipelineJob::dispatch($conversationId, $triggerMessageId)
                            ->delay(now()->addSeconds(3));
                    } catch (\Throwable) {
                    }
                }

                return null;
            }
        } catch (\Throwable $lockErr) {
            // Cache/lock store failure must NEVER silently drop a turn!
            AiLog::warning('pipeline_cache_lock_unavailable', [
                'conversation_id' => $conversationId,
                'error_class' => get_class($lockErr),
            ]);
            $lock = null;
        }

        try {
            return $this->runLocked($conversationId, $triggerMessageId);
        } catch (\Throwable $e) {
            AiLog::error('pipeline_unexpected_exception', [
                'conversation_id' => $conversationId,
                'error_class' => get_class($e),
                'error_at' => basename($e->getFile()).':'.$e->getLine(),
            ]);

            return null;
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
            }
        }
    }

    private function runLocked(int $conversationId, ?int $triggerMessageId): ?AiRun
    {
        $startedAt = microtime(true);
        $conv = Conversation::find($conversationId);
        if (! $conv) {
            return null;
        }

        $biz = (int) $conv->business_id;
        $sellerSetting = $this->sellerSettings->forBusiness($biz);
        $mode = $this->sellerSettings->pipelineMode($biz);
        if ($mode === SellerSetting::PIPELINE_LEGACY) {
            return null;
        }

        $isAiFirst = $mode === SellerSetting::PIPELINE_AI_FIRST;
        $policy = $this->policyEngine ?? app(PolicyEngine::class);
        $fallback = $this->fallbackResponder ?? app(FallbackResponder::class);
        $handoffs = $this->handoffService ?? app(HandoffService::class);
        $sender = $this->outboundSender ?? app(OutboundReplySender::class);

        $burst = $this->collectUnprocessedBurst($conv, $triggerMessageId);
        if ($burst->isEmpty()) {
            return null;
        }

        /** @var ChatMessage $latestMsg */
        $latestMsg = $burst->last();
        $burstIds = $burst->pluck('id')->map(fn ($id) => (int) $id)->all();

        // 1. Pre-LLM PolicyEngine guards (panic, ai_mode off, human paused, recent human reply, standby, opt-out, spam/abuse).
        $pre = $policy->evaluatePreGuards($conv, $sellerSetting, $burst);
        if ($pre['action'] === 'skip') {
            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, (string) $pre['reason'], $burstIds, $startedAt, 'skipped');
        }
        if ($pre['action'] === 'silence') {
            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, (string) $pre['reason'], $burstIds, $startedAt, 'ignored');
        }
        if ($pre['action'] === 'opt_out') {
            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, (string) $pre['reason'], $burstIds, $startedAt, 'ignored');
        }

        // 2. Budget gate before any LLM/STT/vision/embed call.
        $budget = $this->usage->checkBudget($biz, $conv->id);
        if (! $budget['allowed']) {
            if (! $isAiFirst) {
                return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, 'budget_exceeded:'.$budget['reason'], $burstIds, $startedAt, 'skipped', 'budget_cap');
            }

            // ZERO SILENCE in ai_first mode even when budget is exceeded: Level 4 deterministic holding reply + alert!
            $lang = app(LanguageDetector::class)->detect((string) $latestMsg->body, 'banglish');
            $existingHandoff = $handoffs->findOpen($biz, $conv->id);
            $hold = $fallback->level4Holding($conv, $lang, 'budget_exceeded', $existingHandoff);
            $handoff = $handoffs->openOrTouch($conv, 'budget_exceeded', 'normal', null, 'AI budget exceeded: '.$budget['reason']);
            $this->notifyBudgetCapAlert($biz, (string) $budget['reason']);
            $aiMode = $policy->effectiveAiMode($biz, $sellerSetting, (string) ($conv->channel ?: 'facebook'), $conv);
            $withinHours = $policy->isWithinBusinessHours($biz, $sellerSetting);
            $delivery = $hold['throttled']
                ? ['final_action' => 'handoff', 'sent' => false, 'message_id' => null, 'error' => null, 'window_blocked' => false]
                : $sender->deliver($conv, $hold['text'], $aiMode, $withinHours, (string) ($sellerSetting->outside_hours_action ?: 'draft'), true, 4);
            if ($handoff && $delivery['sent']) {
                $handoffs->markHoldingSent($handoff);
            }

            return AiRun::create([
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'inbound_message_id' => $latestMsg->id,
                'reply_message_id' => $delivery['message_id'],
                'pipeline_mode' => $mode,
                'draft_text' => $hold['text'] ?: null,
                'validator_result_json' => [
                    'skip_reason' => 'budget_exceeded:'.$budget['reason'],
                    'fallback_reason' => 'budget_cap',
                    'budget_detail' => [
                        'reason' => $budget['reason'],
                        'limit' => $budget['limit'] ?? null,
                        'used' => $budget['used'] ?? null,
                    ],
                    'burst_message_ids' => $burstIds,
                    'holding_throttled' => $hold['throttled'],
                ],
                'final_action' => $delivery['final_action'],
                'fallback_level' => 4,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
        }

        // 3. Normalize burst messages (original preserved; media cached; voice/image/post signals captured).
        $normTexts = [];
        $rawTexts = [];
        $normStatuses = [];
        $isPaymentProof = false;
        $imageUnmatched = false;
        $imageDescription = '';
        $voiceFailed = false;
        $matchedProductId = null;
        $contextSourceId = null;
        $postUnmapped = null;
        foreach ($burst as $msg) {
            $norm = $this->normalizer->normalizeMessage($msg, $conv);
            $normTexts[] = $norm['normalized_text'];
            if (trim((string) $msg->body) !== '') {
                $rawTexts[] = trim((string) $msg->body);
            } elseif (! empty($msg->meta['transcript'])) {
                $rawTexts[] = trim((string) $msg->meta['transcript']);
            }
            $normStatuses[(int) $msg->id] = $norm['status'];
            if ($norm['is_payment_proof']) {
                $isPaymentProof = true;
            }
            if (! empty($norm['image_unmatched'])) {
                $imageUnmatched = true;
            }
            if (! empty($norm['image_description'])) {
                $imageDescription = trim($imageDescription.' '.(string) $norm['image_description']);
            }
            if (! empty($norm['voice_failed'])) {
                $voiceFailed = true;
            }
            if ($norm['matched_product_id'] !== null) {
                $matchedProductId = $norm['matched_product_id'];
            }
            if (! empty($norm['context_source_id'])) {
                $contextSourceId = (int) $norm['context_source_id'];
            }
            if (! empty($norm['post_unmapped'])) {
                $postUnmapped = $norm['post_unmapped'];
            }
        }
        $mergedTurnText = trim(implode("\n", array_filter($normTexts)));
        $mergedRawText = trim(implode("\n", array_filter($rawTexts)));
        $effectiveRaw = $mergedRawText !== '' ? $mergedRawText : $mergedTurnText;

        // 4. Build 9-section context + encrypted snapshot.
        $context = $this->contextBuilder->build($conv);

        // 5. Structured understanding (prompts/understanding/v2.md) + deterministic LanguageDetector + EntityEvidenceVerifier.
        $uRes = $this->understanding->understand($conv, $context['prompt_text'], $mergedTurnText, [
            'is_payment_proof' => $isPaymentProof,
            'voice_failed' => $voiceFailed,
            'matched_product_id' => $matchedProductId,
            'raw_customer_text' => $effectiveRaw,
        ]);

        // 6. Deterministic ProductResolver (Part A2): overrides stale focus & drops hallucinated LLM product_ids.
        $resolver = $this->productResolver ?? app(ProductResolver::class);
        $productResolution = $resolver->resolve($biz, $effectiveRaw, $conv, [
            'matched_product_id' => $matchedProductId,
            'image_unmatched' => $imageUnmatched,
            'image_description' => $imageDescription,
            'context_source_id' => $contextSourceId,
            'post_unmapped' => $postUnmapped,
            'intents' => is_array($uRes['understanding']) ? (array) ($uRes['understanding']['intents'] ?? []) : [],
        ]);

        $understandingData = $uRes['understanding'];
        if (is_array($understandingData)) {
            $understandingData = $resolver->applyToUnderstanding($understandingData, $productResolution, $biz);
        }

        // Update conversation focus on product match or explicit new multi-candidate topic switch.
        // Reset stale negotiation state when switching products; only clear ai_order_draft when the
        // customer explicitly abandoned the topic (not when adding another item to an active cart).
        $isAddingToOrder = is_array($understandingData) && in_array('place_order', (array) ($understandingData['intents'] ?? []), true);
        if ($isAiFirst && $productResolution['resolved_product_id'] !== null) {
            $newPid = (int) $productResolution['resolved_product_id'];
            $st = (array) ($conv->state_data ?? []);
            if ((int) $conv->product_id !== $newPid) {
                $conv->neg_offer = null;
                $conv->neg_step = 0;
                $draftItems = (array) ($st['ai_order_draft']['items'] ?? []);
                if (! $isAddingToOrder && count($draftItems) <= 1 && isset($st['ai_order_draft']['product_id']) && (int) $st['ai_order_draft']['product_id'] !== $newPid) {
                    unset($st['ai_order_draft']);
                }
            }
            $conv->product_id = $newPid;
            $conv->focus_at = now();
            unset($st['last_candidate_product_ids']);
            $conv->state_data = $st;
            $conv->save();
        } elseif ($isAiFirst && ! empty($productResolution['explicit_match_found']) && ! empty($productResolution['candidate_product_ids'])) {
            $cands = array_map('intval', (array) $productResolution['candidate_product_ids']);
            $st = (array) ($conv->state_data ?? []);
            if ($conv->product_id && ! in_array((int) $conv->product_id, $cands, true)) {
                $conv->product_id = null;
                $conv->neg_offer = null;
                $conv->neg_step = 0;
                $draftItems = (array) ($st['ai_order_draft']['items'] ?? []);
                if (! $isAddingToOrder && count($draftItems) <= 1 && isset($st['ai_order_draft']['product_id']) && ! in_array((int) $st['ai_order_draft']['product_id'], $cands, true)) {
                    unset($st['ai_order_draft']);
                }
            }
            $st['last_candidate_product_ids'] = $cands;
            $conv->state_data = $st;
            $conv->save();
        }

        // Stale-run check: did a newer inbound customer message arrive during analysis?
        $newerInboundId = (int) (ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->max('id') ?? 0);

        if ($newerInboundId > (int) $latestMsg->id) {
            $staleRun = AiRun::create([
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'inbound_message_id' => $latestMsg->id,
                'pipeline_mode' => $mode,
                'prompt_version_id' => $uRes['prompt_version_id'],
                'model_understanding' => $uRes['model'] ?: null,
                'understanding_json' => $understandingData,
                'context_snapshot_enc' => $context['snapshot'],
                'validator_result_json' => [
                    'stale_reason' => 'newer_inbound_arrived',
                    'newer_inbound_message_id' => $newerInboundId,
                    'burst_message_ids' => $burstIds,
                ],
                'final_action' => 'stale',
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'input_tokens' => $uRes['input_tokens'],
                'output_tokens' => $uRes['output_tokens'],
                'cost_usd' => $uRes['cost_usd'],
                'cost_bdt' => $uRes['cost_bdt'],
            ]);

            RunAiPipelineJob::dispatch($conv->id, $newerInboundId)
                ->delay(now()->addSeconds($this->debounceSeconds($biz)));

            return $staleRun;
        }

        // 7. Hybrid retrieval + initial read-only live tool execution.
        $retrieval = $this->retriever->retrieve($biz, $mergedTurnText, $conv, $understandingData);
        $toolTraces = $this->executeReadOnlyTools($biz, $conv, $understandingData, $retrieval, $productResolution, $mergedTurnText);

        // 8. Post-understanding PolicyEngine routing (hard handoffs, spam/abuse, voice failure, business hours, ai_mode).
        $postPolicy = $policy->evaluatePostUnderstanding($conv, $sellerSetting, $understandingData, $effectiveRaw);
        $customerLang = is_array($understandingData)
            ? (string) ($understandingData['language'] ?? 'banglish')
            : app(LanguageDetector::class)->detect($effectiveRaw, 'banglish');

        $genModel = null;
        $draftText = null;
        $quickReplies = [];
        $fallbackLevel = 1;
        $fallbackReason = null;
        $validatorTrace = ['passed' => true, 'violations' => [], 'regenerated' => false];
        $usedNegotiationOffer = null;
        $createdOrderId = null;
        $openHandoffForRun = null;
        $isHandoffReply = false;
        $holdingThrottled = false;

        $totalIn = $uRes['input_tokens'];
        $totalOut = $uRes['output_tokens'];
        $totalUsd = $uRes['cost_usd'];
        $totalBdt = $uRes['cost_bdt'];

        $shouldGenerateInShadow = ! SchemaGuard::hasColumn('seller_settings', 'shadow_generate_replies')
            || (bool) ($sellerSetting->shadow_generate_replies ?? true);

        if ($postPolicy['action'] === 'silence') {
            $draftText = null;
            $fallbackLevel = 0;
        } elseif ($postPolicy['action'] === 'voice_failed_handoff' || $postPolicy['action'] === 'hard_handoff') {
            $isHandoffReply = true;
            $fallbackLevel = 4;
            $reasonCode = (string) ($postPolicy['reason'] ?? 'handoff');
            $rawClassify = $reasonCode === 'llm_failure' && ! empty($uRes['failure_reason'])
                ? (string) $uRes['failure_reason']
                : $reasonCode;
            $fallbackReason = $this->classifyFallbackReason($rawClassify, $toolTraces);
            $existingOpen = $handoffs->findOpen($biz, $conv->id);
            $hold = $fallback->level4Holding($conv, $customerLang, $reasonCode, $existingOpen);
            $draftText = $hold['text'];
            $holdingThrottled = $hold['throttled'];
            if ($isAiFirst) {
                $openHandoffForRun = $handoffs->openOrTouch(
                    $conv,
                    $reasonCode,
                    (string) $postPolicy['priority'],
                    null,
                    "AI pipeline hard handoff ({$reasonCode})"
                );
            }
        } elseif (! $isAiFirst && ! $shouldGenerateInShadow) {
            // Shadow mode with reply generation explicitly switched off for this shop -> analysis only.
            $draftText = null;
            $fallbackLevel = 0;
        } elseif (! $postPolicy['within_business_hours'] && $postPolicy['outside_hours_action'] === 'holding_reply') {
            $draftText = $fallback->outsideHoursHolding($customerLang);
            $fallbackLevel = 4;
            $fallbackReason = 'outside_hours';
            $isHandoffReply = true;
        } else {
            // Normal generation -> validation -> regenerate-once -> deterministic fallback ladder!
            $generator = $this->replyGenerator ?? app(ReplyGenerator::class);
            $validator = $this->replyValidator ?? app(ReplyValidator::class);
            $customerHistory = ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'in')
                ->orderByDesc('id')
                ->limit(30)
                ->pluck('body')
                ->filter()
                ->values()
                ->all();

            $gen1 = $generator->generate($conv, $context['prompt_text'], (array) $understandingData, $retrieval, $toolTraces);
            $toolTraces = $gen1['tool_traces'];
            $genModel = $gen1['model'] ?: null;
            $totalIn += $gen1['input_tokens'];
            $totalOut += $gen1['output_tokens'];
            $totalUsd += $gen1['cost_usd'];
            $totalBdt += $gen1['cost_bdt'];

            // Sync conversation focus if ReplyGenerator discovered a single unambiguous product via SearchProductsTool/GetProductDetailsTool
            if ($isAiFirst && $productResolution['resolved_product_id'] === null) {
                $this->syncDiscoveredProductFocus($conv, $toolTraces);
            }

            // Inspect tool traces for order creation or zero-points hold!
            [$createdOrderId, $zeroPointsHeld] = $this->inspectOrderToolTraces($toolTraces);

            if ($zeroPointsHeld) {
                // Zero-points hold ALWAYS gives the customer a polite holding reply (never silent!).
                $isHandoffReply = true;
                $fallbackLevel = 4;
                $fallbackReason = 'policy_handoff';
                $hold = $fallback->level4Holding($conv, $customerLang, 'zero_points', null);
                $draftText = $hold['text'];
                $openHandoffForRun = $handoffs->findOpen($biz, $conv->id);
            } elseif ($gen1['ok']) {
                $val1 = $validator->validate($biz, $gen1['text'], (array) $understandingData, $toolTraces, $customerHistory);
                if ($val1['passed']) {
                    $draftText = $gen1['text'];
                    $quickReplies = $gen1['quick_replies'];
                    $usedNegotiationOffer = $gen1['used_negotiation_offer'];
                    $fallbackLevel = ! empty($understandingData['needs_clarification']) ? 2 : 1;
                    $validatorTrace = ['passed' => true, 'violations' => [], 'regenerated' => false];
                } else {
                    // Regenerate ONCE with validator critique (B3)
                    $gen2 = $generator->generate($conv, $context['prompt_text'], (array) $understandingData, $retrieval, $toolTraces, $val1['critique']);
                    $toolTraces = $gen2['tool_traces'];
                    $genModel = $gen2['model'] ?: $genModel;
                    $totalIn += $gen2['input_tokens'];
                    $totalOut += $gen2['output_tokens'];
                    $totalUsd += $gen2['cost_usd'];
                    $totalBdt += $gen2['cost_bdt'];

                    [$gen2OrderId, $gen2ZeroPointsHeld] = $this->inspectOrderToolTraces($toolTraces);
                    if ($gen2OrderId !== null) {
                        $createdOrderId = $gen2OrderId;
                    }
                    if ($gen2ZeroPointsHeld) {
                        $isHandoffReply = true;
                        $fallbackLevel = 4;
                        $fallbackReason = 'policy_handoff';
                        $hold = $fallback->level4Holding($conv, $customerLang, 'zero_points', null);
                        $draftText = $hold['text'];
                        $openHandoffForRun = $handoffs->findOpen($biz, $conv->id);
                    } else {
                        $val2 = $gen2['ok']
                            ? $validator->validate($biz, $gen2['text'], (array) $understandingData, $toolTraces, $customerHistory)
                            : ['passed' => false, 'violations' => ['regeneration_failed:'.($gen2['error'] ?? 'unknown')], 'critique' => ''];

                        if ($gen2['ok'] && $val2['passed']) {
                            $draftText = $gen2['text'];
                            $quickReplies = $gen2['quick_replies'];
                            $usedNegotiationOffer = $gen2['used_negotiation_offer'];
                            $fallbackLevel = ! empty($understandingData['needs_clarification']) ? 2 : 1;
                            $validatorTrace = ['passed' => true, 'violations' => [], 'regenerated' => true, 'first_violations' => $val1['violations']];
                        } else {
                            // Validator failed twice -> deterministic fallback ladder (Level 2 / 3 / 4)
                            $validatorTrace = [
                                'passed' => false,
                                'violations' => $val2['violations'],
                                'first_violations' => $val1['violations'],
                                'regenerated' => true,
                            ];
                            $gen2Err = (string) ($gen2['error'] ?? '');
                            $rawReason = (! $gen2['ok'] && $gen2Err !== '') ? $gen2Err : 'validator_failed_twice';
                            [$draftText, $quickReplies, $fallbackLevel, $isHandoffReply, $holdingThrottled, $openHandoffForRun] =
                                $this->applyFallbackLadder($biz, $conv, $customerLang, $productResolution, $understandingData, $isAiFirst, $rawReason, $fallback, $handoffs);
                            if ($fallbackLevel === 4) {
                                $fallbackReason = $this->classifyFallbackReason($rawReason, $toolTraces);
                                if ($fallbackReason === 'budget_cap') {
                                    $this->notifyBudgetCapAlert($biz, $gen2Err);
                                }
                            }
                        }
                    }
                }
            } else {
                // LLM generation down/failed -> deterministic fallback ladder (NEVER silent!)
                $genErr = (string) ($gen1['error'] ?? 'unknown');
                $validatorTrace = ['passed' => false, 'violations' => ['generation_error:'.$genErr], 'regenerated' => false];
                [$draftText, $quickReplies, $fallbackLevel, $isHandoffReply, $holdingThrottled, $openHandoffForRun] =
                    $this->applyFallbackLadder($biz, $conv, $customerLang, $productResolution, $understandingData, $isAiFirst, $genErr, $fallback, $handoffs);
                if ($fallbackLevel === 4) {
                    $fallbackReason = $this->classifyFallbackReason($genErr, $toolTraces);
                    if ($fallbackReason === 'budget_cap') {
                        $this->notifyBudgetCapAlert($biz, $genErr);
                    }
                }
            }
        }

        // Optional first-reply AI disclosure line (seller setting, default OFF).
        if (
            $draftText !== null
            && trim($draftText) !== ''
            && SchemaGuard::hasColumn('seller_settings', 'ai_disclosure_enabled')
            && (bool) ($sellerSetting->ai_disclosure_enabled ?? false)
        ) {
            $hasPriorAiReply = ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'out')
                ->where('sender', 'ai')
                ->whereIn('status', ['sent', 'draft'])
                ->exists();
            if (! $hasPriorAiReply) {
                $disclosure = $customerLang === 'bn'
                    ? '(শপের অটোমেটেড অ্যাসিস্ট্যান্ট থেকে উত্তর)'
                    : '(Automated shop assistant)';
                if (! str_contains($draftText, $disclosure)) {
                    $draftText = trim($draftText)."\n".$disclosure;
                }
            }
        }

        // 9. Delivery (B7): shadow stores draft ONLY; ai_first delivers via OutboundReplySender + WindowGuard.
        // Pre-send stale-run guard: if newer inbound customer messages arrived WHILE generating/validating
        // this reply (and no order was created yet), abort sending the outdated reply and re-run with all messages!
        if ($isAiFirst && $createdOrderId === null && $postPolicy['action'] !== 'silence') {
            $preSendNewerId = (int) (ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'in')
                ->where('sender', 'customer')
                ->max('id') ?? 0);

            if ($preSendNewerId > (int) $latestMsg->id) {
                $staleRun = AiRun::create([
                    'business_id' => $biz,
                    'conversation_id' => $conv->id,
                    'inbound_message_id' => $latestMsg->id,
                    'pipeline_mode' => $mode,
                    'prompt_version_id' => $uRes['prompt_version_id'],
                    'model_understanding' => $uRes['model'] ?: null,
                    'model_generation' => $genModel,
                    'understanding_json' => $understandingData,
                    'retrieved_ids_json' => $retrieval['retrieved_ids'],
                    'tool_calls_json' => $toolTraces,
                    'context_snapshot_enc' => $context['snapshot'],
                    'draft_text' => $draftText,
                    'validator_result_json' => [
                        'stale_reason' => 'newer_inbound_arrived_before_send',
                        'newer_inbound_message_id' => $preSendNewerId,
                        'burst_message_ids' => $burstIds,
                    ],
                    'final_action' => 'stale',
                    'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'cost_usd' => round($totalUsd, 6),
                    'cost_bdt' => round($totalBdt, 4),
                ]);

                RunAiPipelineJob::dispatch($conv->id, $preSendNewerId)
                    ->delay(now()->addSeconds(2));

                return $staleRun;
            }
        }

        $replyMessageId = null;
        $finalAction = 'shadow';
        $deliveryError = null;
        $windowBlocked = false;

        if ($postPolicy['action'] === 'silence') {
            $finalAction = $isAiFirst ? 'ignored' : 'shadow';
        } elseif ($isAiFirst) {
            if ($holdingThrottled) {
                $finalAction = 'handoff';
            } else {
                $delivery = $sender->deliver(
                    conversation: $conv,
                    text: (string) $draftText,
                    aiMode: (string) $postPolicy['ai_mode'],
                    withinBusinessHours: (bool) $postPolicy['within_business_hours'],
                    outsideHoursAction: (string) $postPolicy['outside_hours_action'],
                    isHandoffReply: $isHandoffReply,
                    fallbackLevel: $fallbackLevel,
                    quickReplies: $quickReplies,
                    meta: ['order_id' => $createdOrderId],
                );
                $finalAction = $delivery['final_action'];
                $replyMessageId = $delivery['message_id'];
                $deliveryError = $delivery['error'];
                $windowBlocked = $delivery['window_blocked'];

                // B6: Commit negotiation step ONLY AFTER outbound send actually succeeded!
                if ($delivery['sent'] && is_array($usedNegotiationOffer) && ! empty($usedNegotiationOffer['product_id']) && isset($usedNegotiationOffer['offer'])) {
                    ($this->quoteNegotiationTool ?? app(QuoteNegotiationTool::class))->commitAfterSend(
                        $conv,
                        (int) $usedNegotiationOffer['product_id'],
                        (float) $usedNegotiationOffer['offer'],
                        (string) ($usedNegotiationOffer['kind'] ?? 'counter'),
                    );
                }

                // B4: Stamp holding-line throttle timestamp after successful send!
                if ($openHandoffForRun && $delivery['sent']) {
                    $handoffs->markHoldingSent($openHandoffForRun);
                }
            }
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        $run = AiRun::create([
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $latestMsg->id,
            'reply_message_id' => $replyMessageId,
            'order_id' => $createdOrderId,
            'pipeline_mode' => $mode,
            'prompt_version_id' => $uRes['prompt_version_id'],
            'model_understanding' => $uRes['model'] ?: null,
            'model_generation' => $genModel,
            'understanding_json' => $understandingData,
            'retrieved_ids_json' => $retrieval['retrieved_ids'],
            'tool_calls_json' => $toolTraces,
            'context_snapshot_enc' => $context['snapshot'],
            'draft_text' => $draftText,
            'validator_result_json' => [
                'burst_message_ids' => $burstIds,
                'normalization_statuses' => $normStatuses,
                'trimmed_sections' => $context['trimmed_sections'],
                'truncated_message_ids' => $context['truncated_message_ids'],
                'understanding_ok' => $uRes['ok'],
                'understanding_failure_reason' => $uRes['failure_reason'],
                'understanding_attempts' => $uRes['attempts'],
                'product_resolution' => $productResolution,
                'post_unmapped' => $postUnmapped,
                'dropped_entities' => is_array($understandingData) ? ($understandingData['dropped_entities'] ?? []) : [],
                'policy' => $postPolicy,
                'validator' => $validatorTrace,
                'fallback_reason' => $fallbackReason,
                'quick_replies' => $quickReplies,
                'delivery_error' => $deliveryError,
                'window_blocked' => $windowBlocked,
                'holding_throttled' => $holdingThrottled,
                'retrieval_tokens' => $retrieval['total_tokens'],
                'retrieval_semantic_used' => $retrieval['semantic_used'],
                'discussed_product_ids' => $retrieval['discussed_product_ids'],
            ],
            'final_action' => $finalAction,
            'fallback_level' => $fallbackLevel,
            'latency_ms' => $latencyMs,
            'input_tokens' => $totalIn,
            'output_tokens' => $totalOut,
            'cost_usd' => round($totalUsd, 6),
            'cost_bdt' => round($totalBdt, 4),
        ]);

        if ($openHandoffForRun && ! $openHandoffForRun->ai_run_id) {
            $openHandoffForRun->ai_run_id = $run->id;
            $openHandoffForRun->save();
        }
        if (SchemaGuard::hasColumn('conversations', 'last_ai_run_id')) {
            $conv->last_ai_run_id = $run->id;
            $conv->save();
        }
        if ($replyMessageId !== null && SchemaGuard::hasColumn('chat_messages', 'ai_run_id')) {
            ChatMessage::whereKey($replyMessageId)->update(['ai_run_id' => $run->id]);
        }

        $this->usage->recordCall($biz, [
            'conversation_id' => $conv->id,
            'task_type' => 'pipeline_turn',
            'provider' => 'pipeline',
            'model' => $genModel ?: ($uRes['model'] ?: $mode),
            'status' => $uRes['ok'] ? 'ok' : 'degraded',
            'latency_ms' => $latencyMs,
            'count_as_run' => true,
        ]);

        AiLog::info('pipeline_run_completed', [
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'ai_run_id' => $run->id,
            'pipeline_mode' => $mode,
            'final_action' => $finalAction,
            'fallback_level' => $fallbackLevel,
            'fallback_reason' => $fallbackReason,
            'latency_ms' => $latencyMs,
        ]);

        try {
            UpdateConversationSummaryJob::dispatch($conv->id);
        } catch (\Throwable) {
        }

        return $run;
    }

    /**
     * Deterministic fallback ladder selector when generation/validation fails.
     *
     * @param  array<string, mixed>  $productResolution
     * @param  array<string, mixed>|null  $understanding
     * @return array{0: string, 1: list<array{title: string, payload: string}>, 2: int, 3: bool, 4: bool, 5: ?Handoff}
     */
    private function applyFallbackLadder(
        int $biz,
        Conversation $conv,
        string $lang,
        array $productResolution,
        ?array $understanding,
        bool $isAiFirst,
        string $reasonCode,
        FallbackResponder $fallback,
        HandoffService $handoffs,
    ): array {
        $channel = (string) ($conv->channel ?: 'facebook');

        // Level 2: Ambiguous products / unmatched image / unmapped post (when LLM/validator did not fail outright)
        $rLower = strtolower(trim($reasonCode));
        $isFatalError = $rLower === 'validator_failed_twice'
            || str_starts_with($rLower, 'budget_blocked')
            || str_contains($rLower, 'timeout')
            || str_contains($rLower, 'timed out')
            || str_contains($rLower, 'curl error')
            || str_contains($rLower, 'llm')
            || $rLower === 'max_tool_calls_exceeded'
            || $rLower === 'empty_reply_text'
            || str_starts_with($rLower, 'http_')
            || $rLower === 'unknown';
        if (! $isFatalError && ! empty($productResolution['needs_clarification'])) {
            $l2 = $fallback->level2Clarify(
                $biz,
                $lang,
                (string) ($productResolution['source'] ?? 'none'),
                (array) ($productResolution['candidate_product_ids'] ?? []),
                $channel,
            );

            return [$l2['text'], $l2['quick_replies'], 2, false, false, null];
        }

        // Level 3: Very low confidence & unclear message (non-fatal)
        if (! $isFatalError && $reasonCode !== 'validator_failed_twice' && is_array($understanding) && (float) ($understanding['confidence'] ?? 1.0) < 0.45) {
            $l3 = $fallback->level3NotUnderstood($biz, $lang, $channel);

            return [$l3['text'], $l3['quick_replies'], 3, false, false, null];
        }

        // Level 4: Deterministic holding line + handoff + seller notification (works even if LLM is completely down!)
        $existingOpen = $handoffs->findOpen($biz, $conv->id);
        $l4 = $fallback->level4Holding($conv, $lang, $reasonCode, $existingOpen);
        $handoff = $isAiFirst
            ? $handoffs->openOrTouch($conv, $reasonCode, 'normal', null, "Fallback Level 4 triggered ({$reasonCode})")
            : null;

        return [$l4['text'], [], 4, true, $l4['throttled'], $handoff];
    }

    /**
     * Map any internal failure/degradation string to a standardized machine-readable
     * Level-4 fallback_reason enum:
     *   budget_cap | timeout | tool_error | validator_fail | policy_handoff | no_data | llm_error
     *
     * @param  list<array<string, mixed>>  $toolTraces
     */
    private function classifyFallbackReason(string $rawReason, array $toolTraces = []): string
    {
        $r = strtolower(trim($rawReason));
        if (str_contains($r, 'budget') || str_contains($r, 'daily_cap') || str_contains($r, 'monthly_cost') || str_contains($r, 'monthly_conversation')) {
            return 'budget_cap';
        }
        if (str_contains($r, 'timeout') || str_contains($r, 'timed out') || str_contains($r, 'curl error 28')) {
            return 'timeout';
        }
        if ($r === 'validator_failed_twice' || str_contains($r, 'validator')) {
            return 'validator_fail';
        }
        if ($r === 'max_tool_calls_exceeded' || str_contains($r, 'tool_error') || str_contains($r, 'tool_failed')) {
            return 'tool_error';
        }
        if (in_array($r, ['no_data', 'missing_data', 'not_found'], true)) {
            return 'no_data';
        }
        if (in_array($r, ['angry', 'complaint', 'refund', 'legal_threat', 'payment_proof', 'human_request', 'customer_requested', 'zero_points', 'voice_transcription_failed'], true)) {
            return 'policy_handoff';
        }
        foreach ($toolTraces as $tr) {
            if (isset($tr['ok']) && $tr['ok'] === false) {
                return 'tool_error';
            }
        }

        return 'llm_error';
    }

    /** @return Collection<int, ChatMessage> */
    private function collectUnprocessedBurst(Conversation $conv, ?int $triggerMessageId)
    {
        $biz = (int) $conv->business_id;

        $lastProcessedId = (int) (AiRun::forBusiness($biz)
            ->where('conversation_id', $conv->id)
            ->whereIn('final_action', ['shadow', 'sent', 'draft', 'handoff', 'fallback', 'skipped', 'ignored'])
            ->max('inbound_message_id') ?? 0);

        if ($lastProcessedId > 0) {
            // Only human/seller outbound replies advance the cursor beyond $lastProcessedId.
            // AI outbound replies (inserted after inbound messages that arrived mid-generation)
            // MUST NEVER mask unprocessed customer messages!
            $lastHumanOutId = (int) (ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'out')
                ->where('sender', '!=', 'ai')
                ->max('id') ?? 0);
            $afterId = max($lastProcessedId, $lastHumanOutId);
        } else {
            $lastOutId = (int) (ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'out')
                ->max('id') ?? 0);
            $afterId = $lastOutId;
        }

        $burst = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(20)
            ->get();

        if ($burst->isEmpty() && $triggerMessageId !== null && $triggerMessageId > $lastProcessedId) {
            $burst = ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'in')
                ->where('sender', 'customer')
                ->where('id', '>', $lastProcessedId)
                ->where('id', '<=', $triggerMessageId)
                ->orderBy('id')
                ->limit(20)
                ->get();
        }

        // Prevent ancient/orphaned messages from an older session (> 90s before the newest inbound
        // message in this burst) from leaking into a fresh turn (e.g. an old invalid phone from 10
        // minutes ago hijacking a brand-new order confirmation turn).
        if ($burst->count() > 1) {
            $latestAt = $burst->last()->created_at;
            if ($latestAt !== null) {
                $cutoff = $latestAt->copy()->subSeconds(90);
                $recentOnly = $burst->filter(fn (ChatMessage $m) => $m->created_at === null || $m->created_at->gte($cutoff))->values();
                if ($recentOnly->isNotEmpty()) {
                    $burst = $recentOnly;
                }
            }
        }

        return $burst;
    }

    /** @param list<int> $burstIds */
    private function notifyBudgetCapAlert(int $businessId, string $reason): void
    {
        try {
            app(AiAlertService::class)->notify(
                kind: 'ai_budget_cap',
                title: 'AI budget cap reached',
                body: "Automated LLM calls paused ({$reason}). Customers receive a polite holding reply until the cap resets or is raised.",
                businessId: $businessId,
                link: '/settings?group=ai',
            );
        } catch (\Throwable) {
        }
    }

    /** @param list<int> $burstIds */
    private function recordSkippedRun(
        int $biz,
        Conversation $conv,
        ChatMessage $latestMsg,
        string $mode,
        string $reason,
        array $burstIds,
        float $startedAt,
        string $finalAction = 'skipped',
        ?string $fallbackReason = null,
    ): AiRun {
        return AiRun::create([
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $latestMsg->id,
            'pipeline_mode' => $mode,
            'validator_result_json' => [
                'skip_reason' => $reason,
                'fallback_reason' => $fallbackReason,
                'burst_message_ids' => $burstIds,
            ],
            'final_action' => $finalAction,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cost_usd' => 0,
            'cost_bdt' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $understanding
     * @param  array<string, mixed>  $retrieval
     * @param  array<string, mixed>  $productResolution
     * @return list<array<string, mixed>>
     */
    private function executeReadOnlyTools(
        int $biz,
        Conversation $conv,
        ?array $understanding,
        array $retrieval,
        array $productResolution,
        string $turnText = '',
    ): array {
        $traces = [];
        $intents = is_array($understanding) ? (array) ($understanding['intents'] ?? []) : [];
        $entities = is_array($understanding) ? (array) ($understanding['entities'] ?? []) : [];

        $primaryProductId = $productResolution['resolved_product_id'] !== null
            ? (int) $productResolution['resolved_product_id']
            : null;
        $candidateIds = array_map('intval', (array) ($productResolution['candidate_product_ids'] ?? []));

        $isPureOrderLookup = in_array('order_status', $intents, true)
            && array_intersect($intents, ['price', 'stock', 'size_color', 'place_order', 'bargain']) === [];
        $needsProduct = ! $isPureOrderLookup
            && array_intersect($intents, ['price', 'stock', 'size_color', 'place_order', 'bargain', 'authenticity', 'collect_info']) !== [];
        $fetchedProductIds = [];
        if ($primaryProductId === null && $candidateIds !== [] && $needsProduct) {
            foreach (array_slice($candidateIds, 0, 5) as $cid) {
                $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, ['product_id' => $cid]);
                $fetchedProductIds[] = $cid;
            }
        }

        // Check if this conversation ALREADY created an order within the last 120 seconds for $primaryProductId
        // (e.g. overlapping "final: confirm koren" arriving seconds after OB327 reserved the last 2 units!).
        // If so, pre-fetch that confirmed order via LookupOrderStatusTool instead of showing a misleading
        // `CheckStockTool: in_stock=false` that causes the AI to contradict its own confirmation!
        $recentConfirmedInvoice = null;
        $lastOrderMeta = is_array(($conv->state_data ?? [])['ai_last_order'] ?? null) ? ($conv->state_data ?? [])['ai_last_order'] : null;
        if ($primaryProductId !== null && ! empty($lastOrderMeta['order_id'])) {
            $recentOrd = \App\Models\Order::where('business_id', $biz)
                ->whereKey((int) $lastOrderMeta['order_id'])
                ->where('created_at', '>=', now()->subSeconds(120))
                ->whereNotIn('status', ['Cancelled', 'Returned'])
                ->with('items')
                ->first();
            if ($recentOrd && $recentOrd->items->contains(fn ($it) => (int) $it->product_id === $primaryProductId)) {
                $recentConfirmedInvoice = (string) $recentOrd->invoice_no;
            }
        }

        if ($primaryProductId !== null && $needsProduct) {
            $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, ['product_id' => $primaryProductId]);
            $fetchedProductIds[] = $primaryProductId;
            if ($recentConfirmedInvoice !== null) {
                $traces[] = $this->tools->execute('LookupOrderStatusTool', $biz, [
                    'conversation_id' => $conv->id,
                    'invoice_no' => $recentConfirmedInvoice,
                ]);
            } else {
                $traces[] = $this->tools->execute('CheckStockTool', $biz, [
                    'product_id' => $primaryProductId,
                    'variant' => trim(implode(' ', array_filter([$entities['size'] ?? null, $entities['color'] ?? null]))),
                    'quantity' => is_numeric($entities['quantity'] ?? null) ? max(1, (int) $entities['quantity']) : 1,
                ]);
            }
        }

        // Also pre-fetch live details for EVERY item in an active multi-item ai_order_draft so follow-up
        // turns ("sob miliye dam koto?", "confirm koren") ALWAYS have every cart item's price grounded!
        $openDraft = is_array(($conv->state_data ?? [])['ai_order_draft'] ?? null) ? ($conv->state_data ?? [])['ai_order_draft'] : null;
        $draftItems = is_array($openDraft['items'] ?? null) ? $openDraft['items'] : [];
        foreach (array_slice($draftItems, 0, 6) as $di) {
            $dpid = (int) ($di['product_id'] ?? 0);
            if ($dpid > 0 && ! in_array($dpid, $fetchedProductIds, true)) {
                $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, ['product_id' => $dpid]);
                $fetchedProductIds[] = $dpid;
            }
        }

        $isBargain = in_array('bargain', $intents, true);
        $parsedEntityBudget = $this->parseNumericAmount($entities['budget'] ?? null);
        $budgetNum = $parsedEntityBudget ?? $this->extractDeterministicBudget($turnText);
        $isGiftOrBrowse = $turnText !== '' && (bool) preg_match('/\b(gift|budget|suggest|recommend|ki\s+ache|ki\s+ase|dekhan)\b|গিফট|উপহার|বাজেট|কী\s*আছে|কি\s*আছে|দেখান/iu', $turnText);

        if (! $isBargain && $primaryProductId === null && $budgetNum !== null) {
            $traces[] = $this->tools->execute('SearchProductsTool', $biz, [
                'query' => '',
                'max_price' => $budgetNum,
                'limit' => 5,
            ]);
        } elseif (! $isBargain && $primaryProductId === null && $candidateIds === [] && ($isGiftOrBrowse || array_intersect($intents, ['browse', 'gift', 'product_recommendation', 'general_question']) !== [])) {
            $traces[] = $this->tools->execute('SearchProductsTool', $biz, [
                'query' => '',
                'limit' => 5,
            ]);
        }

        if ($openDraft !== null || array_intersect($intents, ['delivery', 'place_order', 'payment']) !== []) {
            $traces[] = $this->tools->execute('GetDeliveryInfoTool', $biz, [
                'area' => (string) ($entities['area'] ?? $entities['address'] ?? $openDraft['customer_address'] ?? $conv->customer_address ?? ''),
            ]);
        }

        $bargainProductId = $primaryProductId;
        if ($isBargain && $bargainProductId === null) {
            $recentCands = array_map('intval', (array) (($conv->state_data ?? [])['last_candidate_product_ids'] ?? []));
            $bargainProductId = $candidateIds[0] ?? ($recentCands[0] ?? null);
            if ($bargainProductId !== null) {
                $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, ['product_id' => $bargainProductId]);
            }
        }

        if ($isBargain && $bargainProductId !== null) {
            $traces[] = $this->tools->execute('QuoteNegotiationTool', $biz, [
                'product_id' => $bargainProductId,
                'conversation_id' => $conv->id,
                'customer_offer' => $parsedEntityBudget ?? $budgetNum,
            ]);
        }

        $hasExplicitInvoices = $turnText !== '' && preg_match_all('/\b[A-Z]{1,4}\d{2,8}\b/i', $turnText, $invMatches) > 0;
        if ($hasExplicitInvoices || array_intersect($intents, ['order_status', 'modify_order', 'cancel_order']) !== []) {
            $orderArgs = ['conversation_id' => $conv->id];
            if ($hasExplicitInvoices && count($invMatches[0]) >= 2) {
                $orderArgs['invoice_nos'] = array_values(array_unique(array_map('strtoupper', $invMatches[0])));
            } elseif ($hasExplicitInvoices && count($invMatches[0]) === 1) {
                $orderArgs['invoice_no'] = strtoupper($invMatches[0][0]);
            } elseif (! empty($entities['order_id'])) {
                $orderArgs['invoice_no'] = (string) $entities['order_id'];
            }
            $traces[] = $this->tools->execute('LookupOrderStatusTool', $biz, $orderArgs);
        }

        if (array_intersect($intents, ['return_refund', 'payment', 'delivery', 'authenticity']) !== []) {
            $policyType = match (true) {
                in_array('return_refund', $intents, true) => 'return',
                in_array('payment', $intents, true) => 'payment',
                in_array('delivery', $intents, true) => 'delivery',
                default => 'all',
            };
            $traces[] = $this->tools->execute('GetShopPolicyTool', $biz, ['type' => $policyType]);
        }

        return $traces;
    }

    /**
     * Inspect tool traces for real order creation or zero-points hold.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array{0: ?int, 1: bool}
     */
    private function inspectOrderToolTraces(array $toolTraces): array
    {
        $createdOrderId = null;
        $zeroPointsHeld = false;
        foreach ($toolTraces as $tr) {
            if (($tr['tool'] ?? '') === 'CreateOrderDraftTool' && is_array($tr['result'] ?? null)) {
                if (($tr['result']['status'] ?? '') === 'order_created' && ! empty($tr['result']['order_id'])) {
                    $createdOrderId = (int) $tr['result']['order_id'];
                } elseif (($tr['result']['status'] ?? '') === 'held_zero_points') {
                    $zeroPointsHeld = true;
                }
            }
        }

        return [$createdOrderId, $zeroPointsHeld];
    }

    /**
     * When ProductResolver did not pre-lock a product but ReplyGenerator discovered a single
     * unambiguous product via SearchProductsTool (count === 1) or GetProductDetailsTool (1 product),
     * persist that focus on the conversation so follow-up turns ("100 tk dimu") stay on the right product.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     */
    private function syncDiscoveredProductFocus(Conversation $conv, array $toolTraces): void
    {
        $discoveredIds = [];
        foreach ($toolTraces as $tr) {
            $tool = (string) ($tr['tool'] ?? '');
            $res = is_array($tr['result'] ?? null) ? $tr['result'] : [];
            if ($tool === 'SearchProductsTool' && (int) ($res['count'] ?? 0) === 1 && ! empty($res['products'][0]['id'])) {
                $discoveredIds[] = (int) $res['products'][0]['id'];
            } elseif ($tool === 'GetProductDetailsTool' && ! empty($res['found']) && ! empty($res['id'])) {
                $discoveredIds[] = (int) $res['id'];
            }
        }
        $unique = array_values(array_unique(array_filter($discoveredIds)));
        if (count($unique) !== 1) {
            return;
        }
        $newPid = $unique[0];
        $st = (array) ($conv->state_data ?? []);
        if ((int) $conv->product_id !== $newPid) {
            $conv->neg_offer = null;
            $conv->neg_step = 0;
            if (isset($st['ai_order_draft']['product_id']) && (int) $st['ai_order_draft']['product_id'] !== $newPid) {
                unset($st['ai_order_draft']);
            }
        }
        $conv->product_id = $newPid;
        $conv->focus_at = now();
        unset($st['last_candidate_product_ids']);
        $conv->state_data = $st;
        $conv->save();
    }

    private function parseNumericAmount(mixed $raw): ?float
    {
        if (is_numeric($raw) && (float) $raw > 0) {
            return (float) $raw;
        }
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $norm = strtr($raw, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        if (preg_match('/(\d+(?:\.\d+)?)/', $norm, $m) && (float) $m[1] > 0) {
            return (float) $m[1];
        }

        return null;
    }

    private function extractDeterministicBudget(string $text): ?float
    {
        if (trim($text) === '') {
            return null;
        }
        $norm = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        if (preg_match('/(\d{2,6})\s*(?:takar|taka|tk|bdt|টাকার|টাকা|৳)?\s*(?:er|r|এর)?\s*(?:moddhe|modhe|vitore|vitor|niche|মধ্যে|ভিতরে|নিচে)/iu', $norm, $m)) {
            return (float) $m[1];
        }
        if (preg_match('/(?:under|below|within|max)\s*(?:tk|taka|bdt|৳)?\s*(\d{2,6})/iu', $norm, $m)) {
            return (float) $m[1];
        }

        return null;
    }
}
