<?php

namespace App\Support;

/**
 * Shared PHP money formatter implementing Owner Decision 9:
 * - Two precision modes: 'whole' (default, round half up) and 'exact' (always 2 decimals).
 * - Ledger rows in whole mode display exact amounts but hide '.00' for whole values.
 * - Indian / Bangladesh lakh-crore digit grouping (e.g. 12,34,56,789).
 * - Localized Bangla (০-৯) or English (0-9) digits.
 */
final class MoneyFormatter
{
    public const MODE_WHOLE = 'whole';

    public const MODE_EXACT = 'exact';

    private const BN_DIGITS = ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯'];

    public static function normalizeMode(?string $mode): string
    {
        return $mode === self::MODE_EXACT ? self::MODE_EXACT : self::MODE_WHOLE;
    }

    /**
     * Format a money value for display.
     *
     * @param  array{mode?:string,locale?:string,currency?:bool,ledger?:bool,signed?:bool}  $options
     */
    public static function format(int|float|string|null $amount, array $options = []): string
    {
        $mode = self::normalizeMode($options['mode'] ?? self::MODE_WHOLE);
        $locale = ($options['locale'] ?? app()->getLocale()) === 'bn' ? 'bn' : 'en';
        $currency = (bool) ($options['currency'] ?? true);
        $ledger = (bool) ($options['ledger'] ?? false);
        $signed = (bool) ($options['signed'] ?? false);

        if ($mode === self::MODE_EXACT) {
            $numStr = DecimalMoney::roundHalfUp($amount, 2);
        } elseif ($ledger) {
            $numStr = DecimalMoney::roundHalfUp($amount, 2);
            if (str_ends_with($numStr, '.00')) {
                $numStr = substr($numStr, 0, -3);
            }
        } else {
            $numStr = DecimalMoney::roundHalfUp($amount, 0);
        }

        $neg = str_starts_with($numStr, '-');
        $abs = ltrim($numStr, '-');
        $isZero = bccomp($abs, '0', 2) === 0;

        [$intPart, $decPart] = str_contains($abs, '.') ? explode('.', $abs, 2) : [$abs, null];
        $grouped = self::groupLakhCrore($intPart);
        $formatted = $decPart !== null ? $grouped.'.'.$decPart : $grouped;

        $prefix = '';
        if (! $isZero) {
            if ($neg) {
                $prefix = '-';
            } elseif ($signed) {
                $prefix = '+';
            }
        }

        $out = $prefix.($currency ? '৳' : '').$formatted;

        return $locale === 'bn' ? self::toBanglaDigits($out) : $out;
    }

    /** Exact plain decimal string for CSV/Excel cells respecting mode (no ৳ symbol, no commas). */
    public static function exportNumber(int|float|string|null $amount, string $mode = self::MODE_WHOLE, bool $ledger = false): string
    {
        $m = self::normalizeMode($mode);
        if ($m === self::MODE_EXACT) {
            return DecimalMoney::roundHalfUp($amount, 2);
        }
        if ($ledger) {
            $exact = DecimalMoney::roundHalfUp($amount, 2);

            return str_ends_with($exact, '.00') ? substr($exact, 0, -3) : $exact;
        }

        return DecimalMoney::roundHalfUp($amount, 0);
    }

    /**
     * Check whether the rounded exact total differs from the sum of rounded visible rows.
     *
     * @param  iterable<int|float|string|null>  $visibleRows
     */
    public static function hasRoundingDifference(int|float|string|null $exactTotal, iterable $visibleRows, string $mode = self::MODE_WHOLE): bool
    {
        if (self::normalizeMode($mode) !== self::MODE_WHOLE) {
            return false;
        }
        $roundedTotal = DecimalMoney::roundHalfUp($exactTotal, 0);
        $sumRounded = '0';
        foreach ($visibleRows as $row) {
            $sumRounded = bcadd($sumRounded, DecimalMoney::roundHalfUp($row, 0), 0);
        }

        return bccomp($roundedTotal, $sumRounded, 0) !== 0;
    }

    public static function groupLakhCrore(string $digits): string
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return '0';
        }
        $len = strlen($digits);
        if ($len <= 3) {
            return $digits;
        }
        $last3 = substr($digits, -3);
        $rest = substr($digits, 0, $len - 3);
        $groupedRest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);

        return $groupedRest.','.$last3;
    }

    public static function toBanglaDigits(string $value): string
    {
        return strtr($value, self::BN_DIGITS);
    }
}
