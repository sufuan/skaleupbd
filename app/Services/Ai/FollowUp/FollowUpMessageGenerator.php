<?php

namespace App\Services\Ai\FollowUp;

use App\Models\AiFollowUp;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\MerchantPublicProfileService;
use App\Services\Ai\Pipeline\ContextBuilder;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\Pipeline\ToolLeakGuard;
use App\Services\Ai\Tools\GetDeliveryInfoTool;
use App\Services\Ai\Tools\GetProductDetailsTool;
use App\Services\Ai\Tools\SearchProductsTool;

/**
 * Phase 7 — Grounded Follow-up Message Intelligence Engine.
 *
 * Uses the Unified Brain (`ContextBuilder`, `LLMClient`, `ReplyValidator`,
 * `ToolLeakGuard`, `MerchantPublicProfileService`, and live product tools) to
 * generate natural, contextual Bengali continuations without ever mutating the
 * conversation's journey state or trusting stale price/stock snapshots.
 */
class FollowUpMessageGenerator
{
    /** @var list<string> Generic robotic phrases rejected unless grounded in real context */
    private const GENERIC_SPAM_PATTERNS = [
        '/^\s*(are you still interested\??|still interested\??|hello\??|hi there\??)\s*$/iu',
        '/^\s*আপনি কি এখনো আগ্রহী\??\s*$/u',
    ];

    /** @var list<string> Unverified discount / false urgency claims blocked when not backed by active offer */
    private const FAKE_DISCOUNT_OR_URGENCY_PATTERNS = [
        '/\b\d{1,2}\s*%\s*(?:off|discount)\b/iu',
        '/(?:বিশেষ|স্পেশাল|বড়|বড়)\s*(?:ছাড়|ছাড়|ডিসকাউন্ট|অফার)|শুধু\s*আজকের\s*জন্য|অফার\s*শেষ\s*হয়ে\s*যাবে|অফার\s*শেষ\s*হয়ে\s*যাবে|ফ্রি\s*ডেলিভারি/u',
    ];

    public function __construct(
        private readonly LLMClient $llm,
        private readonly ContextBuilder $contextBuilder,
        private readonly ConversationStateMachine $stateMachine,
        private readonly MerchantPublicProfileService $merchantProfile,
        private readonly ReplyValidator $validator,
        private readonly GetProductDetailsTool $productDetails,
        private readonly SearchProductsTool $productSearch,
        private readonly GetDeliveryInfoTool $deliveryInfo,
    ) {}

    /**
     * Generate & validate a grounded follow-up message using fresh DB state.
     *
     * @param  array<string, mixed>  $sellerCfg
     * @return array{
     *     ok: bool,
     *     text: ?string,
     *     hash: ?string,
     *     source: string,
     *     identical_suppressed: bool,
     *     violations: list<string>,
     *     live_facts: array<string, mixed>
     * }
     */
    public function generate(AiFollowUp $followUp, Conversation $conversation, array $sellerCfg): array
    {
        $biz = (int) $followUp->business_id;
        if ($biz <= 0 || (int) $conversation->business_id !== $biz) {
            return [
                'ok' => false,
                'text' => null,
                'hash' => null,
                'source' => 'none',
                'identical_suppressed' => false,
                'violations' => ['tenant_mismatch'],
                'live_facts' => [],
            ];
        }

        // Reload fresh sales memory, live seller profile, live delivery charges, and live product/alternatives.
        $salesMemory = $this->stateMachine->getSalesMemory($conversation);
        $profile = $this->merchantProfile->forBusiness($biz);
        $delivery = $this->deliveryInfo->execute($biz, []);
        $toolTraces = [
            ['tool' => 'GetDeliveryInfoTool', 'ok' => true, 'result' => $delivery],
        ];

        $productId = $followUp->product_id ?: ($conversation->product_id ? (int) $conversation->product_id : null);
        if ($productId === null && ! empty($salesMemory['recommended_product_ids'])) {
            $productId = (int) end($salesMemory['recommended_product_ids']);
        }

        $liveProduct = null;
        $productInStock = false;
        $productActive = false;
        $alternatives = [];

        if ($productId !== null && $productId > 0) {
            $prodModel = Product::where('business_id', $biz)->find($productId);
            if ($prodModel) {
                $productActive = ! isset($prodModel->is_active) || (bool) $prodModel->is_active;
                $det = $this->productDetails->execute($biz, ['product_id' => $productId]);
                if (! empty($det['found'])) {
                    $det['is_active'] = $productActive;
                    $liveProduct = $det;
                    $productInStock = $productActive && (! (bool) ($det['manage_stock'] ?? true) || (int) ($det['available_stock'] ?? 0) > 0);
                    $toolTraces[] = ['tool' => 'GetProductDetailsTool', 'ok' => true, 'result' => $det];
                }
            }
        }

        // If discussed product is OOS/inactive or customer objected on price/design, fetch verified live alternatives.
        $needsAlternatives = ($liveProduct !== null && ! $productInStock)
            || $followUp->trigger_type === AiFollowUp::TRIGGER_ALTERNATIVE_INTEREST
            || in_array('price_high', (array) ($salesMemory['objections'] ?? []), true)
            || in_array('design_dislike', (array) ($salesMemory['objections'] ?? []), true);

        if ($needsAlternatives) {
            $searchArgs = [
                'in_stock_only' => true,
                'limit' => 3,
            ];
            if ($productId !== null && $productId > 0) {
                $searchArgs['exclude_product_ids'] = [$productId];
            }
            if (! empty($salesMemory['budget'])) {
                $searchArgs['max_price'] = (float) $salesMemory['budget'];
            }
            $searchRes = $this->productSearch->execute($biz, $searchArgs);
            $alternatives = array_values((array) ($searchRes['products'] ?? []));
            $toolTraces[] = ['tool' => 'SearchProductsTool', 'ok' => true, 'result' => $searchRes];
        }

        $liveFacts = [
            'shop_name' => (string) ($profile['shop_name'] ?? ''),
            'delivery_inside' => (float) ($delivery['inside_dhaka_charge'] ?? 0),
            'delivery_outside' => (float) ($delivery['outside_dhaka_charge'] ?? 0),
            'cod_enabled' => (bool) ($profile['cod_enabled'] ?? true),
            'advance_required' => (bool) ($profile['advance_required'] ?? false),
            'advance_amount' => (string) ($profile['advance_amount'] ?? ''),
            'product' => $liveProduct ? [
                'id' => (int) $liveProduct['id'],
                'name' => (string) $liveProduct['name'],
                'effective_price' => (float) $liveProduct['effective_price'],
                'offer_active' => (bool) ($liveProduct['offer_active'] ?? false),
                'in_stock' => $productInStock,
                'is_active' => $productActive,
                'available_stock' => (int) ($liveProduct['available_stock'] ?? 0),
                'variants' => array_values((array) ($liveProduct['variants'] ?? [])),
            ] : null,
            'alternatives' => array_map(fn ($p) => [
                'id' => (int) ($p['id'] ?? 0),
                'name' => (string) ($p['name'] ?? ''),
                'effective_price' => (float) ($p['effective_price'] ?? 0),
            ], array_slice($alternatives, 0, 2)),
            'sales_memory' => $salesMemory,
            'trigger_type' => (string) $followUp->trigger_type,
        ];

        $contextBuilt = $this->contextBuilder->build($conversation);
        $candidateText = null;
        $source = 'deterministic_grounded';
        $violations = [];

        // 1. Try Unified Brain LLM generation grounded strictly in fresh DB context + live facts
        try {
            $prompt = $this->buildPrompt($contextBuilt['prompt_text'], $followUp, $liveFacts, $sellerCfg);
            $res = $this->llm->generateJson(new LLMRequest(
                taskType: 'light',
                prompt: $prompt,
                systemPrompt: $this->systemPrompt(),
                businessId: $biz,
                conversationId: $conversation->id,
                temperature: 0.3,
                maxOutputTokens: 300,
                expectJson: true,
            ));

            if ($res->ok) {
                $rawCandidate = trim((string) ($res->json['reply'] ?? $res->json['message'] ?? $res->text));
                if ($rawCandidate !== '') {
                    $check = $this->validateCandidate($biz, $rawCandidate, $liveFacts, $toolTraces);
                    if ($check['passed']) {
                        $candidateText = $rawCandidate;
                        $source = 'unified_brain_llm';
                    } else {
                        $violations = $check['violations'];
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through safely to grounded deterministic continuation
        }

        // 2. Grounded deterministic Bengali continuation when LLM fails or violates safety rules
        if ($candidateText === null) {
            $fallback = $this->buildGroundedFallback($followUp, $liveFacts);
            $check = $this->validateCandidate($biz, $fallback, $liveFacts, $toolTraces);
            if (! $check['passed']) {
                return [
                    'ok' => false,
                    'text' => null,
                    'hash' => null,
                    'source' => 'validation_rejected',
                    'identical_suppressed' => false,
                    'violations' => array_values(array_unique(array_merge($violations, $check['violations']))),
                    'live_facts' => $liveFacts,
                ];
            }
            $candidateText = $fallback;
            $source = 'deterministic_grounded';
        }

        // 3. Identical-body suppression (check previous follow-ups & recent AI messages on this conversation)
        $hash = $this->hashBody($candidateText);
        if ($this->isIdenticalToPrevious($biz, $conversation->id, $hash, $candidateText, $followUp->id)) {
            return [
                'ok' => false,
                'text' => $candidateText,
                'hash' => $hash,
                'source' => $source,
                'identical_suppressed' => true,
                'violations' => ['identical_message_suppressed'],
                'live_facts' => $liveFacts,
            ];
        }

        return [
            'ok' => true,
            'text' => $candidateText,
            'hash' => $hash,
            'source' => $source,
            'identical_suppressed' => false,
            'violations' => [],
            'live_facts' => $liveFacts,
        ];
    }

    /**
     * Validate a candidate follow-up message against ReplyValidator, ToolLeakGuard,
     * fake-discount/urgency guards, and generic-spam guard.
     *
     * @param  array<string, mixed>  $liveFacts
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array{passed: bool, violations: list<string>}
     */
    public function validateCandidate(int $businessId, string $text, array $liveFacts, array $toolTraces): array
    {
        $violations = [];
        $trimmed = trim($text);
        if ($trimmed === '') {
            return ['passed' => false, 'violations' => ['empty_reply']];
        }

        if (ToolLeakGuard::detect($trimmed) !== null) {
            $violations[] = 'tool_leak_detected';
        }

        foreach (self::GENERIC_SPAM_PATTERNS as $pat) {
            if (preg_match($pat, $trimmed)) {
                $violations[] = 'generic_spam_followup';
            }
        }

        $offerActive = (bool) ($liveFacts['product']['offer_active'] ?? false);
        if (! $offerActive) {
            foreach (self::FAKE_DISCOUNT_OR_URGENCY_PATTERNS as $pat) {
                if (preg_match($pat, $trimmed)) {
                    $violations[] = 'fabricated_discount_or_urgency';
                }
            }
        }

        $understanding = [
            'intent' => 'follow_up',
            'product_id' => $liveFacts['product']['id'] ?? null,
        ];
        $rv = $this->validator->validate($businessId, $trimmed, $understanding, $toolTraces);
        if (! $rv['passed']) {
            $violations = array_merge($violations, $rv['violations']);
        }

        $violations = array_values(array_unique($violations));

        return [
            'passed' => $violations === [],
            'violations' => $violations,
        ];
    }

    public function hashBody(string $text): string
    {
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim($text), 'UTF-8')) ?? '';

        return hash('sha256', $normalized);
    }

    private function isIdenticalToPrevious(int $businessId, int $conversationId, string $hash, string $text, int $currentFollowUpId): bool
    {
        $prevFu = AiFollowUp::forBusiness($businessId)
            ->where('conversation_id', $conversationId)
            ->where('id', '!=', $currentFollowUpId)
            ->where('message_hash', $hash)
            ->whereIn('status', [AiFollowUp::STATUS_SENT, AiFollowUp::STATUS_DELIVERED, AiFollowUp::STATUS_GENERATED])
            ->exists();

        if ($prevFu) {
            return true;
        }

        $recentMsgs = ChatMessage::where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->where('status', 'sent')
            ->latest('id')
            ->limit(10)
            ->pluck('body');

        foreach ($recentMsgs as $body) {
            if ($this->hashBody((string) $body) === $hash) {
                return true;
            }
        }

        return false;
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You are a polite, human-like Bengali sales representative writing ONE short contextual follow-up message continuing a customer's earlier chat.
Rules:
1. Write ONLY in natural Bengali script (1-2 concise sentences).
2. Base EVERY price, stock, variant, and delivery detail strictly on LIVE_FACTS JSON. Never invent discounts, scarcity, reviews, stock availability, or delivery promises.
3. Never claim a product is reserved or still available unless LIVE_FACTS.product.in_stock is true.
4. Never send generic spam like "Are you still interested?". Reference the customer's actual discussed product, size/color, delivery question, or later-contact request naturally.
5. Return strict JSON: {"reply": "..."}.
PROMPT;
    }

    /**
     * @param  array<string, mixed>  $liveFacts
     * @param  array<string, mixed>  $sellerCfg
     */
    private function buildPrompt(string $contextPrompt, AiFollowUp $followUp, array $liveFacts, array $sellerCfg): string
    {
        $factsJson = json_encode($liveFacts, JSON_UNESCAPED_UNICODE);

        return "CONVERSATION CONTEXT:\n{$contextPrompt}\n\n"
            ."FOLLOW-UP TRIGGER: {$followUp->trigger_type} ({$followUp->trigger_reason})\n"
            ."STEP NUMBER: {$followUp->step_number}\n"
            ."TONE: ".($sellerCfg['tone'] ?? 'friendly')."\n"
            ."LIVE_FACTS (authoritative DB data right now):\n{$factsJson}\n\n"
            .'Write the natural Bengali follow-up JSON {"reply": "..."} now.';
    }

    /** @param array<string, mixed> $liveFacts */
    private function buildGroundedFallback(AiFollowUp $followUp, array $liveFacts): string
    {
        $prod = $liveFacts['product'];
        $alts = (array) ($liveFacts['alternatives'] ?? []);
        $mem = (array) ($liveFacts['sales_memory'] ?? []);
        $prodName = $prod ? $this->cleanProductName((string) $prod['name']) : ($mem['product_preference'] ?? null);
        $priceBn = $prod ? $this->toBnDigits((string) (int) round((float) $prod['effective_price'])) : null;
        $inStock = (bool) ($prod['in_stock'] ?? false);

        // If the previously discussed product is now OOS/inactive, NEVER claim it is available!
        if ($prod !== null && ! $inStock) {
            if ($alts !== []) {
                $alt = $alts[0];
                $altName = $this->cleanProductName((string) $alt['name']);
                $altPriceBn = $this->toBnDigits((string) (int) round((float) $alt['effective_price']));

                return "আসসালামু আলাইকুম। আগে যে {$prodName} দেখেছিলেন সেটি বর্তমানে স্টকে নেই, তবে আমাদের {$altName} ({$altPriceBn} টাকা) এখন স্টকে আছে। দেখতে চাইলে জানাবেন।";
            }

            return "আসসালামু আলাইকুম। আগে যে {$prodName} নিয়ে কথা হয়েছিল সেটি বর্তমানে স্টকে নেই। আপনার পছন্দ অনুযায়ী অন্য কোনো ডিজাইন দেখতে চাইলে জানাবেন।";
        }

        if ($followUp->trigger_type === AiFollowUp::TRIGGER_ABANDONED_DRAFT && $prodName !== null) {
            $pricePart = $priceBn !== null ? " ({$priceBn} টাকা)" : '';

            return "আসসালামু আলাইকুম। {$prodName}{$pricePart} অর্ডারটি এখনো কনফার্ম করা হয়নি। অর্ডারটি সম্পন্ন করতে চাইলে জানালে আমি সাহায্য করতে পারি।";
        }

        if (in_array($followUp->trigger_type, [AiFollowUp::TRIGGER_CUSTOMER_REQUESTED_LATER, AiFollowUp::TRIGGER_CALLBACK_REQUESTED], true)) {
            if ($prodName !== null && $priceBn !== null) {
                return "আসসালামু আলাইকুম। আপনার কথা অনুযায়ী যোগাযোগ করলাম—{$prodName} ({$priceBn} টাকা) নিয়ে কি এখন এগোতে চান, নাকি আরও কোনো তথ্য জানার আছে?";
            }

            return 'আসসালামু আলাইকুম। আপনার কথা অনুযায়ী আবার যোগাযোগ করলাম। পছন্দের পণ্যটি নিয়ে কোনো সিদ্ধান্ত নিলে বা আরও তথ্য জানতে চাইলে বলবেন।';
        }

        if ($followUp->trigger_type === AiFollowUp::TRIGGER_ALTERNATIVE_INTEREST && $alts !== []) {
            $alt = $alts[0];
            $altName = $this->cleanProductName((string) $alt['name']);
            $altPriceBn = $this->toBnDigits((string) (int) round((float) $alt['effective_price']));

            return "আসসালামু আলাইকুম। আপনার বাজেট ও পছন্দ অনুযায়ী আমাদের {$altName} ({$altPriceBn} টাকা) ডিজাইনটি দেখতে পারেন। বিস্তারিত জানতে চাইলে জানাবেন।";
        }

        if ($followUp->trigger_type === AiFollowUp::TRIGGER_POST_PURCHASE) {
            return 'আসসালামু আলাইকুম। আগের অর্ডারটির পণ্য আশা করি আপনার ভালো লেগেছে। নতুন কোনো ডিজাইন বা প্রোডাক্ট দেখতে চাইলে জানালে দেখিয়ে দিতে পারি।';
        }

        if ($prodName !== null && $priceBn !== null) {
            $delIn = (int) round((float) ($liveFacts['delivery_inside'] ?? 0));
            $delPart = $delIn > 0 ? ' ঢাকার ভেতরে ডেলিভারি চার্জ '.$this->toBnDigits((string) $delIn).' টাকা।' : '';

            return "আসসালামু আলাইকুম। আগে যে {$prodName} ({$priceBn} টাকা) দেখেছিলেন, সেটির সাইজ বা ডেলিভারি নিয়ে আরও কিছু জানতে চাইলে বলবেন।{$delPart}";
        }

        $pref = ! empty($mem['color']) ? trim(($mem['color'].' '.($mem['product_preference'] ?? 'ডিজাইন'))) : ($mem['product_preference'] ?? 'পণ্য');

        return "আসসালামু আলাইকুম। আগে আপনি যে {$pref} নিয়ে জানতে চেয়েছিলেন, সে বিষয়ে আরও কোনো তথ্য বা অন্য ডিজাইন দেখতে চাইলে জানাবেন।";
    }

    private function cleanProductName(string $name): string
    {
        return trim((string) preg_replace('/^\[[^\]]{1,30}\]\s*/u', '', $name)) ?: $name;
    }

    private function toBnDigits(string $s): string
    {
        return strtr($s, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    }
}
