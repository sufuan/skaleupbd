<?php

namespace App\Services\Pbx;

use App\Services\PhoneNormalizer;

/** Every phone the engine touches goes through the ONE existing normalizer. */
class PbxPhone
{
    /** Canonical 01XXXXXXXXX or null when the number is not a valid BD mobile. */
    public static function norm(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $n = app(PhoneNormalizer::class)->normalize($raw);
        $n = is_string($n) ? $n : '';

        return preg_match('/^01\d{9}$/', $n) === 1 ? $n : null;
    }
}
