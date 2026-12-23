<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Conversation;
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
                'model' => $res->model,
                'fallback_used' => $res->fallbackUsed,
                'status' => $res->ok ? 'ok' : 'failed',
                'error_reason' => $res->errorReason,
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

            $json = is_array($res->json) ? $res->json : null;

            // Tool-call branch (strictly bounded to MAX_TOOL_CALLS = 5 and whitelist-only)
            if ($json !== null && ($json['action'] ?? '') === 'call_tool' && $toolCallsMade < self::MAX_TOOL_CALLS) {
                $toolName = trim((string) ($json['tool'] ?? ''));
                $args = is_array($json['args'] ?? null) ? $json['args'] : [];
                // Always bind conversation_id for conversation-aware tools
                if (in_array($toolName, ['QuoteNegotiationTool', 'LookupOrderStatusTool', 'CreateOrderDraftTool', 'UpdateOrderDetailsTool', 'EscalateToHumanTool'], true)) {
                    $args['conversation_id'] = $conversation->id;
                }
                if ($toolName === 'UpdateOrderDetailsTool') {
                    $entities = is_array($understanding['entities'] ?? null) ? $understanding['entities'] : [];
                    if (empty($args['invoice_no']) && empty($args['order_id']) && ! empty($entities['order_id'])) {
                        $args['invoice_no'] = (string) $entities['order_id'];
                    }
                    if (empty($args['customer_phone']) && empty($args['phone']) && empty($args['new_phone']) && ! empty($entities['phone'])) {
                        $args['customer_phone'] = (string) $entities['phone'];
                    }
                    if (empty($args['customer_address']) && empty($args['address']) && empty($args['new_address']) && ! empty($entities['address'])) {
                        $args['customer_address'] = (string) $entities['address'];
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

                continue;
            }

            // Final reply branch
            $text = $json !== null
                ? trim((string) ($json['text'] ?? $res->text))
                : trim($res->text);
            $text = $this->stripMarkdownArtifacts($text);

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
                    $targetLang = (string) ($understanding['language'] ?? 'banglish');
                    $isChallenge = \App\Services\Ai\OrderBreakdownFormatter::isChallengeText($custText);
                    $text = \App\Services\Ai\OrderBreakdownFormatter::formatOrders($lookupOrders, $targetLang, $isChallenge);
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
        $complex = ['bargain', 'place_order', 'modify_order', 'cancel_order', 'competitor', 'bot_question'];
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

        $toolBlock = $toolTraces !== []
            ? (string) json_encode($toolTraces, JSON_UNESCAPED_UNICODE)
            : 'No live tool outputs yet.';

        $targetLang = (string) ($understanding['language'] ?? 'banglish');
        $botNote = in_array('bot_question', (array) ($understanding['intents'] ?? []), true)
            || in_array('bot_question', (array) ($understanding['risk_flags'] ?? []), true)
            ? "\n[BOT TRANSPARENCY REQUIRED] Customer explicitly asked if you are a bot/AI. Answer honestly that you are the shop's automated assistant and offer to connect a human representative."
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
            ? "Target language: {$targetLang}. Channel: {$conversation->channel}. DETAILED ITEMIZED BREAKDOWN REQUIRED: Use a compact 1-line-per-invoice plain format (NO markdown bold/headers). You MUST include EVERY SINGLE invoice returned by LookupOrderStatusTool (do NOT stop after 2 invoices!) with its exact item name(s), qty, unit price (or discounted effective_unit_price), delivery charge, grand total, and status. NEVER drop any invoice or item name! NEVER mention being an automated assistant or offer a human representative."
            : "Target language: {$targetLang}. Channel: {$conversation->channel}. Keep reply to 1-3 short plain sentences, at most 1 question, no markdown, at most 1 emoji. Answer directly without mentioning automated assistant or offering a human representative.";

        $critiqueBlock = $critique !== null && trim($critique) !== ''
            ? "\n\n[VALIDATOR CRITIQUE — FIX EVERY ISSUE BELOW]\n{$critique}"
            : '';

        return $contextPrompt
            ."\n\n[UNDERSTANDING OUTPUT]\n"
            .json_encode($understanding, JSON_UNESCAPED_UNICODE)
            ."\n\n[RETRIEVED KNOWLEDGE & POLICIES]\n{$kbBlock}"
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
}
