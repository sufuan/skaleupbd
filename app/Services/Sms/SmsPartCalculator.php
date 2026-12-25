<?php

namespace App\Services\Sms;

/**
 * Single source of truth for Scalenow Bd SMS part & character counting.
 *
 * Owner rules (Marketing M12 Section 2 & 9):
 * - English / GSM-7: 145 units per part (1-145 = 1, 146-290 = 2, 291-435 = 3).
 *   Never uses 160/153.
 * - GSM-7 extended characters (^ { } [ ] ~ | \ €) count as 2 units each.
 * - Any single Bangla char, ৳, emoji, or non-GSM-7 char forces UCS-2 Unicode:
 *   - 1-70 UTF-16 code units = 1 part
 *   - >70 UTF-16 code units = ceil(units / 67) parts
 *   - Emoji outside BMP counts as 2+ UTF-16 code units; Bangla conjuncts &
 *     diacritics count as individual UTF-16 code units.
 */
class SmsPartCalculator
{
    public const GSM7_PART_SIZE = 145;

    public const UNICODE_SINGLE_LIMIT = 70;

    public const UNICODE_MULTI_PART_SIZE = 67;

    /** Standard GSM 03.38 7-bit basic character set. */
    private const GSM7_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** GSM 03.38 extended table (each consumes 2 septets: ESC + char). */
    private const GSM7_EXTENDED = "^{}\\[~]|€\f";

    /**
     * Analyze message encoding, unit count, and SMS part count.
     *
     * @return array{encoding: string, units: int, parts: int, limit_per_part: int, remaining: int}
     */
    public static function analyze(string $text): array
    {
        if ($text === '') {
            return [
                'encoding' => 'gsm7',
                'units' => 0,
                'parts' => 0,
                'limit_per_part' => self::GSM7_PART_SIZE,
                'remaining' => self::GSM7_PART_SIZE,
            ];
        }

        // Normalize CRLF -> LF so Windows/browser line breaks match GSM/UCS-2 length consistently
        $normalized = str_replace("\r\n", "\n", $text);

        $chars = preg_split('//u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $gsmUnits = 0;
        $isGsm = true;

        foreach ($chars as $ch) {
            if (mb_strpos(self::GSM7_BASIC, $ch, 0, 'UTF-8') !== false) {
                $gsmUnits += 1;
            } elseif (mb_strpos(self::GSM7_EXTENDED, $ch, 0, 'UTF-8') !== false) {
                $gsmUnits += 2;
            } else {
                $isGsm = false;
                break;
            }
        }

        if ($isGsm) {
            $parts = (int) ceil($gsmUnits / self::GSM7_PART_SIZE);
            $capacity = $parts * self::GSM7_PART_SIZE;

            return [
                'encoding' => 'gsm7',
                'units' => $gsmUnits,
                'parts' => $parts,
                'limit_per_part' => self::GSM7_PART_SIZE,
                'remaining' => max(0, $capacity - $gsmUnits),
            ];
        }

        // UCS-2 / UTF-16 code unit count (matches JS string.length 1:1; emojis = 2+ units)
        $utf16Bytes = strlen(mb_convert_encoding($normalized, 'UTF-16BE', 'UTF-8'));
        $unicodeUnits = (int) ($utf16Bytes / 2);

        if ($unicodeUnits <= self::UNICODE_SINGLE_LIMIT) {
            return [
                'encoding' => 'unicode',
                'units' => $unicodeUnits,
                'parts' => 1,
                'limit_per_part' => self::UNICODE_SINGLE_LIMIT,
                'remaining' => self::UNICODE_SINGLE_LIMIT - $unicodeUnits,
            ];
        }

        $parts = (int) ceil($unicodeUnits / self::UNICODE_MULTI_PART_SIZE);
        $capacity = $parts * self::UNICODE_MULTI_PART_SIZE;

        return [
            'encoding' => 'unicode',
            'units' => $unicodeUnits,
            'parts' => $parts,
            'limit_per_part' => self::UNICODE_MULTI_PART_SIZE,
            'remaining' => max(0, $capacity - $unicodeUnits),
        ];
    }

    public static function parts(string $text): int
    {
        return self::analyze($text)['parts'];
    }
}
