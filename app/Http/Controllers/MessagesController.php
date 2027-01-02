<?php

namespace App\Http\Controllers;

use App\Models\AiActivity;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Product;
use App\Services\NegotiationService;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use App\Support\DhakaTime;

class MessagesController extends Controller
{
    public function __construct(
        private RuleBrainService $brain,
        private NegotiationService $negotiation,
        private SettingsService $settings,
    ) {
    }

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /**
     * Strict shop-scoped privacy: messages & notifications belong strictly to the
     * active ShopContext shop (seller's own shop, admin's own shop, or the viewed
     * seller shop when admin is in View-as-Seller mode). Never leak across shops.
     */
    private function isAdminAll(Request $request): bool
    {
        return false;
    }

    /** Authorize conversation access and return its owning business_id. */
    private function authorizeConv(Request $request, Conversation $conversation): int
    {
        if (! $this->isAdminAll($request)) {
            abort_unless((int) $conversation->business_id === $this->biz($request), 403);
        }

        return (int) $conversation->business_id;
    }

    /**
     * Live units the chat can still promise for a product. A product
     * sold in variants keeps its stock on the variant rows (its own
     * row sits at 0), so the thread's stock card must read the
     * variants or every such product reads "Stock: 0, order blocked"
     * while the shelf is full. Combos/plain products use the one
     * Product::available() definition.
     */
    private function liveAvailable(Product $product): int
    {
        $variants = $product->variants()->get();
        if ($variants->isNotEmpty() && $product->type !== 'combo') {
            return (int) $variants->sum(fn ($v) => $v->available());
        }

        return max(0, $product->available());
    }

    /** The shop's inside-Dhaka delivery charge (Business Profile), never a screen default. */
    private function insideDelivery(int $biz): float
    {
        return (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', 60);
    }

    private function inboxQuery(): \App\Services\InboxQueryService
    {
        return app(\App\Services\InboxQueryService::class);
    }

    /** Unified outbound dispatch helper for manual staff replies & Send Product across all 4 channels. */
    private function dispatchOutboundMessage(Conversation $conversation, ChatMessage $msg, bool $isHuman = true): array
    {
        $biz = (int) $conversation->business_id;
        $ch = \App\Services\InboxQueryService::normalizeChannel($conversation->channel);

        $waSender = app(\App\Services\WhatsApp\WhatsAppSender::class);
        if ($ch === 'whatsapp' && $waSender->hasActiveAccount($biz)) {
            return $waSender->sendForConversation($conversation, $msg, [], 'staff-msg-'.$msg->id);
        }

        if (app(\App\Services\ZernioService::class)->connectionForConversation($conversation) !== null) {
            $queuedRes = \App\Jobs\Ai\SendZernioMessageJob::enqueueForMessage($msg, $isHuman);

            return [(bool) $queuedRes['ok'], $queuedRes['ok'] ? null : (string) ($queuedRes['error'] ?? 'Channel send failed')];
        }
        if ($ch === 'tiktok') {
            return [false, 'No active channel connection for this conversation'];
        }

        return app(\App\Services\MetaGraphService::class)->dispatch($msg);
    }

    public function inbox(Request $request, string $initialView = 'main'): Response
    {
        $adminAll = $this->isAdminAll($request);
        $biz = $this->biz($request);
        $scopeBiz = $adminAll ? null : $biz;
        $isPlatformAdmin = (bool) ($request->user()?->is_platform_admin);
        $iq = $this->inboxQuery();

        $activeChannel = strtolower(trim((string) $request->query('channel', 'all')));
        if ($activeChannel !== 'all') {
            $activeChannel = \App\Services\InboxQueryService::normalizeChannel($activeChannel);
            if (! in_array($activeChannel, \App\Services\InboxQueryService::CHANNELS, true)) {
                $activeChannel = 'all';
            }
        }
        $activeSearch = trim((string) $request->query('q', ''));
        $activeLimit = max(20, min(500, (int) $request->query('limit', 50)));

        $channelCounts = $iq->channelCounts($scopeBiz);

        $convQuery = Conversation::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
            ->when($activeChannel !== 'all', fn ($q) => $q->whereIn('channel', \App\Services\InboxQueryService::rawChannelVariants($activeChannel)));

        if ($activeSearch !== '') {
            $like = '%'.$activeSearch.'%';
            $matchedProdIds = Product::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                ->where(function ($pq) use ($like) {
                    $pq->where('name', 'like', $like)->orWhere('sku', 'like', $like);
                })
                ->pluck('id')
                ->all();
            $convQuery->where(function ($sq) use ($like, $matchedProdIds) {
                $sq->where('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like)
                    ->orWhere('external_id', 'like', $like);
                if ($matchedProdIds !== []) {
                    $sq->orWhereIn('product_id', $matchedProdIds);
                }
            });
            $totalMatching = (clone $convQuery)->count();
        } else {
            $totalMatching = (int) ($channelCounts[$activeChannel] ?? $channelCounts['all'] ?? 0);
        }

        $conversations = $convQuery
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit($activeLimit)->get();
        $hasMoreConversations = $totalMatching > $conversations->count();

        // One thread, one list entry (Round 2 finding 6): normalize channel key so
        // 'messenger' and 'facebook' never appear as two rows or two tabs.
        $seenThreads = [];
        $conversations = $conversations->filter(function ($c) use (&$seenThreads, $adminAll) {
            if (empty($c->external_id)) {
                return true;
            }
            $prefix = $adminAll ? ((int) $c->business_id.'|') : '';
            $key = $prefix.\App\Services\InboxQueryService::normalizeChannel($c->channel) . '|' . $c->external_id;
            if (isset($seenThreads[$key])) {
                return false;
            }
            $seenThreads[$key] = true;

            return true;
        })->values();

        $allRules = \App\Models\AiRule::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->get(['id', 'name']);
        $ruleNameMap = $allRules->pluck('name', 'id')->all();

        $activeHandoffsByConv = collect();
        $handoffQueue = [];
        try {
            $openHandoffs = \App\Models\Handoff::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                ->whereIn('status', ['open', 'claimed'])
                ->orderByRaw("CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END ASC")
                ->orderByRaw('CASE WHEN sla_due_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('sla_due_at')
                ->orderBy('id')
                ->limit(100)
                ->get();

            if ($openHandoffs->isNotEmpty()) {
                $openHandoffs->load('conversation:id,customer_name,channel,customer_phone,needs_human');
                $claimantIds = $openHandoffs->pluck('claimed_by')->filter()->unique()->all();
                $claimantNames = $claimantIds !== []
                    ? \App\Models\User::whereIn('id', $claimantIds)->pluck('name', 'id')->all()
                    : [];
                $handoffConvIds = $openHandoffs->pluck('conversation_id')->filter()->unique()->all();
                $handoffLastIn = $handoffConvIds !== []
                    ? ChatMessage::whereIn('id', function ($q) use ($handoffConvIds) {
                        $q->selectRaw('MAX(id)')->from('chat_messages')
                            ->whereIn('conversation_id', $handoffConvIds)
                            ->where('direction', 'in')
                            ->groupBy('conversation_id');
                    })->get()->keyBy('conversation_id')
                    : collect();

                foreach ($openHandoffs as $h) {
                    $formatted = $this->formatHandoffRow(
                        $h,
                        $h->conversation,
                        $h->claimed_by ? ($claimantNames[$h->claimed_by] ?? null) : null,
                        $handoffLastIn->get($h->conversation_id)?->body,
                    );
                    $handoffQueue[] = $formatted;
                    if (! $activeHandoffsByConv->has($h->conversation_id)) {
                        $activeHandoffsByConv->put($h->conversation_id, $formatted);
                    }
                }
            }
        } catch (\Throwable) {
        }

        $selected = null;
        $selId = (int) $request->query('c', 0);
        $sel = $selId
            ? ($conversations->firstWhere('id', $selId) ?? Conversation::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->find($selId))
            : null;
        // If user switched to a specific channel (e.g. TikTok) and $sel belongs to another channel, clear it!
        if ($sel && $activeChannel !== 'all' && \App\Services\InboxQueryService::normalizeChannel($sel->channel) !== $activeChannel) {
            $sel = null;
        }
        $sel ??= $conversations->first();
        $selBiz = $sel ? (int) $sel->business_id : $biz;
        $resolvedModes = $iq->resolveAiModes($selBiz, $sel);
        if ($sel) {
            // Only mark read when staff explicitly opened this conversation (?c=<id>);
            // visiting bare /messages/inbox must NOT silently zero out an unread conversation!
            if ($selId > 0 && (int) $sel->id === $selId && (int) $sel->unread_count > 0) {
                $sel->unread_count = 0;
                $sel->save();
            }
            // Latest 300 messages of the thread, oldest first.
            $msgs = ChatMessage::where('conversation_id', $sel->id)->orderByDesc('id')->limit(300)->get()->sortBy('id')->values();
            $selChannel = \App\Services\InboxQueryService::normalizeChannel($sel->channel);
            $windowHours = $selChannel === 'tiktok' ? (int) config('tiktok.window_hours', 48) : 24;
            $lastInAt = $sel->last_inbound_at ?? $msgs->where('direction', 'in')->last()?->created_at;
            $expiresAt = $selChannel === 'tiktok'
                ? $lastInAt?->copy()->addHours($windowHours)
                : ($sel->window_expires_at ?? $lastInAt?->copy()->addHours(24));
            $windowOpen = $expiresAt !== null && now()->lt($expiresAt);
            $sent = $msgs->whereIn('status', ['sent']);
            $drafts = $msgs->whereIn('status', ['draft', 'flagged']);
            $product = $sel->product_id ? Product::where('business_id', $selBiz)->find($sel->product_id) : null;

            $orders = collect();
            $stats = ['orders' => 0, 'delivered' => 0, 'returned' => 0, 'completed' => 0, 'success' => null, 'ltv' => 0.0];
            $fraud = null;
            $isBlocked = false;
            if ($sel->customer_phone) {
                // Orders store the canonical 01... form - the same
                // PhoneNormalizer order intake uses. Conversation phones
                // arrive raw ("+880 1712-345678" on WhatsApp), so match
                // on the normalised form or those customers look new.
                $phone = PhoneNormalizer::normalize($sel->customer_phone);
                $orders = Order::where('business_id', $selBiz)->where('customer_phone', $phone)
                    ->latest('id')->limit(5)->get(['id', 'invoice_no', 'status', 'grand_total']);
                // Exact DB-side aggregation (never frontend math; stays exact at crore-taka scale).
                // Customer success rate matches SuccessRateService: Delivered / (Delivered + Returned).
                $agg = Order::where('business_id', $selBiz)->where('customer_phone', $phone)
                    ->selectRaw("COUNT(*) as total_orders, SUM(CASE WHEN status = 'Delivered' THEN 1 ELSE 0 END) as delivered_cnt, SUM(CASE WHEN status = 'Returned' THEN 1 ELSE 0 END) as returned_cnt, COALESCE(SUM(CASE WHEN status = 'Delivered' THEN grand_total ELSE 0 END), 0) as delivered_ltv")
                    ->first();
                $totalOrders = (int) ($agg?->total_orders ?? 0);
                $deliveredCnt = (int) ($agg?->delivered_cnt ?? 0);
                $returnedCnt = (int) ($agg?->returned_cnt ?? 0);
                $completedCnt = $deliveredCnt + $returnedCnt;
                $stats = [
                    'orders' => $totalOrders,
                    'delivered' => $deliveredCnt,
                    'returned' => $returnedCnt,
                    'completed' => $completedCnt,
                    'success' => $completedCnt > 0 ? (int) round($deliveredCnt / $completedCnt * 100) : null,
                    'ltv' => round((float) ($agg?->delivered_ltv ?? 0), 2),
                ];
                $isBlocked = (bool) \App\Models\Customer::where('business_id', $selBiz)->where('phone', $phone)->value('is_blacklisted');
                if ($phone !== '') {
                    try {
                        $fraud = app(\App\Services\SuccessRateService::class)->forPhone($selBiz, $phone, true);
                    } catch (\Throwable) {
                        $fraud = null;
                    }
                }
            }
            $staffOptions = \App\Models\User::where('business_id', $selBiz)
                ->orderBy('name')->get(['id', 'name'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name])->all();

            $activeHandoff = $activeHandoffsByConv->get($sel->id);

            $summaryPayload = null;
            try {
                $sumRow = \App\Models\ConversationSummary::forBusiness($selBiz)
                    ->where('conversation_id', $sel->id)
                    ->first();
                if ($sumRow) {
                    $sumData = (array) ($sumRow->summary_json_enc ?? []);
                    $readableText = \App\Services\InboxQueryService::formatReadableSummary($sumData);
                    $summaryPayload = [
                        'id' => (int) $sumRow->id,
                        'version' => (int) $sumRow->version,
                        'text' => $readableText,
                        'is_manual' => ! empty($sumData['manual_summary']),
                        'data' => $sumData,
                        'updated_at' => $sumRow->updated_at ? DhakaTime::fmt($sumRow->updated_at, 'd M, h:i A') : null,
                    ];
                }
            } catch (\Throwable) {
            }

            $aiRunTrace = $this->buildAiRunTrace($selBiz, $sel, $isPlatformAdmin, $product);
            $selAttrs = $sel->getAttributes();
            $selState = (array) ($sel->state_data ?? []);
            $ruralCollected = is_array($selState['rural_collected'] ?? null) ? $selState['rural_collected'] : [];
            $ruralAddr = is_array($selState['rural_addr'] ?? null) ? $selState['rural_addr'] : [];
            $resolvedCustomerName = trim((string) ($selState['real_customer_name'] ?? $ruralCollected['name'] ?? ''));
            if ($resolvedCustomerName === '') {
                $resolvedCustomerName = (string) ($sel->customer_name ?? '');
            }
            $ruralParser = app(\App\Services\RuralAddressParser::class);
            $resolvedThana = trim((string) ($ruralAddr['thana'] ?? $ruralCollected['thana'] ?? ''));
            if ($resolvedThana === '' && ! empty($sel->customer_address)) {
                $resolvedThana = (string) ($ruralParser->extractThana((string) $sel->customer_address) ?? '');
            }
            $rawStateDist = trim((string) ($ruralAddr['district'] ?? $ruralCollected['district'] ?? ''));
            $deliveryInfo = $iq->deliveryCharges($selBiz, trim((string) $sel->customer_address . ' ' . $rawStateDist));
            $resolvedDistrict = $deliveryInfo['district'] ?: ($rawStateDist !== '' ? (\App\Services\RuralAddressParser::DISTRICT_EN_MAP[$rawStateDist] ?? $rawStateDist) : '');
            $aiModeInfo = $resolvedModes;
            $liveStock = $product ? $this->liveAvailable($product) : 0;
            $latestCustMsg = $msgs->where('direction', 'in')->last()?->body;
            $savedReplies = $iq->dynamicSavedReplies(
                $selBiz,
                $product,
                $liveStock,
                $deliveryInfo,
                $latestCustMsg,
                app()->getLocale() === 'bn' ? 'bn' : 'en',
                $resolvedCustomerName,
            );

            $selected = [
                'id' => $sel->id,
                'customer_name' => $resolvedCustomerName,
                'customer_avatar' => $this->conversationAvatar($sel),
                'channel' => $selChannel,
                'customer_phone' => $sel->customer_phone,
                'customer_address' => $sel->customer_address,
                'ai_paused' => (bool) $sel->ai_paused,
                'human_cooldown_until' => ($cd = app(\App\Services\Ai\Pipeline\PolicyEngine::class)->recentHumanTakeoverUntil($sel)) ? DhakaTime::fmt($cd, 'h:i A') : null,
                'ai_mode_override' => ! empty($selAttrs['ai_mode_override']) ? (string) $selAttrs['ai_mode_override'] : null,
                'effective_ai_mode' => $aiModeInfo['effective_mode'],
                'shop_channel_ai_mode' => $aiModeInfo['shop_channel_mode'],
                'needs_human' => (bool) $sel->needs_human || $activeHandoff !== null,
                'handoff' => $activeHandoff,
                'summary' => $summaryPayload,
                'ai_run_trace' => $aiRunTrace,
                'assigned_to' => $sel->assigned_to ? (int) $sel->assigned_to : null,
                'staff_note' => (string) ($sel->staff_note ?? ''),
                'is_blocked' => $isBlocked,
                'fraud' => $fraud,
                'staff_options' => $staffOptions,
                'window_open' => $windowOpen,
                'window_hours' => $windowHours,
                'window_hours_left' => $windowOpen ? max(1, (int) ceil(now()->diffInMinutes($expiresAt) / 60)) : null,
                'delivery_charge' => $deliveryInfo['effective'],
                'delivery_inside' => $deliveryInfo['inside'],
                'delivery_outside' => $deliveryInfo['outside'],
                'delivery_area' => $deliveryInfo['area'],
                'delivery_thana' => $resolvedThana,
                'delivery_district' => $resolvedDistrict,
                'saved_replies' => $savedReplies,
                'thread_truncated' => $msgs->count() >= 300 && ChatMessage::where('conversation_id', $sel->id)->count() > $msgs->count(),
                'product' => $product ? [
                    'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
                    'image' => $product->imageUrl(), 'price' => $product->effectivePrice(),
                    'available' => $liveStock, 'stock' => $liveStock,
                ] : null,
                'ladder' => $product ? $this->negotiation->ladder($product) : [],
                'neg_offer' => $sel->neg_offer !== null ? (float) $sel->neg_offer : null,
                'floor' => $product ? $this->negotiation->floor($product) : null,
                'stats' => $stats,
                'orders' => $orders->map(fn ($o) => [
                    'id' => (int) $o->id,
                    'invoice' => $o->invoice_no,
                    'status' => $o->status,
                    'total' => (float) $o->grand_total,
                ])->all(),
                'messages' => $sent->map(function ($m) use ($ruleNameMap) {
                    $attMeta = is_array($m->attachment_meta) ? $m->attachment_meta : [];
                    $msgMeta = is_array($m->meta) ? $m->meta : [];
                    $isAudio = in_array(strtolower((string) $m->attachment_type), ['audio', 'voice'], true);
                    $hasLocalAudio = $isAudio && ! empty($m->attachment_path)
                        && app(\App\Services\Messaging\VoiceMediaService::class)->localFileExists((string) $m->attachment_path);

                    $audioUrl = null;
                    if ($hasLocalAudio) {
                        $audioUrl = '/messages/audio/'.$m->id;
                    } elseif ($isAudio && ! empty($attMeta['url'])) {
                        $rawUrl = trim((string) $attMeta['url']);
                        // Never expose upstream URLs containing auth tokens/signatures directly in seller HTML if avoidable
                        if (str_starts_with(strtolower($rawUrl), 'https://') && ! str_contains(strtolower($rawUrl), 'access_token=')) {
                            $audioUrl = $rawUrl;
                        }
                    }

                    $voiceStatus = null;
                    if ($isAudio) {
                        if ($audioUrl !== null) {
                            $voiceStatus = 'audio_available';
                        } else {
                            $rawVs = (string) ($attMeta['voice_status'] ?? $msgMeta['voice_status'] ?? '');
                            $rawReason = (string) ($attMeta['media_unavailable_reason'] ?? '');
                            $voiceStatus = $rawVs !== ''
                                ? $rawVs
                                : ($rawReason !== '' ? 'audio_unavailable' : 'audio_unavailable');
                        }
                    }

                    $transcriptStatus = $isAudio && $m->direction === 'in'
                        ? ($msgMeta['transcript_status'] ?? $attMeta['transcript_status'] ?? (! empty($msgMeta['transcript']) ? 'ok' : null))
                        : null;

                    // Strip internal provider keys from seller-facing attachment_meta
                    $safeAttMeta = $attMeta;
                    unset($safeAttMeta['platform_message_id'], $safeAttMeta['tiktok_message_type'], $safeAttMeta['refetch_checked_at']);
                    if ($isAudio && $hasLocalAudio) {
                        unset($safeAttMeta['url']);
                    }

                    return [
                        'id' => $m->id, 'direction' => $m->direction, 'sender' => $m->sender,
                        'body' => \App\Services\InboxQueryService::cleanUtf8($m->body),
                        'attachment_type' => $m->attachment_type,
                        'attachment_path' => $isAudio ? null : $m->attachment_path,
                        'attachment_meta' => $safeAttMeta ?: null,
                        'audio_url' => $audioUrl,
                        'voice_status' => $voiceStatus,
                        'duration' => isset($attMeta['duration']) && is_numeric($attMeta['duration']) ? (float) $attMeta['duration'] : null,
                        'transcript' => $msgMeta['transcript'] ?? null,
                        'transcript_status' => $transcriptStatus,
                        // A send Meta refused must be visible as failed in
                        // the thread, not presented as delivered (Y2-17).
                        'send_status' => $msgMeta['send_status'] ?? null,
                        // The provider's OWN refusal text (Meta or Zernio),
                        // so a failed send says why, not just that it failed.
                        'send_error' => $msgMeta['send_error'] ?? null,
                        'delivery_status' => ($m->getAttributes()['delivery_status'] ?? null)
                            ?? ($msgMeta['delivery_status'] ?? null),
                        'reaction' => $msgMeta['customer_reaction'] ?? null,
                        'model' => $msgMeta['talker_model'] ?? null,
                        'cost_bdt' => $msgMeta['cost_bdt'] ?? null,
                        'rule' => $m->ai_rule_id ? ($ruleNameMap[$m->ai_rule_id] ?? null) : null,
                        'time' => DhakaTime::fmt($m->created_at, 'h:i A'),
                    ];
                })->values()->all(),
                'drafts' => $drafts->map(function ($m) use ($sel, $product, $biz, $ruleNameMap, $deliveryInfo, $resolvedCustomerName) {
                    $meta = (array) ($m->meta ?? []);
                    $isSummary = ($meta['kind'] ?? null) === 'order_summary';
                    $summaryPid = ! empty($meta['product_id']) ? (int) $meta['product_id'] : 0;
                    $summaryProduct = ($isSummary && $summaryPid > 0)
                        ? ($product && (int) $product->id === $summaryPid ? $product : Product::where('business_id', $biz)->find($summaryPid))
                        : $product;
                    $qty = max(1, (int) ($meta['qty'] ?? 1));
                    $unit = isset($meta['unit_price']) ? (float) $meta['unit_price'] : null;
                    $delivery = isset($meta['delivery']) ? (float) $meta['delivery'] : (float) $deliveryInfo['effective'];
                    $draftName = trim((string) ($meta['customer_name'] ?? '')) ?: $resolvedCustomerName;

                    return [
                        'id' => $m->id, 'body' => $m->body, 'status' => $m->status,
                        'attachment_type' => $m->attachment_type,
                        'attachment_path' => $m->attachment_path,
                        'attachment_meta' => $m->attachment_meta,
                        'rule' => $m->ai_rule_id ? ($ruleNameMap[$m->ai_rule_id] ?? null) : null,
                        'kind' => $meta['kind'] ?? null,
                        'no_rule' => (bool) ($meta['no_rule'] ?? false),
                        'draft_reason' => $meta['draft_reason'] ?? null,
                        'hold_reason' => $meta['hold_reason'] ?? null,
                        'model' => $meta['talker_model'] ?? null,
                        'cost_bdt' => $meta['cost_bdt'] ?? null,
                        'ladder_step' => $meta['ladder_step'] ?? null,
                        // The order card the design draws (customer,
                        // product x qty, subtotal + delivery = total)
                        // from the summary's own quoted snapshot - the
                        // figures the customer saw, never re-priced here.
                        'order_summary' => $isSummary ? [
                            'customer_name' => $draftName,
                            'customer_phone' => trim((string) ($meta['customer_phone'] ?? '')) ?: $sel->customer_phone,
                            'customer_address' => trim((string) ($meta['customer_address'] ?? '')) ?: $sel->customer_address,
                            'product_name' => ($summaryProduct?->name ?? '') . (! empty($meta['variant_name']) ? ' (' . $meta['variant_name'] . ')' : ''),
                            'qty' => $qty,
                            'subtotal' => $unit !== null ? $unit * $qty : (float) ($meta['total'] ?? 0) - $delivery,
                            'delivery_charge' => $delivery,
                            'total' => (float) ($meta['total'] ?? (($unit ?? 0) * $qty + $delivery)),
                        ] : null,
                        // Figures for the design's money-guard line; the
                        // server still re-verifies live data at approval.
                        'money_check' => $unit !== null && isset($meta['total']) ? [
                            'unit_price' => $unit, 'qty' => $qty, 'delivery_charge' => $delivery,
                            'discount' => 0, 'draft_total' => (float) $meta['total'],
                        ] : null,
                        // Every draft card carries its creation time (Round
                        // 2 finding 1): without it a stale card in the stack
                        // reads as the newest one.
                        'time' => DhakaTime::fmt($m->created_at, 'd M, h:i A'),
                    ];
                })->values()->all(),
            ];
        }

        // List aggregates in bulk — one query each for the whole page of
        // conversations, never one probe per conversation (the old map ran
        // three extra queries per row, so cost grew with shop history).
        $listIds = $conversations->pluck('id')->all();
        $lastByConv = $listIds === [] ? collect() : ChatMessage::whereIn('id', function ($q) use ($listIds) {
            $q->selectRaw('MAX(id)')->from('chat_messages')
                ->whereIn('conversation_id', $listIds)->where('status', 'sent')->groupBy('conversation_id');
        })->get()->keyBy('conversation_id');
        $listFlags = $listIds === [] ? collect() : ChatMessage::whereIn('conversation_id', $listIds)
            ->selectRaw("conversation_id, MAX(CASE WHEN status IN ('draft','flagged') THEN 1 ELSE 0 END) as has_draft, MAX(CASE WHEN sender = 'ai' AND status = 'sent' THEN 1 ELSE 0 END) as has_ai")
            ->groupBy('conversation_id')
            ->get()
            ->keyBy('conversation_id');
        $draftConvs = [];
        $aiConvs = [];
        foreach ($listFlags as $cid => $lf) {
            if ((int) $lf->has_draft === 1) {
                $draftConvs[(int) $cid] = true;
            }
            if ((int) $lf->has_ai === 1) {
                $aiConvs[(int) $cid] = true;
            }
        }

        // The list row names its product and the search reads name +
        // SKU; the Order Taken tab reads order_taken. None of the
        // three was ever sent, so the product line, product search
        // and that whole tab were dead. An order counts as taken in
        // this chat when the chat itself placed it (last_order_id) or
        // the customer's phone holds a chat-source order.
        $listProductIds = $conversations->pluck('product_id')->filter()->unique()->all();
        $listProducts = $listProductIds === []
            ? collect()
            : Product::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->whereIn('id', $listProductIds)->get(['id', 'name', 'sku'])->keyBy('id');
        $chatPhones = Order::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
            ->whereIn('source', \App\Services\InboxQueryService::CHAT_ORDER_SOURCES)
            ->whereNotNull('customer_phone')->distinct()->pluck('customer_phone')->flip()->all();
        $shopNameMap = $adminAll
            ? \App\Models\Business::whereIn('id', $conversations->pluck('business_id')->filter()->unique()->all() ?: [0])->pluck('name', 'id')->all()
            : [];

        $list = $conversations->map(function ($c) use ($lastByConv, $draftConvs, $aiConvs, $listProducts, $chatPhones, $activeHandoffsByConv, $shopNameMap) {
            $last = $lastByConv->get($c->id);
            $hasDraft = isset($draftConvs[$c->id]);
            $aiReplied = isset($aiConvs[$c->id]);
            $lp = $c->product_id ? $listProducts->get($c->product_id) : null;
            $phone = $c->customer_phone ? PhoneNormalizer::normalize($c->customer_phone) : '';
            $hoff = $activeHandoffsByConv->get($c->id);

            $selStateRow = (array) ($c->state_data ?? []);
            $rowRealName = trim((string) ($selStateRow['real_customer_name'] ?? (($selStateRow['rural_collected'] ?? [])['name'] ?? '')));
            $displayName = $rowRealName !== '' ? $rowRealName : (string) $c->customer_name;

            return [
                'id' => $c->id,
                'business_id' => (int) $c->business_id,
                'shop_name' => $shopNameMap[$c->business_id] ?? null,
                'customer_name' => \App\Services\InboxQueryService::cleanUtf8($displayName),
                'customer_avatar' => $this->conversationAvatar($c),
                'channel' => \App\Services\InboxQueryService::normalizeChannel($c->channel),
                'phone' => $c->customer_phone, 'customer_phone' => $c->customer_phone,
                'product_name' => $lp?->name, 'product_sku' => $lp?->sku,
                'order_taken' => ! empty(($c->state_data ?? [])['last_order_id']) || ($phone !== '' && isset($chatPhones[$phone])),
                'snippet' => $last
                    ? (\App\Services\InboxQueryService::safeSnippet($last->body, 56) ?: match (strtolower((string) ($last->attachment_type ?? ''))) {
                        'image' => '[Photo]',
                        'document', 'file' => '[Document] '.((string) (($last->attachment_meta ?? [])['name'] ?? '')),
                        'link' => '[Link] '.((string) (($last->attachment_meta ?? [])['url'] ?? '')),
                        'audio', 'voice' => '[Voice message]',
                        'video' => '[Video]',
                        default => '',
                    })
                    : '',
                'time' => $c->last_message_at?->diffForHumans(null, true) ?? '',
                'last_message_ts' => $c->last_message_at?->timestamp ?? 0,
                'last_message_id' => $last ? (int) $last->id : 0,
                'unread' => (int) $c->unread_count, 'has_draft' => $hasDraft, 'ai_replied' => $aiReplied && !$hasDraft,
                'needs_human' => (bool) $c->needs_human || $hoff !== null,
                'handoff' => $hoff,
            ];
        })->all();

        $ruleAgg = AiActivity::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
            ->whereNotNull('ai_rule_id')
            ->selectRaw('ai_rule_id, COUNT(*) as cnt, MAX(created_at) as last_at')
            ->groupBy('ai_rule_id')
            ->get()
            ->keyBy('ai_rule_id');

        if ($activeSearch === '' && ! $hasMoreConversations) {
            $fUnread = 0;
            $fNeedsHuman = 0;
            $fAiHandled = 0;
            $fOrderTaken = 0;
            foreach ($list as $item) {
                if ((int) ($item['unread'] ?? 0) > 0) {
                    $fUnread++;
                }
                $isNh = ! empty($item['needs_human']) || ! empty($item['has_draft']);
                if ($isNh) {
                    $fNeedsHuman++;
                } elseif (! empty($item['ai_replied'])) {
                    $fAiHandled++;
                }
                if (! empty($item['order_taken'])) {
                    $fOrderTaken++;
                }
            }
            $filterCounts = [
                'all' => count($list),
                'unread' => $fUnread,
                'ai_handled' => $fAiHandled,
                'needs_human' => $fNeedsHuman,
                'order_taken' => $fOrderTaken,
            ];
        } else {
            $filterCounts = $iq->filterCounts(
                $scopeBiz,
                $activeChannel,
                $activeHandoffsByConv->keys()->map(fn ($id) => (int) $id)->all(),
                array_map('strval', array_keys($chatPhones))
            );
        }
        $sidebarUnreadCount = $activeChannel === 'all'
            ? (int) $filterCounts['unread']
            : $iq->unreadConversationCount($scopeBiz);

        $msgReportAgg = ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
            ->selectRaw("SUM(CASE WHEN sender = 'ai' AND status = 'sent' THEN 1 ELSE 0 END) as ai_replies, SUM(CASE WHEN status IN ('draft','flagged') THEN 1 ELSE 0 END) as drafts_waiting")
            ->first();
        $orderReportAgg = Order::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
            ->whereIn('source', ['FB', 'WA', 'IG'])
            ->selectRaw("COUNT(*) as orders_cnt, SUM(CASE WHEN status = 'Delivered' THEN grand_total ELSE 0 END) as delivered_rev")
            ->first();

        $report = [
            'conversations' => (int) $channelCounts['all'],
            'ai_replies' => (int) ($msgReportAgg?->ai_replies ?? 0),
            'ai_approved' => AiActivity::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->whereIn('action', ['draft_created', 'edited_sent'])->count(),
            'drafts_waiting' => (int) ($msgReportAgg?->drafts_waiting ?? 0),
            'orders_from_chat' => (int) ($orderReportAgg?->orders_cnt ?? 0),
            // Revenue is Delivered-only, the same definition as the
            // customer pane's LTV above and every other revenue surface.
            'orders_revenue' => (float) ($orderReportAgg?->delivered_rev ?? 0),
            'rule_stats' => $allRules->map(function ($r) use ($ruleAgg) {
                $row = $ruleAgg->get($r->id);
                $last = $row && $row->last_at ? \Carbon\Carbon::parse($row->last_at)->diffForHumans(null, true) : __('Never');

                return ['name' => $r->name, 'count' => (int) ($row->cnt ?? 0), 'last' => $last];
            })->all(),
        ];

        $modeLabel = $resolvedModes['panic'] ? 'paused' : $resolvedModes['shop_channel_mode'];
        $messengerReconnect = null;
        if ($biz > 0 && \App\Services\Ai\SchemaGuard::hasTable('channel_connections')) {
            $zConn = \App\Models\ChannelConnection::where('business_id', $biz)
                ->where('channel', \App\Services\ZernioService::CHANNEL)
                ->orderByRaw("CASE WHEN status = 'connected' THEN 0 ELSE 1 END")
                ->latest('id')
                ->first(['status', 'display_name', 'last_error', 'meta']);
            if ($zConn && $zConn->status === 'disconnected' && ! empty(($zConn->meta ?? [])['disconnected_by_provider'])) {
                $messengerReconnect = [
                    'page_name' => $zConn->display_name ?: 'Facebook Page',
                    'last_error' => $zConn->last_error ?: null,
                ];
            }
        }

        return Inertia::render('Messages/Inbox', [
            'conversations' => $list,
            'listTruncated' => $hasMoreConversations,
            'hasMoreConversations' => $hasMoreConversations,
            'totalFiltered' => $totalMatching,
            'channelCounts' => $channelCounts,
            'filterCounts' => $filterCounts,
            'activeChannel' => $activeChannel,
            'activeSearch' => $activeSearch,
            'activeLimit' => $activeLimit,
            'sidebarUnreadCount' => $sidebarUnreadCount,
            'selected' => $selected,
            'handoffs' => $handoffQueue,
            'initialView' => in_array($request->query('view', $initialView), ['main', 'report', 'handoffs'], true)
                ? (string) $request->query('view', $initialView)
                : $initialView,
            'initialFilter' => in_array((string) $request->query('filter', 'all'), ['all', 'unread', 'ai_handled', 'needs_human', 'order_taken'], true)
                ? (string) $request->query('filter', 'all')
                : 'all',
            'report' => $report,
            'aiMode' => $modeLabel,
            'aiModes' => $resolvedModes['channel_modes'],
            'aiPanic' => (bool) $resolvedModes['panic'],
            'messengerReconnect' => $messengerReconnect,
        ]);
    }

    public function handoffs(Request $request): Response
    {
        return $this->inbox($request, 'handoffs');
    }

    /** @return array<string, mixed> */
    private function formatHandoffRow(
        \App\Models\Handoff $h,
        ?Conversation $conv = null,
        ?string $claimedByName = null,
        ?string $lastCustomerMsg = null,
    ): array {
        $slaDue = $h->sla_due_at;
        $minsLeft = $slaDue ? (int) now()->diffInMinutes($slaDue, false) : null;

        return [
            'id' => (int) $h->id,
            'conversation_id' => (int) $h->conversation_id,
            'customer_name' => \App\Services\InboxQueryService::cleanUtf8($conv?->customer_name ?: 'Customer'),
            'channel' => \App\Services\InboxQueryService::normalizeChannel($conv?->channel ?: 'facebook'),
            'reason_code' => (string) $h->reason_code,
            'reason_label' => \App\Services\InboxQueryService::humanHandoffReason($h->reason_code, app()->getLocale() === 'bn' ? 'bn' : 'en'),
            'priority' => (string) ($h->priority ?: 'normal'),
            'status' => (string) ($h->status ?: 'open'),
            'summary_note' => \App\Services\InboxQueryService::cleanUtf8((string) ($h->summary_note ?? '')),
            'sla_due_at' => $slaDue?->toIso8601String(),
            'sla_due_label' => $slaDue ? DhakaTime::fmt($slaDue, 'd M, h:i A') : null,
            'sla_minutes_left' => $minsLeft,
            'sla_overdue' => $minsLeft !== null && $minsLeft < 0,
            'claimed_by' => $h->claimed_by ? (int) $h->claimed_by : null,
            'claimed_by_name' => $claimedByName,
            'last_customer_message' => \App\Services\InboxQueryService::safeSnippet($lastCustomerMsg, 90),
            'created_at' => $h->created_at ? DhakaTime::fmt($h->created_at, 'd M, h:i A') : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildAiRunTrace(int $biz, Conversation $sel, bool $fullAccess, ?Product $loadedProduct = null): ?array
    {
        try {
            $run = \App\Models\AiRun::forBusiness($biz)
                ->where('conversation_id', $sel->id)
                ->latest('id')
                ->first();
        } catch (\Throwable) {
            return null;
        }
        if (! $run) {
            return null;
        }

        $u = is_array($run->understanding_json) ? $run->understanding_json : [];
        $v = is_array($run->validator_result_json) ? $run->validator_result_json : [];
        $tools = is_array($run->tool_calls_json) ? $run->tool_calls_json : [];
        $toolNames = array_values(array_unique(array_filter(array_map(
            fn ($t) => is_array($t) ? (string) ($t['tool'] ?? $t['name'] ?? '') : '',
            $tools
        ))));

        $resolvedProdId = $u['resolved_product_id'] ?? ($v['product_resolution']['resolved_product_id'] ?? null);
        $prodName = $resolvedProdId
            ? ($loadedProduct && (int) $loadedProduct->id === (int) $resolvedProdId
                ? $loadedProduct->name
                : Product::where('business_id', $biz)->whereKey((int) $resolvedProdId)->value('name'))
            : null;
        $fallbackReason = $v['fallback_reason'] ?? null;
        $handoffReason = $v['policy']['reason'] ?? ($v['skip_reason'] ?? $fallbackReason);

        $lastAiRuleId = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $sel->id)
            ->whereNotNull('ai_rule_id')
            ->latest('id')
            ->value('ai_rule_id');
        $ruleUsed = $lastAiRuleId
            ? \App\Models\AiRule::where('business_id', $biz)->whereKey($lastAiRuleId)->value('name')
            : null;
        $runMode = (string) ($v['policy']['ai_mode'] ?? $run->pipeline_mode ?? '');

        $simple = [
            'id' => (int) $run->id,
            'is_full' => $fullAccess,
            'mode' => $runMode,
            'rule_used' => $ruleUsed ? (string) $ruleUsed : null,
            'intents' => array_values((array) ($u['intents'] ?? [])),
            'language' => (string) ($u['language'] ?? ''),
            'product_used' => $prodName ?: ($resolvedProdId ? '#'.$resolvedProdId : null),
            'tools_used' => $toolNames,
            'handoff_reason' => $handoffReason,
            'fallback_reason' => $fallbackReason,
            'final_action' => (string) $run->final_action,
            'created_at' => $run->created_at ? DhakaTime::fmt($run->created_at, 'd M, h:i A') : null,
        ];

        if (! $fullAccess) {
            return $simple;
        }

        $snapshot = is_array($run->context_snapshot_enc) ? $run->context_snapshot_enc : [];
        $contextSections = isset($snapshot['sections']) && is_array($snapshot['sections'])
            ? array_keys($snapshot['sections'])
            : array_keys($snapshot);

        return array_merge($simple, [
            'pipeline_mode' => (string) $run->pipeline_mode,
            'model_understanding' => $run->model_understanding,
            'model_generation' => $run->model_generation,
            'understanding_json' => $u,
            'context_sections' => $contextSections,
            'trimmed_sections' => array_values((array) ($v['trimmed_sections'] ?? [])),
            'truncated_message_ids' => array_values((array) ($v['truncated_message_ids'] ?? [])),
            'tool_calls' => $tools,
            'validator_result' => $v['validator'] ?? $v,
            'fallback_level' => (int) ($run->fallback_level ?? 0),
            'input_tokens' => (int) ($run->input_tokens ?? 0),
            'output_tokens' => (int) ($run->output_tokens ?? 0),
            'cost_usd' => (float) ($run->cost_usd ?? 0),
            'cost_bdt' => (float) ($run->cost_bdt ?? 0),
            'latency_ms' => (int) ($run->latency_ms ?? 0),
            'draft_text' => $run->draft_text,
        ]);
    }

    public function reply(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorizeConv($request, $conversation);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4000'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,gif,pdf,doc,docx,xls,xlsx,txt'],
            'link_url' => ['nullable', 'url:http,https', 'max:1000'],
            'link_title' => ['nullable', 'string', 'max:160'],
        ]);

        $body = trim((string) ($data['body'] ?? ''));
        $linkUrl = trim((string) ($data['link_url'] ?? ''));
        $linkTitle = trim((string) ($data['link_title'] ?? ''));
        $file = $request->file('attachment');

        if ($body === '' && ! $file && $linkUrl === '') {
            return back()->withErrors(['body' => __('Please type a message, attach a photo/document, or add a link.')]);
        }

        $attachmentType = null;
        $attachmentPath = null;
        $attachmentMeta = null;

        if ($file) {
            $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin'));
            $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
            $dir = 'chat-attachments/'.$conversation->business_id.'/'.now()->format('Y-m');
            $filename = \Illuminate\Support\Str::uuid()->toString().'.'.$ext;
            $storedPath = $file->storeAs($dir, $filename, 'public');
            $publicUrl = url('/storage/'.ltrim((string) $storedPath, '/'));

            $attachmentType = $isImage ? 'image' : 'document';
            $attachmentPath = $storedPath;
            $attachmentMeta = array_filter([
                'url' => $publicUrl,
                'name' => mb_substr((string) $file->getClientOriginalName(), 0, 180),
                'mime' => (string) ($file->getMimeType() ?: $file->getClientMimeType() ?: ''),
                'size' => (int) ($file->getSize() ?: 0),
                'ext' => $ext,
                'link_url' => $linkUrl !== '' ? $linkUrl : null,
                'link_title' => $linkTitle !== '' ? $linkTitle : null,
            ], fn ($v) => $v !== null && $v !== '');
        } elseif ($linkUrl !== '') {
            $attachmentType = 'link';
            $attachmentMeta = array_filter([
                'url' => $linkUrl,
                'title' => $linkTitle !== '' ? $linkTitle : $linkUrl,
            ]);
        }

        // Always include the link URL in the outgoing message body so customers on EVERY channel
        // (TikTok, Messenger, Instagram, WhatsApp) receive a clickable link.
        if ($linkUrl !== '' && ! str_contains($body, $linkUrl)) {
            $linkLine = $linkTitle !== '' && $linkTitle !== $linkUrl
                ? "{$linkTitle}\n{$linkUrl}"
                : $linkUrl;
            $body = $body !== '' ? "{$body}\n{$linkLine}" : $linkLine;
        }

        $msg = ChatMessage::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => $body,
            'status' => 'sent',
            'user_id' => $request->user()?->id,
            'attachment_type' => $attachmentType,
            'attachment_path' => $attachmentPath,
            'attachment_meta' => $attachmentMeta,
        ]);
        [$sentOk, $sendErr] = $this->dispatchOutboundMessage($conversation, $msg, true);
        $conversation->last_message_at = now();
        $conversation->last_outbound_at = now();
        $conversation->unread_count = 0;
        if ($sentOk) {
            $conversation->needs_human = false;
            app(\App\Services\Ai\Pipeline\HandoffService::class)
                ->autoResolveStaleVoiceHandoffs($conversation, 'Auto-resolved: staff replied');
        }
        $conversation->save();

        return $sentOk ? back()->with('success', __('Message sent')) : back()->with('error', __('Saved, but channel did not accept it: :error', ['error' => $sendErr]));
    }

    /** Phase 10: Authenticated, strictly tenant-scoped audio playback endpoint (never leaks cross-seller files). */
    public function streamAudio(Request $request, ChatMessage $message): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        if (! $this->isAdminAll($request) && (int) $message->business_id !== $this->biz($request)) {
            abort(403);
        }
        if (! in_array(strtolower((string) $message->attachment_type), ['audio', 'voice'], true)) {
            abort(404);
        }
        $rel = ltrim((string) ($message->attachment_path ?? ''), '/');
        if ($rel === '' || str_contains($rel, '..') || (! str_starts_with($rel, 'chat-media/') && ! str_starts_with($rel, 'ai-media/'))) {
            abort(404);
        }
        $abs = storage_path('app/public/'.$rel);
        if (! is_file($abs)) {
            abort(404);
        }
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        $mime = app(\App\Services\Messaging\VoiceMediaService::class)->normalizeAudioMime(
            (string) (($message->attachment_meta ?? [])['mime'] ?? ''),
            $ext
        );

        return response()->file($abs, [
            'Content-Type' => $mime,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Phase 2: Lightweight JSON delta poll for realtime messages, unread badges, counts & sound notifications. */
    public function poll(Request $request): \Illuminate\Http\JsonResponse
    {
        $adminAll = $this->isAdminAll($request);
        $biz = $this->biz($request);
        $scopeBiz = $adminAll ? null : $biz;
        $iq = $this->inboxQuery();
        $activeChannel = strtolower(trim((string) $request->query('channel', 'all')));
        if ($activeChannel !== 'all') {
            $activeChannel = \App\Services\InboxQueryService::normalizeChannel($activeChannel);
        }
        $sinceMsgId = max(0, (int) $request->query('since_msg_id', 0));
        $selectedId = max(0, (int) $request->query('c', 0));

        // Detect newly arrived customer messages for live notification sound & toast
        $latestInboundId = (int) (ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
            ->where('direction', 'in')
            ->max('id') ?? 0);

        $newInbound = [];
        if ($sinceMsgId > 0 && $latestInboundId > $sinceMsgId) {
            $rows = ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                ->where('direction', 'in')
                ->where('id', '>', $sinceMsgId)
                ->with('conversation:id,customer_name,channel')
                ->orderBy('id')
                ->limit(10)
                ->get(['id', 'conversation_id', 'body', 'created_at']);
            $newInbound = $rows->map(fn ($m) => [
                'id' => (int) $m->id,
                'conversation_id' => (int) $m->conversation_id,
                'customer_name' => \App\Services\InboxQueryService::cleanUtf8((string) ($m->conversation?->customer_name ?? 'Customer')),
                'channel' => \App\Services\InboxQueryService::normalizeChannel($m->conversation?->channel),
                'body' => \App\Services\InboxQueryService::safeSnippet((string) $m->body, 80),
            ])->values()->all();
        }

        // Latest message id on the currently selected conversation so the client knows when to refresh messages
        $selectedLatestMsgId = $selectedId > 0
            ? (int) (ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                ->where('conversation_id', $selectedId)->max('id') ?? 0)
            : 0;

        return response()->json([
            'ok' => true,
            'latest_inbound_id' => $latestInboundId,
            'selected_latest_msg_id' => $selectedLatestMsgId,
            'new_inbound' => $newInbound,
            'sidebar_unread_count' => $iq->unreadConversationCount($scopeBiz),
            'channel_counts' => $iq->channelCounts($scopeBiz),
            'filter_counts' => $iq->filterCounts($scopeBiz, $activeChannel),
        ]);
    }

    /** Phase 1: Explicitly mark a conversation read and return fresh unread badge count. */
    public function markRead(Request $request, Conversation $conversation): \Illuminate\Http\JsonResponse
    {
        $this->authorizeConv($request, $conversation);
        $scopeBiz = $this->isAdminAll($request) ? null : $this->biz($request);
        if ((int) $conversation->unread_count > 0) {
            $conversation->unread_count = 0;
            $conversation->save();
        }

        return response()->json([
            'ok' => true,
            'sidebar_unread_count' => $this->inboxQuery()->unreadConversationCount($scopeBiz),
        ]);
    }

    /** Phase 4: Fast tenant-scoped product search for the inbox "Select product" picker. */
    public function searchProducts(Request $request): \Illuminate\Http\JsonResponse
    {
        $adminAll = $this->isAdminAll($request);
        $biz = $this->biz($request);
        if ($adminAll) {
            $convId = (int) $request->query('conversation_id', 0);
            if ($convId > 0) {
                $convBiz = (int) (Conversation::whereKey($convId)->value('business_id') ?? 0);
                if ($convBiz > 0) {
                    $biz = $convBiz;
                }
            }
        }
        $q = trim((string) $request->query('q', ''));
        $rows = Product::when(! $adminAll || $biz > 0, fn ($query) => $query->where('business_id', $biz))
            ->when(\App\Services\Ai\SchemaGuard::hasColumn('products', 'is_active'), fn ($query) => $query->where('is_active', true))
            ->when($q !== '', function ($query) use ($q) {
                $like = '%'.$q.'%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('name', 'like', $like)->orWhere('sku', 'like', $like);
                });
            })
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(fn (Product $p) => [
                'id' => (int) $p->id,
                'name' => (string) $p->name,
                'sku' => (string) ($p->sku ?? ''),
                'image' => $p->imageUrl(),
                'price' => (float) $p->effectivePrice(),
                'available' => $this->liveAvailable($p),
            ])
            ->values()
            ->all();

        return response()->json(['ok' => true, 'products' => $rows]);
    }

    /** Phase 4: Staff manually selects or changes the conversation's focused product. */
    public function setProduct(Request $request, Conversation $conversation): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $biz = $this->authorizeConv($request, $conversation);
        $data = $request->validate(['product_id' => ['nullable', 'integer']]);
        $pid = ! empty($data['product_id']) ? (int) $data['product_id'] : null;
        if ($pid !== null) {
            $exists = Product::where('business_id', $biz)->whereKey($pid)->exists();
            abort_unless($exists, 404);
        }
        $conversation->product_id = $pid;
        $conversation->save();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true, 'product_id' => $pid]);
        }

        return back()->with('success', $pid ? __('Product linked to conversation') : __('Product unlinked'));
    }

    /** Phase 4: Actually send the detected/selected product info (and image where supported) through the active channel. */
    public function sendProduct(Request $request, Conversation $conversation): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $biz = $this->authorizeConv($request, $conversation);
        $data = $request->validate(['product_id' => ['nullable', 'integer']]);
        $pid = ! empty($data['product_id']) ? (int) $data['product_id'] : (int) ($conversation->product_id ?? 0);
        $product = $pid > 0 ? Product::where('business_id', $biz)->find($pid) : null;
        if (! $product) {
            return back()->with('error', __('Select a product first before sending.'));
        }

        $liveStock = $this->liveAvailable($product);
        $delivery = $this->inboxQuery()->deliveryCharges($biz, $conversation->customer_address);
        $priceFmt = number_format((float) $product->effectivePrice(), 0, '.', ',');
        $bn = app()->getLocale() === 'bn';
        $body = $bn
            ? "{$product->name}".($product->sku ? " ({$product->sku})" : '')."\nদাম: ৳{$priceFmt} | ".($liveStock > 0 ? "স্টক: {$liveStock}টি আছে" : 'স্টক শেষ')."\nডেলিভারি: ঢাকার ভেতরে ৳".(int) $delivery['inside'].', বাইরে ৳'.(int) $delivery['outside']
            : "{$product->name}".($product->sku ? " ({$product->sku})" : '')."\nPrice: ৳{$priceFmt} | ".($liveStock > 0 ? "In stock ({$liveStock})" : 'Out of stock')."\nDelivery: Inside Dhaka ৳".(int) $delivery['inside'].', Outside Dhaka ৳'.(int) $delivery['outside'];

        $imgUrl = $product->imageUrl();
        $msg = ChatMessage::create([
            'business_id' => $biz,
            'conversation_id' => $conversation->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => $body,
            'status' => 'sent',
            'user_id' => $request->user()?->id,
            'meta' => array_filter([
                'kind' => 'product_card',
                'product_id' => $product->id,
                'product_image_url' => $imgUrl,
            ]),
        ]);

        [$sentOk, $sendErr] = $this->dispatchOutboundMessage($conversation, $msg, true);
        $conversation->last_message_at = now();
        $conversation->last_outbound_at = now();
        $conversation->unread_count = 0;
        $conversation->save();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => $sentOk, 'error' => $sendErr, 'message_id' => $msg->id], $sentOk ? 200 : 422);
        }

        return $sentOk
            ? back()->with('success', __('Product sent to customer'))
            : back()->with('error', __('Product saved, but channel did not accept it: :error', ['error' => $sendErr]));
    }

    /** Phase 5: Queue AI summary regeneration (explicitly requested by staff). */
    public function regenerateSummary(Request $request, Conversation $conversation): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $this->authorizeConv($request, $conversation);
        \App\Jobs\Ai\UpdateConversationSummaryJob::dispatch($conversation->id, true);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true, 'queued' => true]);
        }

        return back()->with('success', __('Conversation summary regeneration queued'));
    }

    /** The conversation's customer is on the shop's blocklist (Customers page flag). */
    private function chatCustomerBlocklisted(ChatMessage $message): bool
    {
        $phone = PhoneNormalizer::normalize($message->conversation?->customer_phone ?? '');
        if ($phone === '') {
            return false;
        }

        return (bool) \App\Models\Customer::where('business_id', (int) $message->business_id)
            ->where('phone', $phone)->value('is_blacklisted');
    }

    public function approveDraft(Request $request, ChatMessage $message, OrderService $orders): RedirectResponse
    {
        abort_unless((int) $message->business_id === $this->biz($request), 403);
        if (! in_array($message->status, ['draft', 'flagged'], true)) {
            // State discipline (Hunt Y2-1/Y2-2/Y2-4): a draft that was
            // already approved or rejected is finished. A second
            // approve (double-click, second staff member, stale tab)
            // is an honest refusal - never a second send, a second
            // order or a second point.
            return back()->with('error', __('This draft was already handled - it cannot be approved or rejected again.'));
        }
        $request->validate(['body' => ['nullable', 'string', 'max:4000']]);
        $edited = $request->input('body');
        $kind = $message->meta['kind'] ?? null;
        if ($kind === 'order_summary') {
            // Stock 0 = no order, ever (owner rule), and no order
            // without the customer's real phone. The full-auto path
            // already re-checks the shelf at confirmation; the seller
            // approval path did not, so a summary drafted while stock
            // lasted still created (and charged a point for) an order
            // after the shelf emptied. Refused BEFORE anything is sent,
            // the draft stays waiting.
            $conv = $message->conversation;
            $summaryProduct = Product::where('business_id', $message->business_id)->find($message->meta['product_id'] ?? 0);
            if (! $conv || ! $summaryProduct) {
                return back()->with('error', __('This order summary no longer points at a product in your shop - it cannot create an order.'));
            }
            if (PhoneNormalizer::normalize($conv->customer_phone ?? '') === '') {
                return back()->with('error', __('No phone number was collected in this chat yet - an order cannot be created without it.'));
            }
            $stockOff = (bool) $this->settings->bizGet((int) $message->business_id, "inventory.{$message->business_id}.stock_management_disabled", 'inventory.stock_management_disabled', false);
            if (! $stockOff) {
                $variant = ! empty($message->meta['variant_name'])
                    ? $summaryProduct->variants()->where('name', (string) $message->meta['variant_name'])->first() : null;
                $available = $variant ? $variant->available() : $this->liveAvailable($summaryProduct);
                if ($available < max(1, (int) ($message->meta['qty'] ?? 1))) {
                    return back()->with('error', __('Stock is 0 or below the ordered quantity - the order is blocked until restocked.'));
                }
            }
        }
        if ($kind === 'order_summary' && $this->chatCustomerBlocklisted($message)) {
            // The blocklist binds at the till too (Hunt Y2-16): no
            // order, no point for a customer the shop has blocked.
            return back()->with('error', __('This customer is on your blocklist - a chat order cannot be created for them.'));
        }
        if ($kind === 'order_summary' && ! app(\App\Services\TokenService::class)->canAfford((int) $message->business_id)) {
            // Zero-points hold: keep the draft intact so once the seller
            // tops up points, approving this exact draft creates the order.
            $meta = (array) ($message->meta ?? []);
            $meta['hold_reason'] = 'zero_points';
            $meta['held_at'] = now()->toIso8601String();
            $message->meta = $meta;
            $message->save();

            return back()->with('error', 'পয়েন্ট ব্যালেন্স ০ — অর্ডারটি হোল্ডে রাখা হয়েছে। পয়েন্ট টপ-আপ করে আবার Approve করলে অর্ডার তৈরি হয়ে যাবে।');
        }
        $handled = $this->brain->approveDraft($message, $edited, $request->user()?->id);
        if ($handled === null) {
            // Lost the race (Hunt Z1-8): another approver's locked
            // guard committed first, so this copy was stale - the
            // draft is already handled and NOTHING here may dispatch
            // or create an order for it a second time.
            return back()->with('error', __('This draft was already handled - it cannot be approved or rejected again.'));
        }
        $message->refresh();
        if ($message->status !== 'sent') {
            // Held at approval (Round 6, P5): the figures no longer match
            // live data, so nothing is dispatched and no chat order is
            // created - the approver sees why and edits first.
            return back()->with('error', $message->meta['hold_reason'] ?? __('This reply was held because its figures no longer match the live price or stock. Edit the reply, then approve again.'));
        }
        // Dispatch through the unified 4-channel outbound router (handles TikTok v1,
        // WhatsApp Cloud API, Zernio Messenger/IG, and direct Meta Graph API).
        $conv = $message->conversation ?? Conversation::find($message->conversation_id);
        [$sentOk, $sendErr] = $conv
            ? $this->dispatchOutboundMessage($conv, $message, true)
            : app(\App\Services\MetaGraphService::class)->dispatch($message);

        if ($conv) {
            $conv->last_message_at = now();
            if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'last_outbound_at')) {
                $conv->last_outbound_at = now();
            }
            $conv->unread_count = 0;
            if ($sentOk) {
                $conv->needs_human = false;
            }
            $conv->save();
        }

        if ($kind === 'order_summary') {
            $c = $message->conversation;
            $product = \App\Models\Product::where('business_id', $message->business_id)->find($message->meta['product_id'] ?? 0);
            if ($c && $product) {
                try {
                    // THE one chat order-creation path (brain fix
                    // batch 3): the Full-auto chat confirmation route
                    // builds the identical order through the same
                    // method — the payload, the points deduction and
                    // the details-consumed close-out live there now.
                    $order = $this->brain->createOrderFromSummary($c, $message, $request->user());
                } catch (\App\Exceptions\InsufficientTokensException $e) {
                    $meta = (array) ($message->meta ?? []);
                    $meta['hold_reason'] = 'zero_points';
                    $meta['hold_detail'] = $e->getMessage();
                    $message->status = 'draft';
                    $message->meta = $meta;
                    $message->save();

                    return back()->with('error', $e->getMessage());
                }

                if ($order) {
                    if (! $sentOk) {
                        return back()->with('error', __('Order created, but the confirmation message could not be sent - Meta did not accept it: :error', ['error' => $sendErr]));
                    }

                    return back()->with('success', __('Order created from chat'));
                }

                // Never a clean "Reply sent" for an order that was not created.
                return back()->with('error', __('The summary was sent, but the order could not be created - check the product, stock and phone number, then create it from the chat.'));
            }
        }

        return $sentOk
            ? back()->with('success', __('Reply sent'))
            : back()->with('error', __('Saved, but Meta did not accept it: :error', ['error' => $sendErr]));
    }

    public function rejectDraft(Request $request, ChatMessage $message): RedirectResponse
    {
        abort_unless((int) $message->business_id === $this->biz($request), 403);
        if (! in_array($message->status, ['draft', 'flagged'], true)) {
            // Only a pending draft can be rejected (Hunt Y2-3): a sent
            // message stays on the record as sent.
            return back()->with('error', __('This draft was already handled - it cannot be approved or rejected again.'));
        }
        if (! $this->brain->rejectDraft($message)) {
            // Already handled under the lock (Hunt Z1-8) - the stale
            // copy above passed the fast-path check, the row did not.
            return back()->with('error', __('This draft was already handled - it cannot be approved or rejected again.'));
        }

        return back()->with('success', __('Draft rejected'));
    }

    public function toggleAi(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorizeConv($request, $conversation);
        $resumeCooldownOnly = $request->boolean('resume_cooldown') && ! $conversation->ai_paused;
        if (! $resumeCooldownOnly) {
            $conversation->ai_paused = ! $conversation->ai_paused;
        }
        $state = (array) ($conversation->state_data ?? []);
        if ($conversation->ai_paused) {
            // Phase 4 (3.7): Take over chat stops AI AND assigns to current staff member
            $conversation->assigned_to = $request->user()?->id;
        } else {
            // Stamp ai_resumed_at so PolicyEngine immediately lifts recent_human_reply cooldown!
            $state['ai_resumed_at'] = now()->toIso8601String();
            $conversation->state_data = $state;
            $conversation->needs_human = false;
            if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'ai_opted_out_at')) {
                $conversation->ai_opted_out_at = null;
            }
        }
        $conversation->save();

        return back()->with('success', $conversation->ai_paused ? __('AI paused and chat assigned to you') : __('Chat returned to AI'));
    }

    /** Seller or admin edits conversation summary -> increments version and writes audit log. */
    public function updateSummary(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->authorizeConv($request, $conversation);
        $data = $request->validate([
            'summary_text' => ['required', 'string', 'max:4000'],
        ]);

        if (! \App\Services\Ai\SchemaGuard::hasTable('conversation_summaries')) {
            return back()->with('error', __('Conversation summaries are not available until migrations are applied.'));
        }

        $existing = \App\Models\ConversationSummary::forBusiness($biz)
            ->where('conversation_id', $conversation->id)
            ->first();

        $oldData = $existing ? (array) ($existing->summary_json_enc ?? []) : [];
        $oldText = (string) ($oldData['manual_summary'] ?? $oldData['summary'] ?? '');
        $newText = trim($data['summary_text']);
        $nextVersion = $existing ? ((int) $existing->version + 1) : 1;

        $merged = array_merge($oldData, [
            'manual_summary' => $newText,
            'summary' => $newText,
            'edited_by' => $request->user()?->name ?: 'staff',
            'edited_at' => now()->toIso8601String(),
        ]);

        if ($existing) {
            $existing->version = $nextVersion;
            $existing->summary_json_enc = $merged;
            $existing->save();
            $summaryId = (int) $existing->id;
        } else {
            $created = \App\Models\ConversationSummary::create([
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'version' => 1,
                'summary_json_enc' => $merged,
                'turn_count' => 0,
            ]);
            $summaryId = (int) $created->id;
        }

        app(\App\Services\Ai\AiAuditService::class)->record(
            action: 'summary_edited',
            actor: $request->user(),
            businessId: $biz,
            targetType: 'conversation_summary',
            targetId: $summaryId,
            from: $oldText,
            to: $newText,
            meta: ['conversation_id' => $conversation->id, 'version' => $nextVersion],
        );

        return back()->with('success', __('Conversation summary updated (v:v)', ['v' => $nextVersion]));
    }

    /** Per-conversation AI mode override (null = shop default, or off|draft|auto|full_auto). */
    public function updateAiMode(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorizeConv($request, $conversation);
        $data = $request->validate([
            'ai_mode_override' => ['nullable', 'string', 'in:off,draft,auto,full_auto'],
        ]);
        if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'ai_mode_override')) {
            $conversation->ai_mode_override = $data['ai_mode_override'] ?: null;
            $conversation->save();
        }

        return back()->with('success', __('Conversation AI mode updated'));
    }

    /** Seller-initiated contact data deletion (permitted roles only; retains orders per law/accounting). */
    public function deleteContactData(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->authorizeConv($request, $conversation);
        $user = $request->user();
        abort_unless((bool) ($user?->is_owner || $user?->is_platform_admin || $user?->role === 'admin'), 403);
        $request->validate([
            'confirmed' => ['required', 'accepted'],
        ]);
        $res = app(\App\Services\Ai\ContactDataDeletionService::class)->deleteForContact(
            externalUserId: $conversation->external_id,
            businessId: $biz,
            conversationId: $conversation->id,
            provider: 'seller',
            actor: $request->user(),
        );

        return back()->with('success', __('Contact data deleted (code: :code). Order records retained as required by law.', ['code' => $res['confirmation_code']]));
    }

    /** Claim a handoff from the queue and pause AI for the conversation. */
    public function claimHandoff(Request $request, \App\Models\Handoff $handoff): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $handoff->business_id === $biz, 403);
        if ($handoff->status === 'resolved') {
            return back()->with('error', __('This handoff is already resolved.'));
        }
        $handoff->status = 'claimed';
        $handoff->claimed_by = $request->user()?->id;
        $handoff->claimed_at = now();
        $handoff->save();

        if ($handoff->conversation) {
            $handoff->conversation->ai_paused = true;
            $handoff->conversation->assigned_to = $request->user()?->id;
            $handoff->conversation->save();
        }

        return back()->with('success', __('Handoff claimed'));
    }

    /** Resolve a handoff with note, and optionally save Q&A as knowledge ("Teach the AI"). */
    public function resolveHandoff(Request $request, \App\Models\Handoff $handoff): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $handoff->business_id === $biz, 403);
        $data = $request->validate([
            'resolution_note' => ['required', 'string', 'max:2000'],
            'teach_ai' => ['sometimes', 'boolean'],
            'teach_question' => ['nullable', 'string', 'max:300'],
            'teach_answer' => ['nullable', 'string', 'max:2000'],
        ]);

        $handoff->status = 'resolved';
        $handoff->resolved_by = $request->user()?->id;
        $handoff->resolved_at = now();
        $handoff->resolution_note = trim($data['resolution_note']);
        $handoff->save();

        $conv = $handoff->conversation;
        if ($conv) {
            $conv->needs_human = false;
            // Resume AI cleanly when handoff is resolved (unless customer explicitly opted out)
            if (empty($conv->ai_opted_out_at)) {
                $conv->ai_paused = false;
            }
            $conv->save();
        }

        $taughtEntryId = null;
        if (! empty($data['teach_ai'])) {
            $lastCustomerText = $conv
                ? (string) (ChatMessage::where('conversation_id', $conv->id)->where('direction', 'in')->latest('id')->value('body') ?? '')
                : '';
            $q = trim((string) ($data['teach_question'] ?? '')) ?: mb_substr($lastCustomerText !== '' ? $lastCustomerText : $handoff->reason_code, 0, 160, 'UTF-8');
            $a = trim((string) ($data['teach_answer'] ?? '')) ?: trim($data['resolution_note']);

            if ($q !== '' && $a !== '') {
                $entry = \App\Models\KnowledgeEntry::create([
                    'business_id' => $biz,
                    'title' => mb_substr($q, 0, 160, 'UTF-8'),
                    'body' => mb_substr($a, 0, 4000, 'UTF-8'),
                ]);
                $taughtEntryId = (int) $entry->id;
                try {
                    // Index lexically immediately so the very next turn finds it, then queue embedding refresh.
                    app(\App\Services\Ai\Pipeline\KnowledgeIndexer::class)->indexKnowledgeEntry($entry, false);
                    \App\Jobs\Ai\ReindexSellerKnowledgeJob::dispatch($biz, 'knowledge_entry', $entry->id, true);
                } catch (\Throwable) {
                }
            }
        }

        app(\App\Services\Ai\AiAuditService::class)->record(
            action: 'handoff_resolved',
            actor: $request->user(),
            businessId: $biz,
            targetType: 'handoff',
            targetId: (int) $handoff->id,
            from: 'open',
            to: 'resolved',
            meta: ['teach_ai' => ! empty($data['teach_ai']), 'knowledge_entry_id' => $taughtEntryId],
        );

        return back()->with('success', $taughtEntryId
            ? __('Handoff resolved and saved to AI Knowledge')
            : __('Handoff resolved'));
    }

    /** Save an internal staff note on a conversation (persisted in DB, never sent to customer). */
    public function saveNote(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorizeConv($request, $conversation);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $conversation->staff_note = trim((string) ($data['note'] ?? '')) ?: null;
        $conversation->save();

        return back()->with('success', __('Note saved'));
    }

    /** Assign a conversation to a staff member in the same shop and immediately pause AI. */
    public function assignStaff(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->authorizeConv($request, $conversation);
        $data = $request->validate(['user_id' => ['nullable', 'integer']]);
        $userId = ! empty($data['user_id']) ? (int) $data['user_id'] : null;
        if ($userId !== null) {
            $exists = \App\Models\User::where('business_id', $biz)->where('id', $userId)->exists();
            abort_unless($exists, 403);
            $conversation->assigned_to = $userId;
            $conversation->ai_paused = true; // Rule 10: Staff takes over → AI pauses immediately
            AiActivity::create([
                'business_id' => $biz,
                'action' => 'human_takeover',
                'detail' => $conversation->customer_name . ' — staff assigned; AI paused',
                'conversation_id' => $conversation->id,
                'source' => 'assign',
            ]);
        } else {
            $conversation->assigned_to = null;
            if (empty($conversation->ai_opted_out_at)) {
                $conversation->ai_paused = false;
            }
        }
        $conversation->save();

        return back()->with('success', $userId ? __('Assigned to staff and AI paused') : __('Assignment cleared'));
    }

    /** Toggle blocklist flag for this conversation's customer (blocks future AI replies & chat orders). */
    public function toggleBlock(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->authorizeConv($request, $conversation);
        $phone = PhoneNormalizer::normalize($conversation->customer_phone ?? '');
        if ($phone === '') {
            return back()->with('error', __('Customer phone number is required to block this customer.'));
        }
        $customer = \App\Models\Customer::firstOrCreate(
            ['business_id' => $biz, 'phone' => $phone],
            ['name' => $conversation->customer_name ?: 'Customer', 'is_blacklisted' => false],
        );
        $customer->is_blacklisted = ! (bool) $customer->is_blacklisted;
        $customer->save();
        if ($customer->is_blacklisted) {
            $conversation->ai_paused = true;
            $conversation->needs_human = true;
            $conversation->save();
        }

        return back()->with('success', $customer->is_blacklisted ? __('Customer blocked') : __('Customer unblocked'));
    }

    /** One-click seller correction from AI Activity → creates a pending draft rule proposal (never auto-active). */
    public function correctActivity(Request $request, AiActivity $activity): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $activity->business_id === $biz, 403);
        $data = $request->validate([
            'correct_reply' => ['required', 'string', 'max:2000'],
            'trigger_text' => ['nullable', 'string', 'max:200'],
        ]);
        $conv = $activity->conversation_id ? Conversation::where('business_id', $biz)->find($activity->conversation_id) : null;
        $lastIn = $conv ? ChatMessage::where('conversation_id', $conv->id)->where('direction', 'in')->latest('id')->first() : null;
        $trigger = trim((string) ($data['trigger_text'] ?? ($lastIn?->body ?? '')));
        $normalize = fn (string $s) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
        $keyword = mb_substr($normalize($trigger !== '' ? $trigger : (string) $activity->detail), 0, 120);
        $humanReply = trim((string) $data['correct_reply']);
        $patternKey = sha1('activity|' . $keyword . '|' . $normalize($humanReply));

        // Rule 6: Rejected pattern never re-proposed.
        $wasRejected = \App\Models\AiRuleProposal::where('business_id', $biz)
            ->where('status', 'rejected')
            ->get()
            ->contains(fn ($p) => ($p->rule_data['pattern_key'] ?? null) === $patternKey);
        if ($wasRejected) {
            return back()->with('error', __('This rule suggestion was previously rejected and will not be proposed again.'));
        }

        // Optional training LLM pass to polish the proposal title (non-blocking, falls back cleanly).
        $title = 'AI Activity correction থেকে খসড়া rule';
        $trainingRes = app(\App\Services\AiTalkerService::class)->complete(
            $biz,
            "Summarize this seller reply correction in 5-8 Bangla words as a short rule title. Return only the title.\nCustomer: {$trigger}\nCorrect reply: {$humanReply}",
            40,
            'training',
            $conv?->id
        );
        if ($trainingRes && trim($trainingRes['text']) !== '') {
            $title = mb_substr(trim($trainingRes['text']), 0, 120);
        }

        \App\Models\AiRuleProposal::create([
            'business_id' => $biz,
            'title' => $title,
            'detail' => 'Customer: "' . $trigger . '" → সঠিক উত্তর: "' . $humanReply . '"',
            'rule_data' => [
                'source_activity_id' => $activity->id,
                'customer_message' => $trigger,
                'edited_body' => $humanReply,
                'pattern_key' => $patternKey,
                'training_model' => $trainingRes['model'] ?? null,
                'new_rule' => [
                    'name' => $title,
                    'trigger_type' => 'keyword',
                    'match_text' => $keyword,
                    'action' => 'draft',
                    'reply_template' => $humanReply,
                    'channel' => null,
                ],
            ],
            'status' => 'pending',
        ]);
        AiActivity::create([
            'business_id' => $biz,
            'action' => 'proposal_created',
            'detail' => 'AI Activity থেকে নতুন খসড়া rule প্রস্তাব তৈরি হয়েছে (অনুমোদনের অপেক্ষায়)',
            'conversation_id' => $conv?->id,
            'source' => $trainingRes ? 'talker' : 'template',
            'tokens' => $trainingRes['total_tokens'] ?? null,
            'latency_ms' => $trainingRes['latency_ms'] ?? null,
        ]);

        return back()->with('success', __('Correction saved as a draft rule — approve it in Settings before it takes effect.'));
    }

    public function panic(Request $request): RedirectResponse
    {
        $user = $request->user();
        $isPlatformGlobal = (bool) ($user?->is_platform_admin) && ! \App\Support\ShopContext::isViewMode($request);

        // Platform admin outside view-as toggles the platform-global emergency pause;
        // sellers (and admin inside view-as-seller) toggle ONLY their own shop's AI pause
        // (ai.{biz}.autonomy['panic']) so one seller can never pause another seller's shop.
        if ($isPlatformGlobal) {
            $auto = $this->settings->get('ai.autonomy', []);
            $auto = is_array($auto) ? $auto : [];
            $auto['panic'] = ! ($auto['panic'] ?? false);
            $this->settings->set('ai.autonomy', $auto, $user?->id);

            return back()->with('success', $auto['panic'] ? __('All AI paused') : __('AI resumed'));
        }

        $biz = \App\Support\ShopContext::id($request);
        abort_if($biz <= 0, 403);
        $own = $this->settings->bizGet($biz, "ai.{$biz}.autonomy", 'ai.autonomy', []);
        $own = is_array($own) ? $own : [];
        $own['panic'] = ! ($own['panic'] ?? false);
        $this->settings->set("ai.{$biz}.autonomy", $own, $user?->id);

        return back()->with('success', $own['panic'] ? __('All AI paused for your shop') : __('AI resumed for your shop'));
    }

    public function activity(Request $request): Response
    {
        $adminAll = $this->isAdminAll($request);
        $biz = $this->biz($request);
        $todayStartUtc = \Carbon\Carbon::now('Asia/Dhaka')->startOfDay()->utc();
        $monthStartUtc = \Carbon\Carbon::now('Asia/Dhaka')->startOfMonth()->utc();

        $allRules = \App\Models\AiRule::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->get(['id', 'name']);
        $ruleNames = $allRules->pluck('name', 'id')->all();

        $drafts = ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->whereIn('status', ['draft', 'flagged'])
            ->with('conversation')->orderBy('id')->get()
            ->map(function ($m) use ($ruleNames) {
                $meta = (array) ($m->meta ?? []);
                $prodId = ! empty($meta['product_id']) ? (int) $meta['product_id'] : (int) ($m->conversation?->product_id ?? 0);
                $prod = $prodId > 0 ? Product::where('business_id', $m->business_id)->find($prodId) : null;
                $avail = $prod ? $this->liveAvailable($prod) : null;

                return [
                    'id' => $m->id, 'kind' => 'chat', 'customer' => $m->conversation?->customer_name, 'channel' => $m->conversation?->channel,
                    'customer_text' => ChatMessage::where('conversation_id', $m->conversation_id)->where('direction', 'in')->latest('id')->first()?->body,
                    'body' => $m->body, 'status' => $m->status, 'conversation_id' => $m->conversation_id,
                    'rule' => $m->ai_rule_id ? ($ruleNames[$m->ai_rule_id] ?? null) : null,
                    'summary_kind' => $meta['kind'] ?? null,
                    'draft_reason' => $meta['draft_reason'] ?? null,
                    'hold_reason' => $meta['hold_reason'] ?? null,
                    'product' => $prod ? [
                        'id' => $prod->id,
                        'name' => $prod->name,
                        'available' => $avail,
                        'stock' => $avail,
                    ] : null,
                ];
            })->all();
        $commentDrafts = \App\Models\CommentReply::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->whereIn('status', ['draft', 'flagged'])
            ->with('comment')->orderBy('id')->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'kind' => 'comment', 'customer' => $r->comment?->author_name, 'channel' => $r->comment?->channel,
                'customer_text' => $r->comment?->body, 'body' => $r->body, 'status' => $r->status, 'comment_id' => $r->comment_id,
                'rule' => $r->ai_rule_id ? ($ruleNames[$r->ai_rule_id] ?? null) : null, 'summary_kind' => null,
            ])->all();

        $handed = Conversation::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('needs_human', true)->get()
            ->map(function ($c) {
                // The reason comes from the handover record itself — guessing
                // it from the negotiation state blamed the wrong cause.
                $last = AiActivity::where('business_id', $c->business_id)->where('conversation_id', $c->id)
                    ->whereIn('action', ['handed_human', 'human_takeover', 'image_rejected', 'image_no_match', 'voice_to_human'])
                    ->latest('id')->first();
                $reason = __('Customer needs a human reply');
                if ($last && $last->detail) {
                    $reason = trim((string) preg_replace('/^.*?—\s*/u', '', (string) $last->detail)) ?: $reason;
                }

                return [
                'id' => $c->id, 'customer' => $c->customer_name, 'channel' => $c->channel,
                'reason' => $reason,
                'last' => ChatMessage::where('conversation_id', $c->id)->where('direction', 'in')->latest('id')->first()?->body,
                ];
            })->all();

        // Last 7 days, from the activity log the brief implementation now
        // enriches with source + latency (brief §3.13).
        $since = now()->subDays(7);
        $acts = fn () => AiActivity::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('created_at', '>=', $since);
        $autoSent = $acts()->where('action', 'auto_sent')->count();
        $draftMade = $acts()->where('action', 'draft_created')->count();
        $replyRows = $acts()->whereIn('action', ['auto_sent', 'draft_created'])->whereNotNull('source')->count();
        $talkerRows = $acts()->whereIn('action', ['auto_sent', 'draft_created'])->whereIn('source', ['talker', 'ai_first'])->count();
        $avgLatency = $acts()->whereNotNull('latency_ms')->avg('latency_ms');
        $metrics = [
            'auto_sent' => $autoSent,
            'drafts' => $draftMade,
            'flagged' => ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('sender', 'ai')->where('status', 'flagged')->where('created_at', '>=', $since)->count(),
            'handed' => $acts()->whereIn('action', ['handed_human', 'human_takeover'])->count(),
            'auto_rate' => ($autoSent + $draftMade) > 0 ? (int) round($autoSent / ($autoSent + $draftMade) * 100) : null,
            'talker_share' => $replyRows > 0 ? (int) round($talkerRows / $replyRows * 100) : null,
            'avg_latency_s' => $avgLatency ? round($avgLatency / 1000, 1) : null,
        ];

        return Inertia::render('Messages/AiActivity', [
            'metrics' => $metrics,
            'stats' => [
                'ai_replies_today' => ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('sender', 'ai')->where('created_at', '>=', $todayStartUtc)->count()
                    + \App\Models\CommentReply::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('sender', 'ai')->where('created_at', '>=', $todayStartUtc)->count(),
                // Same Asia/Dhaka TODAY window as the card beside it.
                'sent_by_ai' => ChatMessage::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('sender', 'ai')->where('status', 'sent')->where('created_at', '>=', $todayStartUtc)->count()
                    + \App\Models\CommentReply::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('sender', 'ai')->where('status', 'sent')->where('created_at', '>=', $todayStartUtc)->count(),
                'drafts_waiting' => count($drafts) + count($commentDrafts),
                'handed' => count($handed),
                // The two card sub-lines the design reads (same Dhaka TODAY
                // window; revenue Delivered-only, as everywhere).
                'orders_taken' => Order::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->whereIn('source', \App\Services\InboxQueryService::CHAT_ORDER_SOURCES)->where('created_at', '>=', $todayStartUtc)->count(),
                'orders_revenue' => (float) Order::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->whereIn('source', \App\Services\InboxQueryService::CHAT_ORDER_SOURCES)->where('status', 'Delivered')->where('created_at', '>=', $todayStartUtc)->sum('grand_total'),
            ],
            'draftQueue' => array_merge($drafts, $commentDrafts),
            // Pending Rule Brain proposals, in the shape the suggested-
            // rules cards read. They were never sent, so that whole
            // section could not appear; approving still happens in
            // Settings - nothing enters the Rule Brain from here.
            'suggestedRules' => \App\Models\AiRuleProposal::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('status', 'pending')
                ->when(
                    \App\Services\Ai\SchemaGuard::hasColumn('ai_rule_proposals', 'dismissed_at'),
                    fn ($q) => $q->whereNull('dismissed_at')
                )
                ->orderByDesc('id')->limit(20)->get()
                ->map(function ($p) {
                    $data = (array) ($p->rule_data ?? []);
                    $pattern = $data['pattern_key'] ?? null;

                    return [
                        'id' => $p->id,
                        'title' => $p->title,
                        'occurrences' => $pattern
                            ? \App\Models\AiRuleProposal::where('business_id', $p->business_id)->where('status', '!=', 'rejected')->get()
                                ->filter(fn ($x) => ($x->rule_data['pattern_key'] ?? null) === $pattern)->count()
                            : 1,
                        'trigger_sample' => $data['customer_message'] ?? ($data['new_rule']['match_text'] ?? $p->detail),
                        'proposed_reply' => $data['edited_body'] ?? ($data['new_rule']['reply_template'] ?? $p->detail),
                    ];
                })->all(),
            'handed' => $handed,
            'ruleStats' => (function () use ($biz, $adminAll, $todayStartUtc) {
                $rules = \App\Models\AiRule::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->get(['id', 'name']);
                $todayAgg = AiActivity::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                    ->whereNotNull('ai_rule_id')
                    ->where('created_at', '>=', $todayStartUtc)
                    ->selectRaw('ai_rule_id, COUNT(*) as cnt, MAX(created_at) as last_at')
                    ->groupBy('ai_rule_id')
                    ->get()
                    ->keyBy('ai_rule_id');

                return $rules->map(function ($r) use ($todayAgg) {
                    $row = $todayAgg->get($r->id);
                    $last = $row && $row->last_at ? \Carbon\Carbon::parse($row->last_at)->diffForHumans(null, true) : __('Never');

                    return ['name' => $r->name, 'count' => (int) ($row->cnt ?? 0), 'last' => $last];
                })->all();
            })(),
            'usageSummary' => [
                'today_cost_bdt' => round((float) \App\Models\AiUsageLog::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('created_at', '>=', $todayStartUtc)->sum('cost_bdt'), 4),
                'month_cost_bdt' => round((float) \App\Models\AiUsageLog::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('created_at', '>=', $monthStartUtc)->sum('cost_bdt'), 4),
                'month_tokens' => (int) \App\Models\AiUsageLog::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('created_at', '>=', $monthStartUtc)->sum('total_tokens'),
                'month_calls' => (int) \App\Models\AiUsageLog::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->where('created_at', '>=', $monthStartUtc)->count(),
            ],
            'feed' => (function () use ($biz, $adminAll) {
                $ruleNames = \App\Models\AiRule::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))->pluck('name', 'id')->all();

                return AiActivity::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(50)
                    ->get()
                    ->map(function ($a) use ($ruleNames) {
                        $meta = is_string($a->meta) ? (json_decode($a->meta, true) ?: []) : (is_array($a->meta) ? $a->meta : []);

                        return [
                            'id' => (int) $a->id,
                            'action' => $a->action,
                            'detail' => \App\Services\InboxQueryService::cleanUtf8($a->detail),
                            'when' => $a->created_at?->diffForHumans(null, true),
                            'time' => $a->created_at ? DhakaTime::fmt($a->created_at, 'd M, h:i A') : null,
                            'channel' => $meta['channel'] ?? null,
                            'source' => $a->source,
                            'rule' => $meta['rule'] ?? ($a->ai_rule_id ? ($ruleNames[$a->ai_rule_id] ?? null) : null),
                            'model' => $meta['model'] ?? null,
                            'task_type' => $meta['task_type'] ?? null,
                            'latency_ms' => $a->latency_ms ? (int) $a->latency_ms : null,
                            'tokens' => $a->tokens ? (int) $a->tokens : null,
                            'cost_bdt' => isset($meta['cost_bdt']) ? (float) $meta['cost_bdt'] : null,
                            'fallback_used' => (bool) ($meta['fallback_used'] ?? false),
                            'draft_reason' => $meta['draft_reason'] ?? null,
                            'conversation_id' => $a->conversation_id ? (int) $a->conversation_id : null,
                        ];
                    })->all();
            })(),
        ]);
    }

    private function conversationAvatar(Conversation $c): ?string
    {
        $state = is_array($c->state_data) ? $c->state_data : [];
        $local = trim((string) ($state['customer_avatar_local'] ?? ''));
        if ($local !== '' && str_starts_with($local, '/storage/')) {
            $rel = substr($local, strlen('/storage/'));
            if (\Illuminate\Support\Facades\Storage::disk('public')->exists($rel)) {
                return $local;
            }
        }
        $remote = trim((string) ($state['customer_avatar'] ?? ''));

        return $remote !== '' ? $remote : null;
    }
}
