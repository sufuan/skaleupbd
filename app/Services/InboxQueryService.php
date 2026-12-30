<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\KnowledgeEntry;
use App\Models\MessageTemplate;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\SchemaGuard;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single source of truth for Messages Inbox queries, channel counts, status filter counts,
 * unread conversation counts, area-aware delivery charges, readable AI summaries,
 * and context-ranked dynamic saved replies.
 */
class InboxQueryService
{
    public const CHANNELS = ['facebook', 'whatsapp', 'instagram', 'tiktok'];

    public const CHAT_ORDER_SOURCES = ['FB', 'WA', 'IG', 'TT', 'facebook', 'whatsapp', 'instagram', 'tiktok', 'Facebook', 'WhatsApp', 'Instagram', 'TikTok'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly RuleBrainService $brain,
        private readonly PolicyEngine $policy,
    ) {}

    public static function normalizeChannel(?string $raw): string
    {
        $c = strtolower(trim((string) $raw));

        return match ($c) {
            'facebook', 'messenger', 'fb' => 'facebook',
            'whatsapp', 'wa' => 'whatsapp',
            'instagram', 'ig' => 'instagram',
            'tiktok', 'tt' => 'tiktok',
            default => $c !== '' ? $c : 'facebook',
        };
    }

    /** @return list<string> Raw DB channel strings that map to a canonical channel */
    public static function rawChannelVariants(string $canonical): array
    {
        return match (self::normalizeChannel($canonical)) {
            'facebook' => ['facebook', 'messenger', 'fb', 'Facebook', 'Messenger'],
            'whatsapp' => ['whatsapp', 'wa', 'WhatsApp'],
            'instagram' => ['instagram', 'ig', 'Instagram'],
            'tiktok' => ['tiktok', 'tt', 'TikTok'],
            default => [$canonical],
        };
    }

    /** UTF-8 safe snippet that never splits a Bengali combining vowel sign / hasanta mid-cluster. */
    public static function safeSnippet(?string $text, int $maxChars = 56): string
    {
        $clean = (string) ($text ?? '');
        if ($clean === '') {
            return '';
        }
        if (function_exists('mb_scrub')) {
            $clean = mb_scrub($clean, 'UTF-8');
        }
        $clean = preg_replace('/\s+/u', ' ', trim(str_replace("\xEF\xBF\xBD", '', $clean))) ?? trim($clean);
        if ($clean === '') {
            return '';
        }
        if (mb_strlen($clean, 'UTF-8') <= $maxChars) {
            return $clean;
        }
        $cut = mb_substr($clean, 0, $maxChars, 'UTF-8');
        // Strip trailing Bengali combining marks / hasanta / nukta so no broken glyph renders
        $cut = preg_replace('/[\x{0981}-\x{0983}\x{09BC}\x{09BE}-\x{09CD}\x{09D7}\x{09E2}\x{09E3}]+$/u', '', $cut) ?? $cut;

        return rtrim($cut).'…';
    }

    /** Clean UTF-8 string helper (removes stray invalid UTF-8 replacement characters). */
    public static function cleanUtf8(?string $text): string
    {
        $s = (string) ($text ?? '');
        if ($s === '') {
            return '';
        }
        if (function_exists('mb_scrub')) {
            $s = mb_scrub($s, 'UTF-8');
        }

        return str_replace("\xEF\xBF\xBD", '', $s);
    }

    /** One shared definition across Sidebar and Inbox Unread tab: distinct unread conversations. Pass null $biz for platform admin all-shops view. */
    public function unreadConversationCount(?int $biz): int
    {
        if (($biz !== null && $biz <= 0) || ! SchemaGuard::hasTable('conversations')) {
            return 0;
        }

        return Conversation::when($biz !== null, fn (Builder $q) => $q->where('business_id', $biz))
            ->where('unread_count', '>', 0)
            ->count();
    }

    /** Real DB conversation counts per channel across the shop (or all shops when $biz === null). */
    public function channelCounts(?int $biz): array
    {
        $counts = ['all' => 0, 'facebook' => 0, 'whatsapp' => 0, 'instagram' => 0, 'tiktok' => 0];
        if (($biz !== null && $biz <= 0) || ! SchemaGuard::hasTable('conversations')) {
            return $counts;
        }

        $rows = Conversation::when($biz !== null, fn (Builder $q) => $q->where('business_id', $biz))
            ->selectRaw('channel, COUNT(*) as cnt')
            ->groupBy('channel')
            ->get();

        foreach ($rows as $row) {
            $norm = self::normalizeChannel($row->channel);
            $n = (int) $row->cnt;
            $counts['all'] += $n;
            if (array_key_exists($norm, $counts)) {
                $counts[$norm] += $n;
            }
        }

        return $counts;
    }

    /** Real DB status filter counts scoped to the selected channel (`all` or canonical channel). Pass null $biz for platform admin all-shops view. */
    public function filterCounts(
        ?int $biz,
        string $channel = 'all',
        ?array $preloadedOpenHandoffConvIds = null,
        ?array $preloadedChatPhones = null,
    ): array {
        if (($biz !== null && $biz <= 0) || ! SchemaGuard::hasTable('conversations')) {
            return ['all' => 0, 'unread' => 0, 'ai_handled' => 0, 'needs_human' => 0, 'order_taken' => 0];
        }

        $rows = Conversation::when($biz !== null, fn (Builder $q) => $q->where('business_id', $biz))
            ->when($channel !== 'all', fn (Builder $q) => $q->whereIn('channel', self::rawChannelVariants($channel)))
            ->get(['id', 'unread_count', 'needs_human', 'customer_phone', 'state_data']);

        if ($rows->isEmpty()) {
            return ['all' => 0, 'unread' => 0, 'ai_handled' => 0, 'needs_human' => 0, 'order_taken' => 0];
        }

        $openHandoffSet = array_flip($preloadedOpenHandoffConvIds !== null
            ? $preloadedOpenHandoffConvIds
            : (SchemaGuard::hasTable('handoffs')
                ? Handoff::when($biz !== null, fn (Builder $q) => $q->where('business_id', $biz))
                    ->whereIn('status', ['open', 'claimed'])->pluck('conversation_id')->unique()->all()
                : []));

        $msgFlags = ChatMessage::when($biz !== null, fn (Builder $q) => $q->where('business_id', $biz))
            ->selectRaw("conversation_id, MAX(CASE WHEN status IN ('draft','flagged') THEN 1 ELSE 0 END) as has_draft, MAX(CASE WHEN sender = 'ai' AND status = 'sent' THEN 1 ELSE 0 END) as has_ai")
            ->groupBy('conversation_id')
            ->get()
            ->keyBy('conversation_id');

        $chatPhoneSet = array_flip($preloadedChatPhones !== null
            ? $preloadedChatPhones
            : Order::when($biz !== null, fn (Builder $q) => $q->where('business_id', $biz))
                ->whereIn('source', self::CHAT_ORDER_SOURCES)
                ->whereNotNull('customer_phone')
                ->distinct()
                ->pluck('customer_phone')
                ->filter()
                ->all());

        $unread = 0;
        $needsHuman = 0;
        $aiHandled = 0;
        $orderTaken = 0;

        foreach ($rows as $c) {
            $cid = (int) $c->id;
            if ((int) $c->unread_count > 0) {
                $unread++;
            }
            $mf = $msgFlags->get($cid);
            $hasDraft = $mf && (int) $mf->has_draft === 1;
            $hasAi = $mf && (int) $mf->has_ai === 1;
            $isNeedsHuman = (bool) $c->needs_human || isset($openHandoffSet[$cid]) || $hasDraft;
            if ($isNeedsHuman) {
                $needsHuman++;
            } elseif ($hasAi) {
                $aiHandled++;
            }
            $phone = $c->customer_phone ? PhoneNormalizer::normalize($c->customer_phone) : '';
            if (! empty(($c->state_data ?? [])['last_order_id']) || ($phone !== '' && isset($chatPhoneSet[$phone]))) {
                $orderTaken++;
            }
        }

        return [
            'all' => $rows->count(),
            'unread' => $unread,
            'ai_handled' => $aiHandled,
            'needs_human' => $needsHuman,
            'order_taken' => $orderTaken,
        ];
    }

    /** Extract canonical Bangladesh district name from free-text address (English or Bangla), or '' if unknown. */
    public static function extractDistrict(?string $address): string
    {
        $addr = mb_strtolower(trim((string) ($address ?? '')), 'UTF-8');
        if ($addr === '') {
            return '';
        }

        // Check non-Dhaka districts FIRST when explicitly named (e.g. "Sonadanga, Khulna")
        $districts = [
            'Chattogram' => '/\b(chattogram|chittagong|agrabad|nasirabad|gec|halishahar|panchlaish)\b|চট্টগ্রাম|আগ্রাবাদ/iu',
            'Khulna' => '/\b(khulna|sonadanga|khalishpur|daulatpur)\b|খুলনা|সোনাডাঙ্গা/iu',
            'Sylhet' => '/\b(sylhet|zindabazar|amberkhana|uposhohor)\b|সিলেট/iu',
            'Rajshahi' => '/\b(rajshahi|shaheb\s*bazar|boalia)\b|রাজশাহী/iu',
            'Barishal' => '/\b(barishal|barisal)\b|বরিশাল/iu',
            'Rangpur' => '/\b(rangpur)\b|রংপুর/iu',
            'Mymensingh' => '/\b(mymensingh)\b|ময়মনসিংহ|ময়মনসিংহ/iu',
            'Cumilla' => '/\b(cumilla|comilla)\b|কুমিল্লা/iu',
            'Gazipur' => '/\b(gazipur|tongi|joydebpur|konabari)\b|গাজীপুর|টঙ্গী/iu',
            'Narayanganj' => '/\b(narayanganj|fatullah|siddhirganj)\b|নারায়ণগঞ্জ|নারায়ণগঞ্জ/iu',
            'Bogura' => '/\b(bogura|bogra)\b|বগুড়া|বগুড়া/iu',
            'Jashore' => '/\b(jashore|jessore)\b|যশোর/iu',
            'Dinajpur' => '/\b(dinajpur)\b|দিনাজপুর/iu',
            'Tangail' => '/\b(tangail)\b|টাঙ্গাইল/iu',
            'Noakhali' => '/\b(noakhali|maijdee)\b|নোয়াখালী|নোয়াখালী/iu',
            'Feni' => '/\b(feni)\b|ফেনী/iu',
            "Cox's Bazar" => '/\b(cox[\'’]?s?\s*bazar)\b|কক্সবাজার/iu',
            'Kushtia' => '/\b(kushtia|kustia)\b|কুষ্টিয়া|কুষ্টিয়া/iu',
            'Pabna' => '/\b(pabna)\b|পাবনা/iu',
            'Faridpur' => '/\b(faridpur)\b|ফরিদপুর/iu',
            'Brahmanbaria' => '/\b(brahmanbaria)\b|ব্রাহ্মণবাড়িয়া|ব্রাহ্মণবাড়িয়া/iu',
            'Narsingdi' => '/\b(narsingdi)\b|নরসিংদী/iu',
            'Kishoreganj' => '/\b(kishoreganj)\b|কিশোরগঞ্জ/iu',
            'Jamalpur' => '/\b(jamalpur)\b|জামালপুর/iu',
            'Sherpur' => '/\b(sherpur)\b|শেরপুর/iu',
            'Netrokona' => '/\b(netrokona)\b|নেত্রকোণা|নেত্রকোনা/iu',
            'Habiganj' => '/\b(habiganj)\b|হবিগঞ্জ/iu',
            'Moulvibazar' => '/\b(moulvibazar|sreemangal)\b|মৌলভীবাজার/iu',
            'Sunamganj' => '/\b(sunamganj)\b|সুনামগঞ্জ/iu',
            'Sirajganj' => '/\b(sirajganj)\b|সিরাজগঞ্জ/iu',
            'Natore' => '/\b(natore)\b|নাটোর/iu',
            'Naogaon' => '/\b(naogaon)\b|নওগাঁ/iu',
            'Chapainawabganj' => '/\b(chapai\s*nawabganj|chapainawabganj)\b|চাঁপাইনবাবগঞ্জ/iu',
            'Satkhira' => '/\b(satkhira)\b|সাতক্ষীরা/iu',
            'Bagerhat' => '/\b(bagerhat)\b|বাগেরহাট/iu',
            'Narail' => '/\b(narail)\b|নড়াইল|নড়াইল/iu',
            'Magura' => '/\b(magura)\b|মাগুরা/iu',
            'Jhenaidah' => '/\b(jhenaidah)\b|ঝিনাইদহ/iu',
            'Chuadanga' => '/\b(chuadanga)\b|চুয়াডাঙ্গা|চুয়াডাঙ্গা/iu',
            'Meherpur' => '/\b(meherpur)\b|মেহেরপুর/iu',
            'Bhola' => '/\b(bhola)\b|ভোলা/iu',
            'Patuakhali' => '/\b(patuakhali)\b|পটুয়াখালী|পটুয়াখালী/iu',
            'Pirojpur' => '/\b(pirojpur)\b|পিরোজপুর/iu',
            'Jhalokathi' => '/\b(jhalokathi|jhalokati)\b|ঝালকাঠি/iu',
            'Barguna' => '/\b(barguna)\b|বরগুনা/iu',
            'Kurigram' => '/\b(kurigram)\b|কুড়িগ্রাম|কুড়িগ্রাম/iu',
            'Gaibandha' => '/\b(gaibandha)\b|গাইবান্ধা/iu',
            'Lalmonirhat' => '/\b(lalmonirhat)\b|লালমনিরহাট/iu',
            'Nilphamari' => '/\b(nilphamari|saidpur)\b|নীলফামারী/iu',
            'Panchagarh' => '/\b(panchagarh)\b|পঞ্চগড়|পঞ্চগড়/iu',
            'Thakurgaon' => '/\b(thakurgaon)\b|ঠাকুরগাঁও/iu',
            'Chandpur' => '/\b(chandpur)\b|চাঁদপুর/iu',
            'Lakshmipur' => '/\b(lakshmipur|laxmipur)\b|লক্ষ্মীপুর/iu',
            'Rangamati' => '/\b(rangamati)\b|রাঙ্গামাটি/iu',
            'Bandarban' => '/\b(bandarban)\b|বান্দরবান/iu',
            'Khagrachhari' => '/\b(khagrachari|khagrachhari)\b|খাগড়াছড়ি|খাগড়াছড়ি/iu',
            'Madaripur' => '/\b(madaripur)\b|মাদারীপুর/iu',
            'Gopalganj' => '/\b(gopalganj)\b|গোপালগঞ্জ/iu',
            'Shariatpur' => '/\b(shariatpur)\b|শরীয়তপুর|শরীয়তপুর/iu',
            'Rajbari' => '/\b(rajbari)\b|রাজবাড়ী|রাজবাড়ী/iu',
            'Manikganj' => '/\b(manikganj)\b|মানিকগঞ্জ/iu',
            'Munshiganj' => '/\b(munshiganj)\b|মুন্সীগঞ্জ/iu',
            'Joypurhat' => '/\b(joypurhat)\b|জয়পুরহাট|জয়পুরহাট/iu',
            'Dhaka' => '/\b(dhaka|dhanmondi|mirpur|uttara|gulshan|banani|mohammadpur|badda|rampura|motijheel|bashundhara|farmgate|khilgaon|wari|jatrabari|tejgaon|shyamoli|adabor|kalabagan|azimpur|lalbagh|shahbag|niketan|baridhara|cantonment|savar|keraniganj)\b|ঢাকা|ধানমন্ডি|মিরপুর|উত্তরা|গুলশান|বনানী|মোহাম্মদপুর/iu',
        ];

        foreach ($districts as $canonical => $pattern) {
            if (preg_match($pattern, $addr)) {
                return $canonical;
            }
        }

        return '';
    }

    /** Area-aware delivery charge from shop Business Profile settings (single batched query). */
    public function deliveryCharges(int $biz, ?string $address = null): array
    {
        $keys = [
            "business.{$biz}.default_delivery_cost",
            'business.default_delivery_cost',
            "business.{$biz}.default_delivery_cost_outside",
            'business.default_delivery_cost_outside',
        ];
        $vals = \App\Models\Setting::whereIn('key', $keys)->pluck('value', 'key')->all();
        $insideRaw = $vals[$keys[0]] ?? $vals[$keys[1]] ?? null;
        $outsideRaw = $vals[$keys[2]] ?? $vals[$keys[3]] ?? null;
        $inside = is_numeric($insideRaw) ? (float) $insideRaw : 60.0;
        $outside = is_numeric($outsideRaw) ? (float) $outsideRaw : 120.0;

        $district = self::extractDistrict($address);
        $isOutside = $district !== '' && strcasecmp($district, 'Dhaka') !== 0;

        return [
            'inside' => $inside,
            'outside' => $outside,
            'effective' => $isOutside ? $outside : $inside,
            'area' => $isOutside ? 'outside' : 'inside',
            'district' => $district,
        ];
    }

    /**
     * Format a human-readable summary string from ConversationSummary JSON.
     * Fixes the bug where v4 structured summaries displayed "No conversation summary yet."
     *
     * @param  array<string, mixed>|null  $sumData
     */
    public static function formatReadableSummary(?array $sumData): string
    {
        if (! is_array($sumData) || $sumData === []) {
            return '';
        }

        $manual = trim((string) ($sumData['manual_summary'] ?? ''));
        if ($manual !== '') {
            return $manual;
        }

        $direct = trim((string) ($sumData['summary'] ?? $sumData['notes'] ?? ''));
        if ($direct !== '') {
            return $direct;
        }

        $parts = [];
        $lastTopic = trim((string) ($sumData['last_topic'] ?? ''));
        if ($lastTopic !== '') {
            $parts[] = "Topic: {$lastTopic}";
        }

        $prods = array_filter(array_map(function ($p) {
            if (is_string($p)) {
                return trim($p);
            }
            if (is_array($p)) {
                return trim((string) ($p['name'] ?? $p['product'] ?? ''));
            }

            return '';
        }, (array) ($sumData['products_discussed'] ?? [])));
        if ($prods !== []) {
            $parts[] = 'Products: '.implode(', ', array_unique($prods));
        }

        $prefs = is_array($sumData['customer_preferences'] ?? null) ? $sumData['customer_preferences'] : [];
        $prefBits = [];
        foreach (['size' => 'Size', 'color' => 'Color', 'budget' => 'Budget'] as $k => $lbl) {
            if (! empty($prefs[$k])) {
                $prefBits[] = "{$lbl}: {$prefs[$k]}";
            }
        }
        if ($prefBits !== []) {
            $parts[] = 'Preferences: '.implode(', ', $prefBits);
        }

        $orderState = is_array($sumData['open_order_state'] ?? null) ? $sumData['open_order_state'] : [];
        if (! empty($orderState['status']) && $orderState['status'] !== 'none') {
            $parts[] = 'Order state: '.(string) $orderState['status'];
        }

        $unresolved = array_values(array_filter(array_map('strval', (array) ($sumData['unresolved_questions'] ?? []))));
        if ($unresolved !== []) {
            $parts[] = 'Open questions: '.implode('; ', array_slice($unresolved, 0, 3));
        }

        $promises = array_values(array_filter(array_map('strval', (array) ($sumData['promises_the_seller_made'] ?? []))));
        if ($promises !== []) {
            $parts[] = 'Seller notes: '.implode('; ', array_slice($promises, 0, 2));
        }

        return implode("\n", $parts);
    }

    /** Human-friendly label for a handoff reason_code — never expose raw snake_case internal codes to sellers. */
    public static function humanHandoffReason(?string $code, string $locale = 'en'): string
    {
        $c = strtolower(trim((string) ($code ?? '')));
        $bn = $locale === 'bn';

        return match ($c) {
            'voice_transcription_failed' => $bn ? 'ভয়েস বার্তা শোনা যায়নি' : 'Voice message needs review',
            'validator_failed_twice', 'llm_failure', 'ai_fallback', 'two_clarifications_no_progress' => $bn ? 'মানুষের উত্তর প্রয়োজন' : 'Needs human reply',
            'provider_send_failed' => $bn ? 'বার্তা পাঠানো যায়নি' : 'Delivery issue',
            'window_closed_24h' => $bn ? '২৪ ঘণ্টার সময় শেষ' : '24h window closed',
            'zero_points' => $bn ? 'পয়েন্ট ব্যালেন্স শেষ' : 'Points balance low',
            'refund', 'return' => $bn ? 'রিফান্ড / রিটার্ন অনুরোধ' : 'Refund / return request',
            'complaint', 'angry_customer' => $bn ? 'গ্রাহকের অভিযোগ' : 'Customer complaint',
            'human_requested', 'customer_requested_human' => $bn ? 'গ্রাহক মানুষের সাথে কথা বলতে চান' : 'Customer asked for human',
            'wholesale', 'bulk_order' => $bn ? 'পাইকারি অর্ডার' : 'Bulk order inquiry',
            default => $bn ? 'মানুষের সাহায্য প্রয়োজন' : 'Needs human attention',
        };
    }

    /**
     * Context-aware dynamic saved replies built strictly from live product,
     * shop Business Profile delivery charges, and real shop policy/templates.
     * Any template with unresolved `{...}` placeholders is excluded so customers
     * never receive raw `{advance}` or `{order}` tokens.
     *
     * @return list<array{id: string, label: string, body: string, relevant: bool, configured: bool, category: string}>
     */
    public function dynamicSavedReplies(
        int $biz,
        ?Product $product,
        int $liveStock,
        array $delivery,
        ?string $latestCustomerMessage,
        string $locale = 'en',
        ?string $customerName = null,
    ): array {
        $bn = $locale === 'bn';
        $inside = (int) round((float) $delivery['inside']);
        $outside = (int) round((float) $delivery['outside']);
        $prodName = $product?->name ?: ($bn ? 'পণ্যটি' : 'the item');
        $prodPrice = $product ? (float) $product->effectivePrice() : 0.0;
        $priceFmt = number_format($prodPrice, 0, '.', ',');

        // Look up real return/exchange policy from shop KnowledgeEntry (never invent if missing!)
        $policyEntry = SchemaGuard::hasTable('knowledge_entries')
            ? KnowledgeEntry::where('business_id', $biz)
                ->where(function (Builder $q) {
                    $q->where('title', 'like', '%return%')
                        ->orWhere('title', 'like', '%exchange%')
                        ->orWhere('title', 'like', '%রিটার্ন%')
                        ->orWhere('title', 'like', '%এক্সচেঞ্জ%');
                })
                ->latest('id')
                ->first(['title', 'body'])
            : null;
        $policyBody = $policyEntry ? trim((string) $policyEntry->body) : '';

        $cust = mb_strtolower((string) ($latestCustomerMessage ?? ''), 'UTF-8');
        $wantsDelivery = (bool) preg_match('/\b(delivery|charge|dhaka|courier|kobe|time|ship)\b|ডেলিভারি|চার্জ|ঢাকা|কুরিয়ার/iu', $cust);
        $wantsPrice = (bool) preg_match('/\b(dam|price|koto|stock|ache|available|size)\b|দাম|কত|স্টক|আছে/iu', $cust);
        $wantsOrder = (bool) preg_match('/\b(order|confirm|nibo|dao|den|address|phone)\b|অর্ডার|কনফার্ম|নিব/iu', $cust);
        $wantsReturn = (bool) preg_match('/\b(return|exchange|refund|change|chera|defect)\b|রিটার্ন|এক্সচেঞ্জ|ফেরত/iu', $cust);

        $items = [
            [
                'id' => 'delivery',
                'category' => 'delivery',
                'relevant' => $wantsDelivery,
                'configured' => true,
                'label' => $bn ? 'ডেলিভারি চার্জ ও সময়' : 'Delivery charge & time',
                'body' => $bn
                    ? "ডেলিভারি চার্জ ঢাকার ভেতরে ৳{$inside} এবং ঢাকার বাইরে ৳{$outside}। ক্যাশ অন ডেলিভারি সুবিধা আছে।"
                    : "Delivery charge is ৳{$inside} inside Dhaka and ৳{$outside} outside Dhaka. Cash on Delivery is available.",
            ],
            [
                'id' => 'price_stock',
                'category' => 'product',
                'relevant' => $wantsPrice,
                'configured' => true,
                'label' => $bn ? 'পণ্যের দাম ও স্টক তথ্য' : 'Product price & info',
                'body' => $product
                    ? ($liveStock > 0
                        ? ($bn
                            ? "{$prodName} — দাম ৳{$priceFmt}, বর্তমানে {$liveStock}টি স্টকে আছে। অর্ডার করতে আপনার নাম, ফোন নম্বর ও ঠিকানা দিন।"
                            : "{$prodName} — Price ৳{$priceFmt}, currently {$liveStock} in stock. Please share your name, phone number, and address to order.")
                        : ($bn
                            ? "{$prodName} (৳{$priceFmt}) বর্তমানে স্টকে নেই। স্টক এলে জানিয়ে দেওয়া হবে।"
                            : "{$prodName} (৳{$priceFmt}) is currently out of stock. We will notify you once restocked."))
                    : ($bn
                        ? 'আপনি কোন পণ্যটির দাম ও তথ্য জানতে চাচ্ছেন, অনুগ্রহ করে নাম বা ছবি দিন।'
                        : 'Please let us know which product you are looking for and we will share live price and stock.'),
            ],
            [
                'id' => 'ask_order',
                'category' => 'order',
                'relevant' => $wantsOrder,
                'configured' => true,
                'label' => $bn ? 'অর্ডারের তথ্য চান' : 'Request order details',
                'body' => $bn
                    ? 'অর্ডারটি কনফার্ম করার জন্য অনুগ্রহ করে আপনার পুরো নাম, সচল মোবাইল নম্বর এবং সম্পূর্ণ ঠিকানা দিন।'
                    : 'To confirm your order, please share your full name, active mobile number, and complete delivery address.',
            ],
            [
                'id' => 'return_policy',
                'category' => 'policy',
                'relevant' => $wantsReturn,
                'configured' => $policyBody !== '',
                'label' => $bn ? 'রিটার্ন ও এক্সচেঞ্জ পলিসি' : 'Return / exchange policy',
                'body' => $policyBody !== ''
                    ? mb_substr($policyBody, 0, 500, 'UTF-8')
                    : ($bn
                        ? 'রিটার্ন/এক্সচেঞ্জ পলিসি এখনো Settings > AI Training-এ সেট করা হয়নি।'
                        : 'Return/exchange policy is not configured in Settings > AI Training yet.'),
            ],
        ];

        // Append seller's custom saved MessageTemplates ONLY if clean after live placeholder substitution
        // (skip order/SMS automation templates with unresolved {advance}, {order}, {invoice}, {coupon}, etc.)
        if (SchemaGuard::hasTable('message_templates')) {
            $replacements = [
                '{name}' => trim((string) ($customerName ?? '')) ?: '',
                '{customer}' => trim((string) ($customerName ?? '')) ?: '',
                '{product}' => $product ? (string) $product->name : '',
                '{price}' => $product ? ('৳'.$priceFmt) : '',
                '{delivery}' => '৳'.$inside,
            ];
            $customs = MessageTemplate::where('business_id', $biz)
                ->whereNotNull('body')
                ->where('body', '!=', '')
                ->limit(12)
                ->get(['id', 'key', 'body']);
            foreach ($customs as $tpl) {
                $body = self::cleanUtf8(trim((string) $tpl->body));
                if ($body === '') {
                    continue;
                }
                foreach ($replacements as $token => $val) {
                    if ($val !== '' && str_contains($body, $token)) {
                        $body = str_replace($token, $val, $body);
                    }
                }
                // Never include a template that still contains raw {placeholder} tokens!
                if (preg_match('/\{[a-zA-Z0-9_]+\}/', $body)) {
                    continue;
                }
                $items[] = [
                    'id' => 'tpl_'.$tpl->id,
                    'category' => 'custom',
                    'relevant' => false,
                    'configured' => true,
                    'label' => ucfirst(str_replace('_', ' ', (string) $tpl->key)),
                    'body' => $body,
                ];
            }
        }

        // Put context-relevant replies first while keeping original order among equals
        usort($items, fn ($a, $b) => ((int) $b['relevant']) <=> ((int) $a['relevant']));

        return $items;
    }

    /** Compute shop-level per-channel AI modes + active conversation's real effective AI mode in minimal queries. */
    public function resolveAiModes(int $biz, ?Conversation $conv = null): array
    {
        $autoKeys = $biz > 0 ? ["ai.{$biz}.autonomy", 'ai.autonomy'] : ['ai.autonomy'];
        $autoRows = \App\Models\Setting::whereIn('key', $autoKeys)->get()->keyBy('key');
        $globalAuto = (array) ($autoRows->get('ai.autonomy')?->decodedValue() ?? []);
        $shopAuto = $biz > 0 ? (array) ($autoRows->get("ai.{$biz}.autonomy")?->decodedValue() ?? []) : [];
        $auto = array_merge([
            'facebook' => 'draft',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'tiktok' => 'draft',
            'comment' => 'draft',
            'panic' => false,
        ], $globalAuto, $shopAuto);
        if (! empty($globalAuto['panic'])) {
            $auto['panic'] = true;
        }

        $sellerSetting = ($biz > 0 && SchemaGuard::hasTable('seller_settings'))
            ? SellerSetting::firstOrNew(['business_id' => $biz])
            : new SellerSetting(['business_id' => $biz]);

        $chJson = (SchemaGuard::hasColumn('seller_settings', 'channel_modes_json') && is_array($sellerSetting->channel_modes_json))
            ? $sellerSetting->channel_modes_json
            : [];
        $sellerFallback = (! empty($sellerSetting->ai_mode) && in_array((string) $sellerSetting->ai_mode, SellerSetting::AI_MODES, true))
            ? (string) $sellerSetting->ai_mode
            : null;

        $channelModes = [];
        foreach (['facebook', 'whatsapp', 'instagram', 'tiktok', 'comment'] as $ch) {
            $fromJson = trim((string) ($chJson[$ch] ?? ''));
            if (in_array($fromJson, SellerSetting::AI_MODES, true)) {
                $channelModes[$ch] = $fromJson;
            } elseif ($sellerFallback !== null) {
                $channelModes[$ch] = $sellerFallback;
            } else {
                $channelModes[$ch] = (string) ($auto[$ch] ?? 'draft');
            }
        }

        $activeChannel = $conv ? self::normalizeChannel($conv->channel) : 'facebook';
        $shopChannelMode = $channelModes[$activeChannel] ?? ($auto[$activeChannel] ?? 'draft');
        $effectiveMode = $shopChannelMode;
        if ($conv) {
            if ($conv->ai_paused) {
                $effectiveMode = 'off';
            } elseif (SchemaGuard::hasColumn('conversations', 'ai_mode_override')) {
                $ov = trim((string) ($conv->ai_mode_override ?? ''));
                if (in_array($ov, SellerSetting::AI_MODES, true)) {
                    $effectiveMode = $ov;
                }
            }
        }

        return [
            'panic' => (bool) ($auto['panic'] ?? false),
            'channel_modes' => $channelModes,
            'shop_channel_mode' => $shopChannelMode,
            'effective_mode' => $effectiveMode,
        ];
    }
}
