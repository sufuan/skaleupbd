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
        private readonly ?BrainRuleEngine $brainRuleEngine = null,
    ) {}

    /**
     * Dispatch the debounced unique Unified AI v2 pipeline job for every incoming message.
     * Wrapped in try/catch so webhook intake is always resilient.
     */
    public function dispatchIfEnabled(Conversation $conversation, ?ChatMessage $incoming = null): bool
    {
        try {
            if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasTable('ai_runs')) {
                return false;
            }
            $biz = (int) $conversation->business_id;
            if ($biz <= 0) {
                return false;
            }

            $delay = $this->debounceSeconds($biz);
            $job = RunAiPipelineJob::dispatch($conversation->id, $incoming?->id);
            if ($delay > 0) {
                $job->delay(now()->addSeconds($delay));
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Unified AI v2 pipeline dispatch failed safely', [
                'conversation_id' => $conversation->id,
                'channel' => (string) ($conversation->channel ?: 'facebook'),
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
        if (! $conv || (int) $conv->business_id <= 0) {
            return null;
        }

        $biz = (int) $conv->business_id;
        $channel = \App\Services\InboxQueryService::normalizeChannel($conv->channel);
        $stateMachine = app(\App\Services\Ai\ConversationStateMachine::class);
        $commerceStateBefore = $stateMachine->current($conv);
        $sellerSetting = $this->sellerSettings->forBusiness($biz);
        $mode = SellerSetting::PIPELINE_AI_FIRST;
        $isAiFirst = true;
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
            // Even when human takeover / AI pause / AI off is active, prepare incoming customer voice
            // (local audio cache + transcript) so the seller sees playable audio & transcript in Inbox,
            // while STRICTLY sending ZERO unauthorized AI replies!
            foreach ($burst as $bMsg) {
                if (in_array(strtolower((string) $bMsg->attachment_type), ['audio', 'voice'], true)) {
                    try {
                        $this->normalizer->prepareVoiceMessageOnly($bMsg, $conv);
                    } catch (\Throwable) {
                    }
                }
            }

            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, (string) $pre['reason'], $burstIds, $startedAt, 'skipped');
        }
        if ($pre['action'] === 'silence') {
            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, (string) $pre['reason'], $burstIds, $startedAt, 'ignored');
        }
        if ($pre['action'] === 'opt_out') {
            try {
                app(\App\Services\Ai\FollowUp\FollowUpSchedulerService::class)
                    ->cancelPendingForConversation($biz, $conv->id, 'customer_opted_out');
            } catch (\Throwable) {
            }

            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, (string) $pre['reason'], $burstIds, $startedAt, 'ignored');
        }

        // Phase 7: customer replied -> cancel any outdated pending follow-ups so no stale reminder fires.
        try {
            app(\App\Services\Ai\FollowUp\FollowUpSchedulerService::class)
                ->cancelPendingForConversation($biz, $conv->id, 'customer_replied');
        } catch (\Throwable) {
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
        $imageVisualResult = null;
        $voiceFailed = false;
        $voiceErrorReason = null;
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
            if (! empty($norm['image_visual_result']) && is_array($norm['image_visual_result'])) {
                $imageVisualResult = $norm['image_visual_result'];
            }
            if (! empty($norm['voice_failed'])) {
                $voiceFailed = true;
                if (! empty($norm['voice_error'])) {
                    $voiceErrorReason = (string) $norm['voice_error'];
                }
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

        // 3b. Unified Customer Information Parser (Step 5): deterministically extract & non-destructively
        //     merge Name (never synthetic/village/thana/district), Phone, Alt Phone, Village, Post Office,
        //     Union, Thana, District, and Full Delivery Address onto Conversation BEFORE ContextBuilder!
        $customerInfoTrace = $this->extractAndMergeCustomerInfo($conv, $effectiveRaw);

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
            'image_visual_result' => $imageVisualResult,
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
            if ($stateMachine->current($conv) === \App\Services\Ai\ConversationStateMachine::BROWSING) {
                $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::PRODUCT_CONFIRMED, false);
            }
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

        // 6b. Update structured tenant-isolated sales memory (preferences, budget, color, size, objections, rejected products, sales stage)
        $salesMemory = $stateMachine->updateSalesMemory(
            $conv,
            is_array($understandingData) ? $understandingData : [],
            $effectiveRaw,
            [],
            $productResolution['resolved_product_id'] !== null ? (int) $productResolution['resolved_product_id'] : null,
            true
        );

        // 7. Centralized Brain Rules Engine + Saved Q&A Evaluation (Step 4)
        $brainRules = $this->brainRuleEngine ?? app(BrainRuleEngine::class);
        $resolvedProdModel = $productResolution['resolved_product_id'] !== null
            ? \App\Models\Product::where('business_id', $biz)->find((int) $productResolution['resolved_product_id'])
            : ($conv->product_id ? \App\Models\Product::where('business_id', $biz)->find((int) $conv->product_id) : null);
        $ruleEval = $brainRules->evaluate($biz, $effectiveRaw, $conv, $resolvedProdModel, $understandingData);

        // 8. Hybrid retrieval + initial read-only live tool execution.
        $retrieval = $this->retriever->retrieve($biz, $mergedTurnText, $conv, $understandingData);
        $retrieval['brain_rules'] = $ruleEval;
        $toolTraces = $this->executeReadOnlyTools($biz, $conv, $understandingData, $retrieval, $productResolution, $mergedTurnText);

        // 9. Post-understanding PolicyEngine routing (hard handoffs, spam/abuse, voice failure, business hours, ai_mode).
        $postPolicy = $policy->evaluatePostUnderstanding($conv, $sellerSetting, $understandingData, $effectiveRaw);
        $customerLang = $mergedRawText === ''
            ? 'bn'
            : (is_array($understandingData)
                ? (string) ($understandingData['language'] ?? 'bn')
                : app(LanguageDetector::class)->detect($mergedRawText, 'bn'));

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
        $forcedDeliveryMode = null;
        $appliedRuleId = ! empty($ruleEval['rule']['id']) ? (int) $ruleEval['rule']['id'] : null;

        $totalIn = $uRes['input_tokens'];
        $totalOut = $uRes['output_tokens'];
        $totalUsd = $uRes['cost_usd'];
        $totalBdt = $uRes['cost_bdt'];

        $shouldGenerateInShadow = ! SchemaGuard::hasColumn('seller_settings', 'shadow_generate_replies')
            || (bool) ($sellerSetting->shadow_generate_replies ?? true);

        if ($ruleEval['enforced'] && $ruleEval['action'] === 'hide') {
            $postPolicy['action'] = 'silence';
            $postPolicy['reason'] = 'brain_rule_hide';
            $draftText = null;
            $fallbackLevel = 0;
        } elseif ($postPolicy['action'] === 'silence') {
            $draftText = null;
            $fallbackLevel = 0;
        } elseif ($ruleEval['enforced'] && $ruleEval['action'] === 'handover') {
            $isHandoffReply = true;
            $fallbackLevel = 1;
            $ruleReason = 'brain_rule:'.($ruleEval['rule']['name'] ?? 'handover');
            $existingOpen = $handoffs->findOpen($biz, $conv->id);
            $renderedRuleText = trim((string) ($ruleEval['rendered_reply'] ?? ''));
            if ($renderedRuleText !== '') {
                $draftText = $renderedRuleText;
            } else {
                $hold = $fallback->level4Holding($conv, $customerLang, 'customer_requested', $existingOpen);
                $draftText = $hold['text'];
                $holdingThrottled = $hold['throttled'];
                $fallbackLevel = 4;
            }
            $openHandoffForRun = $handoffs->openOrTouch(
                $conv,
                'brain_rule_handover',
                'high',
                null,
                "Brain Rule handover triggered ({$ruleReason})"
            );
        } elseif ($ruleEval['enforced'] && in_array($ruleEval['action'], ['answer', 'draft'], true) && trim((string) ($ruleEval['rendered_reply'] ?? '')) !== '') {
            $draftText = trim((string) $ruleEval['rendered_reply']);
            $fallbackLevel = 1;
            if ($ruleEval['action'] === 'draft') {
                $forcedDeliveryMode = 'draft';
            }
            $genModel = $ruleEval['source'] === 'saved_qa' ? 'saved_qa_deterministic' : 'brain_rule_deterministic';
        } elseif ($postPolicy['action'] === 'voice_failed_handoff' || $postPolicy['action'] === 'hard_handoff') {
            $isHandoffReply = true;
            $fallbackLevel = 4;
            $reasonCode = ($postPolicy['action'] === 'voice_failed_handoff' && in_array($voiceErrorReason, ['tiktok_api_no_audio_url', 'platform_audio_unavailable', 'provider_no_audio'], true))
                ? 'platform_audio_unavailable'
                : (string) ($postPolicy['reason'] ?? 'handoff');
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
            // Persist any newly shown/recommended product IDs & final sales stage from live tools
            $stateMachine->updateSalesMemory(
                $conv,
                is_array($understandingData) ? $understandingData : [],
                $effectiveRaw,
                $toolTraces,
                $productResolution['resolved_product_id'] !== null ? (int) $productResolution['resolved_product_id'] : null,
                true
            );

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

        // Final Pre-Send Safety Validation Gate (Step 7 + Tool Leak Defense-in-Depth):
        // even enforced Brain Rules / Saved Q&A / Fallbacks cannot bypass zero-price,
        // blank-reply, or raw tool-JSON leak protection before delivery!
        if ($postPolicy['action'] !== 'silence' && ! $holdingThrottled) {
            $candidateText = trim((string) ($draftText ?? ''));
            $finalValidator = $this->replyValidator ?? app(ReplyValidator::class);
            $toolLeakReason = $candidateText !== '' ? ToolLeakGuard::detect($candidateText) : null;
            if ($candidateText === '' || $finalValidator->containsZeroPrice($candidateText) || $toolLeakReason !== null) {
                $blockReason = $toolLeakReason !== null
                    ? 'raw_tool_json_leak:'.$toolLeakReason
                    : ($candidateText === '' ? 'blank_reply_blocked' : 'zero_price_detected');
                if ($toolLeakReason !== null) {
                    AiLog::error('orchestrator_tool_leak_blocked', [
                        'business_id' => $biz,
                        'conversation_id' => $conv->id,
                        'channel' => $channel,
                        'reason' => $toolLeakReason,
                    ]);
                }
                $validatorTrace['passed'] = false;
                $validatorTrace['violations'] = array_values(array_unique(array_merge((array) ($validatorTrace['violations'] ?? []), [$blockReason])));
                $validatorTrace['final_safety_blocked'] = $blockReason;
                if ($toolLeakReason !== null) {
                    $safeRec = ToolLeakGuard::safeFallbackReply($conv, $toolTraces);
                    $draftText = $safeRec['text'];
                    $holdingThrottled = false;
                    $fallbackLevel = 4;
                    $fallbackReason = 'tool_leak_blocked';
                    $isHandoffReply = $safeRec['needs_handoff'];
                    if ($safeRec['needs_handoff']) {
                        $openHandoffForRun = $handoffs->openOrTouch($conv, 'tool_leak_blocked', 'high', null, "মানুষের সাহায্য দরকার — Final Safety Gate blocked tool/JSON leak ({$toolLeakReason})");
                    }
                } else {
                    $existingOpen = $handoffs->findOpen($biz, $conv->id);
                    $hold = $fallback->level4Holding($conv, $customerLang, $blockReason, $existingOpen);
                    $draftText = $hold['text'];
                    $holdingThrottled = $hold['throttled'];
                    $fallbackLevel = 4;
                    $fallbackReason = 'validator_fail';
                    $isHandoffReply = true;
                    $openHandoffForRun = $handoffs->openOrTouch($conv, $blockReason, 'high', null, "Final Safety Validator blocked reply ({$blockReason})");
                }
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
                // Outbound Actual Product Images (Section 8): when customer asks for product photo(s)
                // and the resolved catalog product has verified image/gallery file(s), attach them!
                $productImgAttachment = null;
                $uIntentsForPhoto = is_array($understandingData) ? (array) ($understandingData['intents'] ?? []) : [];
                $askedForPhoto = in_array('photo', $uIntentsForPhoto, true)
                    || (bool) preg_match('/(?:ছবি|পিক|ফটো|দেখান|pic|pics|photo|photos|image|picture|dekhan|dekhao)/iu', $effectiveRaw);
                if ($askedForPhoto && ! $isHandoffReply && $fallbackLevel <= 2) {
                    $photoProdId = (int) ($productResolution['resolved_product_id'] ?? $conv->product_id ?? 0);
                    if ($photoProdId > 0) {
                        $photoProd = \App\Models\Product::where('business_id', $biz)->find($photoProdId);
                        if ($photoProd) {
                            $paths = [];
                            if (! empty($photoProd->image)) {
                                $paths[] = ltrim((string) $photoProd->image, '/');
                            }
                            foreach ((array) ($photoProd->gallery ?? []) as $g) {
                                $gp = ltrim((string) (is_array($g) ? ($g['path'] ?? $g['url'] ?? '') : $g), '/');
                                if ($gp !== '' && ! in_array($gp, $paths, true)) {
                                    $paths[] = $gp;
                                }
                            }
                            $paths = array_slice($paths, 0, 3);
                            if ($paths !== []) {
                                $allUrls = array_map(
                                    fn (string $p) => str_starts_with($p, 'http') ? $p : url('/storage/'.ltrim($p, '/')),
                                    $paths
                                );
                                $productImgAttachment = [
                                    'type' => 'image',
                                    'path' => str_starts_with($paths[0], 'http') ? null : $paths[0],
                                    'meta' => [
                                        'url' => $allUrls[0],
                                        'all_urls' => $allUrls,
                                        'product_id' => (int) $photoProd->id,
                                        'title' => (string) $photoProd->name,
                                    ],
                                ];
                            }
                        }
                    }
                }

                $delivery = $sender->deliver(
                    conversation: $conv,
                    text: (string) $draftText,
                    aiMode: (string) ($forcedDeliveryMode ?? $postPolicy['ai_mode']),
                    withinBusinessHours: (bool) $postPolicy['within_business_hours'],
                    outsideHoursAction: (string) $postPolicy['outside_hours_action'],
                    isHandoffReply: $isHandoffReply,
                    fallbackLevel: $fallbackLevel,
                    quickReplies: $quickReplies,
                    meta: array_filter([
                        'order_id' => $createdOrderId,
                        'ai_rule_id' => $appliedRuleId,
                        'brain_rule_source' => $ruleEval['source'] ?? null,
                        'force_draft' => $forcedDeliveryMode === 'draft' ? true : null,
                        'product_image_attachment' => $productImgAttachment,
                    ], fn ($v) => $v !== null),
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

        $freshForState = Conversation::find($conv->id) ?? $conv;
        $commerceStateAfter = $stateMachine->current($freshForState);
        $orderDecisionTrace = $this->extractOrderDecisionTrace($toolTraces);
        $finalActionCode = $this->resolveFinalActionCode($finalAction, $fallbackLevel, $orderDecisionTrace);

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
                'runtime' => 'unified_ai_v2',
                'channel' => $channel,
                'burst_message_ids' => $burstIds,
                'normalization_statuses' => $normStatuses,
                'trimmed_sections' => $context['trimmed_sections'],
                'truncated_message_ids' => $context['truncated_message_ids'],
                'understanding_ok' => $uRes['ok'],
                'understanding_failure_reason' => $uRes['failure_reason'],
                'understanding_attempts' => $uRes['attempts'],
                'product_resolution' => $productResolution,
                'customer_info' => $customerInfoTrace,
                'conversation_state' => [
                    'before' => $commerceStateBefore,
                    'after' => $commerceStateAfter,
                ],
                'order_decision' => $orderDecisionTrace,
                'final_action_code' => $finalActionCode,
                'brain_rules' => $ruleEval,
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
            'inbound_message_id' => $latestMsg->id,
            'reply_message_id' => $replyMessageId,
            'order_id' => $createdOrderId,
            'channel' => $channel,
            'ai_run_id' => $run->id,
            'pipeline_mode' => $mode,
            'intents' => is_array($understandingData) ? (array) ($understandingData['intents'] ?? []) : [],
            'tools_executed' => array_values(array_map(fn ($t) => (string) ($t['tool'] ?? ''), $toolTraces)),
            'handoff_triggered' => $openHandoffForRun !== null,
            'final_action' => $finalAction,
            'fallback_level' => $fallbackLevel,
            'fallback_reason' => $fallbackReason,
            'latency_ms' => $latencyMs,
        ]);

        try {
            UpdateConversationSummaryJob::dispatch($conv->id);
        } catch (\Throwable) {
        }

        // Phase 7: reactively schedule explicit later-contact / callback requests when seller opted in.
        if ($openHandoffForRun === null && $createdOrderId === null && in_array($finalAction, ['sent', 'draft'], true)) {
            try {
                $fuSettings = app(\App\Services\Ai\FollowUp\FollowUpSettingsService::class);
                if ($fuSettings->isEnabled($biz)) {
                    $fuTriggers = app(\App\Services\Ai\FollowUp\FollowUpTriggerEngine::class);
                    $freshConvForFu = $conv->fresh();
                    if ($freshConvForFu) {
                        $trig = $fuTriggers->evaluate($freshConvForFu, (string) ($fuSettings->forBusiness($biz)['timezone'] ?? 'Asia/Dhaka'));
                        if (! empty($trig['triggered']) && in_array($trig['trigger_type'], [
                            \App\Models\AiFollowUp::TRIGGER_CUSTOMER_REQUESTED_LATER,
                            \App\Models\AiFollowUp::TRIGGER_CALLBACK_REQUESTED,
                        ], true)) {
                            app(\App\Services\Ai\FollowUp\FollowUpSchedulerService::class)
                                ->scheduleForConversation($freshConvForFu, 1, null, $trig);
                        }
                    }
                }
            } catch (\Throwable) {
            }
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
                'runtime' => 'unified_ai_v2',
                'channel' => \App\Services\InboxQueryService::normalizeChannel($conv->channel),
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

        // Always pre-fetch GetProductDetailsTool whenever a resolved product exists (even on
        // acknowledgement/photo/delivery/thanks turns) so ReplyValidator always has grounded prices & colors!
        if ($primaryProductId !== null && ($needsProduct || array_intersect($intents, ['acknowledgement', 'thanks', 'delivery', 'photo', 'other', 'general_question']) !== [])) {
            $proposedEntityQty = is_numeric($entities['quantity'] ?? null) ? max(1, (int) round((float) $entities['quantity'])) : 1;
            $qtyForPricing = (float) $proposedEntityQty;
            $prodForQty = \App\Models\Product::where('business_id', $biz)->find($primaryProductId);
            if ($prodForQty) {
                $qtySvc = app(\App\Services\Ai\QuantityResolverService::class);
                $existingDraftQty = null;
                $draftForQty = is_array(($conv->state_data ?? [])['ai_order_draft'] ?? null) ? $conv->state_data['ai_order_draft'] : [];
                foreach ((array) ($draftForQty['items'] ?? []) as $di) {
                    if ((int) ($di['product_id'] ?? 0) === $primaryProductId && ! empty($di['quantity'])) {
                        $existingDraftQty = (int) $di['quantity'];
                        break;
                    }
                }

                if ($prodForQty->effectiveUnitsPerPack() > 1.0 && in_array($prodForQty->effectiveSaleType(), ['pack', 'combo', 'set'], true)) {
                    // Multi-unit combo/pack product: NEVER trust raw LLM entities['quantity'] (e.g. 3 on a 3-piece combo)!
                    // Always resolve deterministically from the customer's ACTUAL raw messages.
                    $convQty = $qtySvc->resolveOrderQuantityForConversation(
                        product: $prodForQty,
                        proposedQty: $proposedEntityQty,
                        conversation: $conv,
                        existingDraftQty: $existingDraftQty,
                        rawCurrentTurnText: $turnText,
                    );
                    if ($convQty['status'] === 'resolved' && ! empty($convQty['order_qty'])) {
                        $qtyForPricing = (float) $convQty['order_qty'];
                    } else {
                        $qtyForPricing = 1.0;
                    }

                    $resPayload = is_array($convQty['resolver_result'] ?? null) ? $convQty['resolver_result'] : null;
                    $traceStatus = $convQty['status'] === 'clarification_needed'
                        ? (string) ($convQty['reason'] ?? 'clarification_needed')
                        : 'resolved';
                    $unitPriceResolved = $prodForQty->effectiveUnitPriceForQty($qtyForPricing);
                    $traces[] = [
                        'tool' => 'QuantityResolverService',
                        'ok' => $convQty['status'] === 'resolved',
                        'args' => ['product_id' => $primaryProductId, 'text' => mb_substr($turnText, 0, 120, 'UTF-8')],
                        'result' => [
                            'status' => $traceStatus,
                            'source' => $convQty['source'],
                            'product_quantity' => $convQty['order_qty'],
                            'requested_pieces' => $resPayload['requested_pieces'] ?? ($convQty['order_qty'] ? round($convQty['order_qty'] * $prodForQty->effectiveUnitsPerPack(), 2) : null),
                            'units_per_pack' => $prodForQty->effectiveUnitsPerPack(),
                            'sale_type' => $prodForQty->effectiveSaleType(),
                            'unit_price' => $unitPriceResolved,
                            'subtotal' => $convQty['order_qty'] ? round($unitPriceResolved * $convQty['order_qty'], 2) : null,
                            'message_bn' => $convQty['message_bn'] ?? null,
                            'corrected_from_llm_qty' => $convQty['corrected_from'],
                            'meta' => $convQty['meta'] ?? [],
                        ],
                        'error' => null,
                        'duration_ms' => 1,
                    ];
                } elseif ($turnText !== '') {
                    // Single-item / weight / length / volume product: standard single-turn resolution
                    $qtyRes = $qtySvc->resolve($turnText, $prodForQty);
                    $qStatus = (string) ($qtyRes['status'] ?? 'none');
                    if ($qStatus === 'resolved' && ! empty($qtyRes['order_qty'])) {
                        $qtyForPricing = (float) $qtyRes['order_qty'];
                    } elseif (in_array($qStatus, ['not_divisible', 'ambiguous_unit', 'ambiguous_pack_config', 'below_min', 'exceeds_stock'], true)) {
                        $qtyForPricing = 1.0;
                    }
                    if ($qStatus !== 'none') {
                        $traces[] = [
                            'tool' => 'QuantityResolverService',
                            'ok' => $qStatus === 'resolved',
                            'args' => ['product_id' => $primaryProductId, 'text' => mb_substr($turnText, 0, 120, 'UTF-8')],
                            'result' => [
                                'status' => $qStatus,
                                'product_quantity' => $qtyRes['order_qty'] ?? null,
                                'requested_pieces' => $qtyRes['requested_pieces'] ?? null,
                                'units_per_pack' => $prodForQty->effectiveUnitsPerPack(),
                                'sale_type' => $prodForQty->effectiveSaleType(),
                                'unit_price' => $qtyRes['unit_price'] ?? null,
                                'subtotal' => $qtyRes['subtotal'] ?? null,
                                'message_bn' => $qtyRes['message_bn'] ?? null,
                                'meta' => $qtyRes['meta'] ?? [],
                            ],
                            'error' => null,
                            'duration_ms' => 1,
                        ];
                    }
                }
            }
            $areaForPricing = (string) ($entities['area'] ?? $entities['address'] ?? $conv->customer_address ?? '');
            $deliveryChargeForPricing = null;
            if ($areaForPricing !== '') {
                $delInfo = $this->tools->execute('GetDeliveryInfoTool', $biz, ['area' => $areaForPricing, 'product_id' => $primaryProductId]);
                if (isset($delInfo['result']['applicable_charge']) && is_numeric($delInfo['result']['applicable_charge'])) {
                    $deliveryChargeForPricing = (float) $delInfo['result']['applicable_charge'];
                }
            }

            $prodDetailsArgs = array_filter([
                'product_id' => $primaryProductId,
                'quantity' => $qtyForPricing,
                'delivery_charge' => $deliveryChargeForPricing,
            ], fn ($v) => $v !== null);
            $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, $prodDetailsArgs);
            $fetchedProductIds[] = $primaryProductId;
            if ($recentConfirmedInvoice !== null) {
                $traces[] = $this->tools->execute('LookupOrderStatusTool', $biz, [
                    'conversation_id' => $conv->id,
                    'invoice_no' => $recentConfirmedInvoice,
                ]);
            } else {
                $stockTrace = $this->tools->execute('CheckStockTool', $biz, [
                    'product_id' => $primaryProductId,
                    'variant' => trim(implode(' ', array_filter([$entities['size'] ?? null, $entities['color'] ?? null]))),
                    'quantity' => max(1, (int) ceil($qtyForPricing)),
                ]);
                $traces[] = $stockTrace;

                // Phase 4 Sales Agent: When the focused product is out of stock, automatically supply
                // verified in-stock alternatives from THIS seller's catalog so the AI never invents items!
                $stockRes = is_array($stockTrace['result'] ?? null) ? $stockTrace['result'] : [];
                $isOos = array_key_exists('in_stock', $stockRes)
                    ? ! (bool) $stockRes['in_stock']
                    : (isset($stockRes['available_stock']) && (int) $stockRes['available_stock'] <= 0);
                if ($isOos) {
                    $oosMem = app(\App\Services\Ai\ConversationStateMachine::class)->getSalesMemory($conv);
                    $oosExclude = array_values(array_unique(array_merge([$primaryProductId], $oosMem['rejected_product_ids'])));
                    $oosQuery = trim(implode(' ', array_filter([$oosMem['color'], $oosMem['product_preference']])));
                    $altSearch = $this->tools->execute('SearchProductsTool', $biz, array_filter([
                        'query' => $oosQuery,
                        'max_price' => $oosMem['budget'],
                        'in_stock_only' => true,
                        'exclude_product_ids' => $oosExclude,
                        'limit' => 4,
                    ], fn ($v) => $v !== null));
                    if (($altSearch['result']['count'] ?? 0) === 0 && ($oosQuery !== '' || $oosMem['budget'] !== null)) {
                        $altSearch = $this->tools->execute('SearchProductsTool', $biz, [
                            'query' => '',
                            'in_stock_only' => true,
                            'exclude_product_ids' => $oosExclude,
                            'limit' => 4,
                        ]);
                    }
                    $traces[] = $altSearch;
                }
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

        // Also pre-fetch live details for compared products when customer asks to compare 2+ products of THIS seller
        $isCompareTurn = $turnText !== '' && (bool) preg_match('/কোনটা\s*(?:ভালো|ভাল|বেটার|বেস্ট|সুন্দর)|দু(?:ই|টো|টি)?টার\s*মধ্যে|তুলনা|\bcompare\b|\bwhich\s+(?:one|is\s+better)\b|\bvs\b/iu', mb_strtolower($turnText, 'UTF-8'));
        if ($isCompareTurn) {
            $cmpIds = array_values(array_unique(array_merge(
                app(\App\Services\Ai\ConversationStateMachine::class)->getSalesMemory($conv)['compared_product_ids'],
                $candidateIds
            )));
            // Also find any active products of THIS seller explicitly named in the comparison message (ignoring old budget cap!)
            $cmpSearch = $this->tools->execute('SearchProductsTool', $biz, [
                'query' => $turnText,
                'limit' => 4,
            ]);
            foreach ((array) ($cmpSearch['result']['products'] ?? []) as $cp) {
                if (! empty($cp['id'])) {
                    $cmpIds[] = (int) $cp['id'];
                }
            }
            $cmpIds = array_values(array_unique(array_filter($cmpIds, fn (int $id) => $id > 0)));
            foreach (array_slice($cmpIds, 0, 4) as $cmpPid) {
                if (! in_array($cmpPid, $fetchedProductIds, true)) {
                    $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, ['product_id' => $cmpPid]);
                    $fetchedProductIds[] = $cmpPid;
                }
            }
        }

        $isBargain = in_array('bargain', $intents, true);
        $salesMem = app(\App\Services\Ai\ConversationStateMachine::class)->getSalesMemory($conv);
        $turnObjections = app(\App\Services\Ai\ConversationStateMachine::class)->detectObjections($turnText, $intents);
        $parsedEntityBudget = $this->parseNumericAmount($entities['budget'] ?? null);
        $budgetNum = $parsedEntityBudget ?? $this->extractDeterministicBudget($turnText) ?? $salesMem['budget'];
        $isGiftOrBrowse = $turnText !== '' && (bool) preg_match('/\b(gift|budget|suggest|recommend|ki\s+ache|ki\s+ase|dekhan|collection|design)\b|গিফট|উপহার|বাজেট|কী\s*আছে|কি\s*আছে|দেখান|কালেকশন|অন্য\s*ডিজাইন|অন্য\s*কালার/iu', $turnText);
        $isGreetingTurn = in_array('greeting', $intents, true);
        $wantsAlternativeOrObjection = array_intersect($intents, ['alternative', 'objection', 'product_recommendation', 'browse']) !== []
            || array_intersect($turnObjections, ['price_high', 'budget_limit', 'design_dislike', 'color_dislike']) !== [];

        $prefQuery = trim(implode(' ', array_filter([
            $entities['color'] ?? $salesMem['color'] ?? null,
            $salesMem['product_preference'] ?? null,
        ])));
        $excludeForAlt = array_values(array_unique(array_merge(
            $salesMem['rejected_product_ids'],
            in_array('design_dislike', $turnObjections, true) || in_array('color_dislike', $turnObjections, true)
                ? array_filter([$primaryProductId, $conv->product_id ? (int) $conv->product_id : null])
                : []
        )));

        if ($wantsAlternativeOrObjection && (! $isBargain || in_array('alternative', $intents, true) || in_array('price_high', $turnObjections, true))) {
            // Proactive catalog search using remembered preferences (color/category/budget) while excluding rejected items!
            $altMaxPrice = $budgetNum;
            if ($altMaxPrice === null && in_array('price_high', $turnObjections, true) && $primaryProductId !== null) {
                $curProd = \App\Models\Product::where('business_id', $biz)->find($primaryProductId);
                if ($curProd && (float) $curProd->effectivePrice() > 1) {
                    $altMaxPrice = (float) $curProd->effectivePrice() - 1;
                }
            }
            $altTrace = $this->tools->execute('SearchProductsTool', $biz, array_filter([
                'query' => $prefQuery,
                'max_price' => $altMaxPrice,
                'in_stock_only' => true,
                'exclude_product_ids' => $excludeForAlt !== [] ? $excludeForAlt : null,
                'limit' => 5,
            ], fn ($v) => $v !== null));
            // Fallback to broader in-stock search for THIS seller if strict preference filter yielded 0 items
            if (($altTrace['result']['count'] ?? 0) === 0 && ($prefQuery !== '' || $altMaxPrice !== null)) {
                $altTrace = $this->tools->execute('SearchProductsTool', $biz, array_filter([
                    'query' => '',
                    'in_stock_only' => true,
                    'exclude_product_ids' => $excludeForAlt !== [] ? $excludeForAlt : null,
                    'limit' => 5,
                ], fn ($v) => $v !== null));
            }
            $traces[] = $altTrace;
        } elseif (! $isBargain && $primaryProductId === null && $budgetNum !== null) {
            $traces[] = $this->tools->execute('SearchProductsTool', $biz, array_filter([
                'query' => $prefQuery,
                'max_price' => $budgetNum,
                'in_stock_only' => true,
                'exclude_product_ids' => $excludeForAlt !== [] ? $excludeForAlt : null,
                'limit' => 5,
            ], fn ($v) => $v !== null));
        } elseif (! $isBargain && $primaryProductId === null && $candidateIds === [] && ($isGreetingTurn || $isGiftOrBrowse || $needsProduct || array_intersect($intents, ['browse', 'gift', 'product_recommendation', 'general_question', 'photo', 'other']) !== [])) {
            // Seller Isolation Grounding + Proactive Greeting: ALWAYS supply THIS seller's real active in-stock catalog
            // so proactive greetings & browsing replies ONLY mention products THIS seller actually sells!
            $traces[] = $this->tools->execute('SearchProductsTool', $biz, [
                'query' => '',
                'in_stock_only' => true,
                'limit' => 5,
            ]);
        }

        if ($openDraft !== null || in_array('delivery_charge', $turnObjections, true) || array_intersect($intents, ['delivery', 'place_order', 'payment']) !== []) {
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

        // Match BOTH legacy (OB325) and current hyphenated invoices (ORD-2701-0016, OB-2612-0006)
        $hasExplicitInvoices = $turnText !== '' && preg_match_all('/\b(?:ORD|OB|INV)[-\s]?\d{2,4}(?:-\d{2,6})?\b/i', $turnText, $invMatches) > 0;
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
     * Extract structured order decision summary from tool traces for ai_runs & Test Bench.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array<string, mixed>|null
     */
    private function extractOrderDecisionTrace(array $toolTraces): ?array
    {
        $last = null;
        foreach ($toolTraces as $tr) {
            $tool = (string) ($tr['tool'] ?? '');
            $res = is_array($tr['result'] ?? null) ? $tr['result'] : null;
            if ($res === null) {
                continue;
            }
            if (in_array($tool, ['CreateOrderDraftTool', 'UpdateOrderDetailsTool'], true)) {
                $last = array_filter([
                    'tool' => $tool,
                    'status' => $res['status'] ?? null,
                    'order_id' => $res['order_id'] ?? null,
                    'invoice_no' => $res['invoice_no'] ?? null,
                    'merged' => $res['merged'] ?? null,
                    'idempotent_replay' => $res['idempotent_replay'] ?? null,
                    'grand_total' => $res['grand_total'] ?? null,
                    'missing_fields' => $res['missing_fields'] ?? null,
                ], fn ($v) => $v !== null);
            }
        }

        return $last;
    }

    /** Map pipeline outcome to canonical action enum: REPLY | ASK_CLARIFICATION | CREATE_ORDER | UPDATE_ORDER | CANCEL_ORDER | HANDOVER | DRAFT | NO_ACTION. */
    private function resolveFinalActionCode(string $finalAction, int $fallbackLevel, ?array $orderDecision): string
    {
        if (in_array($finalAction, ['ignored', 'skipped', 'stale'], true)) {
            return 'NO_ACTION';
        }
        $ordStatus = (string) ($orderDecision['status'] ?? '');
        if ($ordStatus === 'order_created') {
            return 'CREATE_ORDER';
        }
        if ($ordStatus === 'order_updated') {
            return 'UPDATE_ORDER';
        }
        if (in_array($ordStatus, ['order_cancelled', 'draft_cancelled'], true)) {
            return 'CANCEL_ORDER';
        }
        if ($finalAction === 'handoff') {
            return 'HANDOVER';
        }
        if ($finalAction === 'draft') {
            return 'DRAFT';
        }
        if ($fallbackLevel === 2 || $fallbackLevel === 3) {
            return 'ASK_CLARIFICATION';
        }

        return 'REPLY';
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

    /**
     * Step 5 — Unified Customer Information Parser.
     * Deterministically extracts Name (protected from synthetic handles & village/thana/district),
     * Primary & Alternative Mobile Number, Village/Area, Post Office, Union, Thana/Upazila,
     * District, and Full Delivery Address, and merges non-destructively onto Conversation.
     *
     * @return array<string, mixed>
     */
    private function extractAndMergeCustomerInfo(Conversation $conv, string $rawText): array
    {
        $parser = app(\App\Services\RuralAddressParser::class);
        $state = (array) ($conv->state_data ?? []);
        $existingParsed = is_array($state['parsed_customer'] ?? null) ? $state['parsed_customer'] : [];

        $dirty = false;

        // Hydrate from last 30 inbound customer messages (INCLUDING voice transcripts in meta['transcript']!)
        // so previously provided Name, Phone, or Address are NEVER forgotten or re-asked.
        if (empty($state['customer_history_hydrated'])) {
            $priorMsgs = ChatMessage::where('business_id', (int) $conv->business_id)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'in')
                ->where('sender', 'customer')
                ->orderByDesc('id')
                ->limit(30)
                ->get(['body', 'meta'])
                ->reverse()
                ->map(function (ChatMessage $m): string {
                    $b = trim((string) $m->body);
                    if ($b === '' && ! empty(($m->meta ?? [])['transcript'])) {
                        $b = trim((string) $m->meta['transcript']);
                    }

                    return $b;
                })
                ->filter(fn (string $b) => $b !== '')
                ->values();
            if ($priorMsgs->count() > 0) {
                $histParts = [
                    'village' => $existingParsed['village'] ?? ($state['collect']['village'] ?? null),
                    'post_office' => $existingParsed['post_office'] ?? null,
                    'union' => $existingParsed['union'] ?? null,
                    'thana' => $existingParsed['thana'] ?? ($state['collect']['thana'] ?? null),
                    'district' => $existingParsed['district'] ?? ($state['collect']['district'] ?? null),
                ];
                foreach ($priorMsgs as $hText) {
                    $hPhones = $parser->extractAllPhones((string) $hText);
                    if ($hPhones['phone'] !== null && empty($existingParsed['phone'])) {
                        $existingParsed['phone'] = $hPhones['phone'];
                        if (trim((string) ($conv->customer_phone ?? '')) === '') {
                            $conv->customer_phone = $hPhones['phone'];
                        }
                        $dirty = true;
                    }
                    if ($hPhones['alt_phone'] !== null && empty($existingParsed['alt_phone'])) {
                        $existingParsed['alt_phone'] = $hPhones['alt_phone'];
                        $dirty = true;
                    }
                    $hName = $parser->extractRealName((string) $hText);
                    if ($hName !== null && empty($existingParsed['name']) && ! $parser->isSyntheticName($hName) && ! $parser->isLocationToken($hName)) {
                        $existingParsed['name'] = $hName;
                        $state['real_customer_name'] = $hName;
                        $curN = trim((string) ($conv->customer_name ?? ''));
                        if ($curN === '' || $parser->isSyntheticName($curN) || $parser->isLocationToken($curN)) {
                            $conv->customer_name = $hName;
                        }
                        $dirty = true;
                    }
                    $hAddr = $parser->parseAndMerge((string) $hText, $histParts, $hPhones['phone'], $hName);
                    foreach (['village', 'post_office', 'union', 'thana', 'district'] as $pk) {
                        if (! empty($hAddr[$pk])) {
                            $histParts[$pk] = $hAddr[$pk];
                            $existingParsed[$pk] = $hAddr[$pk];
                            $dirty = true;
                        }
                    }
                }
                $hFormatted = $parser->formatAddress($existingParsed);
                if ($hFormatted !== '') {
                    $existingParsed['full_address'] = $hFormatted;
                    if (trim((string) ($conv->customer_address ?? '')) === '') {
                        $conv->customer_address = $hFormatted;
                    }
                    $dirty = true;
                }
                $state['customer_history_hydrated'] = true;
                $dirty = true;
            }
        }

        $existingAddrParts = [
            'village' => $existingParsed['village'] ?? ($state['collect']['village'] ?? null),
            'post_office' => $existingParsed['post_office'] ?? null,
            'union' => $existingParsed['union'] ?? null,
            'thana' => $existingParsed['thana'] ?? ($state['collect']['thana'] ?? null),
            'district' => $existingParsed['district'] ?? ($state['collect']['district'] ?? null),
        ];

        $phones = $parser->extractAllPhones($rawText);
        $extractedName = $parser->extractRealName($rawText);
        $addr = $parser->parseAndMerge($rawText, $existingAddrParts, $phones['phone'], $extractedName);

        // 1. Name: preserve previously captured real name; allow explicit customer correction ("নাম: ..."),
        //    NEVER overwrite with synthetic or location token.
        $currentName = trim((string) ($conv->customer_name ?? ''));
        $currentIsValid = $currentName !== '' && ! $parser->isSyntheticName($currentName) && ! $parser->isLocationToken($currentName);
        $hasExplicitNameCue = (bool) preg_match('/(?:আমার\s*)?নাম\s*[:\-–]?|\b(?:my\s+)?name\s*(?:is|:)/iu', $rawText);
        if ($extractedName !== null && ! $parser->isSyntheticName($extractedName) && ! $parser->isLocationToken($extractedName)) {
            if (! $currentIsValid || empty($existingParsed['name']) || ($hasExplicitNameCue && $extractedName !== $currentName)) {
                $conv->customer_name = $extractedName;
                $existingParsed['name'] = $extractedName;
                $state['real_customer_name'] = $extractedName;
                if (is_array($state['ai_order_draft'] ?? null)) {
                    $state['ai_order_draft']['customer_name'] = $extractedName;
                }
                $dirty = true;
            }
        } elseif ($currentIsValid && empty($existingParsed['name'])) {
            $existingParsed['name'] = $currentName;
            $state['real_customer_name'] = $currentName;
            $dirty = true;
        }

        // 2. Primary & Alternative Phone: if customer supplies a new valid 11-digit phone number,
        //    update primary phone, retain previous number in alt_phone, and sync any open draft!
        $currentPhone = trim((string) ($conv->customer_phone ?? ''));
        if ($phones['phone'] !== null) {
            if ($currentPhone === '') {
                $conv->customer_phone = $phones['phone'];
                $existingParsed['phone'] = $phones['phone'];
                if (is_array($state['ai_order_draft'] ?? null)) {
                    $state['ai_order_draft']['customer_phone'] = $phones['phone'];
                }
                $dirty = true;
            } elseif ($currentPhone !== $phones['phone']) {
                $existingParsed['alt_phone'] = $currentPhone;
                $conv->customer_phone = $phones['phone'];
                $existingParsed['phone'] = $phones['phone'];
                if (is_array($state['ai_order_draft'] ?? null)) {
                    $state['ai_order_draft']['customer_phone'] = $phones['phone'];
                }
                $dirty = true;
            }
        }
        if ($phones['alt_phone'] !== null && $phones['alt_phone'] !== ($existingParsed['phone'] ?? $currentPhone)) {
            $existingParsed['alt_phone'] = $phones['alt_phone'];
            $dirty = true;
        }

        // 3. Structured Address Parts (village, post_office, union, thana, district) — non-destructive merge
        //    with full customer-correction support (a newer shorter address MUST overwrite a longer stale one!).
        if ($addr['changed']) {
            foreach (['village', 'post_office', 'union', 'thana', 'district'] as $partKey) {
                if (! empty($addr[$partKey])) {
                    $existingParsed[$partKey] = $addr[$partKey];
                }
            }
            $formatted = $parser->formatAddress($existingParsed);
            if ($formatted !== '') {
                $existingParsed['full_address'] = $formatted;
                $conv->customer_address = $formatted;
                if (is_array($state['ai_order_draft'] ?? null)) {
                    $state['ai_order_draft']['customer_address'] = $formatted;
                }
            }
            $dirty = true;
        }

        if ($dirty) {
            $state['parsed_customer'] = $existingParsed;
            $conv->state_data = $state;
            $conv->save();

            // Keep seller-owned linked Customer record in sync when customer explicitly updates contact details
            if (SchemaGuard::hasColumn('conversations', 'customer_id') && $conv->customer_id) {
                $ownedCustomer = \App\Models\Customer::where('business_id', (int) $conv->business_id)
                    ->find((int) $conv->customer_id);
                if ($ownedCustomer) {
                    $cDirty = false;
                    if ($phones['phone'] !== null && $ownedCustomer->phone !== $phones['phone']) {
                        $ownedCustomer->phone = $phones['phone'];
                        $cDirty = true;
                    }
                    if ($addr['changed'] && ! empty($existingParsed['full_address']) && $ownedCustomer->address !== $existingParsed['full_address']) {
                        $ownedCustomer->address = $existingParsed['full_address'];
                        $cDirty = true;
                    }
                    if ($hasExplicitNameCue && $extractedName !== null && ! $parser->isSyntheticName($extractedName) && ! $parser->isLocationToken($extractedName) && $ownedCustomer->name !== $extractedName) {
                        $ownedCustomer->name = $extractedName;
                        $cDirty = true;
                    }
                    if ($cDirty) {
                        $ownedCustomer->save();
                    }
                }
            }
        }

        return [
            'name' => $existingParsed['name'] ?? ($currentIsValid ? $currentName : null),
            'phone' => $conv->customer_phone ?: ($existingParsed['phone'] ?? null),
            'alt_phone' => $existingParsed['alt_phone'] ?? null,
            'village' => $existingParsed['village'] ?? null,
            'post_office' => $existingParsed['post_office'] ?? null,
            'union' => $existingParsed['union'] ?? null,
            'thana' => $existingParsed['thana'] ?? null,
            'district' => $existingParsed['district'] ?? null,
            'district_en' => $parser->districtToEnglish($existingParsed['district'] ?? null),
            'full_address' => $conv->customer_address ?: ($existingParsed['full_address'] ?? null),
            'ambiguous_address' => (bool) ($addr['ambiguous'] ?? false),
            'missing_address_parts' => $parser->missingAddressParts($existingParsed, $rawText),
            'updated_this_turn' => $dirty,
        ];
    }

    /**
     * Step 8 — Unified AI v2 Dry-run Execution for Live AI Test Bench & Admin Sandbox.
     *
     * Runs the EXACT SAME Unified AI v2 Commerce Pipeline inside a rolled-back DB transaction
     * and NEVER calls OutboundReplySender, NEVER dispatches queue jobs, and NEVER creates or
     * modifies any production Customer, Conversation, Message, Order, or Handoff!
     *
     * @param  array<string, mixed>  $opts
     * @return array<string, mixed>
     */
    public function runDryRun(int $businessId, string $messageText, string $channel = 'tiktok', array $opts = []): array
    {
        $startedAt = microtime(true);
        $channel = \App\Services\InboxQueryService::normalizeChannel($channel);
        $rawText = trim($messageText);

        $sellerSetting = $this->sellerSettings->forBusiness($businessId);
        $policy = $this->policyEngine ?? app(PolicyEngine::class);
        $fallback = $this->fallbackResponder ?? app(FallbackResponder::class);
        $brainRules = $this->brainRuleEngine ?? app(BrainRuleEngine::class);
        $resolver = $this->productResolver ?? app(ProductResolver::class);
        $generator = $this->replyGenerator ?? app(ReplyGenerator::class);
        $validator = $this->replyValidator ?? app(ReplyValidator::class);

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $conv = Conversation::create([
                'business_id' => $businessId,
                'channel' => $channel,
                'external_id' => 'testbench-dryrun-'.bin2hex(random_bytes(4)),
                'customer_name' => trim((string) ($opts['customer_name'] ?? 'Test Customer')),
                'product_id' => ! empty($opts['product_id']) ? (int) $opts['product_id'] : null,
                'focus_at' => ! empty($opts['product_id']) ? now() : null,
                'ai_paused' => false,
                'needs_human' => false,
            ]);

            $incoming = ChatMessage::create([
                'business_id' => $businessId,
                'conversation_id' => $conv->id,
                'direction' => 'in',
                'sender' => 'customer',
                'body' => $rawText,
                'status' => 'sent',
                'meta' => ! empty($opts['referral']) && is_array($opts['referral']) ? ['referral' => $opts['referral']] : null,
            ]);

            $burst = collect([$incoming]);
            $stateMachine = app(\App\Services\Ai\ConversationStateMachine::class);
            $stateBefore = $stateMachine->current($conv);

            // 1. Pre-LLM guards (skip/silence/opt-out — preview uses auto mode so seller can test before enabling live AI)
            $previewSetting = clone $sellerSetting;
            $previewSetting->ai_mode = 'auto';
            $previewSetting->channel_modes_json = [
                'facebook' => 'auto', 'instagram' => 'auto', 'whatsapp' => 'auto', 'tiktok' => 'auto',
            ];
            $pre = $policy->evaluatePreGuards($conv, $previewSetting, $burst);
            if ($pre['action'] !== 'continue') {
                return [
                    'dry_run' => true,
                    'runtime' => 'unified_ai_v2',
                    'channel' => $channel,
                    'matched' => false,
                    'source' => 'policy_guard',
                    'reply' => '',
                    'verified' => true,
                    'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'diagnostics' => [
                        'intent' => [],
                        'product' => null,
                        'quantity' => null,
                        'customer_info' => null,
                        'applied_brain_rules' => null,
                        'knowledge_source' => null,
                        'pricing_decision' => null,
                        'discount_decision' => null,
                        'conversation_state' => ['before' => $stateBefore, 'after' => $stateBefore],
                        'order_decision' => null,
                        'generated_reply' => null,
                        'validation_result' => ['passed' => true, 'violations' => [], 'regenerated' => false],
                        'final_action' => 'NO_ACTION',
                        'error_reason' => (string) ($pre['reason'] ?? $pre['action']),
                    ],
                ];
            }

            // 2. Normalize + Unified Customer Info Parser + ContextBuilder
            $norm = $this->normalizer->normalizeMessage($incoming, $conv);
            $effectiveRaw = $rawText !== '' ? $rawText : (string) ($norm['normalized_text'] ?? '');
            $customerInfo = $this->extractAndMergeCustomerInfo($conv, $effectiveRaw);
            $context = $this->contextBuilder->build($conv);

            // 3. Understanding + Deterministic ProductResolver
            $uRes = $this->understanding->understand($conv, $context['prompt_text'], (string) ($norm['normalized_text'] ?? $rawText), [
                'is_payment_proof' => (bool) ($norm['is_payment_proof'] ?? false),
                'voice_failed' => (bool) ($norm['voice_failed'] ?? false),
                'matched_product_id' => $norm['matched_product_id'] ?? null,
                'raw_customer_text' => $effectiveRaw,
            ]);
            $productResolution = $resolver->resolve($businessId, $effectiveRaw, $conv, [
                'matched_product_id' => $norm['matched_product_id'] ?? null,
                'image_unmatched' => (bool) ($norm['image_unmatched'] ?? false),
                'image_description' => (string) ($norm['image_description'] ?? ''),
                'context_source_id' => $norm['context_source_id'] ?? null,
                'post_unmapped' => $norm['post_unmapped'] ?? null,
                'intents' => is_array($uRes['understanding']) ? (array) ($uRes['understanding']['intents'] ?? []) : [],
            ]);
            $understandingData = is_array($uRes['understanding'])
                ? $resolver->applyToUnderstanding($uRes['understanding'], $productResolution, $businessId)
                : null;

            $resolvedProduct = $productResolution['resolved_product_id'] !== null
                ? \App\Models\Product::where('business_id', $businessId)->find((int) $productResolution['resolved_product_id'])
                : null;
            if ($resolvedProduct) {
                $conv->product_id = $resolvedProduct->id;
                $conv->focus_at = now();
                $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::PRODUCT_CONFIRMED, false);
                $conv->save();
            }

            // 4. Quantity resolution (when product resolved)
            $qtyResolution = $resolvedProduct
                ? app(\App\Services\Ai\QuantityResolverService::class)->resolve($effectiveRaw, $resolvedProduct)
                : null;

            // 5. Central Brain Rules & Saved Q&A Evaluation
            $ruleEval = $brainRules->evaluate($businessId, $effectiveRaw, $conv, $resolvedProduct, $understandingData);

            // 6. Hybrid Retrieval + Read-Only Live Tools
            $retrieval = $this->retriever->retrieve($businessId, (string) ($norm['normalized_text'] ?? $rawText), $conv, $understandingData);
            $retrieval['brain_rules'] = $ruleEval;
            $toolTraces = $this->executeReadOnlyTools($businessId, $conv, $understandingData, $retrieval, $productResolution, (string) ($norm['normalized_text'] ?? $rawText));

            // 7. Post-understanding PolicyEngine
            $postPolicy = $policy->evaluatePostUnderstanding($conv, $previewSetting, $understandingData, $effectiveRaw);
            $customerLang = is_array($understandingData)
                ? (string) ($understandingData['language'] ?? 'banglish')
                : app(LanguageDetector::class)->detect($effectiveRaw, 'banglish');

            $draftText = null;
            $fallbackLevel = 1;
            $source = 'unified_ai_v2';
            $modelUsed = $uRes['model'] ?: null;
            $errorReason = null;
            $validatorTrace = ['passed' => true, 'violations' => [], 'regenerated' => false];
            $finalAction = 'sent';
            $totalIn = $uRes['input_tokens'];
            $totalOut = $uRes['output_tokens'];
            $totalBdt = $uRes['cost_bdt'];

            if ($ruleEval['enforced'] && $ruleEval['action'] === 'hide') {
                $finalAction = 'ignored';
                $fallbackLevel = 0;
                $source = 'brain_rule';
            } elseif ($postPolicy['action'] === 'silence') {
                $finalAction = 'ignored';
                $fallbackLevel = 0;
                $source = 'policy_guard';
                $errorReason = (string) ($postPolicy['reason'] ?? 'silence');
            } elseif ($ruleEval['enforced'] && $ruleEval['action'] === 'handover') {
                $finalAction = 'handoff';
                $source = 'brain_rule';
                $draftText = trim((string) ($ruleEval['rendered_reply'] ?? ''))
                    ?: $fallback->level4Holding($conv, $customerLang, 'customer_requested', null)['text'];
            } elseif ($ruleEval['enforced'] && in_array($ruleEval['action'], ['answer', 'draft'], true) && trim((string) ($ruleEval['rendered_reply'] ?? '')) !== '') {
                $draftText = trim((string) $ruleEval['rendered_reply']);
                $source = (string) $ruleEval['source'];
                $finalAction = $ruleEval['action'] === 'draft' ? 'draft' : 'sent';
                $modelUsed = $source === 'saved_qa' ? 'saved_qa_deterministic' : 'brain_rule_deterministic';
            } elseif ($postPolicy['action'] === 'voice_failed_handoff' || $postPolicy['action'] === 'hard_handoff') {
                $finalAction = 'handoff';
                $fallbackLevel = 4;
                $source = 'policy_handoff';
                $errorReason = (string) ($postPolicy['reason'] ?? 'handoff');
                $draftText = $fallback->level4Holding($conv, $customerLang, $errorReason, null)['text'];
            } else {
                $gen1 = $generator->generate($conv, $context['prompt_text'], (array) $understandingData, $retrieval, $toolTraces);
                $toolTraces = $gen1['tool_traces'];
                $modelUsed = $gen1['model'] ?: $modelUsed;
                $totalIn += $gen1['input_tokens'];
                $totalOut += $gen1['output_tokens'];
                $totalBdt += $gen1['cost_bdt'];

                if ($gen1['ok']) {
                    $val1 = $validator->validate($businessId, $gen1['text'], (array) $understandingData, $toolTraces, [$rawText]);
                    if ($val1['passed']) {
                        $draftText = $gen1['text'];
                        $fallbackLevel = ! empty($understandingData['needs_clarification']) ? 2 : 1;
                    } else {
                        $gen2 = $generator->generate($conv, $context['prompt_text'], (array) $understandingData, $retrieval, $toolTraces, $val1['critique']);
                        $toolTraces = $gen2['tool_traces'];
                        $totalIn += $gen2['input_tokens'];
                        $totalOut += $gen2['output_tokens'];
                        $totalBdt += $gen2['cost_bdt'];
                        $val2 = $gen2['ok']
                            ? $validator->validate($businessId, $gen2['text'], (array) $understandingData, $toolTraces, [$rawText])
                            : ['passed' => false, 'violations' => ['regeneration_failed'], 'critique' => ''];
                        if ($gen2['ok'] && $val2['passed']) {
                            $draftText = $gen2['text'];
                            $validatorTrace = ['passed' => true, 'violations' => [], 'regenerated' => true, 'first_violations' => $val1['violations']];
                        } else {
                            $validatorTrace = ['passed' => false, 'violations' => $val2['violations'], 'first_violations' => $val1['violations'], 'regenerated' => true];
                            $draftText = $fallback->level4Holding($conv, $customerLang, 'validator_failed_twice', null)['text'];
                            $fallbackLevel = 4;
                            $finalAction = 'handoff';
                            $errorReason = 'validator_failed_twice';
                        }
                    }
                } else {
                    $errorReason = (string) ($gen1['error'] ?? 'llm_generation_failed');
                    $validatorTrace = ['passed' => false, 'violations' => ['generation_error:'.$errorReason], 'regenerated' => false];
                    $draftText = $fallback->level4Holding($conv, $customerLang, $errorReason, null)['text'];
                    $fallbackLevel = 4;
                    $finalAction = 'handoff';
                }
            }

            // 8. Final Pre-Send Safety Gate (identical to live pipeline!)
            if ($finalAction !== 'ignored') {
                $cand = trim((string) ($draftText ?? ''));
                if ($cand === '' || $validator->containsZeroPrice($cand)) {
                    $block = $cand === '' ? 'blank_reply_blocked' : 'zero_price_detected';
                    $validatorTrace['passed'] = false;
                    $validatorTrace['final_safety_blocked'] = $block;
                    $validatorTrace['violations'][] = $block;
                    $draftText = $fallback->level4Holding($conv, $customerLang, $block, null)['text'];
                    $finalAction = 'handoff';
                    $fallbackLevel = 4;
                    $errorReason = $block;
                }
            }

            // 9. Assemble structured 14-point Diagnostics for Test Bench UI
            $pricingDecision = null;
            $discountDecision = null;
            foreach ($toolTraces as $tr) {
                $tn = (string) ($tr['tool'] ?? '');
                $r = is_array($tr['result'] ?? null) ? $tr['result'] : null;
                if ($tn === 'GetProductDetailsTool' && is_array($r['pricing_breakdown'] ?? null)) {
                    $pricingDecision = $r['pricing_breakdown'];
                } elseif ($tn === 'QuoteNegotiationTool' && ! empty($r['found'])) {
                    $discountDecision = [
                        'effective_price' => $r['effective_price'] ?? null,
                        'floor_price' => $r['floor_price'] ?? null,
                        'max_discount_pct' => $r['max_discount_pct'] ?? null,
                        'customer_offer' => $r['customer_offer'] ?? null,
                        'decision' => $r['decision'] ?? null,
                    ];
                }
            }

            $orderDecision = $this->extractOrderDecisionTrace($toolTraces);
            $stateAfter = $stateMachine->current($conv->fresh() ?? $conv);
            $finalActionCode = $this->resolveFinalActionCode($finalAction, $fallbackLevel, $orderDecision);
            $trainingProfile = $brainRules->loadTrainingProfile($businessId);

            return [
                'dry_run' => true,
                'runtime' => 'unified_ai_v2',
                'channel' => $channel,
                'matched' => trim((string) ($draftText ?? '')) !== '',
                'source' => $source,
                'reply' => trim((string) ($draftText ?? '')),
                'phrased' => true,
                'verified' => (bool) ($validatorTrace['passed'] ?? false),
                'model' => $modelUsed,
                'tokens' => $totalIn + $totalOut,
                'cost_bdt' => round($totalBdt, 4),
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'diagnostics' => [
                    'intent' => is_array($understandingData) ? (array) ($understandingData['intents'] ?? []) : [],
                    'language' => $customerLang,
                    'product' => [
                        'id' => $resolvedProduct?->id,
                        'name' => $resolvedProduct?->name,
                        'price' => $resolvedProduct ? (float) $resolvedProduct->effectivePrice() : null,
                        'source' => $productResolution['source'] ?? 'none',
                        'needs_clarification' => (bool) ($productResolution['needs_clarification'] ?? false),
                        'candidate_ids' => (array) ($productResolution['candidate_product_ids'] ?? []),
                    ],
                    'quantity' => $qtyResolution ? [
                        'status' => $qtyResolution['status'] ?? 'none',
                        'order_qty' => $qtyResolution['order_qty'] ?? null,
                        'requested_pieces' => $qtyResolution['requested_pieces'] ?? null,
                    ] : null,
                    'customer_info' => $customerInfo,
                    'applied_brain_rules' => [
                        'enforced' => (bool) ($ruleEval['enforced'] ?? false),
                        'source' => $ruleEval['source'] ?? 'none',
                        'action' => $ruleEval['action'] ?? null,
                        'rule' => $ruleEval['rule'] ?? null,
                        'candidates_count' => count((array) ($ruleEval['candidates'] ?? [])),
                        'guidance_rules' => (array) ($ruleEval['guidance_rules'] ?? []),
                    ],
                    'knowledge_source' => [
                        'saved_qa' => $ruleEval['knowledge_entry'] ?? null,
                        'retrieved_chunks' => array_map(fn ($c) => [
                            'source_type' => $c['source_type'] ?? null,
                            'title' => $c['title'] ?? null,
                            'score' => $c['score'] ?? null,
                        ], array_slice((array) ($retrieval['chunks'] ?? []), 0, 5)),
                        'shop_rules_count' => count((array) ($trainingProfile['shop_rules'] ?? [])),
                    ],
                    'pricing_decision' => $pricingDecision,
                    'discount_decision' => $discountDecision ?? $trainingProfile['discount_policy'],
                    'conversation_state' => [
                        'before' => $stateBefore,
                        'after' => $stateAfter,
                    ],
                    'order_decision' => $orderDecision,
                    'generated_reply' => trim((string) ($draftText ?? '')),
                    'validation_result' => $validatorTrace,
                    'final_action' => $finalActionCode,
                    'error_reason' => $errorReason,
                ],
            ];
        } finally {
            // Strict Dry-run Guarantee: roll back EVERY temporary test row so ZERO production side effects ever persist!
            \Illuminate\Support\Facades\DB::rollBack();
        }
    }
}
