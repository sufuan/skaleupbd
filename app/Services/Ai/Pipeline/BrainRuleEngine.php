<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AiRule;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\KnowledgeEntry;
use App\Models\Product;
use App\Services\Ai\SchemaGuard;
use App\Services\HonorificService;
use App\Services\InboxQueryService;
use App\Services\NegotiationService;
use App\Services\SettingsService;

/**
 * Step 4 — Centralized Brain Rules Engine & Unified AI Training / Knowledge Resolver.
 *
 * Single authoritative policy & knowledge evaluation layer shared by ALL 4 channels
 * (TikTok, Facebook/Messenger, Instagram, WhatsApp) and the Live AI Test Bench:
 *   - Deterministic AiRule matching (keyword + intent + custom seller rules + approved proposals)
 *   - Deterministic conflict/priority resolution:
 *       1. Action `hide` (spam/scam suppression)
 *       2. Custom or seller-edited keyword rules (longest matched keyword wins; ties -> lowest rule id)
 *       3. Exact / high-confidence Saved Q&A & Seller Corrections (KnowledgeEntry; highest coverage -> latest id)
 *       4. Seller-customized intent rules
 *       5. Default catalog `handover` keyword rules
 *       6. Default catalog guidance rules (passed into ReplyGenerator without breaking multi-turn commerce)
 *   - Dynamic variable rendering ({product}, {price}, {stock}, {delivery_inside}, {delivery_outside}, {honorific}, {shop_name})
 *     with strict zero-price protection
 *   - Single authoritative reader for `ai.{biz}.training` (shop_rules, tone, COD, bKash, delivery times,
 *     exchange/return, shop address, opening hours) + legacy `ai.{biz}.shop_rules` merge + Discount Policy.
 */
class BrainRuleEngine
{
    /** @var array<string, array{action: string, reply_template: ?string}>|null */
    private static ?array $defaultCatalogIndex = null;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly MessageNormalizer $normalizer,
        private readonly NegotiationService $negotiation,
        private readonly HonorificService $honorifics,
    ) {}

    /**
     * Authoritative unified seller training + shop rules + delivery & discount policy loader.
     * Fixes the legacy `ai.{biz}.shop_rules` vs `ai.{biz}.training['shop_rules']` mismatch by
     * reading the canonical `ai.{biz}.training` key and merging any legacy `ai.{biz}.shop_rules` rows.
     *
     * @return array<string, mixed>
     */
    public function loadTrainingProfile(int $businessId): array
    {
        $t = (array) $this->settings->bizGet($businessId, "ai.{$businessId}.training", 'ai.training', []);
        $primaryShopRules = array_values(array_filter(
            array_map(fn ($r) => is_string($r) ? trim($r) : '', (array) ($t['shop_rules'] ?? [])),
            fn (string $r) => $r !== ''
        ));

        // Merge any legacy shop_rules key if it ever exists (deduplicated, preserving order)
        $legacyShopRules = array_values(array_filter(
            array_map(fn ($r) => is_string($r) ? trim($r) : '', (array) $this->settings->bizGet($businessId, "ai.{$businessId}.shop_rules", 'ai.shop_rules', [])),
            fn (string $r) => $r !== ''
        ));
        $shopRules = array_values(array_unique(array_merge($primaryShopRules, $legacyShopRules)));

        $deliveryInside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost", 'business.default_delivery_cost', 60);
        $deliveryOutside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120);
        $negCfg = $this->negotiation->config($businessId > 0 ? $businessId : null);

        return [
            'shop_rules' => $shopRules,
            'tone' => trim((string) ($t['tone'] ?? '')),
            'language' => in_array($t['language'] ?? '', ['auto', 'bn', 'en'], true) ? (string) $t['language'] : 'auto',
            'delivery_inside' => $deliveryInside,
            'delivery_outside' => $deliveryOutside,
            'delivery_time_inside' => trim((string) ($t['delivery_time_inside'] ?? '')),
            'delivery_time_outside' => trim((string) ($t['delivery_time_outside'] ?? '')),
            'cod_enabled' => (bool) ($t['cod_enabled'] ?? true),
            'advance_amount' => trim((string) ($t['advance_amount'] ?? '')),
            'bkash_number' => trim((string) ($t['bkash_number'] ?? '')),
            'exchange_rule' => trim((string) ($t['exchange_rule'] ?? '')),
            'return_rule' => trim((string) ($t['return_rule'] ?? '')),
            'shop_address' => trim((string) ($t['shop_address'] ?? '')),
            'opening_hours' => trim((string) ($t['opening_hours'] ?? '')),
            'discount_policy' => [
                'enabled' => ((int) ($negCfg['max'] ?? 0)) > 0,
                'max_discount_pct' => (float) ($negCfg['max'] ?? 0),
                'step_pct' => (int) ($negCfg['step'] ?? 5),
                'free_delivery_min' => (float) ($negCfg['free_delivery_min'] ?? 1000),
            ],
        ];
    }

    /**
     * Format the seller's unified Shop Rules, AI Training, Delivery & Discount policy
     * for inclusion in ContextBuilder across all channels.
     */
    public function formatTrainingPromptBlock(int $businessId): string
    {
        $p = $this->loadTrainingProfile($businessId);
        $lines = [];

        foreach (array_slice($p['shop_rules'], 0, 50) as $idx => $rule) {
            $n = $idx + 1;
            $lines[] = "Shop Rule {$n}: {$rule}";
        }

        if ($p['tone'] !== '') {
            $lines[] = 'Seller Tone/Style Instruction: '.$p['tone'];
        }
        $lines[] = 'Cash on Delivery (COD): '.($p['cod_enabled'] ? 'Available' : 'Not available');
        if ($p['advance_amount'] !== '') {
            $lines[] = 'Advance Payment Policy: '.$p['advance_amount'];
        }
        if ($p['bkash_number'] !== '') {
            $lines[] = 'Payment / bKash Number: '.$p['bkash_number'];
        }
        if ($p['delivery_time_inside'] !== '') {
            $lines[] = 'Delivery Time (Inside Dhaka): '.$p['delivery_time_inside'];
        }
        if ($p['delivery_time_outside'] !== '') {
            $lines[] = 'Delivery Time (Outside Dhaka): '.$p['delivery_time_outside'];
        }
        if ($p['exchange_rule'] !== '') {
            $lines[] = 'Exchange Policy: '.$p['exchange_rule'];
        }
        if ($p['return_rule'] !== '') {
            $lines[] = 'Return Policy: '.$p['return_rule'];
        }
        if ($p['shop_address'] !== '') {
            $lines[] = 'Shop Address: '.$p['shop_address'];
        }
        if ($p['opening_hours'] !== '') {
            $lines[] = 'Opening Hours: '.$p['opening_hours'];
        }

        $disc = $p['discount_policy'];
        if (! empty($disc['enabled'])) {
            $lines[] = sprintf(
                'Discount/Negotiation Policy: Enabled (max discount %.1f%%, verified via QuoteNegotiationTool only; NEVER grant unauthorized discount).',
                (float) $disc['max_discount_pct']
            );
        } else {
            $lines[] = 'Discount/Negotiation Policy: Fixed price (negotiation disabled; NEVER offer unauthorized discounts).';
        }

        return implode("\n", $lines);
    }

    /**
     * Format seller's Saved Q&A / Seller Corrections (KnowledgeEntry) for unified context.
     */
    public function formatSavedQaPromptBlock(int $businessId): string
    {
        if (! SchemaGuard::hasTable('knowledge_entries')) {
            return '';
        }

        $entries = KnowledgeEntry::where('business_id', $businessId)
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'title', 'body']);

        if ($entries->isEmpty()) {
            return '';
        }

        $lines = [];
        foreach ($entries as $e) {
            $title = trim((string) $e->title);
            $body = trim((string) $e->body);
            if ($title === '' && $body === '') {
                continue;
            }
            $lines[] = "Q: {$title} => A: ".mb_substr($body, 0, 350, 'UTF-8');
        }

        return implode("\n", $lines);
    }

    /**
     * Deterministically evaluate Brain Rules (`ai_rules`) and Saved Q&A (`knowledge_entries`)
     * for an incoming customer message. Works identically across TikTok, Facebook/Messenger,
     * Instagram, WhatsApp, and Live AI Test Bench.
     *
     * @param  array<string, mixed>|null  $understanding
     * @return array{
     *     enforced: bool,
     *     source: string,
     *     action: ?string,
     *     priority_tier: ?int,
     *     rule: ?array<string, mixed>,
     *     knowledge_entry: ?array<string, mixed>,
     *     rendered_reply: ?string,
     *     guidance_rules: list<array<string, mixed>>,
     *     candidates: list<array<string, mixed>>,
     *     blocked_zero_price: bool
     * }
     */
    public function evaluate(
        int $businessId,
        string $rawText,
        Conversation $conv,
        ?Product $product = null,
        ?array $understanding = null,
    ): array {
        $empty = [
            'enforced' => false,
            'source' => 'none',
            'action' => null,
            'priority_tier' => null,
            'rule' => null,
            'knowledge_entry' => null,
            'rendered_reply' => null,
            'guidance_rules' => [],
            'candidates' => [],
            'blocked_zero_price' => false,
        ];

        $text = trim($rawText);
        if ($businessId <= 0 || $text === '') {
            return $empty;
        }

        $channel = InboxQueryService::normalizeChannel($conv->channel);
        $rawLower = mb_strtolower($text, 'UTF-8');
        $normLower = mb_strtolower($this->normalizer->normalizeText($text), 'UTF-8');
        $haystacks = array_values(array_unique(array_filter([$rawLower, $normLower])));

        $intents = is_array($understanding)
            ? array_values(array_map(fn ($i) => strtolower(trim((string) $i)), (array) ($understanding['intents'] ?? [])))
            : [];
        $mappedIntents = $this->mapUnderstandingIntentsToRuleIntents($intents);

        $rules = SchemaGuard::hasTable('ai_rules')
            ? AiRule::where('business_id', $businessId)->where('active', true)->orderBy('id')->get()
            : collect();

        $honorific = $this->resolveHonorific($businessId, $conv, $text);

        $hideCandidates = [];
        $customKeywordCandidates = [];
        $customIntentCandidates = [];
        $defaultHandoverKeywordCandidates = [];
        $guidanceCandidates = [];
        $allCandidates = [];

        foreach ($rules as $rule) {
            $ruleCh = trim((string) ($rule->channel ?? ''));
            if ($ruleCh !== '' && InboxQueryService::normalizeChannel($ruleCh) !== $channel) {
                continue;
            }

            $trigger = strtolower(trim((string) ($rule->trigger_type ?: 'keyword')));
            $action = strtolower(trim((string) ($rule->action ?: 'answer')));
            $isCustom = $this->isCustomOrEditedRule($rule);

            $matched = false;
            $matchedKw = '';
            $specificity = 0;

            if ($trigger === 'keyword') {
                foreach (array_map('trim', explode(',', (string) $rule->match_text)) as $kw) {
                    if ($kw === '') {
                        continue;
                    }
                    $kwLower = mb_strtolower($kw, 'UTF-8');
                    $kwNorm = mb_strtolower($this->normalizer->normalizeText($kw), 'UTF-8');
                    foreach ($haystacks as $hay) {
                        if (str_contains($hay, $kwLower) || ($kwNorm !== '' && str_contains($hay, $kwNorm))) {
                            $len = mb_strlen($kwLower, 'UTF-8');
                            if (! $matched || $len > $specificity) {
                                $matched = true;
                                $matchedKw = $kw;
                                $specificity = $len;
                            }
                        }
                    }
                }
            } elseif ($trigger === 'intent') {
                $ruleIntent = strtolower(trim((string) $rule->match_text));
                if ($ruleIntent !== '' && in_array($ruleIntent, $mappedIntents, true)) {
                    $matched = true;
                    $matchedKw = $ruleIntent;
                    $specificity = mb_strlen($ruleIntent, 'UTF-8');
                }
            }

            if (! $matched) {
                continue;
            }

            // Prevent false-positive default (unmodified) keyword handovers on normal commerce questions:
            //  - "ইনভয়েস" when asking order status (LookupOrderStatusTool handles it)
            //  - "রেখে দেন" in bargaining/order turns ("১২০০ টাকায় রেখে দেন")
            //  - "নষ্ট" in future-tense quality questions ("রং নষ্ট হবে না তো?")
            //  - "অন্য জিনিস" in browsing questions ("অন্য জিনিস আছে?")
            if ($action === 'handover') {
                $rNameLower = mb_strtolower((string) $rule->name, 'UTF-8');
                $rawL = $rawLower;
                if (str_contains($rNameLower, 'invoice') && preg_match('/স্ট্যাটাস|কবে|অবস্থা|খোঁজ|কোথায়|কোথায়|status|track|where|kobe/iu', $rawL)) {
                    continue;
                }
                if (str_contains($rNameLower, 'reserve') && preg_match('/\d+|টাকা|দাম|কমা|ডিসকাউন্ট|অর্ডার|taka|tk|dam|order/iu', $rawL)) {
                    continue;
                }
                if (str_contains($rNameLower, 'damaged') && preg_match('/নষ্ট\s*(?:হবে|হয়|হয়)\s*(?:না|কি|নাকি)|রং\s*(?:উঠবে|যাবে|নষ্ট)/iu', $rawL)) {
                    continue;
                }
                if (str_contains($rNameLower, 'wrong product') && preg_match('/অন্য\s*জিনিস\s*(?:আছে|দেখান|দেখব|কি|নাকি)/iu', $rawL)) {
                    continue;
                }
                // Phase 4 Sales Agent: Browsing design/color/size dislikes ("ডিজাইন পছন্দ হয়নি", "কালার পছন্দ হয়নি",
                // "pochondo hoyni, onno design dekhan") WITHOUT post-order return/exchange context are sales objections
                // to handle with catalog alternatives — NOT post-delivery return/exchange handoffs!
                if (
                    ! $isCustom
                    && (str_contains($rNameLower, 'return') || str_contains($rNameLower, 'exchange'))
                    && in_array(mb_strtolower($matchedKw, 'UTF-8'), ['পছন্দ হয়নি', 'পছন্দ হয়নি', 'pochondo hoyni', 'সাইজ হয়নি', 'সাইজ হয়নি', 'size hoyni', 'ঠিক হয়নি', 'ঠিক হয়নি'], true)
                    && ! preg_match('/রিটার্ন|ফেরত|এক্সচেঞ্জ|বদলে|পার্সেল|পেয়েছি|পেয়েছি|হাতে\s*পেয়ে|হাতে\s*পেয়ে|ডেলিভারি\s*হয়ে|return|refund|exchange|parcel|received|delivered/iu', $rawL)
                ) {
                    $convState = (array) ($conv->state_data ?? []);
                    $hasRecentOrder = ! empty($convState['ai_last_order']['order_id']);
                    if (! $hasRecentOrder || preg_match('/ডিজাইন|কালার|রঙ|অন্য|আরেকটা|দেখান|design|color|colour|other|another/iu', $rawL)) {
                        continue;
                    }
                }
            }

            $rawTemplate = $rule->reply_template !== null ? (string) $rule->reply_template : null;
            // Strip legacy default-seeded address solicitation & unnecessary "প্রতিনিধি" deferral tails from
            // unmodified catalog rules so ordinary answers don't tack on unsolicited address asks or handoffs!
            if (! $isCustom && $rawTemplate !== null) {
                $rawTemplate = trim((string) preg_replace('/\s*অর্ডার\s*করতে\s*চাইলে\s*নাম,\s*ঠিকানা\s*আর\s*ফোন\s*নম্বর(?:টা)?\s*পাঠিয়ে\s*দিন[।.]?\s*/u', '', $rawTemplate));
                if ($action !== 'handover') {
                    $rawTemplate = trim((string) preg_replace('/\s*(?:একটু\s*অপেক্ষা\s*করুন,?\s*)?আমাদের\s*প্রতিনিধি\s*[^।.]*[।.]?\s*/u', '', $rawTemplate));
                }
            }

            $item = [
                'id' => (int) $rule->id,
                'name' => (string) $rule->name,
                'trigger_type' => $trigger,
                'match_text' => (string) $rule->match_text,
                'matched_keyword' => $matchedKw,
                'specificity' => $specificity,
                'action' => $action,
                'is_custom' => $isCustom,
                'reply_template' => $rawTemplate,
                'rule_model' => $rule,
            ];

            $allCandidates[] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'trigger_type' => $trigger,
                'matched_keyword' => $matchedKw,
                'specificity' => $specificity,
                'action' => $action,
                'is_custom' => $isCustom,
            ];

            if ($action === 'hide') {
                $hideCandidates[] = $item;
            } elseif ($trigger === 'keyword' && $isCustom) {
                $customKeywordCandidates[] = $item;
            } elseif ($trigger === 'intent' && $isCustom) {
                $customIntentCandidates[] = $item;
            } elseif ($trigger === 'keyword' && $action === 'handover') {
                $defaultHandoverKeywordCandidates[] = $item;
            } else {
                $guidanceCandidates[] = $item;
            }
        }

        // Deterministic sort helper: longest matched keyword first, then lowest rule id (install/priority order)
        $sortBySpecificity = function (array &$list): void {
            usort($list, function (array $a, array $b) {
                if ($a['specificity'] !== $b['specificity']) {
                    return $b['specificity'] <=> $a['specificity'];
                }

                return $a['id'] <=> $b['id'];
            });
        };

        $sortBySpecificity($hideCandidates);
        $sortBySpecificity($customKeywordCandidates);
        $sortBySpecificity($customIntentCandidates);
        $sortBySpecificity($defaultHandoverKeywordCandidates);
        $sortBySpecificity($guidanceCandidates);

        $guidanceSummaries = array_values(array_map(fn (array $g) => [
            'id' => $g['id'],
            'name' => $g['name'],
            'trigger_type' => $g['trigger_type'],
            'action' => $g['action'],
            'matched_keyword' => $g['matched_keyword'],
            'reply_template' => $g['reply_template'],
        ], array_slice($guidanceCandidates, 0, 5)));

        // Priority 1: `hide` action (deterministic suppression)
        if ($hideCandidates !== []) {
            $win = $hideCandidates[0];

            return [
                'enforced' => true,
                'source' => 'brain_rule',
                'action' => 'hide',
                'priority_tier' => 1,
                'rule' => $this->stripModel($win),
                'knowledge_entry' => null,
                'rendered_reply' => null,
                'guidance_rules' => $guidanceSummaries,
                'candidates' => $allCandidates,
                'blocked_zero_price' => false,
            ];
        }

        // Priority 2: Custom or seller-edited keyword rules (conflict resolved by longest keyword -> lowest id)
        if ($customKeywordCandidates !== []) {
            $win = $customKeywordCandidates[0];

            return $this->finalizeRuleDecision($win, 2, $product, $businessId, $honorific, $guidanceSummaries, $allCandidates);
        }

        // Priority 3: Exact / high-confidence Saved Q&A & Seller Corrections (KnowledgeEntry)
        $qaMatch = $this->matchSavedQa($businessId, $text, $normLower);
        if ($qaMatch !== null) {
            $renderedQa = $this->renderTemplate($qaMatch['body'], $product, $businessId, $honorific);
            if ($renderedQa['ok'] && trim($renderedQa['text']) !== '') {
                return [
                    'enforced' => true,
                    'source' => 'saved_qa',
                    'action' => 'answer',
                    'priority_tier' => 3,
                    'rule' => null,
                    'knowledge_entry' => [
                        'id' => $qaMatch['id'],
                        'title' => $qaMatch['title'],
                        'score' => $qaMatch['score'],
                        'match_type' => $qaMatch['match_type'],
                    ],
                    'rendered_reply' => $renderedQa['text'],
                    'guidance_rules' => $guidanceSummaries,
                    'candidates' => $allCandidates,
                    'blocked_zero_price' => false,
                ];
            }
        }

        // Priority 4: Seller-customized intent rules (non-null custom template or custom action)
        if ($customIntentCandidates !== []) {
            $win = $customIntentCandidates[0];

            return $this->finalizeRuleDecision($win, 4, $product, $businessId, $honorific, $guidanceSummaries, $allCandidates);
        }

        // Priority 5: Default catalog `handover` keyword rules (refund, damaged, wrong item, hold, invoice, courier no-call)
        if ($defaultHandoverKeywordCandidates !== []) {
            $win = $defaultHandoverKeywordCandidates[0];

            return $this->finalizeRuleDecision($win, 5, $product, $businessId, $honorific, $guidanceSummaries, $allCandidates);
        }

        // Priority 6: Default catalog guidance rules (passed into ReplyGenerator so multi-turn commerce stays natural)
        if ($guidanceCandidates !== []) {
            return [
                'enforced' => false,
                'source' => 'guidance',
                'action' => $guidanceCandidates[0]['action'],
                'priority_tier' => 6,
                'rule' => $this->stripModel($guidanceCandidates[0]),
                'knowledge_entry' => null,
                'rendered_reply' => null,
                'guidance_rules' => $guidanceSummaries,
                'candidates' => $allCandidates,
                'blocked_zero_price' => false,
            ];
        }

        return $empty;
    }

    /**
     * Render dynamic template variables deterministically with strict zero-price protection.
     *
     * @return array{ok: bool, text: string, blocked_zero_price: bool}
     */
    public function renderTemplate(string $template, ?Product $product, int $businessId, ?string $honorific = null): array
    {
        $tpl = trim($template);
        if ($tpl === '') {
            return ['ok' => true, 'text' => '', 'blocked_zero_price' => false];
        }

        // Zero-price protection: NEVER render {price} when product is unknown or price <= 0
        if (str_contains($tpl, '{price}')) {
            $effPrice = $product ? (float) $product->effectivePrice() : 0.0;
            if ($product === null || $effPrice <= 0.0) {
                return ['ok' => false, 'text' => '', 'blocked_zero_price' => true];
            }
        }

        $inside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost", 'business.default_delivery_cost', 60);
        $outside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120);
        $shopName = Business::find($businessId)?->name ?: $this->settings->shopName($businessId);

        $replace = [
            '{product}' => $product?->name ?? 'পণ্যটা',
            '{price}' => $product ? number_format((float) $product->effectivePrice()) : '',
            '{stock}' => $product ? (string) max(0, (int) $product->available()) : '',
            '{delivery_inside}' => number_format($inside),
            '{delivery_outside}' => number_format($outside),
            '{honorific}' => $honorific ?? '',
            '{shop_name}' => (string) $shopName,
        ];

        $rendered = (string) preg_replace('/ {2,}/', ' ', strtr($tpl, $replace));
        if ($honorific === null || $honorific === '') {
            $rendered = (string) preg_replace('/^, /', '', $rendered);
            $rendered = str_replace([' ,', ' ।', ',,'], [',', '।', ','], $rendered);
            $rendered = (string) preg_replace('/ {2,}/', ' ', $rendered);
        }

        return ['ok' => true, 'text' => trim($rendered), 'blocked_zero_price' => false];
    }

    /**
     * Match Saved Q&A / Seller Corrections (KnowledgeEntry) deterministically.
     * Supports both Bangla and normalized Banglish; newer entries win ties (seller corrections override older Q&A).
     *
     * @return array{id: int, title: string, body: string, score: float, match_type: string}|null
     */
    private function matchSavedQa(int $businessId, string $rawText, string $normLower): ?array
    {
        if (! SchemaGuard::hasTable('knowledge_entries')) {
            return null;
        }

        $entries = KnowledgeEntry::where('business_id', $businessId)
            ->orderByDesc('id')
            ->get(['id', 'title', 'body']);

        if ($entries->isEmpty()) {
            return null;
        }

        $rawLower = mb_strtolower(trim($rawText), 'UTF-8');
        $rawClean = $this->stripPunctuation($rawLower);
        $normClean = $this->stripPunctuation($normLower);
        $stopWords = ['ki', 'koto', 'ache', 'ase', 'vai', 'vaiya', 'apu', 'bhai', 'apni', 'tumi', 'ami', 'er', 'ar', 'ta', 'ti', 'te', 'হবে', 'আছে', 'কত', 'কি', 'কী', 'ভাই', 'আপু', 'এর', 'আর'];

        $best = null;

        foreach ($entries as $e) {
            $title = trim((string) $e->title);
            $body = trim((string) $e->body);
            // Skip auto-generated generic Delivery & COD blob (it belongs in context/retrieval, not verbatim Q&A takeover)
            if ($title === '' || $body === '' || strcasecmp($title, 'Delivery & COD') === 0) {
                continue;
            }

            $titleLower = mb_strtolower($title, 'UTF-8');
            $titleClean = $this->stripPunctuation($titleLower);
            $titleNorm = $this->stripPunctuation(mb_strtolower($this->normalizer->normalizeText($title), 'UTF-8'));

            // 1. Exact or full-phrase containment match
            if (
                ($titleClean !== '' && mb_strlen($titleClean, 'UTF-8') >= 4 && (str_contains($rawClean, $titleClean) || str_contains($normClean, $titleClean)))
                || ($titleNorm !== '' && mb_strlen($titleNorm, 'UTF-8') >= 4 && (str_contains($rawClean, $titleNorm) || str_contains($normClean, $titleNorm)))
            ) {
                $score = 1.0 + (mb_strlen($titleClean, 'UTF-8') / 1000.0);
                if ($best === null || $score > $best['score']) {
                    $best = [
                        'id' => (int) $e->id,
                        'title' => $title,
                        'body' => $body,
                        'score' => round($score, 4),
                        'match_type' => 'exact_phrase',
                    ];
                }

                continue;
            }

            // 2. Meaningful token overlap match (>= 2 distinct non-stopword tokens AND >= 60% of title keywords)
            $titleWords = array_values(array_unique(array_filter(
                preg_split('/\s+/u', $titleNorm ?: $titleClean) ?: [],
                fn (string $w) => mb_strlen($w, 'UTF-8') >= 3 && ! in_array($w, $stopWords, true)
            )));
            if (count($titleWords) < 2) {
                continue;
            }

            $hits = 0;
            foreach ($titleWords as $w) {
                if (str_contains($rawClean, $w) || str_contains($normClean, $w)) {
                    $hits++;
                }
            }
            $coverage = $hits / count($titleWords);
            if ($hits >= 2 && $coverage >= 0.60) {
                $score = round($coverage * 0.9 + ($hits / 100.0), 4);
                if ($best === null || $score > $best['score']) {
                    $best = [
                        'id' => (int) $e->id,
                        'title' => $title,
                        'body' => $body,
                        'score' => $score,
                        'match_type' => 'token_overlap',
                    ];
                }
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $win
     * @param  list<array<string, mixed>>  $guidanceSummaries
     * @param  list<array<string, mixed>>  $allCandidates
     * @return array<string, mixed>
     */
    private function finalizeRuleDecision(
        array $win,
        int $tier,
        ?Product $product,
        int $businessId,
        ?string $honorific,
        array $guidanceSummaries,
        array $allCandidates,
    ): array {
        $action = (string) $win['action'];
        $template = $win['reply_template'];

        // Behaviour-only rule with null template (e.g. bargain / order_intent): never short-circuit unless handover/hide
        if (($template === null || trim($template) === '') && ! in_array($action, ['handover', 'hide'], true)) {
            return [
                'enforced' => false,
                'source' => 'guidance',
                'action' => $action,
                'priority_tier' => $tier,
                'rule' => $this->stripModel($win),
                'knowledge_entry' => null,
                'rendered_reply' => null,
                'guidance_rules' => $guidanceSummaries,
                'candidates' => $allCandidates,
                'blocked_zero_price' => false,
            ];
        }

        $rendered = $this->renderTemplate((string) ($template ?? ''), $product, $businessId, $honorific);
        if (! $rendered['ok']) {
            // Zero-price guard blocked rendering {price} without a valid product price -> let pipeline clarify!
            return [
                'enforced' => false,
                'source' => 'guidance',
                'action' => $action,
                'priority_tier' => $tier,
                'rule' => $this->stripModel($win),
                'knowledge_entry' => null,
                'rendered_reply' => null,
                'guidance_rules' => $guidanceSummaries,
                'candidates' => $allCandidates,
                'blocked_zero_price' => true,
            ];
        }

        return [
            'enforced' => true,
            'source' => 'brain_rule',
            'action' => $action,
            'priority_tier' => $tier,
            'rule' => $this->stripModel($win),
            'knowledge_entry' => null,
            'rendered_reply' => $rendered['text'] !== '' ? $rendered['text'] : null,
            'guidance_rules' => $guidanceSummaries,
            'candidates' => $allCandidates,
            'blocked_zero_price' => false,
        ];
    }

    /** True when the rule was added by the seller/approved proposal OR its template/action was edited from the default catalog. */
    private function isCustomOrEditedRule(AiRule $rule): bool
    {
        if (self::$defaultCatalogIndex === null) {
            self::$defaultCatalogIndex = [];
            foreach (AiRule::defaults() as $def) {
                $key = strtolower(trim((string) $def['trigger_type'])).'|'.mb_strtolower(trim((string) $def['match_text']), 'UTF-8');
                self::$defaultCatalogIndex[$key] = [
                    'action' => strtolower(trim((string) $def['action'])),
                    'reply_template' => $def['reply_template'] !== null ? trim((string) $def['reply_template']) : null,
                ];
            }
        }

        $key = strtolower(trim((string) $rule->trigger_type)).'|'.mb_strtolower(trim((string) $rule->match_text), 'UTF-8');
        if (! isset(self::$defaultCatalogIndex[$key])) {
            return true;
        }

        $def = self::$defaultCatalogIndex[$key];
        $curAction = strtolower(trim((string) $rule->action));
        $curTpl = $rule->reply_template !== null ? trim((string) $rule->reply_template) : null;

        return $curAction !== $def['action'] || $curTpl !== $def['reply_template'];
    }

    /** @param list<string> $understandingIntents @return list<string> */
    private function mapUnderstandingIntentsToRuleIntents(array $understandingIntents): array
    {
        $map = [
            'price' => ['price'],
            'stock' => ['stock'],
            'delivery' => ['delivery'],
            'bargain' => ['bargain'],
            'place_order' => ['order_intent'],
            'greeting' => ['greeting'],
            'cancel_order' => ['cancel_order'],
            'modify_order' => ['change_order'],
            'talk_human' => ['wants_human'],
            'bot_question' => ['are_you_bot'],
            'spam_abuse' => ['spam', 'abuse'],
            'return_refund' => ['return_refund'],
            'payment' => ['advance_payment', 'cod'],
            'complaint' => ['angry'],
            'order_status' => ['order_status'],
        ];

        $out = [];
        foreach ($understandingIntents as $i) {
            $out[] = $i;
            foreach ($map[$i] ?? [] as $mapped) {
                $out[] = $mapped;
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    private function resolveHonorific(int $businessId, Conversation $conv, string $text): ?string
    {
        try {
            $behavior = (array) $this->settings->bizGet($businessId, "ai.{$businessId}.behavior", 'ai.behavior', []);
            $pref = (string) ($behavior['honorific'] ?? 'auto');
            if ($pref === 'bhai' || $pref === 'ভাইয়া') {
                return 'ভাইয়া';
            }
            if ($pref === 'apu' || $pref === 'আপু') {
                return 'আপু';
            }

            return $this->honorifics->resolve($conv->customer_name, $text, $conv->gender ?? null);
        } catch (\Throwable) {
            return null;
        }
    }

    private function stripPunctuation(string $text): string
    {
        $clean = (string) preg_replace('/[?!.,;:\'"()\[\]{}।৳\-_\/]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $clean));
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function stripModel(array $item): array
    {
        unset($item['rule_model']);

        return $item;
    }
}
