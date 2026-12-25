<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * The app's one timezone rule. Stored datetimes are UTC instants
 * (written by PHP in the app timezone); sellers live in Asia/Dhaka, so
 * anything a human reads — a formatted time, a "today" window, a
 * calendar date — is the Dhaka wall-clock reading of that instant.
 * Business-date columns (finance txn_date and friends) already store
 * Dhaka calendar dates and never pass through here.
 */
class DhakaTime
{
    public const TZ = 'Asia/Dhaka';

    /** Format a stored instant as Dhaka wall-clock, or null. */
    public static function fmt(mixed $value, string $format): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $c = $value instanceof CarbonInterface ? $value->copy() : Carbon::parse($value);

        return $c->setTimezone(self::TZ)->format($format);
    }

    /**
     * Format a value that is STORED as Dhaka wall-clock numbers, as
     * stored - no conversion. Attendance datetimes are the one case:
     * AttendanceService::nowDhaka() deliberately writes Dhaka readings
     * into the UTC frame, so the stored numbers already ARE the Dhaka
     * reading; running them through fmt() would add +6h a second time.
     */
    public static function fmtWall(mixed $value, string $format): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $c = $value instanceof CarbonInterface ? $value->copy() : Carbon::parse($value);

        return $c->format($format);
    }

    /** Current Carbon instant in Asia/Dhaka. */
    public static function now(): Carbon
    {
        return Carbon::now(self::TZ);
    }

    /** Today's calendar date in Dhaka (Y-m-d). */
    public static function today(): string
    {
        return Carbon::now(self::TZ)->toDateString();
    }

    /** Convert any date/datetime value (or null -> today) to Asia/Dhaka Y-m-d string. */
    public static function date(mixed $value = null): string
    {
        if ($value === null || $value === '') {
            return self::today();
        }
        if ($value instanceof CarbonInterface) {
            return $value->copy()->setTimezone(self::TZ)->toDateString();
        }
        $str = trim((string) $value);
        // Pure YYYY-MM-DD calendar date already represents a Dhaka date; do not shift it.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }

        return Carbon::parse($str)->setTimezone(self::TZ)->toDateString();
    }

    /** UTC instant for (Dhaka now - N days), safe for comparing against UTC timestamp columns. */
    public static function subDaysUtc(int $days): Carbon
    {
        return Carbon::now(self::TZ)->subDays($days)->utc();
    }

    /**
     * UTC bounds [from, to] covering one Dhaka calendar day — for
     * whereBetween() against stored UTC instants. (A plain whereDate()
     * compares the UTC date, which is the previous day during Dhaka
     * mornings.)
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function dayBoundsUtc(string $dhakaDate): array
    {
        $start = Carbon::parse($dhakaDate, self::TZ)->startOfDay();

        return [$start->copy()->utc(), $start->copy()->endOfDay()->utc()];
    }

    /**
     * UTC bounds [from, to] covering an inclusive Dhaka calendar date range.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function rangeBoundsUtc(string $fromDhakaDate, string $toDhakaDate): array
    {
        $start = Carbon::parse($fromDhakaDate, self::TZ)->startOfDay()->utc();
        $end = Carbon::parse($toDhakaDate, self::TZ)->endOfDay()->utc();

        return [$start, $end];
    }

    /**
     * Dhaka calendar bounds [Y-m-d start, Y-m-d end] for a YYYY-MM month string.
     *
     * @return array{0: string, 1: string}
     */
    public static function monthBounds(string $yearMonth): array
    {
        $first = Carbon::createFromFormat('Y-m-d', $yearMonth.'-01', self::TZ)->startOfMonth();

        return [$first->toDateString(), $first->copy()->endOfMonth()->toDateString()];
    }
}
