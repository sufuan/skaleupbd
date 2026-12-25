<?php

namespace App\Support;

/**
 * Formula-injection safe CSV cell escaping (OWASP CSV Injection defense).
 * Any cell beginning with =, +, -, @, tab, or CR is prefixed with a single
 * quote so Excel/Sheets always treat it as literal text.
 */
class CsvSafe
{
    public static function cell(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return $value === true ? 'true' : ($value === false ? 'false' : '');
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $str = (string) $value;
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            return "'".$str;
        }

        return $str;
    }

    /** @param  array<int, mixed>  $row */
    public static function row(array $row): array
    {
        return array_map([self::class, 'cell'], $row);
    }
}
