<?php

namespace App\Support;

/**
 * Exact decimal money arithmetic backed by BCMath (zero float drift).
 * All Finance balances, running totals, P&L sums, and rounding go through here.
 */
final class DecimalMoney
{
    public static function normalize(int|float|string|null $value, int $scale = 2): string
    {
        if ($value === null || $value === '') {
            return self::zero($scale);
        }

        if (is_int($value)) {
            return bcadd((string) $value, '0', $scale);
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return self::zero($scale);
            }
            // Convert float to high-precision string without scientific notation, then half-up round.
            $str = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');

            return self::roundHalfUp($str === '' || $str === '-' ? '0' : $str, $scale);
        }

        $str = trim(str_replace([',', '৳', ' '], '', $value));
        if ($str === '' || $str === '-' || $str === '+') {
            return self::zero($scale);
        }
        // Normalize Bangla digits if passed as input
        $str = strtr($str, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        if (! preg_match('/^[+-]?\d+(\.\d+)?$/', $str)) {
            return self::zero($scale);
        }
        if (str_starts_with($str, '+')) {
            $str = substr($str, 1);
        }

        return self::roundHalfUp($str, $scale);
    }

    public static function zero(int $scale = 2): string
    {
        return $scale > 0 ? '0.'.str_repeat('0', $scale) : '0';
    }

    public static function add(int|float|string|null $a, int|float|string|null $b, int $scale = 2): string
    {
        return bcadd(self::normalize($a, $scale + 2), self::normalize($b, $scale + 2), $scale);
    }

    public static function sub(int|float|string|null $a, int|float|string|null $b, int $scale = 2): string
    {
        return bcsub(self::normalize($a, $scale + 2), self::normalize($b, $scale + 2), $scale);
    }

    public static function mul(int|float|string|null $a, int|float|string|null $b, int $scale = 2): string
    {
        $raw = bcmul(self::normalize($a, 6), self::normalize($b, 6), 8);

        return self::roundHalfUp($raw, $scale);
    }

    public static function div(int|float|string|null $a, int|float|string|null $b, int $scale = 2): string
    {
        $den = self::normalize($b, 6);
        if (bccomp($den, '0', 6) === 0) {
            return self::zero($scale);
        }
        $raw = bcdiv(self::normalize($a, 6), $den, $scale + 4);

        return self::roundHalfUp($raw, $scale);
    }

    /** @param iterable<int|float|string|null> $values */
    public static function sum(iterable $values, int $scale = 2): string
    {
        $acc = self::zero($scale + 2);
        foreach ($values as $v) {
            $acc = bcadd($acc, self::normalize($v, $scale + 2), $scale + 2);
        }

        return self::roundHalfUp($acc, $scale);
    }

    public static function compare(int|float|string|null $a, int|float|string|null $b, int $scale = 2): int
    {
        return bccomp(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    /**
     * Strict round-half-away-from-zero (exact commercial half-up):
     * 0.5 -> 1, 1.5 -> 2, 2.5 -> 3, -0.5 -> -1, 99999.995 -> 100000 (at 0) / 100000.00 (at 2).
     */
    public static function roundHalfUp(int|float|string|null $value, int $precision = 0): string
    {
        if ($value === null || $value === '') {
            return self::zero($precision);
        }
        if (is_float($value)) {
            $raw = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        } else {
            $raw = trim(str_replace([',', '৳', ' '], '', (string) $value));
        }
        if ($raw === '' || $raw === '-' || ! preg_match('/^[+-]?\d+(\.\d+)?$/', $raw)) {
            return self::zero($precision);
        }
        $neg = str_starts_with($raw, '-');
        $abs = ltrim($raw, '+-');

        $half = '0.'.str_repeat('0', $precision).'5';
        $shifted = bcadd($abs, $half, $precision + 6);
        $truncated = bcadd($shifted, '0', $precision);

        // Normalize -0 / -0.00 to 0 / 0.00
        if (bccomp($truncated, '0', $precision) === 0) {
            return self::zero($precision);
        }

        return ($neg ? '-' : '').$truncated;
    }

    public static function toPaisa(int|float|string|null $value): int
    {
        $exact = self::normalize($value, 2);

        return (int) bcmul($exact, '100', 0);
    }

    public static function fromPaisa(int $paisa): string
    {
        return bcdiv((string) $paisa, '100', 2);
    }
}
