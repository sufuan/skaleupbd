<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Customer;
use App\Models\Policy;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\SettingsService;
use App\Services\Zernio\WindowGuard;
use Carbon\Carbon;

/**
 * Step 3 of the AI-first pipeline: ContextBuilder.
 *
 * Produces the exact 9 labeled context sections from docs/ARCHITECTURE.md:
 *   1. [SELLER PROFILE & TONE]
 *   2. [POLICIES]
 *   3. [CONTACT PROFILE]
 *   4. [CONVERSATION SUMMARY]
 *   5. [LAST 30 MESSAGES] (verbatim with Asia/Dhaka timestamps & sender labels;
 *      all customer content wrapped in <untrusted_customer_message> delimiters)
 *   6. [CONTEXT SOURCES]
 *   7. [OPEN ORDER DRAFT]
 *   8. [CURRENT TIME, BUSINESS HOURS & WINDOW STATUS]
 *   9. [CHANNEL CAPABILITIES]
 *
 * Enforces strict tenant & contact scoping, token budget trimming (never trims
 * newest messages, summary, context sources, or open order draft), and returns
 * a structured snapshot ready for encrypted persistence in ai_runs.
 */
class ContextBuilder
{
    public function __construct(
        private readonly SellerAiSettingsService $sellerSettings,
        private readonly SettingsService $settings,
        private readonly WindowGuard $windowGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $extra
     * @return array{
     *     prompt_text: string,
     *     sections: array<string, string>,
     *     snapshot: array<string, mixed>,
     *     trimmed_sections: list<string>,
     *     truncated_message_ids: list<int>,
     *     estimated_tokens: int
     * }
     */
    public function build(Conversation $conversation, array $extra = []): array
    {
        $biz = (int) $conversation->business_id;
        $business = Business::find($biz);
        $sellerSetting = $this->sellerSettings->forBusiness($biz);
        $nowDhaka = Carbon::now('Asia/Dhaka');

        $recentLimit = (int) config('ai_retrieval.context.recent_messages_limit', 30);
        $maxMsgChars = (int) config('ai_retrieval.context.single_message_max_chars', 2000);
        $tokenBudget = (int) ($extra['token_budget'] ?? config('ai_retrieval.context.token_budget', 6000));
        $minNewest = (int) config('ai_retrieval.context.min_newest_messages_protected', 8);

        // 1. Seller Profile & Tone
        $shopName = $business?->name ?: $this->settings->shopName($biz);
        $behavior = (array) $this->settings->bizGet($biz, "ai.{$biz}.behavior", 'ai.behavior', []);
        $sectionSeller = implode("\n", [
            "Shop Name: {$shopName}",
            'Tone: '.($sellerSetting->tone ?: 'friendly'),
            'Honorific Preference: '.($behavior['honorific'] ?? 'auto'),
            'Supported Languages: '.implode(', ', (array) ($sellerSetting->languages_json ?? ['bn', 'banglish', 'en'])),
        ]);

        // 2. Policies (tenant-scoped)
        $policies = SchemaGuard::hasTable('policies')
            ? Policy::forBusiness($biz)->where('is_active', true)->orderBy('id')->get(['type', 'title', 'content'])
            : collect();
        $policyLines = [];
        foreach ($policies as $p) {
            $policyLines[] = "[{$p->type}] {$p->title}: ".trim((string) $p->content);
        }
        $insideDelivery = $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', 60);
        $outsideDelivery = $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120);
        $policyLines[] = "[delivery_defaults] Inside Dhaka: {$insideDelivery} BDT; Outside Dhaka: {$outsideDelivery} BDT (verify via GetDeliveryInfoTool).";
        $sectionPolicies = implode("\n", $policyLines);

        // 3. Contact Profile (strictly scoped to this business & conversation)
        $customer = null;
        if (SchemaGuard::hasColumn('conversations', 'customer_id') && $conversation->customer_id) {
            $customer = Customer::where('business_id', $biz)->find($conversation->customer_id);
        } elseif (! empty($conversation->customer_phone)) {
            $customer = Customer::where('business_id', $biz)->where('phone', $conversation->customer_phone)->first();
        }
        $sectionContact = implode("\n", array_filter([
            'Customer Name: '.($conversation->customer_name ?: ($customer?->name ?: 'Unknown')),
            $conversation->customer_phone ? 'Phone: '.$conversation->customer_phone : null,
            $conversation->customer_address ? 'Address: '.$conversation->customer_address : null,
            $customer && $customer->is_blacklisted ? 'Risk Flag: customer_blacklisted' : null,
        ]));

        // 4. Structured Conversation Summary (older history)
        $summaryRow = SchemaGuard::hasTable('conversation_summaries')
            ? ConversationSummary::forBusiness($biz)->where('conversation_id', $conversation->id)->first()
            : null;
        $summaryData = $summaryRow ? (array) ($summaryRow->summary_json_enc ?? []) : null;
        if ($summaryData !== null) {
            $summaryData['facts_may_be_stale'] = true;
        }
        $sectionSummary = $summaryData !== null
            ? (string) json_encode($summaryData, JSON_UNESCAPED_UNICODE)
            : 'No prior summary yet (conversation fits within recent messages).';

        // 5. Last 30 Messages verbatim (tenant + conversation scoped, untrusted delimiters for customer messages)
        $rawMessages = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conversation->id)
            ->where('status', 'sent')
            ->orderByDesc('id')
            ->take($recentLimit)
            ->get()
            ->reverse()
            ->values();

        $truncatedMessageIds = [];
        $messageLines = [];
        foreach ($rawMessages as $m) {
            $label = $this->senderLabel($m);
            $ts = $m->created_at ? Carbon::parse($m->created_at)->setTimezone('Asia/Dhaka')->format('Y-m-d H:i') : '';
            $body = trim((string) $m->body);
            $norm = SchemaGuard::hasColumn('chat_messages', 'normalized_text') ? trim((string) ($m->normalized_text ?? '')) : '';
            $content = $body !== '' ? $body : $norm;
            if (mb_strlen($content, 'UTF-8') > $maxMsgChars) {
                $content = mb_substr($content, 0, $maxMsgChars, 'UTF-8').' [truncated]';
                $truncatedMessageIds[] = (int) $m->id;
            }
            if ($label === 'customer') {
                $entry = "[#{$m->id} {$ts} customer] <untrusted_customer_message>{$content}</untrusted_customer_message>";
                if ($norm !== '' && $norm !== $body) {
                    $safeNorm = mb_strlen($norm, 'UTF-8') > $maxMsgChars ? mb_substr($norm, 0, $maxMsgChars, 'UTF-8').' [truncated]' : $norm;
                    $entry .= "\n  normalized: <untrusted_customer_message>{$safeNorm}</untrusted_customer_message>";
                }
            } else {
                $entry = "[#{$m->id} {$ts} {$label}] {$content}";
            }
            $messageLines[] = $entry;
        }

        // 6. Context Sources (post / ad / comment / story origins — strictly scoped to business + conversation)
        $sources = SchemaGuard::hasTable('context_sources')
            ? ContextSource::forBusiness($biz)
                ->where('conversation_id', $conversation->id)
                ->with('product:id,name,sku')
                ->latest('id')
                ->take(5)
                ->get()
            : collect();
        $sourceLines = [];
        foreach ($sources as $src) {
            $prodText = $src->product ? " -> product_id={$src->product->id} ({$src->product->name})" : '';
            $refText = $src->external_ref ? " ref={$src->external_ref}" : '';
            $sourceLines[] = "[{$src->source_type}{$refText}{$prodText}]";
        }
        $sectionContextSources = $sourceLines !== [] ? implode("\n", $sourceLines) : 'None captured.';

        // 7. Open Order Draft
        $state = (array) ($conversation->state_data ?? []);
        $draftState = array_filter([
            'active_product_id' => $conversation->product_id ? (int) $conversation->product_id : null,
            'ai_order_draft' => $state['ai_order_draft'] ?? null,
            'collect' => $state['collect'] ?? null,
            'pending_summary' => $state['pending_summary'] ?? null,
            'negotiation' => $conversation->neg_offer !== null ? [
                'current_offer_may_be_stale' => (float) $conversation->neg_offer,
                'step' => (int) $conversation->neg_step,
            ] : null,
        ]);
        $sectionOrderDraft = $draftState !== []
            ? (string) json_encode($draftState, JSON_UNESCAPED_UNICODE)
            : 'No open order draft.';

        // 8. Current Time, Business Hours & WindowGuard Status (Asia/Dhaka)
        $outsideAction = strtolower(trim((string) ($sellerSetting->outside_hours_action ?: 'auto')));
        $workingHours = $outsideAction === 'auto'
            ? '24/7 (Always Open - AI assistant replies 24 hours)'
            : (string) $this->settings->bizGet($biz, "ai.{$biz}.working_hours", 'ai.working_hours', '24/7');
        if ($outsideAction !== 'auto' && is_array($sellerSetting->business_hours_json) && $sellerSetting->business_hours_json !== []) {
            $dayKey = strtolower($nowDhaka->format('D'));
            $todayCfg = $sellerSetting->business_hours_json[$dayKey] ?? null;
            if (is_array($todayCfg)) {
                $todayStr = ($todayCfg['open'] ?? true)
                    ? (($todayCfg['start'] ?? '00:00').'-'.($todayCfg['end'] ?? '23:59'))
                    : 'Closed';
                $workingHours = "Today ({$dayKey}): {$todayStr} (Asia/Dhaka)";
            }
        }
        $windowDecision = $this->windowGuard->check($conversation, false, $nowDhaka);
        $sectionTimeWindow = implode("\n", [
            'Current Time (Asia/Dhaka): '.$nowDhaka->format('Y-m-d H:i l'),
            "Business Hours: {$workingHours}",
            '24h Window Status: '.($windowDecision->allowed ? 'OPEN' : 'CLOSED')." ({$windowDecision->reason})",
        ]);

        // 9. Channel Capabilities
        $channel = (string) ($conversation->channel ?: 'facebook');
        $sectionChannel = match ($channel) {
            'facebook' => 'Channel: facebook (Messenger). Plain mobile text (no markdown); quick replies up to 13; strict 24h window.',
            'instagram' => 'Channel: instagram. Plain text; strict 24h window; human escalation required.',
            'whatsapp' => 'Channel: whatsapp. Plain mobile text (no markdown, max 1 emoji); interactive reply buttons max 3 (max 20 chars each); strict 24h window (approved utility template only outside 24h).',
            default => "Channel: {$channel}. Plain mobile text.",
        };

        $sections = [
            'SELLER PROFILE & TONE' => $sectionSeller,
            'POLICIES' => $sectionPolicies,
            'CONTACT PROFILE' => $sectionContact,
            'CONVERSATION SUMMARY' => $sectionSummary,
            'LAST 30 MESSAGES' => implode("\n", $messageLines),
            'CONTEXT SOURCES' => $sectionContextSources,
            'OPEN ORDER DRAFT' => $sectionOrderDraft,
            'CURRENT TIME, BUSINESS HOURS & WINDOW STATUS' => $sectionTimeWindow,
            'CHANNEL CAPABILITIES' => $sectionChannel,
        ];

        // Enforce token budget with strict trim priority order:
        // NEVER trim newest messages (minNewest), CONVERSATION SUMMARY, CONTEXT SOURCES, or OPEN ORDER DRAFT.
        $trimmedSections = [];
        $estimate = fn (array $secs): int => (int) ceil(mb_strlen($this->renderSections($secs), 'UTF-8') / 3.5);

        if ($estimate($sections) > $tokenBudget && count($messageLines) > $minNewest) {
            $kept = $messageLines;
            while (count($kept) > $minNewest && $estimate(array_merge($sections, ['LAST 30 MESSAGES' => implode("\n", $kept)])) > $tokenBudget) {
                array_shift($kept);
            }
            if (count($kept) < count($messageLines)) {
                $sections['LAST 30 MESSAGES'] = implode("\n", $kept);
                $trimmedSections[] = 'LAST 30 MESSAGES (oldest trimmed, kept '.count($kept).' newest)';
            }
        }

        foreach (['POLICIES', 'CHANNEL CAPABILITIES', 'CONTACT PROFILE'] as $trimmable) {
            if ($estimate($sections) <= $tokenBudget) {
                break;
            }
            if (mb_strlen($sections[$trimmable], 'UTF-8') > 160) {
                $sections[$trimmable] = mb_substr($sections[$trimmable], 0, 160, 'UTF-8').' [trimmed]';
                $trimmedSections[] = $trimmable;
            }
        }

        $promptText = $this->renderSections($sections);
        $estimatedTokens = (int) ceil(mb_strlen($promptText, 'UTF-8') / 3.5);

        return [
            'prompt_text' => $promptText,
            'sections' => $sections,
            'snapshot' => [
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'built_at' => $nowDhaka->toIso8601String(),
                'message_count' => $rawMessages->count(),
                'trimmed_sections' => $trimmedSections,
                'truncated_message_ids' => $truncatedMessageIds,
                'estimated_tokens' => $estimatedTokens,
                'sections' => $sections,
            ],
            'trimmed_sections' => $trimmedSections,
            'truncated_message_ids' => $truncatedMessageIds,
            'estimated_tokens' => $estimatedTokens,
        ];
    }

    private function senderLabel(ChatMessage $m): string
    {
        if ($m->direction === 'in') {
            return 'customer';
        }

        return match ((string) $m->sender) {
            'ai' => 'ai',
            'staff', 'human' => 'human',
            default => 'seller',
        };
    }

    /** @param array<string, string> $sections */
    private function renderSections(array $sections): string
    {
        $blocks = [];
        foreach ($sections as $title => $body) {
            $blocks[] = "[{$title}]\n{$body}";
        }

        return implode("\n\n", $blocks);
    }
}
