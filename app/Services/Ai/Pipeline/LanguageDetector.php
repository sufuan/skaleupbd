<?php

namespace App\Services\Ai\Pipeline;

/**
 * Phase 4 Part A3 — Deterministic language detector for Bangladesh F-commerce.
 *
 * Overrides LLM language labels whenever the script or Banglish lexicon gives
 * a clear deterministic signal:
 *   - Bangla script dominant -> `bn`
 *   - Mixed Bangla script + substantial Latin -> `mixed`
 *   - Latin letters containing Banglish lexicon tokens (e.g., "dam?", "kto",
 *     "ache", "vai", "panjbi") -> `banglish`
 *   - Plain English Latin text -> `en`
 */
class LanguageDetector
{
    /** @var array<string, true>|null */
    private static ?array $lexiconMap = null;

    public function detect(string $text, ?string $fallback = null): string
    {
        // Strip bracketed system placeholders ([voice_transcript: ...], etc.), URLs, and digits.
        $cleaned = (string) preg_replace('/\[[^\]]+\]/u', ' ', $text);
        $cleaned = (string) preg_replace('/https?:\/\/\S+/iu', ' ', $cleaned);
        $cleaned = trim($cleaned);

        if ($cleaned === '') {
            return $this->validOrDefault($fallback);
        }

        $banglaChars = preg_match_all('/\p{Bengali}/u', $cleaned) ?: 0;
        $latinChars = preg_match_all('/[A-Za-z]/', $cleaned) ?: 0;
        $totalLetters = $banglaChars + $latinChars;

        if ($totalLetters === 0) {
            return $this->validOrDefault($fallback);
        }

        // Case 1: Contains Bangla Unicode script.
        if ($banglaChars > 0) {
            $banglaRatio = $banglaChars / $totalLetters;
            // Pure Bangla or Bangla with a tiny English code/size/SKU (e.g., "কটন পাঞ্জাবি XL দাম কত?") -> bn.
            if ($latinChars <= 3 || $banglaRatio >= 0.70) {
                return 'bn';
            }

            return 'mixed';
        }

        // Case 2: Latin-only text — distinguish Banglish vs English using the maintained lexicon.
        $tokens = preg_split('/[^a-zA-Z]+/', strtolower($cleaned), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return $this->validOrDefault($fallback);
        }

        $lexicon = $this->lexicon();
        $banglishHits = 0;
        foreach ($tokens as $tok) {
            if (isset($lexicon[$tok])) {
                $banglishHits++;

                continue;
            }
            // Collapse stretched repeated characters (e.g., "daaaam" -> "daam"/"dam", "kotoooo" -> "koto", "vaiiiiii" -> "vai").
            $collapsed2 = (string) preg_replace('/([a-z])\1{2,}/', '$1$1', $tok);
            $collapsed1 = (string) preg_replace('/([a-z])\1+/', '$1', $tok);
            if (isset($lexicon[$collapsed2]) || isset($lexicon[$collapsed1])) {
                $banglishHits++;
            }
        }

        if ($banglishHits >= 1) {
            return 'banglish';
        }

        // Proper-noun-only address/location snippets (e.g., "Dhanmondi 27, Dhaka" or "01811223344, Dhaka")
        // contain no English grammar/shopping words; preserve the caller's conversation language fallback!
        $bdLocations = [
            'dhaka', 'dhanmondi', 'mirpur', 'uttara', 'gulshan', 'banani', 'mohammadpur',
            'motijheel', 'chittagong', 'chattogram', 'sylhet', 'rajshahi', 'khulna',
            'barishal', 'rangpur', 'mymensingh', 'comilla', 'cumilla', 'gazipur', 'narayanganj',
            'savar', 'tongi', 'bogura', 'jessore', 'jashore', 'road', 'house', 'sector', 'block',
        ];
        $allLocationOrShort = true;
        foreach ($tokens as $tok) {
            if (! in_array($tok, $bdLocations, true)) {
                $allLocationOrShort = false;
                break;
            }
        }
        if ($allLocationOrShort && $fallback !== null) {
            return $this->validOrDefault($fallback);
        }

        return 'en';
    }

    /**
     * Resolve final language label: deterministic detection overrides model label
     * whenever the message carries real linguistic characters.
     */
    public function resolve(string $customerText, ?string $modelLanguage): string
    {
        $stripped = trim((string) preg_replace('/\[[^\]]+\]|https?:\/\/\S+|[^\p{L}]+/u', '', $customerText));
        if ($stripped === '') {
            return $this->validOrDefault($modelLanguage);
        }

        return $this->detect($customerText, $modelLanguage);
    }

    /** @return array<string, true> */
    private function lexicon(): array
    {
        if (self::$lexiconMap === null) {
            $words = (array) config('ai_banglish_lexicon.words', []);
            $map = [];
            foreach ($words as $w) {
                $clean = strtolower(trim((string) $w));
                if ($clean !== '') {
                    $map[$clean] = true;
                }
            }
            self::$lexiconMap = $map;
        }

        return self::$lexiconMap;
    }

    private function validOrDefault(?string $lang): string
    {
        $l = strtolower(trim((string) $lang));

        return in_array($l, ['bn', 'en', 'banglish', 'mixed'], true) ? $l : 'banglish';
    }
}
