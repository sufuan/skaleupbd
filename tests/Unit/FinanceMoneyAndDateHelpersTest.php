<?php

namespace Tests\Unit;

use App\Support\CsvSafe;
use App\Support\DecimalMoney;
use App\Support\DhakaTime;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class FinanceMoneyAndDateHelpersTest extends TestCase
{
    public function test_decimal_money_exact_arithmetic_and_rounding_edges(): void
    {
        // Classic float trap: 0.1 + 0.2 = 0.30 exactly
        $this->assertSame('0.30', DecimalMoney::add('0.1', '0.2'));
        $this->assertSame('100000000.05', DecimalMoney::add('99999999.99', '0.06'));

        // Strict round half up (half away from zero)
        $this->assertSame('1', DecimalMoney::roundHalfUp('0.5', 0));
        $this->assertSame('2', DecimalMoney::roundHalfUp('1.5', 0));
        $this->assertSame('3', DecimalMoney::roundHalfUp('2.5', 0));
        $this->assertSame('-1', DecimalMoney::roundHalfUp('-0.5', 0));
        $this->assertSame('-2', DecimalMoney::roundHalfUp('-1.5', 0));
        $this->assertSame('100000', DecimalMoney::roundHalfUp('99999.995', 0));
        $this->assertSame('100000.00', DecimalMoney::roundHalfUp('99999.995', 2));
        $this->assertSame('0', DecimalMoney::roundHalfUp('-0.004', 0));
        $this->assertSame('0.00', DecimalMoney::roundHalfUp('-0.004', 2));

        // Crore-scale sum exactness
        $sum = DecimalMoney::sum(['12345678.40', '87654321.60', '0.05']);
        $this->assertSame('100000000.05', $sum);
        $this->assertSame(123456, DecimalMoney::toPaisa('1234.56'));
        $this->assertSame('1234.56', DecimalMoney::fromPaisa(123456));
    }

    public function test_money_formatter_whole_exact_ledger_bangla_english_and_lakh_crore(): void
    {
        // Whole mode (default)
        $this->assertSame('৳1,25,00,001', MoneyFormatter::format('12500000.50', ['mode' => 'whole', 'locale' => 'en']));
        $this->assertSame('৳১,২৫,০০,০০১', MoneyFormatter::format('12500000.50', ['mode' => 'whole', 'locale' => 'bn']));
        $this->assertSame('-৳1,251', MoneyFormatter::format('-1250.50', ['mode' => 'whole', 'locale' => 'en']));
        $this->assertSame('৳0', MoneyFormatter::format('0', ['mode' => 'whole', 'locale' => 'en']));
        $this->assertSame('৳০', MoneyFormatter::format('-0.00', ['mode' => 'whole', 'locale' => 'bn']));
        $this->assertSame('৳1,00,000', MoneyFormatter::format('99999.995', ['mode' => 'whole', 'locale' => 'en']));

        // Exact mode (always 2 decimals)
        $this->assertSame('৳1,25,00,000.50', MoneyFormatter::format('12500000.50', ['mode' => 'exact', 'locale' => 'en']));
        $this->assertSame('৳১,২৫,০০,০০০.৫০', MoneyFormatter::format('12500000.50', ['mode' => 'exact', 'locale' => 'bn']));
        $this->assertSame('৳500.00', MoneyFormatter::format('500', ['mode' => 'exact', 'locale' => 'en']));

        // Ledger rows in whole mode: exact decimals shown, '.00' hidden for whole numbers
        $this->assertSame('৳1,250', MoneyFormatter::format('1250.00', ['mode' => 'whole', 'locale' => 'en', 'ledger' => true]));
        $this->assertSame('৳1,250.50', MoneyFormatter::format('1250.50', ['mode' => 'whole', 'locale' => 'en', 'ledger' => true]));
        $this->assertSame('৳১,২৫০.৫০', MoneyFormatter::format('1250.50', ['mode' => 'whole', 'locale' => 'bn', 'ledger' => true]));

        // Rounding difference detection: 0.4 + 0.4 = 0.8 (rounds to 1) vs round(0.4)+round(0.4) = 0
        $this->assertTrue(MoneyFormatter::hasRoundingDifference('0.80', ['0.40', '0.40'], 'whole'));
        $this->assertFalse(MoneyFormatter::hasRoundingDifference('0.80', ['0.40', '0.40'], 'exact'));
        $this->assertFalse(MoneyFormatter::hasRoundingDifference('100.00', ['40.00', '60.00'], 'whole'));
    }

    public function test_dhaka_time_handles_midnight_dhaka_boundary_and_month_bounds(): void
    {
        // 2026-12-25 19:30:00 UTC == 2026-12-26 01:30:00 Asia/Dhaka!
        $utcInstant = Carbon::parse('2026-12-25 19:30:00', 'UTC');
        $this->assertSame('2026-12-26', DhakaTime::date($utcInstant));

        // Pure calendar date must not shift
        $this->assertSame('2026-12-25', DhakaTime::date('2026-12-25'));

        // Month bounds
        $this->assertSame(['2026-02-01', '2026-02-28'], DhakaTime::monthBounds('2026-02'));
        [$start, $end] = DhakaTime::rangeBoundsUtc('2026-12-01', '2026-12-31');
        $this->assertSame('2026-11-30 18:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-31 17:59:59', $end->format('Y-m-d H:i:s'));
    }

    public function test_csv_safe_neutralizes_formula_injection(): void
    {
        $this->assertSame("'=SUM(A1:A10)", CsvSafe::cell('=SUM(A1:A10)'));
        $this->assertSame("'+cmd|' /C calc", CsvSafe::cell("+cmd|' /C calc"));
        $this->assertSame("'-1+1", CsvSafe::cell('-1+1'));
        $this->assertSame("'@SUM(1)", CsvSafe::cell('@SUM(1)'));
        $this->assertSame('Normal note', CsvSafe::cell('Normal note'));
    }
}
