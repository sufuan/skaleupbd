<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Conversation;

/**
 * Defense-in-depth guard against raw LLM tool-call JSON or internal tool names
 * ever leaking into customer-facing replies on ANY channel
 * (Messenger, TikTok, WhatsApp, Instagram).
 */
class ToolLeakGuard
{
    /** Every registered internal AI tool name that must NEVER appear in customer messages. */
    public const ALL_TOOL_NAMES = [
        'CreateOrderDraftTool',
        'UpdateOrderDetailsTool',
        'QuoteNegotiationTool',
        'LookupOrderStatusTool',
        'EscalateToHumanTool',
        'SearchProductsTool',
        'GetProductDetailsTool',
        'CheckStockTool',
        'GetDeliveryInfoTool',
        'GetShopPolicyTool',
    ];

    /**
     * Detect whether a candidate outbound reply contains raw tool-call JSON,
     * internal tool identifiers, or internal JSON schema keys.
     *
     * Returns a short machine-readable reason code when blocked, or null when safe.
     */
    public static function detect(string $text): ?string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        // 1. Explicit `call_tool` keyword
        if (preg_match('/\bcall_tool\b/i', $trimmed)) {
            return 'contains_call_tool';
        }

        // 2. Any internal tool class/registry name
        foreach (self::ALL_TOOL_NAMES as $toolName) {
            if (stripos($trimmed, $toolName) !== false) {
                return 'contains_tool_name:'.$toolName;
            }
        }

        // 3. Internal structured JSON schema keys
        if (preg_match('/"(?:action|args|tool|product_id|customer_phone|customer_address|customer_name|payment_method|confirmed|conversation_id)"\s*:/i', $trimmed)) {
            return 'contains_internal_json_key';
        }

        // 4. Whole reply (with or without markdown ```json fences) is a JSON object `{ ... }`
        $unwrapped = self::stripCodeFences($trimmed);
        if (str_starts_with($unwrapped, '{') && str_ends_with($unwrapped, '}')) {
            return 'raw_json_object';
        }

        // 5. Truncated/malformed JSON starting with `{` that looks like tool/action JSON
        if (str_starts_with($unwrapped, '{') && preg_match('/(?:action|tool|args|call_tool|items|product_id|customer_)/i', $unwrapped)) {
            return 'truncated_tool_json';
        }

        // 6. Embedded JSON object snippet inside prose containing tool/action markers
        if (preg_match('/\{[^{}]*"(?:action|tool|args)"\s*:/is', $trimmed)) {
            return 'embedded_tool_json';
        }

        return null;
    }

    /**
     * Robustly extract a JSON object from an LLM response:
     *  - Unwraps markdown code fences (```json ... ``` or ``` ... ```), even with surrounding prose
     *  - Extracts the first balanced `{ ... }` JSON object when extra text precedes or follows it
     *  - Tolerates trailing commas before `}` / `]`
     *
     * @return array<string, mixed>|null
     */
    public static function extractJsonPayload(string $raw): ?array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }

        // Pass 1: Direct decode
        $decoded = self::decodeLenient($clean);
        if ($decoded !== null) {
            return $decoded;
        }

        // Pass 2: Fenced code block (```json ... ``` or ``` ... ```), even with prose outside
        if (preg_match_all('/```(?:json)?\s*([\s\S]*?)\s*```/i', $clean, $blocks)) {
            foreach ($blocks[1] as $block) {
                $decoded = self::decodeLenient(trim($block));
                if ($decoded !== null) {
                    return $decoded;
                }
            }
        }

        // Pass 3: Balanced brace scan for `{ ... }` inside surrounding prose
        $balanced = self::extractBalancedJsonObject($clean);
        if ($balanced !== null) {
            $decoded = self::decodeLenient($balanced);
            if ($decoded !== null) {
                return $decoded;
            }
        }

        // Pass 4: Outer `{` to last `}` fallback
        $start = strpos($clean, '{');
        $end = strrpos($clean, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = self::decodeLenient(substr($clean, $start, $end - $start + 1));
            if ($decoded !== null) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Build a safe, deterministic Bengali reply when raw tool JSON is blocked or
     * tool call budget is exhausted. NEVER outputs JSON and NEVER fabricates
     * an order confirmation unless CreateOrderDraftTool returned `order_created`
     * with a real database order_id.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array{text: string, needs_handoff: bool}
     */
    public static function safeFallbackReply(Conversation $conversation, array $toolTraces = []): array
    {
        // 1. Check latest CreateOrderDraftTool trace for real DB order_created or awaiting_confirmation
        for ($i = count($toolTraces) - 1; $i >= 0; $i--) {
            $tr = $toolTraces[$i];
            if (($tr['tool'] ?? '') !== 'CreateOrderDraftTool' || ! is_array($tr['result'] ?? null)) {
                continue;
            }
            $res = $tr['result'];
            $status = (string) ($res['status'] ?? '');

            if ($status === 'order_created' && ! empty($res['order_id'])) {
                $inv = trim((string) ($res['invoice_no'] ?? ('#'.$res['order_id'])));
                $total = isset($res['grand_total']) && is_numeric($res['grand_total'])
                    ? (int) round((float) $res['grand_total'])
                    : null;
                $totalPart = $total !== null && $total > 0 ? " মোট বিল {$total} টাকা (ক্যাশ অন ডেলিভারি)।" : '';

                return [
                    'text' => "ধন্যবাদ! আপনার অর্ডারটি সফলভাবে কনফার্ম হয়েছে (অর্ডার নম্বর: {$inv})।{$totalPart} খুব শীঘ্রই পার্সেলটি পাঠানো হবে।",
                    'needs_handoff' => false,
                ];
            }

            if ($status === 'awaiting_confirmation') {
                $total = isset($res['grand_total']) && is_numeric($res['grand_total'])
                    ? (int) round((float) $res['grand_total'])
                    : null;
                $delivery = isset($res['delivery_charge']) && is_numeric($res['delivery_charge'])
                    ? (int) round((float) $res['delivery_charge'])
                    : null;
                $sum = '';
                if ($total !== null && $total > 0) {
                    $delPart = $delivery !== null ? " (ডেলিভারি চার্জ {$delivery} টাকা সহ)" : '';
                    $sum = " মোট {$total} টাকা{$delPart}।";
                }

                return [
                    'text' => "আপনার অর্ডারের তথ্য পেয়েছি।{$sum} অর্ডারটি কি এখন কনফার্ম করব?",
                    'needs_handoff' => false,
                ];
            }
        }

        // 2. Check saved conversation draft (awaiting confirmation)
        $draft = is_array(($conversation->state_data ?? [])['ai_order_draft'] ?? null)
            ? ($conversation->state_data ?? [])['ai_order_draft']
            : [];
        if (! empty($draft['items']) && ! empty($draft['customer_phone']) && ! empty($draft['customer_address'])) {
            return [
                'text' => 'আপনার অর্ডারের তথ্য পেয়েছি। অর্ডারটি কি এখন কনফার্ম করব?',
                'needs_handoff' => false,
            ];
        }

        // 3. Default safe Bengali handoff message
        return [
            'text' => 'একটু অপেক্ষা করুন, আমাদের প্রতিনিধি শীঘ্রই আপনার বিষয়টি দেখে জানাবেন।',
            'needs_handoff' => true,
        ];
    }

    /**
     * Normalize Bengali decomposed nukta characters (য+় -> য়, ড+় -> ড়, ঢ+় -> ঢ়)
     * so Unicode regexes match consistently regardless of IME/LLM encoding.
     */
    public static function normalizeBengaliUnicode(string $text): string
    {
        return str_replace(
            ["\u{09AF}\u{09BC}", "\u{09A1}\u{09BC}", "\u{09A2}\u{09BC}"],
            ["\u{09DF}", "\u{09DC}", "\u{09DD}"],
            $text,
        );
    }

    private static function stripCodeFences(string $text): string
    {
        $s = trim($text);
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $s, $m)) {
            return trim($m[1]);
        }

        return $s;
    }

    /** @return array<string, mixed>|null */
    private static function decodeLenient(string $candidate): ?array
    {
        $decoded = json_decode($candidate, true);
        if (is_array($decoded) && ! array_is_list($decoded)) {
            return $decoded;
        }
        // Tolerate trailing commas before } or ]
        $noTrailing = preg_replace('/,\s*([}\]])/', '$1', $candidate);
        if (is_string($noTrailing) && $noTrailing !== $candidate) {
            $decoded = json_decode($noTrailing, true);
            if (is_array($decoded) && ! array_is_list($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /** Scan for the first syntactically balanced `{ ... }` JSON object, respecting strings/escapes. */
    private static function extractBalancedJsonObject(string $raw): ?string
    {
        $len = strlen($raw);
        $offset = 0;

        while ($offset < $len) {
            $start = strpos($raw, '{', $offset);
            if ($start === false) {
                return null;
            }

            $depth = 0;
            $inString = false;
            $escaped = false;

            for ($i = $start; $i < $len; $i++) {
                $ch = $raw[$i];
                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($ch === '\\') {
                        $escaped = true;
                    } elseif ($ch === '"') {
                        $inString = false;
                    }

                    continue;
                }

                if ($ch === '"') {
                    $inString = true;
                } elseif ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $slice = substr($raw, $start, $i - $start + 1);
                        if (self::decodeLenient($slice) !== null) {
                            return $slice;
                        }
                        break;
                    }
                }
            }

            $offset = $start + 1;
        }

        return null;
    }
}
