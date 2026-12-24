<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns unexpected exceptions into short, seller-friendly Bangla messages
 * carrying a safe reference code, while logging the raw details server-side
 * with secrets and phone numbers masked (Q3-004).
 */
class UserError
{
    public const DEFAULT_MESSAGE = 'কাজটি সম্পন্ন করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।';

    /**
     * Log the exception with a short reference code and return a safe
     * user-facing message that never leaks stack traces, SQL, file paths,
     * or raw provider errors.
     */
    public static function report(
        Throwable $e,
        string $context,
        ?string $friendlyMessage = null,
        array $meta = [],
    ): string {
        $ref = 'ERR-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));

        Log::error("[{$ref}] {$context}", [
            'ref' => $ref,
            'exception' => $e::class,
            'message' => self::maskPhones($e->getMessage()),
            'meta' => self::sanitizeMeta($meta),
        ]);

        $base = trim((string) ($friendlyMessage ?? '')) !== ''
            ? trim((string) $friendlyMessage)
            : self::DEFAULT_MESSAGE;

        return "{$base} (রেফারেন্স: {$ref})";
    }

    /** Mask Bangladesh/international phone numbers before writing to logs. */
    public static function maskPhones(string $text): string
    {
        return (string) preg_replace_callback('/(?<!\d)(\+?88)?0?1[3-9]\d{8}(?!\d)/', function (array $m) {
            $raw = $m[0];
            $len = strlen($raw);
            if ($len <= 4) {
                return '****';
            }

            return str_repeat('*', $len - 4).substr($raw, -4);
        }, $text);
    }

    private static function sanitizeMeta(array $meta): array
    {
        $out = [];
        foreach ($meta as $k => $v) {
            $key = strtolower((string) $k);
            if (preg_match('/secret|token|password|api_key|authorization|body|message/', $key)) {
                $out[$k] = '[REDACTED]';
                continue;
            }
            if (is_array($v)) {
                $out[$k] = self::sanitizeMeta($v);
                continue;
            }
            if (is_string($v) && preg_match('/phone|mobile|msisdn/', $key)) {
                $out[$k] = self::maskPhones($v);
                continue;
            }
            $out[$k] = is_string($v) ? self::maskPhones($v) : $v;
        }

        return $out;
    }
}
