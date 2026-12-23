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

    public function inbox(Request $request, string $initialView = 'main'): Response
    {
        $biz = $this->biz($request);
        $isPlatformAdmin = (bool) ($request->user()?->is_platform_admin);
        // The list is capped at the 100 most recent conversations: a shop's
        // full history made every inbox open ship (and probe) every
        // conversation it ever had. Report counts below stay global.
        $conversations = Conversation::where('business_id', $biz)
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit(100)->get();

        // One thread, one list entry (Round 2 finding 6): the same
        // channel thread can exist as two conversation rows (an older
        // row and a re-created one sharing the channel's external id),
        // which showed the customer twice in the list under two names.
        // The list is freshest-first, so the first row per
        // channel+external_id wins and later duplicates are dropped
        // from the LIST only — no rows are merged or deleted.
        $seenThreads = [];
        $conversations = $conversations->filter(function ($c) use (&$seenThreads) {
            if (empty($c->external_id)) {
                return true;
            }
            $key = $c->channel . '|' . $c->external_id;
            if (isset($seenThreads[$key])) {
                return false;
            }
            $seenThreads[$key] = true;

            return true;
        })->values();

        $allRules = \App\Models\AiRule::where('business_id', $biz)->get(['id', 'name']);
        $ruleNameMap = $allRules->pluck('name', 'id')->all();

        $activeHandoffsByConv = collect();
        $handoffQueue = [];
        try {
            $openHandoffs = \App\Models\Handoff::forBusiness($biz)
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
            ? ($conversations->firstWhere('id', $selId) ?? Conversation::where('business_id', $biz)->find($selId))
            : null;
        $sel ??= $conversations->first();
        if ($sel) {
            if ((int) $sel->unread_count > 0) {
                $sel->unread_count = 0;
                $sel->save();
            }
            // Latest 300 messages of the thread, oldest first — a
            // long-lived thread no longer ships its whole history per open.
            $msgs = ChatMessage::where('conversation_id', $sel->id)->orderByDesc('id')->limit(300)->get()->sortBy('id')->values();
            // Meta's 24h reply window, computed from the customer's last
            // inbound message (StageService keeps window_expires_at =
            // last inbound + 24h; fall back to deriving it when the
            // stored expiry is missing) - the header pill must never
            // claim Open for a window that has closed (Hunt V4).
            $expiresAt = $sel->window_expires_at;
            if (! $expiresAt) {
                $lastInAt = $sel->last_inbound_at ?? $msgs->where('direction', 'in')->last()?->created_at;
                $expiresAt = $lastInAt?->copy()->addHours(24);
            }
            $windowOpen = $expiresAt !== null && now()->lt($expiresAt);
            $sent = $msgs->whereIn('status', ['sent']);
            $drafts = $msgs->whereIn('status', ['draft', 'flagged']);
            $product = $sel->product_id ? Product::where('business_id', $biz)->find($sel->product_id) : null;

            $orders = collect();
            $stats = ['orders' => 0, 'success' => null, 'ltv' => 0];
            $fraud = null;
            $isBlocked = false;
            if ($sel->customer_phone) {
                // Orders store the canonical 01... form - the same
                // PhoneNormalizer order intake uses. Conversation phones
                // arrive raw ("+880 1712-345678" on WhatsApp), so match
                // on the normalised form or those customers look new.
                $phone = PhoneNormalizer::normalize($sel->customer_phone);
                $orders = Order::where('business_id', $biz)->where('customer_phone', $phone)
                    ->latest('id')->limit(5)->get(['id', 'invoice_no', 'status', 'grand_total']);
                $all = Order::where('business_id', $biz)->where('customer_phone', $phone)->get();
                $stats['orders'] = $all->count();
                // Lifetime value matches the Customers page definition
                // (Customer::lifetimeValue): delivered orders only.
                $stats['ltv'] = (float) $all->where('status', 'Delivered')->sum('grand_total');
                $done = $all->whereIn('status', ['Delivered', 'Returned'])->count();
                $stats['success'] = $done > 0 ? (int) round($all->where('status', 'Delivered')->count() / $done * 100) : null;
                $isBlocked = (bool) \App\Models\Customer::where('business_id', $biz)->where('phone', $phone)->value('is_blacklisted');
                if ($phone !== '') {
                    try {
                        $fraud = app(\App\Services\SuccessRateService::class)->forPhone($biz, $phone, true);
                    } catch (\Throwable) {
                        $fraud = null;
                    }
                }
            }
            $staffOptions = \App\Models\User::where('business_id', $biz)
                ->orderBy('name')->get(['id', 'name'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name])->all();

            $activeHandoff = $activeHandoffsByConv->get($sel->id);

            $summaryPayload = null;
            try {
                $sumRow = \App\Models\ConversationSummary::forBusiness($biz)
                    ->where('conversation_id', $sel->id)
                    ->first();
                if ($sumRow) {
                    $sumData = (array) ($sumRow->summary_json_enc ?? []);
                    $summaryPayload = [
                        'id' => (int) $sumRow->id,
                        'version' => (int) $sumRow->version,
                        'text' => (string) ($sumData['manual_summary'] ?? $sumData['summary'] ?? $sumData['notes'] ?? ''),
                        'data' => $sumData,
                        'updated_at' => $sumRow->updated_at ? DhakaTime::fmt($sumRow->updated_at, 'd M, h:i A') : null,
                    ];
                }
            } catch (\Throwable) {
            }

            $aiRunTrace = $this->buildAiRunTrace($biz, $sel, $isPlatformAdmin, $product);
            $selAttrs = $sel->getAttributes();

            $selected = [
                'id' => $sel->id,
                'customer_name' => $sel->customer_name,
                'customer_avatar' => $this->conversationAvatar($sel),
                'channel' => $sel->channel,
                'customer_phone' => $sel->customer_phone,
                'customer_address' => $sel->customer_address,
                'ai_paused' => (bool) $sel->ai_paused,
                'ai_mode_override' => ! empty($selAttrs['ai_mode_override']) ? (string) $selAttrs['ai_mode_override'] : null,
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
                'window_hours_left' => $windowOpen ? max(1, (int) ceil(now()->diffInMinutes($expiresAt) / 60)) : null,
                // The pane, the saved replies and the product insert all
                // quote this figure: it is the shop's own Business
                // Profile charge, not the screen's 60 fallback.
                'delivery_charge' => $this->insideDelivery($biz),
                // The 300-message cap must be visible, not silent
                // (Hunt Y2-13): the thread shows a note when older
                // messages exist beyond the ones shipped.
                'thread_truncated' => ChatMessage::where('conversation_id', $sel->id)->count() > $msgs->count(),
                // Everything the live-inventory card reads. Without
                // available/stock the design could never see stock 0
                // (the order button stayed live on a sold-out product)
                // and the live-stock line was blank; price is the
                // price a customer pays today, offer included.
                'product' => $product ? [
                    'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
                    'image' => $product->imageUrl(), 'price' => $product->effectivePrice(),
                    'available' => $this->liveAvailable($product), 'stock' => $this->liveAvailable($product),
                ] : null,
                'ladder' => $product ? $this->negotiation->ladder($product) : [],
                'neg_offer' => $sel->neg_offer !== null ? (float) $sel->neg_offer : null,
                'floor' => $product ? $this->negotiation->floor($product) : null,
                'stats' => $stats,
                'orders' => $orders->map(fn ($o) => ['invoice' => $o->invoice_no, 'status' => $o->status, 'total' => (float) $o->grand_total])->all(),
                'messages' => $sent->map(fn ($m) => [
                    'id' => $m->id, 'direction' => $m->direction, 'sender' => $m->sender, 'body' => $m->body,
                    'attachment_type' => $m->attachment_type,
                    'attachment_path' => $m->attachment_path,
                    'attachment_meta' => $m->attachment_meta,
                    'transcript' => $m->meta['transcript'] ?? null,
                    // A send Meta refused must be visible as failed in
                    // the thread, not presented as delivered (Y2-17).
                    'send_status' => $m->meta['send_status'] ?? null,
                    // The provider's OWN refusal text (Meta or Zernio),
                    // so a failed send says why, not just that it failed.
                    'send_error' => $m->meta['send_error'] ?? null,
                    'delivery_status' => ($m->getAttributes()['delivery_status'] ?? null)
                        ?? ($m->meta['delivery_status'] ?? null),
                    'reaction' => $m->meta['customer_reaction'] ?? null,
                    'model' => $m->meta['talker_model'] ?? null,
                    'cost_bdt' => $m->meta['cost_bdt'] ?? null,
                    'rule' => $m->ai_rule_id ? ($ruleNameMap[$m->ai_rule_id] ?? null) : null,
                    'time' => DhakaTime::fmt($m->created_at, 'h:i A'),
                ])->values()->all(),
                'drafts' => $drafts->map(function ($m) use ($sel, $product, $biz, $ruleNameMap) {
                    $meta = (array) ($m->meta ?? []);
                    $isSummary = ($meta['kind'] ?? null) === 'order_summary';
                    $summaryProduct = $isSummary && ! empty($meta['product_id'])
                        ? Product::where('business_id', $biz)->find((int) $meta['product_id']) : $product;
                    $qty = max(1, (int) ($meta['qty'] ?? 1));
                    $unit = isset($meta['unit_price']) ? (float) $meta['unit_price'] : null;
                    $delivery = isset($meta['delivery']) ? (float) $meta['delivery'] : $this->insideDelivery($biz);

                    return [
                        'id' => $m->id, 'body' => $m->body, 'status' => $m->status,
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
                            'customer_name' => $sel->customer_name,
                            'customer_phone' => $sel->customer_phone,
                            'customer_address' => $sel->customer_address,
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
        $draftConvs = $listIds === [] ? [] : ChatMessage::whereIn('conversation_id', $listIds)
            ->whereIn('status', ['draft', 'flagged'])->distinct()->pluck('conversation_id')->flip()->all();
        $aiConvs = $listIds === [] ? [] : ChatMessage::whereIn('conversation_id', $listIds)
            ->where('sender', 'ai')->where('status', 'sent')->distinct()->pluck('conversation_id')->flip()->all();

        // The list row names its product and the search reads name +
        // SKU; the Order Taken tab reads order_taken. None of the
        // three was ever sent, so the product line, product search
        // and that whole tab were dead. An order counts as taken in
        // this chat when the chat itself placed it (last_order_id) or
        // the customer's phone holds a chat-source order.
        $listProducts = Product::where('business_id', $biz)
            ->whereIn('id', $conversations->pluck('product_id')->filter()->unique()->all() ?: [0])
            ->get(['id', 'name', 'sku'])->keyBy('id');
        $chatPhones = Order::where('business_id', $biz)->whereIn('source', ['FB', 'WA', 'IG'])
            ->whereNotNull('customer_phone')->distinct()->pluck('customer_phone')->flip()->all();

        $list = $conversations->map(function ($c) use ($lastByConv, $draftConvs, $aiConvs, $listProducts, $chatPhones, $activeHandoffsByConv) {
            $last = $lastByConv->get($c->id);
            $hasDraft = isset($draftConvs[$c->id]);
            $aiReplied = isset($aiConvs[$c->id]);
            $lp = $c->product_id ? $listProducts->get($c->product_id) : null;
            $phone = $c->customer_phone ? PhoneNormalizer::normalize($c->customer_phone) : '';
            $hoff = $activeHandoffsByConv->get($c->id);

            return [
                'id' => $c->id, 'customer_name' => $c->customer_name, 'customer_avatar' => $this->conversationAvatar($c), 'channel' => $c->channel,
                'phone' => $c->customer_phone, 'customer_phone' => $c->customer_phone,
                'product_name' => $lp?->name, 'product_sku' => $lp?->sku,
                'order_taken' => ! empty(($c->state_data ?? [])['last_order_id']) || ($phone !== '' && isset($chatPhones[$phone])),
                'snippet' => $last ? mb_strimwidth($last->body, 0, 60, '…') : '',
                'time' => $c->last_message_at?->diffForHumans(null, true) ?? '',
                'unread' => (int) $c->unread_count, 'has_draft' => $hasDraft, 'ai_replied' => $aiReplied && !$hasDraft,
                'needs_human' => (bool) $c->needs_human || $hoff !== null,
                'handoff' => $hoff,
            ];
        })->all();

        $ruleAgg = AiActivity::where('business_id', $biz)
            ->whereNotNull('ai_rule_id')
            ->selectRaw('ai_rule_id, COUNT(*) as cnt, MAX(created_at) as last_at')
            ->groupBy('ai_rule_id')
            ->get()
            ->keyBy('ai_rule_id');

        $report = [
            'conversations' => Conversation::where('business_id', $biz)->count(),
            'ai_replies' => ChatMessage::where('business_id', $biz)->where('sender', 'ai')->where('status', 'sent')->count(),
            'ai_approved' => AiActivity::where('business_id', $biz)->whereIn('action', ['draft_created', 'edited_sent'])->count(),
            'drafts_waiting' => ChatMessage::where('business_id', $biz)->whereIn('status', ['draft', 'flagged'])->count(),
            'orders_from_chat' => Order::where('business_id', $biz)->whereIn('source', ['FB', 'WA', 'IG'])->count(),
            // Revenue is Delivered-only, the same definition as the
            // customer pane's LTV above and every other revenue surface.
            'orders_revenue' => (float) Order::where('business_id', $biz)->whereIn('source', ['FB', 'WA', 'IG'])->where('status', 'Delivered')->sum('grand_total'),
            'rule_stats' => $allRules->map(function ($r) use ($ruleAgg) {
                $row = $ruleAgg->get($r->id);
                $last = $row && $row->last_at ? \Carbon\Carbon::parse($row->last_at)->diffForHumans(null, true) : __('Never');

                return ['name' => $r->name, 'count' => (int) ($row->cnt ?? 0), 'last' => $last];
            })->all(),
        ];

        $auto = $this->brain->autonomy($biz > 0 ? $biz : null);
        $modeLabel = $auto['panic'] ? 'paused' : ($auto['facebook'] ?? 'draft');
        $messengerStatus = $biz > 0 ? app(\App\Services\Zernio\ZernioConnectService::class)->statusForBusiness($biz) : null;
        $messengerReconnect = ($messengerStatus['connection']['needs_reconnect'] ?? false) ? [
            'page_name' => $messengerStatus['connection']['display_name'] ?? 'Facebook Page',
            'last_error' => $messengerStatus['connection']['last_error'] ?? null,
        ] : null;

        return Inertia::render('Messages/Inbox', [
            'conversations' => $list,
            // The 100-conversation cap is visible too (Hunt Y2-13):
            // the report count is global, the list is not.
            'listTruncated' => $report['conversations'] > count($list),
            'selected' => $selected,
            'handoffs' => $handoffQueue,
            'initialView' => in_array($request->query('view', $initialView), ['main', 'report', 'handoffs'], true)
                ? (string) $request->query('view', $initialView)
                : $initialView,
            'initialFilter' => (string) $request->query('filter', 'all'),
            'report' => $report,
            'aiMode' => $modeLabel,
            'aiPanic' => (bool) $auto['panic'],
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
            'customer_name' => $conv?->customer_name ?: 'Customer',
            'channel' => $conv?->channel ?: 'facebook',
            'reason_code' => (string) $h->reason_code,
            'priority' => (string) ($h->priority ?: 'normal'),
            'status' => (string) ($h->status ?: 'open'),
            'summary_note' => (string) ($h->summary_note ?? ''),
            'sla_due_at' => $slaDue?->toIso8601String(),
            'sla_due_label' => $slaDue ? DhakaTime::fmt($slaDue, 'd M, h:i A') : null,
            'sla_minutes_left' => $minsLeft,
            'sla_overdue' => $minsLeft !== null && $minsLeft < 0,
            'claimed_by' => $h->claimed_by ? (int) $h->claimed_by : null,
            'claimed_by_name' => $claimedByName,
            'last_customer_message' => $lastCustomerMsg,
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

        $simple = [
            'id' => (int) $run->id,
            'is_full' => $fullAccess,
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
        abort_unless((int) $conversation->business_id === $this->biz($request), 403);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $msg = ChatMessage::create([
            'business_id' => $conversation->business_id, 'conversation_id' => $conversation->id,
            'direction' => 'out', 'sender' => 'staff', 'body' => $data['body'], 'status' => 'sent',
            'user_id' => $request->user()?->id,
        ]);
        [$sentOk, $sendErr] = app(\App\Services\MetaGraphService::class)->dispatch($msg);
        $conversation->last_message_at = now();
        $conversation->last_outbound_at = now();
        // A reply Meta refused reached nobody: the chat stays on the
        // needs-a-human list instead of silently dropping off it.
        if ($sentOk) {
            $conversation->needs_human = false;
        }
        $conversation->save();

        return $sentOk ? back()->with('success', __('Message sent')) : back()->with('error', __('Saved, but Meta did not accept it: :error', ['error' => $sendErr]));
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
        // The dispatch result is surfaced exactly like the staff-reply
        // path below handles it (Hunt Y2-17): a send Meta refused is
        // flashed as failed and stays marked failed in the thread via
        // meta.send_status - never reported as a clean send.
        [$sentOk, $sendErr] = app(\App\Services\MetaGraphService::class)->dispatch($message);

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
        abort_unless((int) $conversation->business_id === $this->biz($request), 403);
        $conversation->ai_paused = ! $conversation->ai_paused;
        if (! $conversation->ai_paused && \App\Services\Ai\SchemaGuard::hasColumn('conversations', 'ai_opted_out_at')) {
            $conversation->ai_opted_out_at = null;
        }
        $conversation->save();

        return back()->with('success', $conversation->ai_paused ? __('AI paused for this chat') : __('AI resumed for this chat'));
    }

    /** Seller or admin edits conversation summary -> increments version and writes audit log. */
    public function updateSummary(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $conversation->business_id === $biz, 403);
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
        $biz = $this->biz($request);
        abort_unless((int) $conversation->business_id === $biz, 403);
        $data = $request->validate([
            'ai_mode_override' => ['nullable', 'string', 'in:off,draft,auto,full_auto'],
        ]);
        if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'ai_mode_override')) {
            $conversation->ai_mode_override = $data['ai_mode_override'] ?: null;
            $conversation->save();
        }

        return back()->with('success', __('Conversation AI mode updated'));
    }

    /** Seller-initiated contact data deletion (retains orders per law/accounting). */
    public function deleteContactData(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $conversation->business_id === $biz, 403);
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
        abort_unless((int) $conversation->business_id === $this->biz($request), 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $conversation->staff_note = trim((string) ($data['note'] ?? '')) ?: null;
        $conversation->save();

        return back()->with('success', __('Note saved'));
    }

    /** Assign a conversation to a staff member in the same shop and immediately pause AI. */
    public function assignStaff(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $conversation->business_id === $biz, 403);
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
        }
        $conversation->save();

        return back()->with('success', $userId ? __('Assigned to staff and AI paused') : __('Assignment cleared'));
    }

    /** Toggle blocklist flag for this conversation's customer (blocks future AI replies & chat orders). */
    public function toggleBlock(Request $request, Conversation $conversation): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $conversation->business_id === $biz, 403);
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
        // The panic flag lives in the platform-global ai.autonomy setting
        // (it pauses AI for EVERY shop, not just the caller's), so it
        // stays platform admin only even though the channel levels in
        // the same row are now namespaced per shop (ai.{biz}.autonomy).
        // Per-conversation AI pause (toggleAi) stays available to sellers.
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $auto = $this->settings->get('ai.autonomy', []);
        $auto['panic'] = !($auto['panic'] ?? false);
        $this->settings->set('ai.autonomy', $auto, $request->user()?->id);

        return back()->with('success', $auto['panic'] ? __('All AI paused') : __('AI resumed'));
    }

    public function activity(Request $request): Response
    {
        $biz = $this->biz($request);
        $allRules = \App\Models\AiRule::where('business_id', $biz)->get(['id', 'name']);
        $ruleNames = $allRules->pluck('name', 'id')->all();

        $drafts = ChatMessage::where('business_id', $biz)->whereIn('status', ['draft', 'flagged'])
            ->with('conversation')->orderBy('id')->get()
            ->map(function ($m) use ($biz, $ruleNames) {
                $meta = (array) ($m->meta ?? []);
                $prodId = ! empty($meta['product_id']) ? (int) $meta['product_id'] : (int) ($m->conversation?->product_id ?? 0);
                $prod = $prodId > 0 ? Product::where('business_id', $biz)->find($prodId) : null;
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
        $commentDrafts = \App\Models\CommentReply::where('business_id', $biz)->whereIn('status', ['draft', 'flagged'])
            ->with('comment')->orderBy('id')->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'kind' => 'comment', 'customer' => $r->comment?->author_name, 'channel' => $r->comment?->channel,
                'customer_text' => $r->comment?->body, 'body' => $r->body, 'status' => $r->status, 'comment_id' => $r->comment_id,
                'rule' => $r->ai_rule_id ? ($ruleNames[$r->ai_rule_id] ?? null) : null, 'summary_kind' => null,
            ])->all();

        $handed = Conversation::where('business_id', $biz)->where('needs_human', true)->get()
            ->map(function ($c) use ($biz) {
                // The reason comes from the handover record itself — guessing
                // it from the negotiation state blamed the wrong cause.
                $last = AiActivity::where('business_id', $biz)->where('conversation_id', $c->id)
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
        $acts = fn () => AiActivity::where('business_id', $biz)->where('created_at', '>=', $since);
        $autoSent = $acts()->where('action', 'auto_sent')->count();
        $draftMade = $acts()->where('action', 'draft_created')->count();
        $replyRows = $acts()->whereIn('action', ['auto_sent', 'draft_created'])->whereNotNull('source')->count();
        $talkerRows = $acts()->whereIn('action', ['auto_sent', 'draft_created'])->where('source', 'talker')->count();
        $avgLatency = $acts()->whereNotNull('latency_ms')->avg('latency_ms');
        $metrics = [
            'auto_sent' => $autoSent,
            'drafts' => $draftMade,
            'flagged' => ChatMessage::where('business_id', $biz)->where('sender', 'ai')->where('status', 'flagged')->where('created_at', '>=', $since)->count(),
            'handed' => $acts()->whereIn('action', ['handed_human', 'human_takeover'])->count(),
            'auto_rate' => ($autoSent + $draftMade) > 0 ? (int) round($autoSent / ($autoSent + $draftMade) * 100) : null,
            'talker_share' => $replyRows > 0 ? (int) round($talkerRows / $replyRows * 100) : null,
            'avg_latency_s' => $avgLatency ? round($avgLatency / 1000, 1) : null,
        ];

        return Inertia::render('Messages/AiActivity', [
            'metrics' => $metrics,
            'stats' => [
                'ai_replies_today' => ChatMessage::where('business_id', $biz)->where('sender', 'ai')->whereDate('created_at', today())->count()
                    + \App\Models\CommentReply::where('business_id', $biz)->where('sender', 'ai')->whereDate('created_at', today())->count(),
                // Same TODAY window as the card beside it (it was all-time,
                // which read as a contradiction next to today's count).
                'sent_by_ai' => ChatMessage::where('business_id', $biz)->where('sender', 'ai')->where('status', 'sent')->whereDate('created_at', today())->count()
                    + \App\Models\CommentReply::where('business_id', $biz)->where('sender', 'ai')->where('status', 'sent')->whereDate('created_at', today())->count(),
                'drafts_waiting' => count($drafts) + count($commentDrafts),
                'handed' => count($handed),
                // The two card sub-lines the design reads (same TODAY
                // window; revenue Delivered-only, as everywhere).
                'orders_taken' => Order::where('business_id', $biz)->whereIn('source', ['FB', 'WA', 'IG'])->whereDate('created_at', today())->count(),
                'orders_revenue' => (float) Order::where('business_id', $biz)->whereIn('source', ['FB', 'WA', 'IG'])->where('status', 'Delivered')->whereDate('created_at', today())->sum('grand_total'),
            ],
            'draftQueue' => array_merge($drafts, $commentDrafts),
            // Pending Rule Brain proposals, in the shape the suggested-
            // rules cards read. They were never sent, so that whole
            // section could not appear; approving still happens in
            // Settings - nothing enters the Rule Brain from here.
            'suggestedRules' => \App\Models\AiRuleProposal::where('business_id', $biz)->where('status', 'pending')
                ->when(
                    \App\Services\Ai\SchemaGuard::hasColumn('ai_rule_proposals', 'dismissed_at'),
                    fn ($q) => $q->whereNull('dismissed_at')
                )
                ->orderByDesc('id')->limit(20)->get()
                ->map(function ($p) use ($biz) {
                    $data = (array) ($p->rule_data ?? []);
                    $pattern = $data['pattern_key'] ?? null;

                    return [
                        'id' => $p->id,
                        'title' => $p->title,
                        'occurrences' => $pattern
                            ? \App\Models\AiRuleProposal::where('business_id', $biz)->where('status', '!=', 'rejected')->get()
                                ->filter(fn ($x) => ($x->rule_data['pattern_key'] ?? null) === $pattern)->count()
                            : 1,
                        'trigger_sample' => $data['customer_message'] ?? ($data['new_rule']['match_text'] ?? $p->detail),
                        'proposed_reply' => $data['edited_body'] ?? ($data['new_rule']['reply_template'] ?? $p->detail),
                    ];
                })->all(),
            'handed' => $handed,
            'ruleStats' => (function () use ($biz) {
                $rules = \App\Models\AiRule::where('business_id', $biz)->get(['id', 'name']);
                $todayAgg = AiActivity::where('business_id', $biz)
                    ->whereNotNull('ai_rule_id')
                    ->whereDate('created_at', today())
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
                'today_cost_bdt' => round((float) \App\Models\AiUsageLog::where('business_id', $biz)->where('created_at', '>=', now()->startOfDay())->sum('cost_bdt'), 4),
                'month_cost_bdt' => round((float) \App\Models\AiUsageLog::where('business_id', $biz)->where('created_at', '>=', now()->startOfMonth())->sum('cost_bdt'), 4),
                'month_tokens' => (int) \App\Models\AiUsageLog::where('business_id', $biz)->where('created_at', '>=', now()->startOfMonth())->sum('total_tokens'),
                'month_calls' => (int) \App\Models\AiUsageLog::where('business_id', $biz)->where('created_at', '>=', now()->startOfMonth())->count(),
            ],
            'feed' => (function () use ($biz) {
                $ruleNames = \App\Models\AiRule::where('business_id', $biz)->pluck('name', 'id')->all();

                return AiActivity::where('business_id', $biz)->latest('id')->limit(30)->get()
                    ->map(function ($a) use ($ruleNames) {
                        $meta = is_string($a->meta) ? (json_decode($a->meta, true) ?: []) : (is_array($a->meta) ? $a->meta : []);

                        return [
                            'id' => (int) $a->id,
                            'action' => $a->action,
                            'detail' => $a->detail,
                            'when' => $a->created_at?->diffForHumans(null, true),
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
