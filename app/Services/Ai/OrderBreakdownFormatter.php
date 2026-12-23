<?php

namespace App\Services\Ai;

/**
 * Step 1.1 (OB325 permanent fix): Deterministic order-breakdown formatter & validator.
 *
 * Guarantees that every itemized order breakdown and challenge response is built
 * strictly from the database order_items rows returned by LookupOrderStatusTool —
 * never letting the LLM invent, drop, or swap product names (e.g. swapping
 * T-Shirt Pack with Cotton Panjabi when both cost 1250 BDT).
 */
class OrderBreakdownFormatter
{
    public static function isBreakdownRequest(string $text): bool
    {
        $norm = mb_strtolower(trim($text), 'UTF-8');
        if ($norm === '') {
            return false;
        }

        return (bool) preg_match(
            '/\b(item\s+onujayi|item\s+breakdown|itemized|alada\s+alada|table\s+akare|invoice\s*,\s*item|item\s*,\s*total|prottek\s+item|sob\s+order|all\s+order|breakdown|order\s+details|item\s+list)\b|আইটেম\s*অনুযায়ী|আইটেম|আলাদা\s*আলাদা|বিস্তারিত\s*হিসাব|অর্ডার\s*তালিকা/iu',
            $norm
        );
    }

    public static function isChallengeText(string $text): bool
    {
        $norm = mb_strtolower(trim($text), 'UTF-8');
        if ($norm === '') {
            return false;
        }

        return (bool) preg_match(
            '/\b(chai\s*nai|order\s+kori\s*nai|eta\s+order\s+kori\s*nai|bhul\s+product|bhul\s+item|wrong\s+item|wrong\s+product|product\s+bhul|item\s+bhul|eta\s+to\s+chai\s*nai|ami\s+to\s+.*\s+chai\s*nai|swap\s+hoye|bodole)\b|অর্ডার\s*করিনি|চাই\s*নাই|ভুল\s*প্রোডাক্ট|ভুল\s*আইটেম|বদলে/iu',
            $norm
        );
    }

    public static function isBreakdownOrChallenge(string $text): bool
    {
        return self::isBreakdownRequest($text) || self::isChallengeText($text);
    }

    /**
     * Deterministically format one or more orders from LookupOrderStatusTool rows.
     *
     * @param  list<array<string, mixed>>  $orders
     */
    public static function formatOrders(array $orders, string $language = 'banglish', bool $isChallenge = false): string
    {
        if ($orders === []) {
            return '';
        }

        $lang = in_array($language, ['bn', 'en', 'banglish'], true) ? $language : 'banglish';
        $currency = $lang === 'bn' ? 'টাকা' : 'taka';
        $deliveryWord = $lang === 'bn' ? 'ডেলিভারি' : 'Delivery';
        $discountWord = $lang === 'bn' ? 'ডিসকাউন্ট' : 'Discount';
        $totalWord = $lang === 'bn' ? 'মোট' : 'Total';

        $lines = [];

        if ($isChallenge) {
            $lines[] = match ($lang) {
                'bn' => 'আপনার অর্ডারের ডাটাবেজ রেকর্ড যাচাই করে সঠিক আইটেম তালিকা নিচে দিলাম:',
                'en' => 'I checked your order record in our system. Here is the exact item breakdown:',
                default => 'Apnar order-er database record check kore thik item breakdown niche dilam:',
            };
        } else {
            $lines[] = match ($lang) {
                'bn' => 'আপনার অর্ডারের বিস্তারিত হিসাব:',
                'en' => 'Here is your itemized order breakdown:',
                default => 'Apnar order-er item onujayi hishab:',
            };
        }

        foreach ($orders as $ord) {
            $inv = trim((string) ($ord['invoice_no'] ?? ''));
            $status = trim((string) ($ord['status'] ?? 'Processing'));
            $delivery = self::fmtNum((float) ($ord['delivery_charge'] ?? 0));
            $discount = (float) ($ord['discount'] ?? 0);
            $grandTotal = self::fmtNum((float) ($ord['grand_total'] ?? 0));

            $itemParts = [];
            foreach ((array) ($ord['items'] ?? []) as $it) {
                $name = trim((string) ($it['name'] ?? 'Item'));
                $variant = trim((string) ($it['variant'] ?? ''));
                $qty = max(1, (int) ($it['qty'] ?? 1));
                $effUnit = (float) ($it['effective_unit_price'] ?? $it['unit_price'] ?? 0);
                $lineNet = (float) ($it['line_net'] ?? $it['line_subtotal'] ?? ($effUnit * $qty));

                $label = $variant !== '' ? "{$name} ({$variant})" : $name;
                $itemParts[] = "{$label} x{$qty} (".self::fmtNum($effUnit)." {$currency} = ".self::fmtNum($lineNet)." {$currency})";
            }

            $itemsStr = $itemParts !== [] ? implode(', ', $itemParts) : ($lang === 'bn' ? 'আইটেম পাওয়া যায়নি' : 'No items');
            $discStr = $discount > 0 ? " | {$discountWord}: -".self::fmtNum($discount)." {$currency}" : '';

            $lines[] = "{$inv} ({$status}): {$itemsStr} | {$deliveryWord}: {$delivery} {$currency}{$discStr} | {$totalWord}: {$grandTotal} {$currency}";
        }

        if ($isChallenge) {
            $lines[] = match ($lang) {
                'bn' => 'এতে কোনো আইটেম বদলাতে বা ঠিক করতে চাইলে জানাবেন, আমি এখনই আপডেট করে দিচ্ছি।',
                'en' => 'If any item needs to be corrected or updated before shipping, please let me know and I will fix it right away.',
                default => 'Ete kono item change ba thik korte chaile bolun, ami ekhoni update kore dicchi.',
            };
        }

        return implode("\n", $lines);
    }

    /**
     * Validate a reply against exact LookupOrderStatusTool order rows.
     * Returns list of mismatch descriptions (empty = valid).
     *
     * @param  list<array<string, mixed>>  $orders
     * @return list<string>
     */
    public static function findMismatches(string $replyText, array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        $lower = mb_strtolower($replyText, 'UTF-8');
        $mismatches = [];

        foreach ($orders as $ord) {
            $inv = trim((string) ($ord['invoice_no'] ?? ''));
            if ($inv !== '' && ! str_contains($lower, mb_strtolower($inv, 'UTF-8'))) {
                $mismatches[] = "missing_invoice:{$inv}";
            }

            $total = (float) ($ord['grand_total'] ?? 0);
            if ($total > 0) {
                $totalStr = self::fmtNum($total);
                if (! str_contains($lower, $totalStr)) {
                    $mismatches[] = "missing_total:{$inv}:{$totalStr}";
                }
            }

            foreach ((array) ($ord['items'] ?? []) as $it) {
                $name = trim((string) ($it['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                if (! self::containsItemName($lower, $name)) {
                    $mismatches[] = "missing_item:{$inv}:{$name}";
                }
            }
        }

        return $mismatches;
    }

    private static function containsItemName(string $replyLower, string $itemName): bool
    {
        $nameLower = mb_strtolower($itemName, 'UTF-8');
        if (str_contains($replyLower, $nameLower)) {
            return true;
        }

        // Also match core product name before parenthetical or dash (e.g. "T-Shirt Pack" from "T-Shirt Pack (3 pcs)")
        $base = trim((string) preg_replace('/\s*\([^)]*\)\s*/u', ' ', $nameLower));
        if ($base !== '' && mb_strlen($base, 'UTF-8') >= 4 && str_contains($replyLower, $base)) {
            return true;
        }

        // Require all distinctive tokens (length >= 3) of the item name to appear
        $tokens = preg_split('/[\s\-\(\)]+/u', $base, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $distinctive = array_values(array_filter(
            $tokens,
            fn ($w) => mb_strlen($w, 'UTF-8') >= 3 && ! in_array($w, ['pcs', 'set', 'the', 'and', 'for'], true)
        ));
        if ($distinctive === []) {
            return false;
        }
        foreach ($distinctive as $tok) {
            if (! str_contains($replyLower, $tok)) {
                return false;
            }
        }

        return true;
    }

    private static function fmtNum(float $val): string
    {
        return abs($val - round($val)) < 0.005
            ? (string) (int) round($val)
            : rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
    }
}
