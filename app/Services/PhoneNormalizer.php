<?php

namespace App\Services;

/**
 * Dual-accept Bangladesh mobile normalizer.
 *
 * Accepts 01XXXXXXXXX, 8801XXXXXXXXX, +8801XXXXXXXXX, and Bangla digits (০–৯).
 * - normalize(): legacy canonical 01XXXXXXXXX form (kept for existing tables)
 * - to880(): strict E.164-digits 8801XXXXXXXXX form (used by Marketing & display)
 * - variants(): returns all matching DB forms ['01...', '8801...', '+8801...']
 */
class PhoneNormalizer
{
    public static function normalize(?string $phone): string
    {
        $phone = strtr((string) $phone, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $d = (string) preg_replace('/\D+/', '', $phone);
        if (str_starts_with($d, '880')) {
            $d = substr($d, 2); // 8801... -> 01...
        }
        if (strlen($d) === 10 && str_starts_with($d, '1')) {
            $d = '0'.$d;
        }

        return $d;
    }

    /** Canonical 13-digit BD format: 8801XXXXXXXXX (empty string if not a BD mobile). */
    public static function to880(?string $phone): string
    {
        $local = self::normalize($phone);
        if (preg_match('/^01[3-9]\d{8}$/', $local)) {
            return '88'.$local;
        }

        return $local !== '' && preg_match('/^01\d{9}$/', $local) ? '88'.$local : $local;
    }

    /** Strict BD mobile operator check (013–019, 11 local digits or 13 with 880). */
    public static function isValidBdMobile(?string $phone): bool
    {
        return (bool) preg_match('/^01[3-9]\d{8}$/', self::normalize($phone));
    }

    public static function isValid(?string $phone): bool
    {
        return (bool) preg_match('/^01\d{9}$/', self::normalize($phone));
    }

    /** All equivalent stored phone representations for cross-table lookups. */
    public static function variants(?string $phone): array
    {
        $local = self::normalize($phone);
        if ($local === '') {
            return [];
        }
        $list = [$local];
        if (preg_match('/^01\d{9}$/', $local)) {
            $e164 = '88'.$local;
            $list[] = $e164;
            $list[] = '+'.$e164;
        }
        $raw = trim((string) $phone);
        if ($raw !== '' && ! in_array($raw, $list, true)) {
            $list[] = $raw;
        }

        return array_values(array_unique($list));
    }
}
