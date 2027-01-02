<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Conversation;
use App\Services\Ai\AiLog;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\PromptLoader;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\UsageMeterService;

/**
 * Phase 4 Part B2 — Grounded ReplyGenerator (LLM call 2).
 *
 * - Loads prompts/reply_generator/v2.md via PromptLoader (SHA-256 tracked).
 * - Runs a bounded tool-calling loop (max 5 whitelisted tool calls per turn).
 * - Routes complex turns (bargain, order confirmation, complaint, multi-intent)
 *   to the admin-configured `heavy` model and straightforward turns to `light`.
 * - Enforces Zernio per-channel quick-reply limits (Messenger/IG max 13, WA max 3).
 * - Supports critique-driven single regeneration when ReplyValidator flags an issue.
 */
class ReplyGenerator
{
    public const MAX_TOOL_CALLS = 5;

    public function __construct(
        private readonly LLMClient $llm,
        private readonly PromptLoader $prompts,
        private readonly ToolRegistry $tools,
        private readonly UsageMeterService $usage,
    ) {}

    /**
     * Generate a grounded reply (with optional bounded tool loop & critique retry).
     *
     * @param  array<string, mixed>  $understanding
     * @param  array<string, mixed>  $retrieval
     * @param  list<array<string, mixed>>  $initialToolTraces
     * @return array{
     *     ok: bool,
     *     text: string,
     *     quick_replies: list<array{title: string, payload: string}>,
     *     used_negotiation_offer: ?array<string, mixed>,
     *     tool_traces: list<array<string, mixed>>,
     *     prompt_version_id: int,
     *     model: string,
     *     input_tokens: int,
     *     output_tokens: int,
     *     cost_usd: float,
     *     cost_bdt: float,
     *     latency_ms: int,
     *     error: ?string
     * }
     */
    public function generate(
        Conversation $conversation,
        string $contextPrompt,
        array $understanding,
        array $retrieval,
        array $initialToolTraces = [],
        ?string $validatorCritique = null,
    ): array {
        $biz = (int) $conversation->business_id;
        $promptVersion = $this->prompts->load('reply_generator', 'v3');
        $taskSlot = $this->selectTaskSlot($understanding);

        $toolTraces = $initialToolTraces;
        $toolCallsMade = 0;
        $lastRejectSig = null;
        $consecutiveRejectCount = 0;
        $totalIn = 0;
        $totalOut = 0;
        $totalUsd = 0.0;
        $totalBdt = 0.0;
        $totalLatency = 0;
        $modelUsed = '';

        for ($step = 0; $step <= self::MAX_TOOL_CALLS; $step++) {
            $budget = $this->usage->checkBudget($biz, $conversation->id);
            if (! $budget['allowed']) {
                return [
                    'ok' => false,
                    'text' => '',
                    'quick_replies' => [],
                    'used_negotiation_offer' => null,
                    'tool_traces' => $toolTraces,
                    'prompt_version_id' => $promptVersion->id,
                    'model' => $modelUsed,
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'cost_usd' => round($totalUsd, 6),
                    'cost_bdt' => round($totalBdt, 4),
                    'latency_ms' => $totalLatency,
                    'error' => 'budget_blocked:'.$budget['reason'],
                ];
            }

            $userPrompt = $this->assemblePrompt($contextPrompt, $understanding, $retrieval, $toolTraces, $validatorCritique, $conversation);

            $res = $this->llm->generateJson(new LLMRequest(
                taskType: $taskSlot,
                prompt: $userPrompt,
                systemPrompt: $promptVersion->body,
                businessId: $biz,
                conversationId: $conversation->id,
                temperature: 0.3,
                maxOutputTokens: 850,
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
                'task_type' => 'reply_generation',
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

            if (! $res->ok) {
                return [
                    'ok' => false,
                    'text' => '',
                    'quick_replies' => [],
                    'used_negotiation_offer' => null,
                    'tool_traces' => $toolTraces,
                    'prompt_version_id' => $promptVersion->id,
                    'model' => $modelUsed,
                    'input_tokens' => $totalIn,
                    'output_tokens' => $totalOut,
                    'cost_usd' => round($totalUsd, 6),
                    'cost_bdt' => round($totalBdt, 4),
                    'latency_ms' => $totalLatency,
                    'error' => $res->errorReason ?: 'llm_generation_failed',
                ];
            }

            $json = is_array($res->json) ? $res->json : ToolLeakGuard::extractJsonPayload((string) $res->text);

            // If the LLM accidentally placed a tool-call JSON inside `text`, unwrap it so the tool executes instead of leaking.
            if ($json !== null && ($json['action'] ?? '') !== 'call_tool' && isset($json['text']) && is_string($json['text'])) {
                $nested = ToolLeakGuard::extractJsonPayload($json['text']);
                if ($nested !== null && ($nested['action'] ?? '') === 'call_tool' && ! empty($nested['tool'])) {
                    $json = $nested;
                }
            }

            // Tool-call branch (strictly bounded to MAX_TOOL_CALLS = 5 and whitelist-only)
            if ($json !== null && ($json['action'] ?? '') === 'call_tool') {
                if ($toolCallsMade >= self::MAX_TOOL_CALLS) {
                    // NEVER fall through to final reply branch with raw tool-call JSON!
                    AiLog::warning('reply_generator_tool_limit_blocked_json', [
                        'business_id' => $biz,
                        'conversation_id' => $conversation->id,
                        'tool' => (string) ($json['tool'] ?? ''),
                        'tool_calls_made' => $toolCallsMade,
                    ]);

                    return $this->safeRecoverOrFail(
                        $conversation,
                        $toolTraces,
                        $promptVersion->id,
                        $modelUsed,
                        $totalIn,
                        $totalOut,
                        $totalUsd,
                        $totalBdt,
                        $totalLatency,
                        'max_tool_calls_exceeded',
                    );
                }

                $toolName = trim((string) ($json['tool'] ?? ''));
                $args = is_array($json['args'] ?? null) ? $json['args'] : [];
                // Always bind conversation_id for conversation-aware tools
                if (in_array($toolName, ['QuoteNegotiationTool', 'LookupOrderStatusTool', 'CreateOrderDraftTool', 'UpdateOrderDetailsTool', 'EscalateToHumanTool'], true)) {
                    $args['conversation_id'] = $conversation->id;
                }
                if ($toolName === 'UpdateOrderDetailsTool') {
                    $entities = is_array($understanding['entities'] ?? null) ? $understanding['entities'] : [];
                    $uIntents = (array) ($understanding['intents'] ?? []);
                    if (empty($args['invoice_no']) && empty($args['order_id']) && ! empty($entities['order_id'])) {
                        $args['invoice_no'] = (string) $entities['order_id'];
                    }
                    if (empty($args['customer_phone']) && empty($args['phone']) && empty($args['new_phone']) && ! empty($entities['phone'])) {
                        $args['customer_phone'] = (string) $entities['phone'];
                    }
                    if (empty($args['customer_address']) && empty($args['address']) && empty($args['new_address']) && ! empty($entities['address'])) {
                        $args['customer_address'] = (string) $entities['address'];
                    }
                    if (! isset($args['quantity']) && ! isset($args['qty']) && isset($entities['quantity']) && is_numeric($entities['quantity']) && (int) $entities['quantity'] >= 1) {
                        $args['quantity'] = (int) $entities['quantity'];
                    }
                    // Section 25: Normalize garment count -> product/combo quantity deterministically on UpdateOrderDetailsTool
                    // using the customer's ACTUAL raw inbound text (NEVER LLM-rewritten normalized_text which can hallucinate "কম্বো প্যাক"!).
                    if (isset($args['quantity']) || isset($args['qty'])) {
                        $uPid = (int) ($understanding['resolved_product_id'] ?? $conversation->product_id ?? 0);
                        $uProposed = max(1, (int) ($args['quantity'] ?? $args['qty'] ?? 1));
                        if ($uPid > 0) {
                            $uProd = \App\Models\Product::where('business_id', $biz)->find($uPid);
                            if ($uProd && $uProd->effectiveUnitsPerPack() > 1.0 && in_array($uProd->effectiveSaleType(), ['pack', 'combo', 'set'], true)) {
                                $qCheck = app(\App\Services\Ai\QuantityResolverService::class)->resolveOrderQuantityForConversation(
                                    product: $uProd,
                                    proposedQty: $uProposed,
                                    conversation: $conversation,
                                );
                                if (($qCheck['status'] ?? '') === 'resolved' && ! empty($qCheck['order_qty'])) {
                                    $args['quantity'] = (int) $qCheck['order_qty'];
                                    unset($args['qty']);
                                }
                            }
                        }
                    }
                    if (! isset($args['cancel']) && in_array('cancel_order', $uIntents, true)) {
                        $args['cancel'] = true;
                    }
                }
                // Guard QuoteNegotiationTool against hallucinating a different product than resolved focus
                if ($toolName === 'QuoteNegotiationTool' && ! empty($understanding['resolved_product_id'])) {
                    $args['product_id'] = (int) $understanding['resolved_product_id'];
                }
                // Auto-fill CreateOrderDraftTool fields from verified understanding entities when LLM omits them
                if ($toolName === 'CreateOrderDraftTool') {
                    $entities = is_array($understanding['entities'] ?? null) ? $understanding['entities'] : [];
                    $hasSavedDraftCart = ! empty(($conversation->state_data ?? [])['ai_order_draft']['items']);
                    if (empty($args['items']) && empty($args['add_items']) && empty($args['product_id']) && ! $hasSavedDraftCart && ! empty($understanding['resolved_product_id'])) {
                        $args['product_id'] = (int) $understanding['resolved_product_id'];
                    }
                    // Section 25: Deterministic Combo/Pack Quantity Guard — prevent LLM from passing garment count
                    // or product-title number (e.g. 3 or 6 garments on a 3-piece combo) as product quantity (1 or 2 sets)!
                    // ALWAYS uses the customer's ACTUAL raw inbound messages (never LLM-rewritten normalized_text) across ALL items.
                    $qtySvc = app(\App\Services\Ai\QuantityResolverService::class);
                    $clarificationHit = null;
                    foreach (['items', 'add_items'] as $listKey) {
                        if (! empty($args[$listKey]) && is_array($args[$listKey])) {
                            foreach ($args[$listKey] as $iIdx => $itemRow) {
                                if (! is_array($itemRow) || empty($itemRow['product_id'])) {
                                    continue;
                                }
                                $cProd = \App\Models\Product::where('business_id', $biz)->find((int) $itemRow['product_id']);
                                if ($cProd && $cProd->effectiveUnitsPerPack() > 1.0 && in_array($cProd->effectiveSaleType(), ['pack', 'combo', 'set'], true)) {
                                    $pQty = max(1, (int) ($itemRow['quantity'] ?? $itemRow['qty'] ?? 1));
                                    $qCheck = $qtySvc->resolveOrderQuantityForConversation($cProd, $pQty, $conversation, null, null, count($args[$listKey]) > 1);
                                    if ($qCheck['status'] === 'resolved' && ! empty($qCheck['order_qty'])) {
                                        $args[$listKey][$iIdx]['quantity'] = (int) $qCheck['order_qty'];
                                        unset($args[$listKey][$iIdx]['qty']);
                                    } elseif ($qCheck['status'] === 'clarification_needed') {
                                        $clarificationHit = $qCheck;
                                        break 2;
                                    }
                                }
                            }
                        }
                    }
                    if ($clarificationHit === null && ! empty($args['product_id'])) {
                        $cProd = \App\Models\Product::where('business_id', $biz)->find((int) $args['product_id']);
                        if ($cProd && $cProd->effectiveUnitsPerPack() > 1.0 && in_array($cProd->effectiveSaleType(), ['pack', 'combo', 'set'], true)) {
                            $pQty = max(1, (int) ($args['quantity'] ?? $args['qty'] ?? 1));
                            $qCheck = $qtySvc->resolveOrderQuantityForConversation($cProd, $pQty, $conversation);
                            if ($qCheck['status'] === 'resolved' && ! empty($qCheck['order_qty'])) {
                                $args['quantity'] = (int) $qCheck['order_qty'];
                                unset($args['qty']);
                            } elseif ($qCheck['status'] === 'clarification_needed') {
                                $clarificationHit = $qCheck;
                            }
                        }
                    }
                    if ($clarificationHit !== null) {
                        $toolTraces[] = [
                            'tool' => 'CreateOrderDraftTool',
                            'ok' => true,
                            'args' => $args,
                            'result' => [
                                'status' => 'quantity_clarification_needed',
                                'reason' => $clarificationHit['reason'],
                                'message_bn' => $clarificationHit['message_bn'],
                                'meta' => $clarificationHit['meta'] ?? [],
                            ],
                            'error' => null,
                            'duration_ms' => 1,
                        ];
                        $toolCallsMade++;

                        continue;
                    }
                    // Safety guard: NEVER allow bare `confirmed: true` to silently create an order from guessed
                    // older products when NO open order draft exists AND the current turn did not explicitly
                    // mention any product (prevents wrong-item orders like OB325 with Blue Panjabi instead of T-Shirt).
                    $hasCurrentTurnProductMatch = ! empty($understanding['resolved_product_id'])
                        || ! empty($understanding['candidate_product_ids']);
                    $wantsConfirm = (bool) ($args['confirmed'] ?? $args['confirm'] ?? false);
                    if ($wantsConfirm && ! $hasSavedDraftCart && ! $hasCurrentTurnProductMatch) {
                        $args['confirmed'] = false;
                        unset($args['confirm']);
                    }
                    // Repeated Confirmation Loop Fix (Step 6): when conversation is ALREADY in AWAITING_CONFIRMATION
                    // with a complete draft and customer sends an explicit confirmation ("হ্যাঁ", "জি", "কনফার্ম",
                    // "হ্যাঁ ভাইয়া পাঠিয়ে দেন", "ok", "confirm") without CHANGING quantity/items, enforce confirmed=true
                    // using the ACTUAL raw customer message (never LLM-paraphrased normalized_text)!
                    $curState = app(\App\Services\Ai\ConversationStateMachine::class)->current($conversation);
                    $savedDraft = is_array(($conversation->state_data ?? [])['ai_order_draft'] ?? null) ? ($conversation->state_data ?? [])['ai_order_draft'] : [];
                    $draftComplete = ! empty($savedDraft['items'])
                        && ! empty($savedDraft['customer_name'])
                        && ! empty($savedDraft['customer_phone'])
                        && ! empty($savedDraft['customer_address']);
                    $latestRawIn = (string) (\App\Models\ChatMessage::where('business_id', $biz)
                        ->where('conversation_id', $conversation->id)
                        ->where('direction', 'in')
                        ->where('sender', 'customer')
                        ->orderByDesc('id')
                        ->value('body') ?? '');
                    $confirmProbe = mb_strtolower(trim($latestRawIn !== '' ? $latestRawIn : (string) ($understanding['normalized_text'] ?? '')), 'UTF-8');
                    $isExplicitConfirm = (bool) preg_match('/^(?:(?:হ্যাঁ|হ্যা|জি|জ্বি|জ্বী|ওকে|ঠিক\s*আছে|ok|okay|yes|ji|ha|haa)[\s,।!]*)?(?:(?:ভাইয়া|ভাইয়া|ভাই|আপু|আপা)[\s,।!]*)?(?:হ্যাঁ|হ্যা|জি|জ্বি|জ্বী|ওকে|ঠিক\s*আছে|কনফার্ম|কনফার্ম\s*(?:করেন|করুন|করে\s*দেন|করে\s*দিন)|অর্ডার\s*(?:করেন|করুন|কনফার্ম|দিন|দেন)|পাঠিয়ে\s*(?:দেন|দিন)|পাঠিয়ে\s*(?:দেন|দিন)|করে\s*দিন|করে\s*দেন|দিন|দেন|yes|ok|okay|confirm|confirmed|ji|ha|haa|thik\s*ache|thik\s*ase|confirm\s*koren|confirm\s*korun|order\s*confirm|pathiye\s*den)[!।.,\s]*$/iu', $confirmProbe);
                    $savedFirstQty = (int) (($savedDraft['items'][0]['quantity'] ?? 1));
                    $qtyActuallyChanged = isset($args['quantity']) && is_numeric($args['quantity']) && (int) $args['quantity'] !== $savedFirstQty;
                    $hasNewQtyOrItems = $qtyActuallyChanged || ! empty($args['add_items']) || ! empty($args['remove_product_id']);
                    if (! $wantsConfirm && $curState === \App\Services\Ai\ConversationStateMachine::AWAITING_CONFIRMATION && $draftComplete && $isExplicitConfirm && ! $hasNewQtyOrItems) {
                        $args['confirmed'] = true;
                    }
                    if (empty($args['customer_phone']) && empty($args['phone']) && empty($args['mobile']) && ! empty($entities['phone'])) {
                        $args['customer_phone'] = (string) $entities['phone'];
                    }
                    if (empty($args['customer_address']) && empty($args['address']) && empty($args['delivery_address'])) {
                        $entAddr = trim((string) ($entities['address'] ?? $entities['area'] ?? ''));
                        if ($entAddr !== '') {
                            $args['customer_address'] = $entAddr;
                        }
                    }
                    // Respect explicit "notun order / ager ta na / separate order / do not add to OB..." intent deterministically
                    $normU = mb_strtolower((string) ($understanding['normalized_text'] ?? ''), 'UTF-8');
                    if (
                        ! isset($args['separate_new_order'])
                        && preg_match('/\b(notun\s+order|alada\s+order|new\s+order|separate\s+order|ager\s*ta\s*na|sathe\s+add\s+na|add\s+na|not\s+(?:the\s+)?(?:previous|old|earlier)|don\'?t\s+add|do\s+not\s+add)\b|নতুন\s*অর্ডার|আলাদা\s*অর্ডার|আগের\s*(?:টার|অর্ডারের)\s*সাথে\s*না/iu', $normU)
                    ) {
                        $args['separate_new_order'] = true;
                    }
                }
                $trace = $this->tools->execute($toolName, $biz, $args);
                $toolTraces[] = $trace;
                $toolCallsMade++;

                // Break repetitive identical-tool rejection loops (e.g. CreateOrderDraftTool:no_purchase_intent x2)
                $resStatus = is_array($trace['result'] ?? null) ? (string) ($trace['result']['status'] ?? '') : (string) ($trace['error'] ?? '');
                if (in_array($resStatus, ['no_purchase_intent', 'error', 'tool_not_whitelisted'], true) || ! ($trace['ok'] ?? true)) {
                    $sig = $toolName.':'.$resStatus;
                    if ($sig === $lastRejectSig) {
                        $consecutiveRejectCount++;
                        if ($consecutiveRejectCount >= 2) {
                            AiLog::warning('reply_generator_repeated_tool_rejection', [
                                'business_id' => $biz,
                                'conversation_id' => $conversation->id,
                                'tool' => $toolName,
                                'status' => $resStatus,
                            ]);

                            return $this->safeRecoverOrFail(
                                $conversation,
                                $toolTraces,
                                $promptVersion->id,
                                $modelUsed,
                                $totalIn,
                                $totalOut,
                                $totalUsd,
                                $totalBdt,
                                $totalLatency,
                                'repeated_tool_rejection:'.$resStatus,
                            );
                        }
                    } else {
                        $lastRejectSig = $sig;
                        $consecutiveRejectCount = 1;
                    }
                } else {
                    $lastRejectSig = null;
                    $consecutiveRejectCount = 0;
                }

                continue;
            }

            // Final reply branch — STRICTLY NEVER fall back to raw $res->text when JSON has no text or looks like tool JSON!
            if ($json !== null) {
                $text = trim((string) ($json['text'] ?? ''));
                if ($text === '') {
                    AiLog::warning('reply_generator_missing_text_in_json', [
                        'business_id' => $biz,
                        'conversation_id' => $conversation->id,
                        'action' => (string) ($json['action'] ?? ''),
                    ]);

                    return $this->safeRecoverOrFail(
                        $conversation,
                        $toolTraces,
                        $promptVersion->id,
                        $modelUsed,
                        $totalIn,
                        $totalOut,
                        $totalUsd,
                        $totalBdt,
                        $totalLatency,
                        'missing_reply_text_in_json',
                    );
                }
            } else {
                $rawText = trim((string) $res->text);
                if (($rawLeak = ToolLeakGuard::detect($rawText)) !== null) {
                    AiLog::warning('reply_generator_raw_json_blocked', [
                        'business_id' => $biz,
                        'conversation_id' => $conversation->id,
                        'reason' => $rawLeak,
                    ]);

                    return $this->safeRecoverOrFail(
                        $conversation,
                        $toolTraces,
                        $promptVersion->id,
                        $modelUsed,
                        $totalIn,
                        $totalOut,
                        $totalUsd,
                        $totalBdt,
                        $totalLatency,
                        'raw_tool_json_blocked:'.$rawLeak,
                    );
                }
                $text = $rawText;
            }
            $text = $this->stripMarkdownArtifacts($text);

            // Final check on extracted text: NEVER allow tool names / JSON keys / raw JSON objects to escape ReplyGenerator.
            if (($textLeak = ToolLeakGuard::detect($text)) !== null) {
                AiLog::warning('reply_generator_tool_leak_in_text_blocked', [
                    'business_id' => $biz,
                    'conversation_id' => $conversation->id,
                    'reason' => $textLeak,
                ]);

                return $this->safeRecoverOrFail(
                    $conversation,
                    $toolTraces,
                    $promptVersion->id,
                    $modelUsed,
                    $totalIn,
                    $totalOut,
                    $totalUsd,
                    $totalBdt,
                    $totalLatency,
                    'tool_leak_in_reply_text:'.$textLeak,
                );
            }

            // Step 1.1 (OB325 deterministic breakdown): whenever LookupOrderStatusTool returned
            // order rows with items AND the customer asked for an itemized breakdown or challenged
            // an item ("ei product ta to chai nai"), compose the breakdown deterministically from
            // exact DB order_items so the LLM can never swap or drop a product.
            $custText = (string) ($understanding['normalized_text'] ?? '');
            if (\App\Services\Ai\OrderBreakdownFormatter::isBreakdownOrChallenge($custText)) {
                $lookupOrders = [];
                foreach ($toolTraces as $tr) {
                    if (($tr['tool'] ?? '') === 'LookupOrderStatusTool' && ! empty($tr['result']['orders'])) {
                        foreach ((array) $tr['result']['orders'] as $ordRow) {
                            if (! empty($ordRow['items']) && is_array($ordRow['items'])) {
                                $lookupOrders[] = $ordRow;
                            }
                        }
                    }
                }
                if ($lookupOrders !== []) {
                    $isChallenge = \App\Services\Ai\OrderBreakdownFormatter::isChallengeText($custText);
                    $text = \App\Services\Ai\OrderBreakdownFormatter::formatOrders($lookupOrders, 'bn', $isChallenge);
                }
            }

            $quickReplies = $this->sanitizeQuickReplies(
                $json !== null ? (array) ($json['quick_replies'] ?? []) : [],
                (string) ($conversation->channel ?: 'facebook'),
            );

            $usedNeg = ($json !== null && is_array($json['used_negotiation_offer'] ?? null))
                ? $json['used_negotiation_offer']
                : null;

            return [
                'ok' => $text !== '',
                'text' => $text,
                'quick_replies' => $quickReplies,
                'used_negotiation_offer' => $usedNeg,
                'tool_traces' => $toolTraces,
                'prompt_version_id' => $promptVersion->id,
                'model' => $modelUsed,
                'input_tokens' => $totalIn,
                'output_tokens' => $totalOut,
                'cost_usd' => round($totalUsd, 6),
                'cost_bdt' => round($totalBdt, 4),
                'latency_ms' => $totalLatency,
                'error' => $text === '' ? 'empty_reply_text' : null,
            ];
        }

        return [
            'ok' => false,
            'text' => '',
            'quick_replies' => [],
            'used_negotiation_offer' => null,
            'tool_traces' => $toolTraces,
            'prompt_version_id' => $promptVersion->id,
            'model' => $modelUsed,
            'input_tokens' => $totalIn,
            'output_tokens' => $totalOut,
            'cost_usd' => round($totalUsd, 6),
            'cost_bdt' => round($totalBdt, 4),
            'latency_ms' => $totalLatency,
            'error' => 'max_tool_calls_exceeded',
        ];
    }

    /** @param array<string, mixed> $understanding */
    private function selectTaskSlot(array $understanding): string
    {
        $intents = (array) ($understanding['intents'] ?? []);
        $complex = ['bargain', 'place_order', 'modify_order', 'cancel_order', 'competitor', 'bot_question', 'objection', 'alternative'];
        if (count($intents) >= 2 || array_intersect($intents, $complex) !== []) {
            return 'heavy';
        }

        return 'light';
    }

    /**
     * @param  array<string, mixed>  $understanding
     * @param  array<string, mixed>  $retrieval
     * @param  list<array<string, mixed>>  $toolTraces
     */
    private function assemblePrompt(
        string $contextPrompt,
        array $understanding,
        array $retrieval,
        array $toolTraces,
        ?string $critique,
        Conversation $conversation,
    ): string {
        $chunksText = [];
        foreach ((array) ($retrieval['chunks'] ?? []) as $c) {
            $chunksText[] = "[{$c['source_type']}] {$c['title']}: ".mb_substr((string) ($c['content'] ?? ''), 0, 400, 'UTF-8');
        }
        $kbBlock = $chunksText !== [] ? implode("\n", $chunksText) : 'None retrieved.';

        $guidanceLines = [];
        foreach ((array) ($retrieval['brain_rules']['guidance_rules'] ?? []) as $gr) {
            $tpl = trim((string) ($gr['reply_template'] ?? ''));
            $guidanceLines[] = sprintf(
                '- [%s | action=%s] %s%s',
                (string) ($gr['trigger_type'] ?? 'rule'),
                (string) ($gr['action'] ?? 'answer'),
                (string) ($gr['name'] ?? ''),
                $tpl !== '' ? ' -> '.$tpl : ''
            );
        }
        $brainRuleBlock = $guidanceLines !== []
            ? "\n\n[APPLIED BRAIN RULES GUIDANCE]\n".implode("\n", $guidanceLines)
            : '';

        $toolBlock = $toolTraces !== []
            ? (string) json_encode($toolTraces, JSON_UNESCAPED_UNICODE)
            : 'No live tool outputs yet.';

        // Platform Business Rule: ALWAYS reply in natural Bengali script (বাংলা), even if customer writes in English ("Hi", "Price?") or Banglish!
        $targetLang = 'bn';
        $banglaRule = 'MANDATORY LANGUAGE RULE: ALWAYS write the entire customer reply in natural, polite Bengali script (বাংলা) — even if the customer wrote in English (e.g. "Hi", "Hello", "Price?", "How much?") or Banglish! NEVER reply in English or Romanized Banglish (keep only product codes/invoice IDs as-is).';
        $botNote = in_array('bot_question', (array) ($understanding['intents'] ?? []), true)
            || in_array('bot_question', (array) ($understanding['risk_flags'] ?? []), true)
            ? "\n[BOT TRANSPARENCY REQUIRED] Customer explicitly asked if you are a bot/AI. Answer honestly in Bengali (বাংলা) that you are the shop's automated assistant and offer to connect a human representative."
            : '';

        // Detect when LookupOrderStatusTool returned order(s) with items and customer wants itemized breakdown / table
        $hasOrderLookupWithItems = false;
        foreach ($toolTraces as $tr) {
            if (($tr['tool'] ?? '') === 'LookupOrderStatusTool' && ! empty($tr['result']['orders'])) {
                foreach ((array) $tr['result']['orders'] as $ordRow) {
                    if (! empty($ordRow['items'])) {
                        $hasOrderLookupWithItems = true;
                        break 2;
                    }
                }
            }
        }
        $normU = mb_strtolower((string) ($understanding['normalized_text'] ?? ''), 'UTF-8');
        $wantsItemBreakdown = $hasOrderLookupWithItems && (bool) preg_match(
            '/\b(item|items|breakdown|table|alada|onujayi|prottek|sob\s+order|all\s+order|unit\s+price|quantity|details|list)\b|আইটেম|আলাদা|তালিকা|বিস্তারিত/iu',
            $normU
        );

        $lengthInstruction = $wantsItemBreakdown
            ? "Target language: bn (Bengali script / বাংলা ONLY). {$banglaRule} Channel: {$conversation->channel}. DETAILED ITEMIZED BREAKDOWN REQUIRED: Use a compact 1-line-per-invoice plain format (NO markdown bold/headers). You MUST include EVERY SINGLE invoice returned by LookupOrderStatusTool (do NOT stop after 2 invoices!) with its exact item name(s), qty, unit price (or discounted effective_unit_price), delivery charge, grand total, and status. NEVER drop any invoice or item name! NEVER mention being an automated assistant or offer a human representative."
            : "Target language: bn (Bengali script / বাংলা ONLY). {$banglaRule} Channel: {$conversation->channel}. Keep reply to 1-3 short plain sentences, at most 1 question, no markdown, at most 1 emoji. Answer directly without mentioning automated assistant or offering a human representative.";

        $critiqueBlock = $critique !== null && trim($critique) !== ''
            ? "\n\n[VALIDATOR CRITIQUE — FIX EVERY ISSUE BELOW]\n{$critique}"
            : '';

        // Phase 4 Sales Agent contextual hint (greeting discovery / remembered preferences / objections)
        $salesHints = [];
        $uIntents = (array) ($understanding['intents'] ?? []);
        $salesMem = app(\App\Services\Ai\ConversationStateMachine::class)->getSalesMemory($conversation);
        if (in_array('greeting', $uIntents, true) && count($uIntents) <= 2 && empty($understanding['resolved_product_id'])) {
            $salesHints[] = 'PROACTIVE GREETING: Do NOT just say "কীভাবে সাহায্য করতে পারি?". Greet warmly in natural Bengali, briefly reference THIS seller\'s verified collection from [LIVE TOOL OUTPUTS], and ask ONE friendly discovery question (e.g. for themselves or a gift, or preferred style/color/budget).';
        }
        $knownPrefs = array_filter([
            $salesMem['product_preference'] ? 'category/product='.$salesMem['product_preference'] : null,
            $salesMem['design_style'] ? 'style='.$salesMem['design_style'] : null,
            $salesMem['color'] ? 'color='.$salesMem['color'] : null,
            $salesMem['size'] ? 'size='.$salesMem['size'] : null,
            $salesMem['budget'] ? 'budget='.$salesMem['budget'].' BDT' : null,
            $salesMem['intended_use'] ? 'use='.$salesMem['intended_use'] : null,
        ]);
        if ($knownPrefs !== []) {
            $salesHints[] = 'REMEMBERED CUSTOMER PREFERENCES (DO NOT RE-ASK): '.implode(', ', $knownPrefs).'. Stage: '.$salesMem['sales_stage'].'.';
        }
        if (count($salesMem['compared_product_ids']) >= 2) {
            $salesHints[] = 'PRODUCTS BEING COMPARED (use ONLY live tool prices/stock, NEVER stale memory): '.implode(', ', $salesMem['compared_product_ids']).'.';
        }
        if ($salesMem['rejected_product_ids'] !== []) {
            $salesHints[] = 'REJECTED PRODUCT IDS (DO NOT RE-SUGGEST): '.implode(', ', $salesMem['rejected_product_ids']).'.';
        }
        if ($salesMem['objections'] !== []) {
            $salesHints[] = 'CUSTOMER OBJECTIONS TO ADDRESS TRUTHFULLY (ZERO fake urgency/scarcity/reviews/discounts): '.implode(', ', $salesMem['objections']).'.';
        }
        $salesBlock = $salesHints !== []
            ? "\n\n[SALES AGENT GUIDANCE]\n".implode("\n", $salesHints)
            : '';

        return $contextPrompt
            ."\n\n[UNDERSTANDING OUTPUT]\n"
            .json_encode($understanding, JSON_UNESCAPED_UNICODE)
            ."\n\n[RETRIEVED KNOWLEDGE & POLICIES]\n{$kbBlock}"
            .$brainRuleBlock
            .$salesBlock
            ."\n\n[LIVE TOOL OUTPUTS]\n{$toolBlock}"
            ."\n\n[WHITELISTED TOOLS AVAILABLE]\n"
            .implode(', ', $this->tools->whitelistedNames())
            ."\n\n[OUTPUT REQUIREMENT]\n"
            .$lengthInstruction
            .$botNote
            .$critiqueBlock;
    }

    /**
     * Enforce Zernio per-platform quick-reply limits (verified in docs/PHASE4_NOTES.md):
     * facebook/instagram <= 13, whatsapp <= 3, title <= 20 chars.
     *
     * @param  array<int, mixed>  $raw
     * @return list<array{title: string, payload: string}>
     */
    private function sanitizeQuickReplies(array $raw, string $channel): array
    {
        $max = match ($channel) {
            'facebook', 'instagram' => 13,
            'whatsapp' => 3,
            default => 0,
        };
        if ($max === 0 || $raw === []) {
            return [];
        }

        $clean = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $payload = trim((string) ($item['payload'] ?? strtoupper(preg_replace('/[^a-zA-Z0-9_]/', '_', $title) ?? 'OPT')));
            $clean[] = [
                'title' => mb_substr($title, 0, 20, 'UTF-8'),
                'payload' => substr($payload, 0, 64),
            ];
            if (count($clean) >= $max) {
                break;
            }
        }

        return $clean;
    }

    private function stripMarkdownArtifacts(string $text): string
    {
        $text = (string) preg_replace('/```[a-z]*\s*|\s*```/i', '', $text);
        $text = str_replace(['**', '__', '###', '##'], '', $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /**
     * When the LLM leaks raw tool JSON, omits `text`, or hits MAX_TOOL_CALLS:
     *  - If a real order was already created (`order_created`) or a verified draft summary
     *    (`awaiting_confirmation`) exists in `$toolTraces`, return a deterministic Bengali reply
     *    built strictly from server tool outputs (NEVER raw JSON, NEVER fake confirmation).
     *  - Otherwise return `ok: false` with empty text so the orchestrator routes safely to
     *    the deterministic FallbackResponder + Handoff ladder.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array<string, mixed>
     */
    private function safeRecoverOrFail(
        Conversation $conversation,
        array $toolTraces,
        int $promptVersionId,
        string $modelUsed,
        int $totalIn,
        int $totalOut,
        float $totalUsd,
        float $totalBdt,
        int $totalLatency,
        string $errorCode,
    ): array {
        $safe = ToolLeakGuard::safeFallbackReply($conversation, $toolTraces);
        if (! $safe['needs_handoff'] && $safe['text'] !== '') {
            return [
                'ok' => true,
                'text' => $safe['text'],
                'quick_replies' => [],
                'used_negotiation_offer' => null,
                'tool_traces' => $toolTraces,
                'prompt_version_id' => $promptVersionId,
                'model' => $modelUsed,
                'input_tokens' => $totalIn,
                'output_tokens' => $totalOut,
                'cost_usd' => round($totalUsd, 6),
                'cost_bdt' => round($totalBdt, 4),
                'latency_ms' => $totalLatency,
                'error' => null,
            ];
        }

        return [
            'ok' => false,
            'text' => '',
            'quick_replies' => [],
            'used_negotiation_offer' => null,
            'tool_traces' => $toolTraces,
            'prompt_version_id' => $promptVersionId,
            'model' => $modelUsed,
            'input_tokens' => $totalIn,
            'output_tokens' => $totalOut,
            'cost_usd' => round($totalUsd, 6),
            'cost_bdt' => round($totalBdt, 4),
            'latency_ms' => $totalLatency,
            'error' => $errorCode,
        ];
    }
}
