<?php

namespace App\Services\Ai\Pipeline;

use App\Jobs\Ai\RunAiPipelineJob;
use App\Jobs\Ai\UpdateConversationSummaryJob;
use App\Models\AiRun;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\SellerSetting;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\UsageMeterService;
use App\Services\PhoneNormalizer;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Phase 3 AI-first Core Pipeline Orchestrator (Steps 1 to 6 — ANALYSIS ONLY).
 *
 * Runs ONLY when seller_settings.ai_pipeline_mode is `shadow` or `ai_first`.
 * Executes:
 *   1. Per-conversation Cache::lock + burst merging + skip/safety/budget guards
 *   2. MessageNormalizer (original preserved, normalized_text + media/context_sources)
 *   3. ContextBuilder (9 labeled sections + untrusted delimiters + encrypted snapshot)
 *   4. UnderstandingService (prompts/understanding/v2.md, strict JSON, retry once)
 *   5. HybridRetriever (exact + Bangla/Banglish lexical + semantic cosine, <=800 tokens)
 *   6. Read-only ToolRegistry execution (never mutates orders/stock/points/negotiation)
 *   7. Persists complete audit trace in `ai_runs` with `final_action='shadow'` and
 *      dispatches async `UpdateConversationSummaryJob`.
 *
 * ZERO customer-facing replies are generated or sent in Phase 3.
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

    /**
     * Compute clamped debounce window (5 to 10 seconds per Phase 3 specification).
     */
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

    /**
     * Entry point executed by RunAiPipelineJob under a per-conversation Cache::lock.
     */
    public function runForConversation(int $conversationId, ?int $triggerMessageId = null): ?AiRun
    {
        if (! SchemaGuard::hasTable('ai_runs') || ! SchemaGuard::hasTable('seller_settings')) {
            return null;
        }

        $lock = Cache::lock('ai-pipeline-conv-'.$conversationId, 120);
        if (! $lock->acquire()) {
            return null;
        }

        try {
            return $this->runLocked($conversationId, $triggerMessageId);
        } catch (\Throwable $e) {
            Log::error('AI-first pipeline run caught unexpected exception (legacy unaffected)', [
                'conversation_id' => $conversationId,
                'error_class' => get_class($e),
            ]);

            return null;
        } finally {
            $lock->release();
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
        $mode = (string) ($sellerSetting->ai_pipeline_mode ?: SellerSetting::PIPELINE_LEGACY);
        if ($mode === SellerSetting::PIPELINE_LEGACY) {
            return null;
        }

        // Collect merged burst of consecutive customer messages since the last
        // outbound reply OR the last completed shadow/ai_first run.
        $burst = $this->collectUnprocessedBurst($conv, $triggerMessageId);
        if ($burst->isEmpty()) {
            return null;
        }

        /** @var ChatMessage $latestMsg */
        $latestMsg = $burst->last();
        $burstIds = $burst->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Loop prevention & operational skip checks (record skip reason in ai_runs).
        $skipReason = $this->detectSkipReason($conv, $sellerSetting, $burst);
        if ($skipReason !== null) {
            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, $skipReason, $burstIds, $startedAt);
        }

        // Budget gate before any LLM/STT/vision/embed call.
        $budget = $this->usage->checkBudget($biz, $conv->id);
        if (! $budget['allowed']) {
            return $this->recordSkippedRun($biz, $conv, $latestMsg, $mode, 'budget_exceeded:'.$budget['reason'], $burstIds, $startedAt);
        }

        // Step 2: Normalize every message in the burst (never throws; preserves original body).
        $normTexts = [];
        $rawTexts = [];
        $normStatuses = [];
        $isPaymentProof = false;
        $imageUnmatched = false;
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

        // Step 3: Build 9-section context + encrypted snapshot.
        $context = $this->contextBuilder->build($conv);

        // Step 5: Structured understanding via prompts/understanding/v2.md (light model)
        // + deterministic LanguageDetector (A3) + EntityEvidenceVerifier (A4).
        $uRes = $this->understanding->understand($conv, $context['prompt_text'], $mergedTurnText, [
            'is_payment_proof' => $isPaymentProof,
            'voice_failed' => $voiceFailed,
            'matched_product_id' => $matchedProductId,
            'raw_customer_text' => $mergedRawText !== '' ? $mergedRawText : $mergedTurnText,
        ]);

        // Phase 4 A2: Deterministic ProductResolver overrides stale focus & drops hallucinated LLM product_ids.
        $resolver = $this->productResolver ?? app(ProductResolver::class);
        $productResolution = $resolver->resolve(
            $biz,
            $mergedRawText !== '' ? $mergedRawText : $mergedTurnText,
            $conv,
            [
                'matched_product_id' => $matchedProductId,
                'image_unmatched' => $imageUnmatched,
                'context_source_id' => $contextSourceId,
                'post_unmapped' => $postUnmapped,
                'intents' => is_array($uRes['understanding']) ? (array) ($uRes['understanding']['intents'] ?? []) : [],
            ],
        );

        $understandingData = $uRes['understanding'];
        if (is_array($understandingData)) {
            $understandingData = $resolver->applyToUnderstanding($understandingData, $productResolution, $biz);
        }

        // Stale-run check: did a newer inbound customer message arrive while we were analyzing?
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
                'understanding_json' => $uRes['understanding'],
                'context_snapshot_enc' => $context['snapshot'],
                'validator_result_json' => [
                    'phase3_analysis_only' => true,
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

            // Re-dispatch cleanly for the newer burst (outside current lock after return).
            RunAiPipelineJob::dispatch($conv->id, $newerInboundId)
                ->delay(now()->addSeconds($this->debounceSeconds($biz)));

            return $staleRun;
        }

        // Step 6: Hybrid retrieval (exact + Bangla/Banglish lexical + semantic, <=800 tokens).
        $retrieval = $this->retriever->retrieve($biz, $mergedTurnText, $conv, $understandingData);

        // Step 7: Execute READ-ONLY tools based on deterministic ProductResolver + understanding.
        $toolTraces = $this->executeReadOnlyTools($biz, $conv, $understandingData, $retrieval, $productResolution);

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        // Phase 3 NEVER sends customer replies — final_action is ALWAYS 'shadow'.
        $run = AiRun::create([
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $latestMsg->id,
            'pipeline_mode' => $mode,
            'prompt_version_id' => $uRes['prompt_version_id'],
            'model_understanding' => $uRes['model'] ?: null,
            'model_generation' => null,
            'understanding_json' => $understandingData,
            'retrieved_ids_json' => $retrieval['retrieved_ids'],
            'tool_calls_json' => $toolTraces,
            'context_snapshot_enc' => $context['snapshot'],
            'draft_text' => null,
            'validator_result_json' => [
                'phase3_analysis_only' => true,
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
                'retrieval_tokens' => $retrieval['total_tokens'],
                'retrieval_semantic_used' => $retrieval['semantic_used'],
                'discussed_product_ids' => $retrieval['discussed_product_ids'],
            ],
            'final_action' => 'shadow',
            'fallback_level' => 0,
            'latency_ms' => $latencyMs,
            'input_tokens' => $uRes['input_tokens'],
            'output_tokens' => $uRes['output_tokens'],
            'cost_usd' => $uRes['cost_usd'],
            'cost_bdt' => $uRes['cost_bdt'],
        ]);

        // Increment daily ai_runs_count on usage_meter (tokens/cost already logged per call).
        $this->usage->recordCall($biz, [
            'conversation_id' => $conv->id,
            'task_type' => 'pipeline_turn',
            'provider' => 'pipeline',
            'model' => $uRes['model'] ?: 'shadow',
            'status' => $uRes['ok'] ? 'ok' : 'degraded',
            'latency_ms' => $latencyMs,
            'count_as_run' => true,
        ]);

        // Step 4: Dispatch async structured summary updater (never blocks turn).
        try {
            UpdateConversationSummaryJob::dispatch($conv->id);
        } catch (\Throwable) {
        }

        return $run;
    }

    /**
     * Collect all consecutive customer inbound messages forming the current turn burst.
     *
     * @return Collection<int, ChatMessage>
     */
    private function collectUnprocessedBurst(Conversation $conv, ?int $triggerMessageId)
    {
        $biz = (int) $conv->business_id;

        $lastProcessedId = (int) (AiRun::forBusiness($biz)
            ->where('conversation_id', $conv->id)
            ->whereIn('final_action', ['shadow', 'sent', 'draft', 'handoff', 'fallback', 'skipped'])
            ->max('inbound_message_id') ?? 0);

        $lastOutId = (int) (ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->max('id') ?? 0);

        $afterId = max($lastProcessedId, $lastOutId);

        $burst = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(20)
            ->get();

        // Fallback if legacy already sent an outbound reply BEFORE the debounced shadow job ran:
        // still analyze the triggered inbound burst so shadow runs are not starved by legacy replies!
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

        return $burst;
    }

    /**
     * Evaluate all safety, loop-prevention, pause, standby, and spam skip guards.
     *
     * @param  Collection<int, ChatMessage>  $burst
     */
    private function detectSkipReason(Conversation $conv, SellerSetting $sellerSetting, $burst): ?string
    {
        $biz = (int) $conv->business_id;

        // 1. Platform-wide panic switch
        $globalAutonomy = (array) $this->settings->get('ai.autonomy', []);
        if (! empty($globalAutonomy['panic'])) {
            return 'platform_panic_enabled';
        }

        // 2. Shop AI mode off (either seller_settings.ai_mode or legacy channel autonomy = off)
        if ($sellerSetting->ai_mode === 'off') {
            return 'ai_mode_off';
        }
        $channel = (string) ($conv->channel ?: 'facebook');
        $shopAutonomy = (array) $this->settings->bizGet($biz, "ai.{$biz}.autonomy", 'ai.autonomy', []);
        if (($shopAutonomy[$channel] ?? null) === 'off') {
            return 'channel_ai_mode_off';
        }

        // 3. Conversation human-paused
        if ((bool) $conv->ai_paused) {
            return 'conversation_human_paused';
        }

        // 4. Standby flag from Zernio/Meta handover protocol (another app owns thread)
        foreach ($burst as $msg) {
            $meta = (array) ($msg->meta ?? []);
            if (! empty($meta['standby'])) {
                return 'conversation_in_standby';
            }
        }

        // 5. Recent human/seller manual reply inside the conversation
        $recentHumanMins = max(1, (int) config('ai_retrieval.debounce.recent_human_reply_minutes', 10));
        $recentHumanReply = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->whereIn('sender', ['staff', 'human', 'seller', 'agent'])
            ->where('created_at', '>=', now()->subMinutes($recentHumanMins))
            ->exists();
        if ($recentHumanReply) {
            return 'recent_human_reply';
        }

        // 6. Blacklisted customer
        $phone = PhoneNormalizer::normalize((string) ($conv->customer_phone ?? ''));
        if ($phone !== '' && Customer::where('business_id', $biz)->where('phone', $phone)->where('is_blacklisted', true)->exists()) {
            return 'customer_blacklisted';
        }

        // 7. Obvious spam burst (matches RuleBrainService spam keywords)
        $joined = mb_strtolower($burst->pluck('body')->implode(' '), 'UTF-8');
        foreach ((array) (RuleBrainService::INTENTS['spam'] ?? []) as $spamWord) {
            if ($spamWord !== '' && str_contains($joined, mb_strtolower($spamWord, 'UTF-8'))) {
                return 'spam_detected';
            }
        }

        return null;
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
    ): AiRun {
        return AiRun::create([
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $latestMsg->id,
            'pipeline_mode' => $mode,
            'validator_result_json' => [
                'phase3_analysis_only' => true,
                'skip_reason' => $reason,
                'burst_message_ids' => $burstIds,
            ],
            'final_action' => 'skipped',
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cost_usd' => 0,
            'cost_bdt' => 0,
        ]);
    }

    /**
     * Select and run relevant whitelisted READ-ONLY tools based on structured
     * understanding + hybrid retrieval results.
     *
     * @param  array<string, mixed>|null  $understanding
     * @param  array<string, mixed>  $retrieval
     * @return list<array<string, mixed>>
     */
    private function executeReadOnlyTools(
        int $biz,
        Conversation $conv,
        ?array $understanding,
        array $retrieval,
        array $productResolution,
    ): array {
        $traces = [];
        $intents = is_array($understanding) ? (array) ($understanding['intents'] ?? []) : [];
        $entities = is_array($understanding) ? (array) ($understanding['entities'] ?? []) : [];

        // Phase 4 A2: Use ONLY ProductResolver's verified product_id (never fall back to stale focus
        // or unverified retrieval IDs when clarification is required!).
        $primaryProductId = $productResolution['resolved_product_id'] !== null
            ? (int) $productResolution['resolved_product_id']
            : null;
        $candidateIds = array_map('intval', (array) ($productResolution['candidate_product_ids'] ?? []));

        // If 2+ ambiguous candidates matched (e.g. Cotton Panjabi 1 & 2), fetch candidate names/prices
        // ONLY for those verified candidates so ReplyGenerator can ask "which one?" accurately.
        $needsProduct = array_intersect($intents, ['price', 'stock', 'size_color', 'place_order', 'bargain', 'authenticity', 'collect_info']) !== [];
        if ($primaryProductId === null && $candidateIds !== [] && $needsProduct) {
            foreach (array_slice($candidateIds, 0, 3) as $cid) {
                $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, ['product_id' => $cid]);
            }
        }

        // Product details & stock check when a single verified product is resolved.
        if ($primaryProductId !== null && $needsProduct) {
            $traces[] = $this->tools->execute('GetProductDetailsTool', $biz, ['product_id' => $primaryProductId]);
            $traces[] = $this->tools->execute('CheckStockTool', $biz, [
                'product_id' => $primaryProductId,
                'variant' => trim(implode(' ', array_filter([$entities['size'] ?? null, $entities['color'] ?? null]))),
                'quantity' => is_numeric($entities['quantity'] ?? null) ? max(1, (int) $entities['quantity']) : 1,
            ]);
        }

        // Delivery info
        if (array_intersect($intents, ['delivery', 'place_order', 'payment']) !== []) {
            $traces[] = $this->tools->execute('GetDeliveryInfoTool', $biz, [
                'area' => (string) ($entities['area'] ?? $entities['address'] ?? ''),
            ]);
        }

        // Bargaining quote (STRICTLY READ-ONLY in Phase 3!)
        if (in_array('bargain', $intents, true) && $primaryProductId !== null) {
            $traces[] = $this->tools->execute('QuoteNegotiationTool', $biz, [
                'product_id' => $primaryProductId,
                'conversation_id' => $conv->id,
                'customer_offer' => is_numeric($entities['budget'] ?? null) ? (float) $entities['budget'] : null,
            ]);
        }

        // Order status lookup (privacy-strict)
        if (array_intersect($intents, ['order_status', 'modify_order', 'cancel_order']) !== []) {
            $orderArgs = ['conversation_id' => $conv->id];
            if (! empty($entities['order_id'])) {
                $orderArgs['invoice_no'] = (string) $entities['order_id'];
            }
            $traces[] = $this->tools->execute('LookupOrderStatusTool', $biz, $orderArgs);
        }

        // Shop policies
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
}
