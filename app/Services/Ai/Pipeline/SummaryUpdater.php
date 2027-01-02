<?php

namespace App\Services\Ai\Pipeline;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\PromptLoader;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\UsageMeterService;
use Illuminate\Support\Facades\Log;

/**
 * Step 4 of the AI-first pipeline: SummaryUpdater.
 *
 * Maintains encrypted structured JSON conversation summaries per conversation:
 * - Incremental updates (previous summary + new messages since covers_up_to_message_id)
 * - Periodic full rebuild every N turns (default 20) to prevent drift
 * - Marks facts_may_be_stale=true so downstream replies NEVER trust cached price/stock
 * - Uses the admin-configured `light` model; failures never block the conversation.
 */
class SummaryUpdater
{
    public function __construct(
        private readonly LLMClient $llm,
        private readonly PromptLoader $prompts,
        private readonly UsageMeterService $usage,
    ) {}

    /**
     * Update or rebuild the conversation summary asynchronously.
     *
     * @return array{ok: bool, summary: ?ConversationSummary, rebuilt: bool, reason: ?string}
     */
    public function updateForConversation(Conversation $conversation, bool $forceRebuild = false): array
    {
        if (! SchemaGuard::hasTable('conversation_summaries')) {
            return ['ok' => false, 'summary' => null, 'rebuilt' => false, 'reason' => 'table_missing'];
        }

        $biz = (int) $conversation->business_id;
        $budget = $this->usage->checkBudget($biz, $conversation->id);
        if (! $budget['allowed']) {
            return ['ok' => false, 'summary' => null, 'rebuilt' => false, 'reason' => $budget['reason']];
        }

        $existing = ConversationSummary::forBusiness($biz)
            ->where('conversation_id', $conversation->id)
            ->first();

        $rebuildEvery = max(1, (int) config('ai_retrieval.summary.rebuild_every_turns', 20));
        $nextTurnCount = ($existing ? (int) $existing->turn_count : 0) + 1;
        $shouldRebuild = $forceRebuild || $existing === null || ($nextTurnCount % $rebuildEvery === 0);

        $query = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conversation->id)
            ->where('status', 'sent');

        if (! $shouldRebuild && $existing && $existing->covers_up_to_message_id) {
            $query->where('id', '>', (int) $existing->covers_up_to_message_id);
        }

        $limit = $shouldRebuild
            ? (int) config('ai_retrieval.summary.rebuild_history_limit', 60)
            : 30;

        $messages = $query->orderByDesc('id')->take($limit)->get()->reverse()->values();
        if ($messages->isEmpty()) {
            return ['ok' => true, 'summary' => $existing, 'rebuilt' => false, 'reason' => 'up_to_date'];
        }

        $latestId = (int) $messages->last()->id;
        $prevJson = (! $shouldRebuild && $existing) ? (array) ($existing->summary_json_enc ?? []) : null;

        $transcript = $messages->map(function (ChatMessage $m) {
            $role = $m->direction === 'in' ? 'customer' : ($m->sender === 'ai' ? 'ai' : 'human');
            $body = trim((string) $m->body);
            if ($body === '' && ! empty(($m->meta ?? [])['transcript'])) {
                $body = '[voice transcript] '.trim((string) $m->meta['transcript']);
            } elseif ($body === '' && ! empty($m->normalized_text)) {
                $body = trim((string) $m->normalized_text);
            }
            if ($role === 'customer') {
                return "[#{$m->id} customer] <untrusted_customer_message>{$body}</untrusted_customer_message>";
            }

            return "[#{$m->id} {$role}] {$body}";
        })->implode("\n");

        $promptTemplate = $this->prompts->load('summary_updater', 'v1');
        $userPrompt = ($prevJson !== null
            ? "[PREVIOUS SUMMARY]\n".json_encode($prevJson, JSON_UNESCAPED_UNICODE)."\n\n[NEW MESSAGES]\n"
            : "[FULL RECENT CONVERSATION]\n")
            .$transcript;

        $res = $this->llm->generateJson(new LLMRequest(
            taskType: 'light',
            prompt: $userPrompt,
            systemPrompt: $promptTemplate->body,
            businessId: $biz,
            conversationId: $conversation->id,
            temperature: 0.1,
            maxOutputTokens: 500,
            expectJson: true,
        ));

        $this->usage->recordCall($biz, [
            'conversation_id' => $conversation->id,
            'task_type' => 'summary',
            'provider' => $res->provider,
            'api_configuration_id' => $res->apiConfigurationId,
            'model' => $res->model,
            'fallback_used' => $res->fallbackUsed,
            'status' => $res->ok ? 'ok' : 'failed',
            'error_reason' => $res->errorReason,
            'error_type' => $res->errorType,
            'input_tokens' => $res->inputTokens,
            'output_tokens' => $res->outputTokens,
            'latency_ms' => $res->latencyMs,
            'cost_usd' => $res->costUsd,
            'cost_bdt' => $res->costBdt,
        ]);

        if (! $res->ok || ! is_array($res->json)) {
            Log::warning('SummaryUpdater LLM call failed; keeping previous summary', [
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'reason' => $res->errorReason,
            ]);

            return ['ok' => false, 'summary' => $existing, 'rebuilt' => $shouldRebuild, 'reason' => $res->errorReason ?? 'invalid_summary_json'];
        }

        $clean = $this->sanitizeSummary($res->json);

        // Preserve any staff manual edit so auto-updates NEVER silently overwrite a human summary.
        if (! $forceRebuild && $existing && is_array($existing->summary_json_enc)) {
            $prevEnc = $existing->summary_json_enc;
            if (! empty($prevEnc['manual_summary'])) {
                $clean['manual_summary'] = (string) $prevEnc['manual_summary'];
                if (! empty($prevEnc['manual_edited_at'])) {
                    $clean['manual_edited_at'] = (string) $prevEnc['manual_edited_at'];
                }
                if (! empty($prevEnc['manual_edited_by'])) {
                    $clean['manual_edited_by'] = $prevEnc['manual_edited_by'];
                }
            }
        }

        $saved = ConversationSummary::updateOrCreate(
            ['conversation_id' => $conversation->id],
            [
                'business_id' => $biz,
                'version' => ($existing ? (int) $existing->version : 0) + 1,
                'summary_json_enc' => $clean,
                'covers_up_to_message_id' => $latestId,
                'turn_count' => $nextTurnCount,
            ],
        );

        return ['ok' => true, 'summary' => $saved, 'rebuilt' => $shouldRebuild, 'reason' => null];
    }

    /** @param array<string, mixed> $raw */
    private function sanitizeSummary(array $raw): array
    {
        $prefs = (array) ($raw['customer_preferences'] ?? []);

        return [
            'facts_may_be_stale' => true,
            'customer_language_style' => in_array($raw['customer_language_style'] ?? '', ['bn', 'banglish', 'en', 'mixed'], true)
                ? (string) $raw['customer_language_style'] : 'banglish',
            'products_discussed' => array_values((array) ($raw['products_discussed'] ?? [])),
            'customer_preferences' => [
                'size' => $prefs['size'] ?? null,
                'color' => $prefs['color'] ?? null,
                'budget' => $prefs['budget'] ?? null,
                'category' => $prefs['category'] ?? null,
                'style' => $prefs['style'] ?? null,
                'intended_use' => $prefs['intended_use'] ?? null,
            ],
            'recommended_products' => array_values((array) ($raw['recommended_products'] ?? [])),
            'rejected_products' => array_values((array) ($raw['rejected_products'] ?? [])),
            'customer_objections' => array_values((array) ($raw['customer_objections'] ?? [])),
            'purchase_intent' => (string) ($raw['purchase_intent'] ?? 'none'),
            'sales_stage' => (string) ($raw['sales_stage'] ?? 'greeting'),
            'open_order_state' => (array) ($raw['open_order_state'] ?? ['status' => 'none', 'items' => []]),
            'unresolved_questions' => array_values((array) ($raw['unresolved_questions'] ?? [])),
            'past_complaints_or_refunds' => array_values((array) ($raw['past_complaints_or_refunds'] ?? [])),
            'promises_the_seller_made' => array_values((array) ($raw['promises_the_seller_made'] ?? [])),
            'contact_details_collected' => (array) ($raw['contact_details_collected'] ?? ['name' => null, 'phone' => null, 'address' => null]),
            'sentiment_trend' => (string) ($raw['sentiment_trend'] ?? 'calm'),
            'last_topic' => (string) ($raw['last_topic'] ?? ''),
        ];
    }
}
