<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Log;

/**
 * Phase 6 Task E — Structured AI correlation logger.
 *
 * Always attaches standardized correlation IDs (business_id, conversation_id,
 * ai_run_id) and strictly strips any accidental secret, token, API key, or
 * raw message body fields before writing to the application log.
 */
class AiLog
{
    /** @var list<string> */
    private const FORBIDDEN_KEY_FRAGMENTS = [
        'secret', 'token', 'password', 'api_key', 'apikey', 'authorization',
        'body', 'draft_text', 'raw_text', 'message_text', 'payload', 'signed_request',
        'cookie', 'credential', 'private_key',
    ];

    /**
     * @param  array<string, mixed>  $context
     */
    public static function info(string $event, array $context = []): void
    {
        Log::info('[AI] '.$event, self::sanitize($context));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function warning(string $event, array $context = []): void
    {
        Log::warning('[AI] '.$event, self::sanitize($context));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function error(string $event, array $context = []): void
    {
        Log::error('[AI] '.$event, self::sanitize($context));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public static function sanitize(array $context): array
    {
        $clean = [
            'business_id' => isset($context['business_id']) ? (int) $context['business_id'] : null,
            'conversation_id' => isset($context['conversation_id']) ? (int) $context['conversation_id'] : null,
            'ai_run_id' => isset($context['ai_run_id']) ? (int) $context['ai_run_id'] : null,
        ];

        foreach ($context as $k => $v) {
            if (in_array($k, ['business_id', 'conversation_id', 'ai_run_id'], true)) {
                continue;
            }
            $kl = strtolower((string) $k);
            $forbidden = false;
            foreach (self::FORBIDDEN_KEY_FRAGMENTS as $frag) {
                if (str_contains($kl, $frag)) {
                    $forbidden = true;
                    break;
                }
            }
            if ($forbidden) {
                continue;
            }

            if (is_string($v)) {
                // Scrub obvious key/token patterns (sk_, AIza, EAAB/EAAG, Bearer ...) and cap length.
                $v = (string) preg_replace('/(AIza[0-9A-Za-z_\-]{20,}|EAA[A-Za-z0-9]{20,}|sk_[A-Za-z0-9_\-]{12,}|Bearer\s+\S+)/i', '[REDACTED]', $v);
                $clean[$k] = mb_substr($v, 0, 180, 'UTF-8');
            } elseif (is_scalar($v) || $v === null) {
                $clean[$k] = $v;
            } elseif (is_array($v)) {
                $clean[$k] = array_slice($v, 0, 10);
            }
        }

        return $clean;
    }
}
