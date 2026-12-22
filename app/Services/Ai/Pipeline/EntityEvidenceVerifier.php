<?php

namespace App\Services\Ai\Pipeline;

/**
 * Phase 4 Part A4 — Evidence-backed entity verifier.
 *
 * Every extracted entity (color, size, quantity, phone, address, area,
 * order_id, budget) MUST be backed by a verbatim quote appearing in a
 * customer message of this conversation. Any entity invented from product
 * defaults or model hallucination (e.g. color="blue" in "cotton panjbi dam kto")
 * is dropped immediately.
 */
class EntityEvidenceVerifier
{
    /** @var array<string, list<string>> */
    private const COLOR_EQUIVALENTS = [
        'white' => ['white', 'sada', 'সাদা', 'অফ হোয়াইট', 'off white', 'cream'],
        'black' => ['black', 'kalo', 'কালো', 'ব্ল্যাক'],
        'blue' => ['blue', 'nil', 'নীল', 'ব্লু', 'navy', 'নেভি', 'sky', 'আকাশি'],
        'navy' => ['navy', 'নেভি', 'navy blue'],
        'red' => ['red', 'lal', 'লাল', 'রেড', 'maroon', 'মেরুন'],
        'green' => ['green', 'sobuj', 'সবুজ', 'গ্রিন', 'olive', 'অলিভ'],
        'yellow' => ['yellow', 'holud', 'হলুদ', 'mustard'],
        'pink' => ['pink', 'golapi', 'গোলাপি', 'পিঙ্ক'],
        'brown' => ['brown', 'badami', 'বাদামি', 'chocolate'],
        'grey' => ['grey', 'gray', 'ash', 'অ্যাশ', 'ধূসর'],
        'purple' => ['purple', 'beguni', 'বেগুনি', 'violet'],
        'orange' => ['orange', 'komola', 'কমলা'],
    ];

    /**
     * Verify all extracted entities against customer message history.
     *
     * @param  array<string, mixed>  $entities
     * @param  list<string>  $customerMessages  Verbatim customer message texts in this conversation
     * @return array{
     *     entities: array<string, mixed>,
     *     evidence: array<string, string>,
     *     dropped: list<string>
     * }
     */
    public function verify(array $entities, array $customerMessages): array
    {
        $bnDigits = (array) config('ai_banglish.bengali_digits', []);
        $corpusList = [];
        foreach ($customerMessages as $m) {
            $raw = trim((string) $m);
            if ($raw === '') {
                continue;
            }
            $corpusList[] = $raw;
            $ascii = strtr($raw, $bnDigits);
            if ($ascii !== $raw) {
                $corpusList[] = $ascii;
            }
        }

        $joinedRaw = implode("\n", $corpusList);
        $joinedLower = mb_strtolower($joinedRaw, 'UTF-8');
        $joinedDigitsOnly = preg_replace('/\D+/', '', $joinedRaw) ?? '';

        $verified = [];
        $evidence = [];
        $dropped = [];

        foreach (UnderstandingService::ENTITY_KEYS as $key) {
            $val = $entities[$key] ?? null;
            if ($val === null || $val === '') {
                $verified[$key] = null;

                continue;
            }

            $quote = $this->findEvidence($key, $val, $joinedRaw, $joinedLower, $joinedDigitsOnly);
            if ($quote !== null) {
                $verified[$key] = $val;
                $evidence[$key] = $quote;
            } else {
                $verified[$key] = null;
                $dropped[] = $key;
            }
        }

        return [
            'entities' => $verified,
            'evidence' => $evidence,
            'dropped' => $dropped,
        ];
    }

    private function findEvidence(
        string $key,
        mixed $value,
        string $joinedRaw,
        string $joinedLower,
        string $joinedDigitsOnly,
    ): ?string {
        $str = trim((string) $value);
        if ($str === '' || $joinedLower === '') {
            return null;
        }
        $lower = mb_strtolower($str, 'UTF-8');

        // 1. Phone: exact digits (normalized 01XXXXXXXXX or stripped punctuation) must appear in customer text.
        if ($key === 'phone') {
            $digits = preg_replace('/\D+/', '', $str) ?? '';
            if (strlen($digits) >= 10) {
                $last10 = substr($digits, -10);
                if (str_contains($joinedDigitsOnly, $last10)) {
                    return $str;
                }
            }

            return null;
        }

        // 2. Quantity / Budget: exact number (or Bangla number word for 1-5) must appear.
        if ($key === 'quantity' || $key === 'budget') {
            $num = preg_replace('/[^\d.]/', '', $str) ?? '';
            if ($num !== '' && preg_match('/(?<!\d)'.preg_quote($num, '/').'(?!\d)/u', $joinedLower)) {
                return $num;
            }
            if ($key === 'quantity') {
                $wordMap = [
                    '1' => ['একটা', 'একটি', 'ekta', 'ekti', 'one'],
                    '2' => ['দুইটা', 'দুটি', 'duita', 'duta', 'two'],
                    '3' => ['তিনটা', 'তিনটি', 'tinta', 'three'],
                    '4' => ['চারটা', 'চারটি', 'charta', 'four'],
                    '5' => ['পাঁচটা', 'pachta', 'five'],
                ];
                foreach ($wordMap[$num] ?? [] as $w) {
                    if (str_contains($joinedLower, $w)) {
                        return $w;
                    }
                }
            }

            return null;
        }

        // 3. Color: verbatim color word or explicit Bangla/Banglish equivalent must appear as a whole word.
        if ($key === 'color') {
            $candidates = self::COLOR_EQUIVALENTS[$lower] ?? [$lower];
            foreach ($candidates as $cand) {
                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($cand, '/').'(?![\p{L}\p{N}])/iu', $joinedRaw, $m)) {
                    return $m[0];
                }
            }

            return null;
        }

        // 4. Size: must appear as a standalone token (e.g. M, L, XL, XXL, 40, 42) so "l" inside "cotton" never false-matches!
        if ($key === 'size') {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($lower, '/').'(?![\p{L}\p{N}])/iu', $joinedRaw, $m)) {
                return $m[0];
            }

            return null;
        }

        // 5. Order ID: exact token substring must appear verbatim.
        if ($key === 'order_id') {
            if (str_contains($joinedLower, $lower)) {
                return $str;
            }

            return null;
        }

        // 6. Address / Area: direct substring OR >= 60% of significant tokens appear verbatim in customer text.
        if (str_contains($joinedLower, $lower)) {
            return $str;
        }
        $tokens = array_values(array_filter(
            preg_split('/[^\p{L}\p{M}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $t) => mb_strlen($t, 'UTF-8') >= 2
        ));
        if ($tokens === []) {
            return null;
        }
        $matchedTokens = [];
        foreach ($tokens as $tok) {
            if (str_contains($joinedLower, $tok)) {
                $matchedTokens[] = $tok;
            }
        }
        if ((count($matchedTokens) / count($tokens)) >= 0.6) {
            return implode(' ', $matchedTokens);
        }

        return null;
    }
}
