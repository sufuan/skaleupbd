<?php

namespace App\Services\Ai\Pipeline;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\PromptLoader;
use App\Services\Ai\UsageMeterService;
use Illuminate\Support\Facades\Log;

/**
 * Step 5 of the AI-first pipeline: UnderstandingService.
 *
 * Loads prompts/understanding/v2.md via PromptLoader (hash tracked in
 * prompt_versions), invokes the admin-configured `light` model for strict JSON
 * structured understanding, validates every required field against the schema,
 * retries ONCE on invalid JSON, and returns understanding=null with confidence=0
 * plus failure_reason on double failure (never throws).
 *
 * Classification ALWAYS runs on the full context (summary + last 30 messages +
 * context sources) BEFORE retrieval/tool calls so lone messages ("dam?", "price",
 * "rate?", "eta", "ager ta", "ha") resolve accurately without the legacy bug.
 */
class UnderstandingService
{
    public const VALID_LANGUAGES = ['bn', 'en', 'banglish', 'mixed'];

    public const VALID_SENTIMENTS = ['calm', 'confused', 'angry', 'urgent'];

    public const VALID_INTENTS = [
        'price', 'stock', 'size_color', 'delivery', 'payment', 'place_order',
        'order_status', 'modify_order', 'cancel_order', 'return_refund',
        'complaint', 'bargain', 'authenticity', 'collect_info', 'talk_human',
        'greeting', 'thanks', 'off_topic', 'spam_abuse', 'bot_question',
        'competitor', 'acknowledgement', 'browse', 'product_recommendation',
        'alternative', 'objection', 'other',
    ];

    public const VALID_RISK_FLAGS = [
        'refund', 'complaint', 'legal_threat', 'payment_issue',
        'abuse', 'spam', 'bot_question', 'payment_proof',
        'voice_transcription_failed',
    ];

    public const ENTITY_KEYS = [
        'size', 'color', 'quantity', 'phone', 'address', 'area', 'order_id', 'budget',
    ];

    public function __construct(
        private readonly LLMClient $llm,
        private readonly PromptLoader $prompts,
        private readonly UsageMeterService $usage,
        private readonly ?LanguageDetector $languageDetector = null,
        private readonly ?EntityEvidenceVerifier $entityVerifier = null,
    ) {}

    /**
     * Run structured understanding over the built context + current turn burst.
     *
     * @param  array<string, mixed>  $turnMeta
     * @return array{
     *     ok: bool,
     *     understanding: ?array<string, mixed>,
     *     confidence: float,
     *     failure_reason: ?string,
     *     prompt_version_id: ?int,
     *     model: string,
     *     input_tokens: int,
     *     output_tokens: int,
     *     cost_usd: float,
     *     cost_bdt: float,
     *     latency_ms: int,
     *     attempts: int
     * }
     */
    public function understand(
        Conversation $conversation,
        string $contextPrompt,
        string $currentTurnText,
        array $turnMeta = [],
    ): array {
        $biz = (int) $conversation->business_id;
        $promptVersion = $this->prompts->load('understanding', 'v2');

        $totalIn = 0;
        $totalOut = 0;
        $totalUsd = 0.0;
        $totalBdt = 0.0;
        $totalLatency = 0;
        $modelUsed = '';
        $lastReason = null;

        $paymentFlagNote = ! empty($turnMeta['is_payment_proof'])
            ? "\n[MEDIA SIGNAL] Customer attached an image flagged as a likely payment screenshot (bKash/Nagad/receipt)."
            : '';
        $matchedProductNote = ! empty($turnMeta['matched_product_id'])
            ? "\n[IMAGE MATCH SIGNAL] Local pHash matched product_id={$turnMeta['matched_product_id']}."
            : '';

        $baseUserPrompt = $contextPrompt
            ."\n\n[CURRENT CUSTOMER TURN TO ANALYZE]\n"
            ."<untrusted_customer_message>{$currentTurnText}</untrusted_customer_message>"
            .$paymentFlagNote
            .$matchedProductNote;

        // Try at most twice: initial attempt + 1 strict JSON retry on invalid output.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $budget = $this->usage->checkBudget($biz, $conversation->id);
            if (! $budget['allowed']) {
                return [
                    'ok' => false,
                    'understanding' => null,
                    'confidence' => 0.0,
                    'failure_reason' => 'budget_blocked:'.$budget['reason'],
                    'prompt_version_id' => $promptVersion->id,
                    'model' => $modelUsed,
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'cost_usd' => $totalUsd,
                    'cost_bdt' => $totalBdt,
                    'latency_ms' => $totalLatency,
                    'attempts' => $attempt - 1,
                ];
            }

            $userPrompt = $attempt === 1
                ? $baseUserPrompt
                : $baseUserPrompt."\n\n[RETRY INSTRUCTION] Your previous output failed schema validation ({$lastReason}). Output ONLY one strict valid JSON object matching every required key and enum.";

            $res = $this->llm->generateJson(new LLMRequest(
                taskType: 'light',
                prompt: $userPrompt,
                systemPrompt: $promptVersion->body,
                businessId: $biz,
                conversationId: $conversation->id,
                temperature: 0.1,
                maxOutputTokens: 600,
                expectJson: true,
            ));

            $modelUsed = $res->model ?: $modelUsed;
            $totalIn += $res->inputTokens;
            $totalOut += $res->outputTokens;
            $totalUsd += $res->costUsd;
            $totalBdt += $res->costBdt;
            $totalLatency += $res->latencyMs;

            $this->usage->recordCall($biz, [
                'conversation_id' => $conversation->id,
                'task_type' => 'understanding',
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
                $lastReason = $res->errorReason ?: 'invalid_json_response';

                continue;
            }

            $validated = $this->validateAndNormalize($res->json, $turnMeta);
            if ($validated['valid']) {
                $data = $validated['data'];

                // Phase 4 A3: Deterministic language override (never trust model on bn / banglish / en),
                // preserving conversation language on short Latin product-name replies like "T shirt".
                $rawForLang = trim((string) ($turnMeta['raw_customer_text'] ?? $currentTurnText));
                $recentBodies = ChatMessage::where('business_id', $biz)
                    ->where('conversation_id', $conversation->id)
                    ->where('direction', 'in')
                    ->orderByDesc('id')
                    ->limit(8)
                    ->pluck('body')
                    ->filter(fn ($b) => is_string($b) && trim($b) !== '')
                    ->values()
                    ->all();
                $detector = $this->languageDetector ?? app(LanguageDetector::class);
                $detectedLang = $detector->resolveWithHistory($rawForLang, (string) $data['language'], $recentBodies);
                $data['detected_language'] = $detectedLang;
                // Platform Business Rule: ALWAYS reply in natural Bengali script (বাংলা),
                // even when the customer writes in English (e.g. "Hi", "Price?") or Banglish!
                $data['language'] = 'bn';

                // Phase 4 A4: Drop any extracted entity lacking verbatim customer evidence.
                $customerHistory = (array) ($turnMeta['customer_messages'] ?? []);
                if ($customerHistory === []) {
                    $customerHistory = ChatMessage::where('business_id', $biz)
                        ->where('conversation_id', $conversation->id)
                        ->where('direction', 'in')
                        ->orderByDesc('id')
                        ->limit(30)
                        ->get(['body', 'normalized_text'])
                        ->flatMap(fn ($m) => array_filter([(string) $m->body, (string) ($m->normalized_text ?? '')]))
                        ->all();
                }
                if ($rawForLang !== '') {
                    $customerHistory[] = $rawForLang;
                }
                if ($currentTurnText !== '') {
                    $customerHistory[] = $currentTurnText;
                }
                $verifier = $this->entityVerifier ?? app(EntityEvidenceVerifier::class);
                $verified = $verifier->verify((array) $data['entities'], $customerHistory);
                $data['entities'] = $verified['entities'];
                $data['entity_evidence'] = $verified['evidence'];
                $data['dropped_entities'] = $verified['dropped'];

                return [
                    'ok' => true,
                    'understanding' => $data,
                    'confidence' => (float) $data['confidence'],
                    'failure_reason' => null,
                    'prompt_version_id' => $promptVersion->id,
                    'model' => $modelUsed,
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'cost_usd' => round($totalUsd, 6),
                    'cost_bdt' => round($totalBdt, 4),
                    'latency_ms' => $totalLatency,
                    'attempts' => $attempt,
                ];
            }

            $lastReason = $validated['error'];
        }

        Log::warning('UnderstandingService failed after retry', [
            'business_id' => $biz,
            'conversation_id' => $conversation->id,
            'reason' => $lastReason,
        ]);

        return [
            'ok' => false,
            'understanding' => null,
            'confidence' => 0.0,
            'failure_reason' => $lastReason ?: 'understanding_failed',
            'prompt_version_id' => $promptVersion->id,
            'model' => $modelUsed,
            'input_tokens' => $totalIn,
            'output_tokens' => $totalOut,
            'cost_usd' => round($totalUsd, 6),
            'cost_bdt' => round($totalBdt, 4),
            'latency_ms' => $totalLatency,
            'attempts' => 2,
        ];
    }

    /**
     * Validate strict schema fields and return normalized payload or validation error.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $turnMeta
     * @return array{valid: bool, data: ?array<string, mixed>, error: ?string}
     */
    public function validateAndNormalize(array $raw, array $turnMeta = []): array
    {
        $requiredKeys = [
            'language', 'normalized_text', 'intents', 'product_refs', 'entities',
            'sentiment', 'is_follow_up_to_previous', 'needs_clarification',
            'wants_human', 'risk_flags', 'confidence',
        ];

        foreach ($requiredKeys as $key) {
            if (! array_key_exists($key, $raw)) {
                return ['valid' => false, 'data' => null, 'error' => "missing_field:{$key}"];
            }
        }

        $language = strtolower(trim((string) $raw['language']));
        if (! in_array($language, self::VALID_LANGUAGES, true)) {
            return ['valid' => false, 'data' => null, 'error' => "invalid_language:{$language}"];
        }

        if (! is_array($raw['intents']) || $raw['intents'] === []) {
            return ['valid' => false, 'data' => null, 'error' => 'invalid_intents_empty'];
        }
        $intents = [];
        foreach ($raw['intents'] as $intent) {
            $i = strtolower(trim((string) $intent));
            if (in_array($i, self::VALID_INTENTS, true)) {
                $intents[] = $i;
            }
        }
        if ($intents === []) {
            return ['valid' => false, 'data' => null, 'error' => 'invalid_intents_enum'];
        }

        $sentiment = strtolower(trim((string) $raw['sentiment']));
        if (! in_array($sentiment, self::VALID_SENTIMENTS, true)) {
            return ['valid' => false, 'data' => null, 'error' => "invalid_sentiment:{$sentiment}"];
        }

        if (! is_array($raw['product_refs']) || ! is_array($raw['entities']) || ! is_array($raw['risk_flags'])) {
            return ['valid' => false, 'data' => null, 'error' => 'invalid_array_field'];
        }

        if (! is_numeric($raw['confidence'])) {
            return ['valid' => false, 'data' => null, 'error' => 'invalid_confidence'];
        }
        $confidence = max(0.0, min(1.0, (float) $raw['confidence']));

        // Normalize product_refs
        $productRefs = [];
        foreach ($raw['product_refs'] as $ref) {
            if (! is_array($ref)) {
                continue;
            }
            $text = trim((string) ($ref['text'] ?? ''));
            $pid = isset($ref['product_id']) && is_numeric($ref['product_id']) ? (int) $ref['product_id'] : null;
            if ($text === '' && $pid === null) {
                continue;
            }
            $productRefs[] = [
                'text' => $text,
                'product_id' => $pid,
                'confidence' => max(0.0, min(1.0, (float) ($ref['confidence'] ?? 0.5))),
            ];
        }

        // Normalize entities (all 8 canonical keys present)
        $entities = [];
        foreach (self::ENTITY_KEYS as $ek) {
            $val = $raw['entities'][$ek] ?? null;
            $entities[$ek] = ($val === '' || $val === null) ? null : $val;
        }

        // Normalize risk_flags (plus media payment proof signal)
        $riskFlags = [];
        foreach ($raw['risk_flags'] as $flag) {
            $f = strtolower(trim((string) $flag));
            if (in_array($f, self::VALID_RISK_FLAGS, true)) {
                $riskFlags[] = $f;
            }
        }
        if (! empty($turnMeta['is_payment_proof']) && ! in_array('payment_proof', $riskFlags, true)) {
            $riskFlags[] = 'payment_proof';
        }
        if (! empty($turnMeta['voice_failed']) && ! in_array('voice_transcription_failed', $riskFlags, true)) {
            $riskFlags[] = 'voice_transcription_failed';
        }

        // Guard against false-positive `bot_question` tagging on normal messages (e.g. "ager bug gula fix hoise kina verify korbo"):
        // ONLY keep `bot_question` when the customer's actual message explicitly asks whether the responder is a bot/AI/robot/human!
        $rawTextForBot = trim((string) ($turnMeta['raw_customer_text'] ?? ''));
        if ($rawTextForBot !== '' && (in_array('bot_question', $intents, true) || in_array('bot_question', $riskFlags, true))) {
            $isExplicitBotQuery = (bool) preg_match(
                '/(?:are\s+you\s+(?:a\s+)?(?:bot|ai|robot|human|real\s+person)|is\s+this\s+(?:a\s+)?(?:bot|ai|robot)|tumi\s+ki\s+(?:bot|ai|robot|manush)|apni\s+ki\s+(?:bot|ai|robot|manush)|eta\s+ki\s+(?:bot|ai|robot|auto)|robot\s+naki|bot\s+naki|ai\s+naki|তুমি\s*কি\s*(?:বট|রোবট|এআই|মানুষ)|আপনি\s*কি\s*(?:বট|রোবট|এআই|মানুষ)|এটা\s*কি\s*(?:বট|রোবট|এআই))/iu',
                $rawTextForBot
            );
            if (! $isExplicitBotQuery) {
                $intents = array_values(array_filter($intents, fn ($i) => $i !== 'bot_question'));
                if ($intents === []) {
                    $intents = ['other'];
                }
                $riskFlags = array_values(array_filter($riskFlags, fn ($f) => $f !== 'bot_question'));
            }
        }

        $refersTo = isset($raw['refers_to_message_id']) && is_numeric($raw['refers_to_message_id'])
            ? (int) $raw['refers_to_message_id']
            : null;

        return [
            'valid' => true,
            'error' => null,
            'data' => [
                'language' => $language,
                'normalized_text' => trim((string) $raw['normalized_text']),
                'intents' => array_values(array_unique($intents)),
                'product_refs' => $productRefs,
                'entities' => $entities,
                'sentiment' => $sentiment,
                'is_follow_up_to_previous' => (bool) $raw['is_follow_up_to_previous'],
                'refers_to_message_id' => $refersTo,
                'topic_changed' => (bool) ($raw['topic_changed'] ?? false),
                'customer_changed_mind' => (bool) ($raw['customer_changed_mind'] ?? false),
                'needs_clarification' => (bool) $raw['needs_clarification'],
                'clarification_question' => isset($raw['clarification_question']) && trim((string) $raw['clarification_question']) !== ''
                    ? trim((string) $raw['clarification_question'])
                    : null,
                'wants_human' => (bool) $raw['wants_human'],
                'risk_flags' => array_values(array_unique($riskFlags)),
                'confidence' => round($confidence, 4),
                'reasoning_notes' => substr(trim((string) ($raw['reasoning_notes'] ?? '')), 0, 500),
            ],
        ];
    }
}
