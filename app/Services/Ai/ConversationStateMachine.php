<?php

namespace App\Services\Ai;

use App\Models\Conversation;
use App\Models\Product;

/**
 * Explicit Finite State Machine + Structured Sales Memory for AI Commerce Conversations.
 *
 * Commerce States:
 *   BROWSING -> PRODUCT_CONFIRMED -> COLLECTING_INFO -> AWAITING_CONFIRMATION -> ORDERED -> SHIPPED / CANCELLED
 *
 * Sales Journey Stages (persisted alongside commerce_state in `state_data['sales_memory']`):
 *   greeting -> discovery -> recommendation -> objection_handling -> closing -> post_order
 *
 * Code strictly enforces allowed transitions — the LLM can NEVER skip a gate
 * (e.g. jumping straight from BROWSING to COLLECTING_INFO or ORDERED without
 * product confirmation and explicit customer order confirmation).
 */
class ConversationStateMachine
{
    public const BROWSING = 'BROWSING';

    public const PRODUCT_CONFIRMED = 'PRODUCT_CONFIRMED';

    public const COLLECTING_INFO = 'COLLECTING_INFO';

    public const AWAITING_CONFIRMATION = 'AWAITING_CONFIRMATION';

    public const ORDERED = 'ORDERED';

    public const SHIPPED = 'SHIPPED';

    public const CANCELLED = 'CANCELLED';

    public const ALL_STATES = [
        self::BROWSING,
        self::PRODUCT_CONFIRMED,
        self::COLLECTING_INFO,
        self::AWAITING_CONFIRMATION,
        self::ORDERED,
        self::SHIPPED,
        self::CANCELLED,
    ];

    public const SALES_STAGE_GREETING = 'greeting';

    public const SALES_STAGE_DISCOVERY = 'discovery';

    public const SALES_STAGE_RECOMMENDATION = 'recommendation';

    public const SALES_STAGE_OBJECTION = 'objection_handling';

    public const SALES_STAGE_CLOSING = 'closing';

    public const SALES_STAGE_POST_ORDER = 'post_order';

    public const PURCHASE_INTENT_NONE = 'none';

    public const PURCHASE_INTENT_BROWSING = 'browsing';

    public const PURCHASE_INTENT_CONSIDERING = 'considering';

    public const PURCHASE_INTENT_READY = 'ready_to_buy';

    public const PURCHASE_INTENT_ORDERED = 'ordered';

    /** @var array<string, list<string>> Deterministic color normalization map (Bangla / Banglish / English) */
    private const COLOR_KEYWORDS = [
        'কালো' => ['কালো', 'kalo', 'black', 'ব্ল্যাক'],
        'সাদা' => ['সাদা', 'sada', 'white', 'অফ হোয়াইট', 'off white', 'cream', 'ক্রিম'],
        'লাল' => ['লাল', 'lal', 'red', 'রেড'],
        'মেরুন' => ['মেরুন', 'maroon', 'merun'],
        'নীল' => ['নীল', 'nil', 'blue', 'ব্লু', 'নেভি', 'navy', 'আকাশি', 'sky'],
        'সবুজ' => ['সবুজ', 'sobuj', 'green', 'গ্রিন', 'অলিভ', 'olive'],
        'হলুদ' => ['হলুদ', 'holud', 'yellow', 'মাস্টার্ড', 'mustard'],
        'গোলাপি' => ['গোলাপি', 'golapi', 'pink', 'পিঙ্ক'],
        'বাদামি' => ['বাদামি', 'badami', 'brown', 'চকলেট', 'chocolate'],
        'বেগুনি' => ['বেগুনি', 'beguni', 'purple', 'violet'],
        'অ্যাশ' => ['অ্যাশ', 'ধূসর', 'grey', 'gray', 'ash'],
        'কমলা' => ['কমলা', 'komola', 'orange'],
    ];

    /** @var array<string, string> Design/style/fabric preference tokens remembered across turns */
    private const DESIGN_STYLE_PATTERNS = [
        'জর্জেট' => '/জর্জেট|\bgeorgette\b/iu',
        'কটন' => '/কটন|সুতি|\bcotton\b/iu',
        'সিল্ক' => '/সিল্ক|রেশমি|\bsilk\b/iu',
        'মসলিন' => '/মসলিন|\bmuslin\b/iu',
        'লিনেন' => '/লিনেন|\blinen\b/iu',
        'প্রিন্টেড' => '/প্রিন্ট|প্রিন্টেড|\bprinted\b/iu',
        'এমব্রয়ডারি' => '/এমব্রয়ডারি|কাজ\s*করা|কারচুপি|\bembroid/iu',
        'সিম্পল' => '/সিম্পল|সাদামাটা|প্লেইন|\bsimple\b|\bplain\b|\bminimal\b/iu',
        'গর্জিয়াস' => '/গর্জিয়াস|হেভি\s*কাজ|পার্টি\s*ওয়্যার|\bgorgeous\b|\bheavy\b/iu',
        'ক্যাজুয়াল' => '/ক্যাজুয়াল|ডেইলি\s*ইউজ|রেগুলার|\bcasual\b|\bdaily\b/iu',
        'ফরমাল' => '/ফরমাল|\bformal\b/iu',
    ];

    /** @var array<string, string> Category/product preference tokens remembered across turns */
    private const CATEGORY_PATTERNS = [
        'থ্রি-পিস' => '/থ্রি[\s\-]*পিস|থ্রী[\s\-]*পিস|\bthree[\s\-]*piece\b|\b3[\s\-]*piece\b/iu',
        'ড্রেস' => '/ড্রেস|কামিজ|গাউন|কুর্তি|ফ্রক|\bdress\b|\bgown\b|\bkurti\b|\bkameez\b/iu',
        'শাড়ি' => '/শাড়ি|শাড়ি|\bsaree\b|\bshari\b/iu',
        'পাঞ্জাবি' => '/পাঞ্জাবি|পাঞ্জাবী|\bpanjabi\b|\bpunjabi\b/iu',
        'শার্ট' => '/শার্ট|\bshirt\b/iu',
        'টি-শার্ট' => '/টি[\s\-]*শার্ট|\bt[\s\-]*shirt\b|\btshirt\b/iu',
        'প্যান্ট' => '/প্যান্ট|ট্রাউজার|জিন্স|\bpant\b|\btrouser\b|\bjeans\b/iu',
        'বোরকা' => '/বোরকা|আবায়া|হিজাব|\bborka\b|\babaya\b|\bhijab\b/iu',
        'ঘড়ি' => '/ঘড়ি|ঘড়ি|স্মার্টওয়াচ|\bwatch\b|\bsmartwatch\b/iu',
        'জুতা' => '/জুতা|স্যান্ডেল|স্নিকার|\bshoe\b|\bshoes\b|\bsandal\b|\bsneaker\b/iu',
        'ব্যাগ' => '/ব্যাগ|পার্স|ওয়ালেট|ওয়ালেট|\bbag\b|\bwallet\b|\bpurse\b/iu',
        'কসমেটিকস' => '/কসমেটিক|পারফিউম|লিপস্টিক|ক্রিম|\bcosmetic\b|\bperfume\b/iu',
    ];

    /** @var array<string, list<string>> Allowed state transitions */
    private const TRANSITIONS = [
        self::BROWSING => [self::BROWSING, self::PRODUCT_CONFIRMED, self::CANCELLED],
        self::PRODUCT_CONFIRMED => [self::BROWSING, self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION, self::CANCELLED],
        self::COLLECTING_INFO => [self::BROWSING, self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION, self::CANCELLED],
        self::AWAITING_CONFIRMATION => [self::BROWSING, self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION, self::ORDERED, self::CANCELLED],
        self::ORDERED => [self::ORDERED, self::BROWSING, self::PRODUCT_CONFIRMED, self::SHIPPED, self::CANCELLED],
        self::SHIPPED => [self::SHIPPED, self::BROWSING],
        self::CANCELLED => [self::CANCELLED, self::BROWSING, self::PRODUCT_CONFIRMED],
    ];

    public function current(Conversation $conversation): string
    {
        if (SchemaGuard::hasColumn('conversations', 'commerce_state')) {
            $raw = strtoupper(trim((string) ($conversation->commerce_state ?? '')));
            if (in_array($raw, self::ALL_STATES, true)) {
                return $raw;
            }
        }
        $stateData = (array) ($conversation->state_data ?? []);
        $fromData = strtoupper(trim((string) ($stateData['commerce_state'] ?? '')));
        if (in_array($fromData, self::ALL_STATES, true)) {
            return $fromData;
        }

        return self::BROWSING;
    }

    public function canTransition(string $from, string $to): bool
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if (! isset(self::TRANSITIONS[$from])) {
            return false;
        }

        return in_array($to, self::TRANSITIONS[$from], true);
    }

    /**
     * Enforce transition guard and persist state cleanly.
     */
    public function transition(Conversation $conversation, string $to, bool $save = true): bool
    {
        $from = $this->current($conversation);
        $to = strtoupper($to);
        if (! $this->canTransition($from, $to)) {
            return false;
        }

        if (SchemaGuard::hasColumn('conversations', 'commerce_state')) {
            $conversation->commerce_state = $to;
        }
        $data = (array) ($conversation->state_data ?? []);
        $data['commerce_state'] = $to;
        $conversation->state_data = $data;

        if ($save) {
            $conversation->save();
        }

        return true;
    }

    /** True only when the product has been confirmed and we are allowed to collect address/phone. */
    public function canCollectOrderInfo(Conversation $conversation): bool
    {
        $cur = $this->current($conversation);

        return in_array($cur, [self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION], true);
    }

    /**
     * Read structured, tenant-isolated sales memory from `conversations.state_data['sales_memory']`.
     *
     * @return array{
     *     budget: ?float,
     *     product_preference: ?string,
     *     design_style: ?string,
     *     color: ?string,
     *     size: ?string,
     *     intended_use: ?string,
     *     recommended_product_ids: list<int>,
     *     rejected_product_ids: list<int>,
     *     compared_product_ids: list<int>,
     *     objections: list<string>,
     *     purchase_intent: string,
     *     sales_stage: string
     * }
     */
    public function getSalesMemory(Conversation $conversation): array
    {
        $raw = is_array(($conversation->state_data ?? [])['sales_memory'] ?? null)
            ? (array) $conversation->state_data['sales_memory']
            : [];

        return [
            'budget' => isset($raw['budget']) && is_numeric($raw['budget']) && (float) $raw['budget'] > 0 ? (float) $raw['budget'] : null,
            'product_preference' => ! empty($raw['product_preference']) ? trim((string) $raw['product_preference']) : null,
            'design_style' => ! empty($raw['design_style']) ? trim((string) $raw['design_style']) : null,
            'color' => ! empty($raw['color']) ? trim((string) $raw['color']) : null,
            'size' => ! empty($raw['size']) ? trim((string) $raw['size']) : null,
            'intended_use' => ! empty($raw['intended_use']) ? trim((string) $raw['intended_use']) : null,
            'recommended_product_ids' => array_values(array_unique(array_filter(
                array_map('intval', (array) ($raw['recommended_product_ids'] ?? [])),
                fn (int $id) => $id > 0
            ))),
            'rejected_product_ids' => array_values(array_unique(array_filter(
                array_map('intval', (array) ($raw['rejected_product_ids'] ?? [])),
                fn (int $id) => $id > 0
            ))),
            'compared_product_ids' => array_values(array_unique(array_filter(
                array_map('intval', (array) ($raw['compared_product_ids'] ?? [])),
                fn (int $id) => $id > 0
            ))),
            'objections' => array_values(array_unique(array_filter(
                array_map('strval', (array) ($raw['objections'] ?? []))
            ))),
            'purchase_intent' => (string) ($raw['purchase_intent'] ?? self::PURCHASE_INTENT_NONE),
            'sales_stage' => (string) ($raw['sales_stage'] ?? self::SALES_STAGE_GREETING),
        ];
    }

    /**
     * Hydrate missing preference fields in `sales_memory` from a tenant-scoped
     * `ConversationSummary` when resuming a longer conversation.
     *
     * STALE MEMORY PROTECTION: NEVER copies price, stock, variant availability,
     * or delivery charge from summary — ONLY customer preference metadata.
     *
     * @param  array<string, mixed>|null  $summaryData
     * @return array<string, mixed>
     */
    public function hydrateSalesMemoryFromSummary(Conversation $conversation, ?array $summaryData, bool $save = false): array
    {
        $mem = $this->getSalesMemory($conversation);
        if (! is_array($summaryData) || $summaryData === []) {
            return $mem;
        }

        $prefs = is_array($summaryData['customer_preferences'] ?? null) ? $summaryData['customer_preferences'] : [];
        $changed = false;

        if ($mem['budget'] === null) {
            $b = $this->parseBudgetAmount($prefs['budget'] ?? null);
            if ($b !== null) {
                $mem['budget'] = $b;
                $changed = true;
            }
        }
        if ($mem['color'] === null && ! empty($prefs['color'])) {
            $mem['color'] = trim((string) $prefs['color']);
            $changed = true;
        }
        if ($mem['size'] === null && ! empty($prefs['size'])) {
            $mem['size'] = strtoupper(trim((string) $prefs['size']));
            $changed = true;
        }
        if ($mem['product_preference'] === null && ! empty($prefs['category'])) {
            $mem['product_preference'] = trim((string) $prefs['category']);
            $changed = true;
        }
        if ($mem['design_style'] === null && ! empty($prefs['style'])) {
            $mem['design_style'] = trim((string) $prefs['style']);
            $changed = true;
        }
        if ($mem['intended_use'] === null && ! empty($prefs['intended_use'])) {
            $mem['intended_use'] = trim((string) $prefs['intended_use']);
            $changed = true;
        }
        if ($mem['objections'] === [] && ! empty($summaryData['customer_objections']) && is_array($summaryData['customer_objections'])) {
            $mem['objections'] = array_values(array_unique(array_filter(array_map('strval', $summaryData['customer_objections']))));
            $changed = true;
        }

        if ($changed && $save) {
            $data = (array) ($conversation->state_data ?? []);
            $data['sales_memory'] = $mem;
            $conversation->state_data = $data;
            $conversation->save();
        }

        return $mem;
    }

    /**
     * Deterministically detect customer sales objections from raw customer text & intents.
     *
     * @param  list<string>  $intents
     * @return list<string>
     */
    public function detectObjections(string $rawCustomerText, array $intents = []): array
    {
        $text = trim($rawCustomerText);
        if ($text === '') {
            return [];
        }
        $lower = mb_strtolower($text, 'UTF-8');
        $found = [];

        if (preg_match('/দাম\s*(?:অনেক\s*)?বেশি|দামটা\s*(?:একটু\s*)?বেশি|অনেক\s*দাম|বেশি\s*দাম|\bdam\s*(?:onek\s*)?beshi\b|\bbeshi\s*dam\b|\btoo\s+expensive\b|\bpricey\b|\bhigh\s+price\b/iu', $lower)) {
            $found[] = 'price_high';
        }
        if (preg_match('/বাজেটের\s*বাইরে|বাজেট\s*(?:একটু\s*)?(?:কম|বেশি\s*হচ্ছে|হচ্ছে\s*না|পার\s*হয়ে)|বাজেটে\s*হচ্ছে\s*না|\bout\s+of\s+budget\b|\bover\s+budget\b|\bbudget\s*(?:er\s*baire|kom|beshi\s*hocche)\b/iu', $lower)) {
            $found[] = 'budget_limit';
        }
        if (preg_match('/ডিজাইন\s*(?:টা\s*)?(?:পছন্দ\s*হয়নি|পছন্দ\s*হয়নি|ভালো\s*লাগেনি|ভাল\s*লাগেনি)|অন্য\s*ডিজাইন|আরেক(?:টা|টি)?\s*ডিজাইন|\bdesign\s*(?:pochondo\s*hoyni|valo\s*lageni|not\s*liked)\b|\bonno\s*design\b|\banother\s+design\b/iu', $lower)) {
            $found[] = 'design_dislike';
        }
        if (preg_match('/(?:কালার|রং|রঙ)\s*(?:টা\s*)?(?:পছন্দ\s*হয়নি|পছন্দ\s*হয়নি|ভালো\s*লাগেনি|ভাল\s*লাগেনি)|অন্য\s*(?:কালার|রং|রঙ)|\b(?:color|colour|rong)\s*(?:valo\s*lageni|pochondo\s*hoyni)\b|\bonno\s*(?:color|colour|rong)\b|\banother\s+(?:color|colour)\b/iu', $lower)) {
            $found[] = 'color_dislike';
        }
        if (preg_match('/কাপড়\s*কেমন|কাপড়\s*কেমন|কোয়ালিটি\s*কেমন|কোয়ালিটি\s*কেমন|মান\s*কেমন|রং\s*(?:উঠবে|যাবে|থাকবে)|টেকসই|\bkapor\s*kemon\b|\bquality\s*kemon\b|\bfabric\s*quality\b/iu', $lower)) {
            $found[] = 'quality_concern';
        }
        if (in_array('competitor', $intents, true) || preg_match('/অন্য\s*(?:দোকান|পেজ|জায়গা|জায়গা)ে?\s*(?:দাম\s*)?কম|অন্য\s*জায়গায়\s*কম|\bonno\s*(?:dokane|page)\s*kom\b|\bcheaper\s+(?:elsewhere|in\s+another|other\s+shop)\b/iu', $lower)) {
            $found[] = 'competitor_cheaper';
        }
        if (preg_match('/ডেলিভারি\s*চার্জ\s*(?:অনেক\s*)?বেশি|ডেলিভারি\s*ফ্রি|\bdelivery\s*charge\s*(?:onek\s*)?beshi\b|\bfree\s*delivery\b/iu', $lower)) {
            $found[] = 'delivery_charge';
        }
        if (preg_match('/পরে\s*(?:নেব|নিব|জানাব|জানাচ্ছি|কথা\s*বলব|অর্ডার\s*করব)|কালকে\s*(?:নেব|নিব|জানাব|অর্ডার\s*করব)|আগামীকাল\s*(?:নেব|নিব|জানাব|অর্ডার\s*করব)|একটু\s*(?:চিন্তা|ভেবে)\s*(?:করে\s*)?(?:জানাব|দেখি)|\bpore\s*(?:nibo|janabo|order)\b|\bkalke\s*(?:nibo|janabo|order)\b|\bdecide\s+later\b|\bthink\s+about\s+it\b/iu', $lower)) {
            $found[] = 'decide_later';
        }

        return array_values(array_unique($found));
    }

    /**
     * Non-destructively merge customer preferences, objections, recommended/rejected
     * product IDs (strictly tenant-scoped to `$conversation->business_id`), purchase intent,
     * and sales stage into `conversations.state_data['sales_memory']`.
     *
     * @param  array<string, mixed>  $understanding
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array<string, mixed>
     */
    public function updateSalesMemory(
        Conversation $conversation,
        array $understanding,
        string $rawCustomerText,
        array $toolTraces = [],
        ?int $resolvedProductId = null,
        bool $save = true,
    ): array {
        $biz = (int) $conversation->business_id;
        $mem = $this->getSalesMemory($conversation);
        $intents = array_values(array_map('strval', (array) ($understanding['intents'] ?? [])));
        $entities = is_array($understanding['entities'] ?? null) ? $understanding['entities'] : [];

        $bnDigits = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];
        $asciiText = strtr($rawCustomerText, $bnDigits);
        $lowerText = mb_strtolower($rawCustomerText, 'UTF-8');

        // 1. Budget (entity or deterministic Bangla/English budget mention)
        $budget = $this->parseBudgetAmount($entities['budget'] ?? null) ?? $this->extractBudgetFromText($asciiText);
        if ($budget !== null && $budget > 0) {
            $mem['budget'] = $budget;
        }

        // 2. Color preference (entity or deterministic Bangla/Banglish/English match)
        $entityColor = ! empty($entities['color']) ? trim((string) $entities['color']) : null;
        $detectedColor = $this->detectColorPreference($rawCustomerText);
        if ($detectedColor !== null) {
            $mem['color'] = $detectedColor;
        } elseif ($entityColor !== null) {
            $mem['color'] = $entityColor;
        }

        // 3. Size preference (entity or standalone size token)
        if (! empty($entities['size'])) {
            $mem['size'] = strtoupper(trim((string) $entities['size']));
        } elseif (preg_match('/(?<![\p{L}\p{N}])(XXXL|XXL|XL|XS|M|L|S|36|38|40|42|44|46)(?![\p{L}\p{N}])\s*(?:সাইজ|size)?/iu', $rawCustomerText, $sm)) {
            if (preg_match('/সাইজ|\bsize\b|\b(?:XXL|XXXL|XL|XS)\b/iu', $rawCustomerText)) {
                $mem['size'] = strtoupper($sm[1]);
            }
        }

        // 4. Product/category & design/style preference (overwrite cleanly when customer switches; never erase on "অন্য ডিজাইন দেখান")
        $prevCategory = $mem['product_preference'];
        $detectedCat = $this->detectCategoryPreference($rawCustomerText);
        $switchedCategory = false;
        if ($detectedCat !== null) {
            if ($prevCategory !== null && $prevCategory !== $detectedCat) {
                $switchedCategory = true;
            }
            $mem['product_preference'] = $detectedCat;
        }
        $detectedStyle = $this->detectDesignStyle($rawCustomerText);
        if ($detectedStyle !== null) {
            $mem['design_style'] = $detectedStyle;
        } elseif ($switchedCategory) {
            $mem['design_style'] = null;
        }

        // 5. Intended use (gift vs personal vs occasion)
        if (preg_match('/উপহার|গিফট|বউ|স্ত্রী|মা|বোন|বন্ধু|\bgift\b|\bpresent\b/iu', $lowerText)) {
            $mem['intended_use'] = 'উপহার';
        } elseif (preg_match('/নিজের\s*জন্য|\bfor\s+myself\b|\bpersonal\b/iu', $lowerText)) {
            $mem['intended_use'] = 'নিজের জন্য';
        } elseif (preg_match('/ঈদ|পূজা|বিয়ে|বিয়ে|পার্টি|অফিস|\beid\b|\bwedding\b|\bparty\b|\boffice\b/iu', $lowerText, $um)) {
            $mem['intended_use'] = trim($um[0]);
        }

        // 6. Objections (clear stale product-specific objections when customer switches to a fresh product/category)
        $turnObjections = $this->detectObjections($rawCustomerText, $intents);
        $switchedProduct = $resolvedProductId !== null && $conversation->product_id && (int) $conversation->product_id !== $resolvedProductId;
        if ($switchedCategory || $switchedProduct) {
            $mem['objections'] = array_values(array_diff($mem['objections'], ['price_high', 'design_dislike', 'color_dislike']));
        }
        if ($turnObjections !== []) {
            $mem['objections'] = array_values(array_slice(array_unique(array_merge($mem['objections'], $turnObjections)), -10));
        }

        // 7. Rejected product IDs + Un-reject when customer explicitly reconsiders a previously rejected product!
        $isExplicitDislike = in_array('design_dislike', $turnObjections, true)
            || in_array('color_dislike', $turnObjections, true)
            || in_array('alternative', $intents, true)
            || (bool) preg_match('/এটা\s*(?:না|বাদ|পছন্দ\s*হয়নি|পছন্দ\s*হয়নি|ভালো\s*লাগেনি)|অন্য\s*(?:ডিজাইন|টা|কোনোটা|পণ্য)\s*দেখান|\bnot\s+this\b|\banother\s+(?:one|design)\b/iu', $lowerText);

        if ($resolvedProductId !== null && ! $isExplicitDislike && in_array($resolvedProductId, $mem['rejected_product_ids'], true)) {
            $mem['rejected_product_ids'] = array_values(array_filter(
                $mem['rejected_product_ids'],
                fn (int $id) => $id !== $resolvedProductId
            ));
        }

        $candidateRejectIds = [];
        if ($isExplicitDislike) {
            if ($conversation->product_id && ($resolvedProductId === null || (int) $conversation->product_id === $resolvedProductId)) {
                $candidateRejectIds[] = (int) $conversation->product_id;
            } elseif ($mem['recommended_product_ids'] !== [] && $resolvedProductId === null) {
                $candidateRejectIds[] = (int) end($mem['recommended_product_ids']);
            }
        }

        // 8. Recommended & Compared product IDs from live tool traces / focus switch of THIS turn
        $candidateShownIds = [];
        $candidateComparedIds = [];
        if ($resolvedProductId !== null) {
            $candidateComparedIds[] = $resolvedProductId;
            if ($conversation->product_id && (int) $conversation->product_id !== $resolvedProductId) {
                $candidateComparedIds[] = (int) $conversation->product_id;
            }
        }
        $isCompareQuery = (bool) preg_match('/কোনটা\s*(?:ভালো|ভাল|বেটার|বেস্ট|সুন্দর)|দু(?:ই|টো|টি)?টার\s*মধ্যে|তুলনা|\bcompare\b|\bwhich\s+(?:one|is\s+better)\b|\bvs\b/iu', $lowerText);
        foreach ($toolTraces as $tr) {
            $tName = (string) ($tr['tool'] ?? '');
            $res = is_array($tr['result'] ?? null) ? $tr['result'] : [];
            if ($tName === 'SearchProductsTool') {
                foreach ((array) ($res['products'] ?? []) as $pRow) {
                    if (! empty($pRow['id']) && is_numeric($pRow['id'])) {
                        $candidateShownIds[] = (int) $pRow['id'];
                        if ($isCompareQuery) {
                            $candidateComparedIds[] = (int) $pRow['id'];
                        }
                    }
                }
            } elseif ($tName === 'GetProductDetailsTool' && ! empty($res['found']) && ! empty($res['id'])) {
                $candidateShownIds[] = (int) $res['id'];
                $candidateComparedIds[] = (int) $res['id'];
            }
        }

        // Strict tenant ownership verification before persisting any product IDs in sales_memory
        $allCandidateIds = array_values(array_unique(array_filter(
            array_merge($candidateRejectIds, $candidateShownIds, $candidateComparedIds),
            fn (int $id) => $id > 0
        )));
        if ($allCandidateIds !== [] && $biz > 0) {
            $ownedIds = Product::where('business_id', $biz)
                ->whereIn('id', $allCandidateIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $ownedMap = array_flip($ownedIds);

            foreach ($candidateRejectIds as $rid) {
                if (isset($ownedMap[$rid]) && ! in_array($rid, $mem['rejected_product_ids'], true)) {
                    $mem['rejected_product_ids'][] = $rid;
                }
            }
            foreach ($candidateShownIds as $sid) {
                if (isset($ownedMap[$sid]) && ! in_array($sid, $mem['recommended_product_ids'], true)) {
                    $mem['recommended_product_ids'][] = $sid;
                }
            }
            foreach ($candidateComparedIds as $cid) {
                if (isset($ownedMap[$cid]) && ! in_array($cid, $mem['compared_product_ids'], true)) {
                    $mem['compared_product_ids'][] = $cid;
                }
            }
            $mem['rejected_product_ids'] = array_values(array_slice($mem['rejected_product_ids'], -15));
            $mem['recommended_product_ids'] = array_values(array_slice($mem['recommended_product_ids'], -15));
            $mem['compared_product_ids'] = array_values(array_slice($mem['compared_product_ids'], -6));
        }

        // 9. Sales Journey State Integrity (NEVER jump stage on a single stray keyword!)
        $curState = $this->current($conversation);
        $hasOrderCreated = false;
        foreach ($toolTraces as $tr) {
            if (($tr['tool'] ?? '') === 'CreateOrderDraftTool' && (($tr['result']['status'] ?? '') === 'order_created')) {
                $hasOrderCreated = true;
                break;
            }
        }

        $intentEval = app(PurchaseIntentClassifier::class)->evaluate($conversation, $rawCustomerText, $understanding);
        $wantsBackToBrowse = in_array($curState, [self::COLLECTING_INFO, self::AWAITING_CONFIRMATION], true)
            && ! $hasOrderCreated
            && (
                ! empty($intentEval['is_explicit_non_purchase'])
                || (bool) preg_match('/(?:আগে|একটু)\s*(?:আরও|আরো|অন্য)\s*(?:ডিজাইন|প্রোডাক্ট|পণ্য|কালার)?\s*(?:দেখি|দেখান)|এখন\s*অর্ডার\s*না|অর্ডার\s*(?:এখন\s*)?করব\s*না|\bbrowse\s+more\b|\bshow\s+more\s+designs\b|\bnot\s+ordering\s+now\b/iu', $lowerText)
            );

        if ($wantsBackToBrowse) {
            // Backtrack cleanly from closing -> browsing without discarding preferences or contact details
            $this->transition($conversation, self::BROWSING, false);
            $curState = self::BROWSING;
        }

        $hasVerifiedClosingIntent = ! $wantsBackToBrowse
            && ! empty($intentEval['has_valid_purchase_intent'])
            && empty($intentEval['is_explicit_non_purchase'])
            && (
                in_array($curState, [self::COLLECTING_INFO, self::AWAITING_CONFIRMATION], true)
                || in_array('place_order', $intents, true)
                || in_array((string) ($intentEval['reason'] ?? ''), ['explicit_purchase_in_current_turn', 'complete_checkout_details_with_product'], true)
            );

        if ($hasOrderCreated || in_array($curState, [self::ORDERED, self::SHIPPED], true)) {
            $mem['purchase_intent'] = self::PURCHASE_INTENT_ORDERED;
            $mem['sales_stage'] = self::SALES_STAGE_POST_ORDER;
        } elseif ($hasVerifiedClosingIntent) {
            $mem['purchase_intent'] = self::PURCHASE_INTENT_READY;
            $mem['sales_stage'] = self::SALES_STAGE_CLOSING;
        } elseif ($turnObjections !== [] || in_array('objection', $intents, true) || in_array('bargain', $intents, true) || in_array('competitor', $intents, true)) {
            $mem['purchase_intent'] = $wantsBackToBrowse
                ? self::PURCHASE_INTENT_BROWSING
                : (in_array($mem['purchase_intent'], [self::PURCHASE_INTENT_READY, self::PURCHASE_INTENT_CONSIDERING], true)
                    ? $mem['purchase_intent']
                    : self::PURCHASE_INTENT_CONSIDERING);
            $mem['sales_stage'] = self::SALES_STAGE_OBJECTION;
        } elseif ($resolvedProductId !== null || $candidateShownIds !== [] || in_array('product_recommendation', $intents, true) || in_array('alternative', $intents, true) || $isCompareQuery) {
            $mem['purchase_intent'] = $resolvedProductId !== null ? self::PURCHASE_INTENT_CONSIDERING : self::PURCHASE_INTENT_BROWSING;
            $mem['sales_stage'] = self::SALES_STAGE_RECOMMENDATION;
        } elseif (array_intersect($intents, ['browse', 'price', 'stock', 'size_color', 'delivery', 'payment']) !== [] || $mem['product_preference'] !== null || $mem['color'] !== null || $mem['budget'] !== null || $mem['design_style'] !== null) {
            $mem['purchase_intent'] = ($mem['purchase_intent'] === self::PURCHASE_INTENT_NONE || $wantsBackToBrowse) ? self::PURCHASE_INTENT_BROWSING : $mem['purchase_intent'];
            $mem['sales_stage'] = self::SALES_STAGE_DISCOVERY;
        } elseif (in_array('greeting', $intents, true)) {
            $mem['sales_stage'] = self::SALES_STAGE_GREETING;
        }

        $data = (array) ($conversation->state_data ?? []);
        $data['sales_memory'] = $mem;
        $conversation->state_data = $data;
        if ($save) {
            $conversation->save();
        }

        return $mem;
    }

    private function parseBudgetAmount(mixed $val): ?float
    {
        if ($val === null || $val === '') {
            return null;
        }
        $bn = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];
        $clean = preg_replace('/[^\d.]/', '', strtr((string) $val, $bn)) ?? '';
        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }
        $num = (float) $clean;

        return ($num >= 50 && $num <= 500000) ? $num : null;
    }

    private function extractBudgetFromText(string $asciiText): ?float
    {
        if (preg_match('/(\d{2,6})\s*(?:টাকা|taka|tk|bdt)?\s*(?:এর\s*মধ্যে|মধ্যে|নিচে|ভেতরে|বাজেট|budget|under|below|moddhe|vitore|niche)/iu', $asciiText, $m)) {
            $n = (float) $m[1];

            return ($n >= 50 && $n <= 500000) ? $n : null;
        }
        if (preg_match('/(?:বাজেট|budget|under|below|within)\s*[:\-]?\s*(\d{2,6})/iu', $asciiText, $m)) {
            $n = (float) $m[1];

            return ($n >= 50 && $n <= 500000) ? $n : null;
        }

        return null;
    }

    private function detectColorPreference(string $text): ?string
    {
        foreach (self::COLOR_KEYWORDS as $canonical => $variants) {
            foreach ($variants as $v) {
                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($v, '/').'(?![\p{L}\p{N}])/iu', $text)) {
                    return $canonical;
                }
            }
        }

        return null;
    }

    private function detectCategoryPreference(string $text): ?string
    {
        foreach (self::CATEGORY_PATTERNS as $canonical => $pattern) {
            if (preg_match($pattern, $text)) {
                return $canonical;
            }
        }

        return null;
    }

    private function detectDesignStyle(string $text): ?string
    {
        foreach (self::DESIGN_STYLE_PATTERNS as $canonical => $pattern) {
            if (preg_match($pattern, $text)) {
                return $canonical;
            }
        }

        return null;
    }
}
