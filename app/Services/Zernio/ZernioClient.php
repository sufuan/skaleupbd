<?php

namespace App\Services\Zernio;

use App\Models\AppNotification;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Central HTTP client for all Phase 2+ Zernio API calls.
 *
 * Guarantees:
 * - Reads encrypted API key strictly from DB via ZernioService::apiKey() (never .env, never logged).
 * - Enforces timeouts and attaches Idempotency-Key on writes.
 * - Retries 429 (respecting Retry-After) and 5xx with exponential backoff.
 * - On 402 PAYMENT_REQUIRED: sets zernio.billing_blocked=true, halts further API calls,
 *   and alerts Platform Admin via AppNotification (deduplicated to max once per hour).
 * - Never logs API keys, tokens, or full message bodies.
 */
class ZernioClient
{
    public const V1_BASE = 'https://zernio.com/api/v1';

    public const V2_BASE = 'https://api.zernio.com/v2';

    private const MAX_ATTEMPTS = 3;

    private const TIMEOUT_SECONDS = 15;

    /** @var Closure(int): void|null */
    private ?Closure $sleeper = null;

    /** @var list<int> */
    private array $recordedSleeps = [];

    public function __construct(
        private readonly ZernioService $zernio,
        private readonly SettingsService $settings,
    ) {}

    /** Inject a test sleeper so retry/backoff tests run instantaneously while verifying exact delays. */
    public function useSleeper(Closure $sleeper): self
    {
        $this->sleeper = $sleeper;

        return $this;
    }

    /** @return list<int> */
    public function recordedSleeps(): array
    {
        return $this->recordedSleeps;
    }

    public function isBillingBlocked(): bool
    {
        return (bool) $this->settings->get('zernio.billing_blocked', false);
    }

    public function billingBlockedReason(): ?string
    {
        $reason = (string) $this->settings->get('zernio.billing_blocked_reason', '');

        return $reason !== '' ? $reason : null;
    }

    public function clearBillingBlock(?int $actorId = null): void
    {
        $this->settings->set('zernio.billing_blocked', false, $actorId);
        $this->settings->set('zernio.billing_blocked_reason', '', $actorId);
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string, error_code: ?string, retryable: bool} */
    public function get(string $path, array $query = [], bool $v2 = false): array
    {
        return $this->request('GET', $path, $query, null, null, $v2);
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string, error_code: ?string, retryable: bool} */
    public function post(string $path, array $body = [], ?string $idempotencyKey = null, bool $v2 = false): array
    {
        return $this->request('POST', $path, [], $body, $idempotencyKey, $v2);
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string, error_code: ?string, retryable: bool} */
    public function put(string $path, array $body = [], ?string $idempotencyKey = null, bool $v2 = false): array
    {
        return $this->request('PUT', $path, [], $body, $idempotencyKey, $v2);
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string, error_code: ?string, retryable: bool} */
    public function delete(string $path, array $query = [], ?string $idempotencyKey = null, bool $v2 = false): array
    {
        return $this->request('DELETE', $path, $query, null, $idempotencyKey, $v2);
    }

    /**
     * Convenience wrapper for v2 DM send used by SendZernioMessageJob (Messenger).
     *
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string, error_code: ?string, retryable: bool}
     */
    public function sendMessage(array $body, string $idempotencyKey): array
    {
        return $this->post('/messages', $body, $idempotencyKey, true);
    }

    /**
     * Step 4: TikTok DM reply adapter via Zernio v1 Inbox API.
     * Enforces TikTok's strict rule: text-only OR single image, NEVER both.
     *
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string, error_code: ?string, retryable: bool}
     */
    public function sendTikTokMessage(
        string $conversationId,
        string $accountId,
        ?string $text,
        ?string $imageUrl,
        string $idempotencyKey,
    ): array {
        $cleanText = trim((string) ($text ?? ''));
        $cleanImg = trim((string) ($imageUrl ?? ''));

        if ($cleanText !== '' && $cleanImg !== '') {
            return [
                'ok' => false,
                'status' => 400,
                'data' => [],
                'error' => 'TikTok messages must be either text-only or a single image, never both.',
                'error_code' => 'text_and_image_forbidden',
                'retryable' => false,
            ];
        }

        if ($cleanText === '' && $cleanImg === '') {
            return [
                'ok' => false,
                'status' => 422,
                'data' => [],
                'error' => 'Empty TikTok message payload.',
                'error_code' => 'empty_payload',
                'retryable' => false,
            ];
        }

        $body = ['accountId' => $accountId];
        if ($cleanImg !== '') {
            $body['attachmentUrl'] = $cleanImg;
            $body['attachmentType'] = 'image';
        } else {
            $maxChars = max(100, (int) config('tiktok.max_text_chars', 6000));
            $body['message'] = mb_substr($cleanText, 0, $maxChars, 'UTF-8');
        }

        return $this->post(
            '/inbox/conversations/'.rawurlencode($conversationId).'/messages',
            $body,
            $idempotencyKey,
            false
        );
    }

    /**
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: ?string, error_code: ?string, retryable: bool}
     */
    private function request(string $method, string $path, array $query, ?array $body, ?string $idempotencyKey, bool $v2): array
    {
        if ($this->isBillingBlocked()) {
            return [
                'ok' => false,
                'status' => 402,
                'data' => [],
                'error' => 'Zernio transport is paused due to billing_blocked (HTTP 402). Platform admin must resolve Zernio billing and resume.',
                'error_code' => 'billing_blocked',
                'retryable' => false,
            ];
        }

        $key = $this->zernio->apiKey();
        if ($key === null) {
            return [
                'ok' => false,
                'status' => 0,
                'data' => [],
                'error' => 'Zernio API key is not configured.',
                'error_code' => 'missing_api_key',
                'retryable' => false,
            ];
        }

        $base = $v2 ? self::V2_BASE : self::V1_BASE;
        $url = rtrim($base, '/').'/'.ltrim($path, '/');

        $headers = [];
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $headers['Idempotency-Key'] = substr(trim($idempotencyKey), 0, 200);
        }

        $lastError = 'Zernio request failed';
        $lastCode = 'request_failed';
        $lastStatus = 0;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $pending = Http::timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(10)
                    ->withToken($key)
                    ->acceptJson()
                    ->withHeaders($headers);

                /** @var Response $res */
                $res = match ($method) {
                    'GET' => $pending->get($url, $query),
                    'POST' => $pending->post($url, $body ?? []),
                    'PUT' => $pending->put($url, $body ?? []),
                    'DELETE' => $query !== [] ? $pending->delete($url.'?'.http_build_query($query)) : $pending->delete($url),
                    default => throw new \InvalidArgumentException("Unsupported Zernio HTTP method: {$method}"),
                };
            } catch (\Throwable $e) {
                $lastStatus = 0;
                $lastCode = 'network_error';
                $lastError = 'Zernio network error';
                Log::warning('Zernio HTTP network error', [
                    'method' => $method,
                    'path' => $path,
                    'attempt' => $attempt,
                    'error_class' => get_class($e),
                ]);
                if ($attempt < self::MAX_ATTEMPTS) {
                    $this->sleepSeconds(min(16, (int) pow(2, $attempt - 1)));

                    continue;
                }

                return [
                    'ok' => false,
                    'status' => 0,
                    'data' => [],
                    'error' => $lastError,
                    'error_code' => $lastCode,
                    'retryable' => true,
                ];
            }

            $status = $res->status();
            $json = is_array($res->json()) ? $res->json() : [];

            if ($res->successful()) {
                return [
                    'ok' => true,
                    'status' => $status,
                    'data' => $json,
                    'error' => null,
                    'error_code' => null,
                    'retryable' => false,
                ];
            }

            $lastStatus = $status;
            $lastCode = $this->extractErrorCode($json, $status);
            $lastError = $this->extractErrorMessage($json, $status);

            // Hard billing halt on HTTP 402 PAYMENT_REQUIRED.
            if ($status === 402) {
                $this->tripBillingBlock($lastError);

                return [
                    'ok' => false,
                    'status' => 402,
                    'data' => $json,
                    'error' => $lastError,
                    'error_code' => 'billing_blocked',
                    'retryable' => false,
                ];
            }

            // Retry 429 (honoring Retry-After) and 5xx with exponential backoff.
            if ($status === 429 || $status >= 500) {
                Log::warning('Zernio HTTP transient error', [
                    'method' => $method,
                    'path' => $path,
                    'status' => $status,
                    'attempt' => $attempt,
                    'error_code' => $lastCode,
                ]);
                if ($attempt < self::MAX_ATTEMPTS) {
                    $delay = $status === 429
                        ? $this->parseRetryAfter($res->header('Retry-After'), $attempt)
                        : min(16, (int) pow(2, $attempt - 1));
                    $this->sleepSeconds($delay);

                    continue;
                }

                return [
                    'ok' => false,
                    'status' => $status,
                    'data' => $json,
                    'error' => $lastError,
                    'error_code' => $lastCode,
                    'retryable' => true,
                ];
            }

            // Other 4xx errors are terminal (do not retry).
            Log::warning('Zernio HTTP client error', [
                'method' => $method,
                'path' => $path,
                'status' => $status,
                'error_code' => $lastCode,
            ]);

            return [
                'ok' => false,
                'status' => $status,
                'data' => $json,
                'error' => $lastError,
                'error_code' => $lastCode,
                'retryable' => false,
            ];
        }

        return [
            'ok' => false,
            'status' => $lastStatus,
            'data' => [],
            'error' => $lastError,
            'error_code' => $lastCode,
            'retryable' => $lastStatus === 429 || $lastStatus >= 500,
        ];
    }

    private function tripBillingBlock(string $reason): void
    {
        $this->settings->set('zernio.billing_blocked', true);
        $this->settings->set('zernio.billing_blocked_at', now()->toIso8601String());
        $this->settings->set('zernio.billing_blocked_reason', substr($reason, 0, 240));

        Log::error('Zernio transport marked billing_blocked (HTTP 402)', [
            'reason' => substr($reason, 0, 200),
        ]);

        // Alert Platform Admin immediately using existing AppNotification,
        // deduplicated to at most once per hour.
        $alreadyAlerted = AppNotification::whereNull('business_id')
            ->where('kind', 'zernio_billing_blocked')
            ->where('created_at', '>=', now()->subHour())
            ->exists();

        if (! $alreadyAlerted) {
            AppNotification::create([
                'business_id' => null,
                'kind' => 'zernio_billing_blocked',
                'title' => 'Zernio Billing Blocked (HTTP 402)',
                'body' => 'Zernio returned 402 Payment Required. All Zernio API calls are paused to prevent failures. Please update Zernio billing/card and resume in Settings -> API Connection -> Messaging Channels.',
                'link' => '/settings?group=api&tab=channels',
            ]);
        }
    }

    private function parseRetryAfter(?string $header, int $attempt): int
    {
        $fallback = min(30, (int) pow(2, $attempt));
        if ($header === null || trim($header) === '') {
            return $fallback;
        }
        $trimmed = trim($header);
        if (ctype_digit($trimmed)) {
            return max(1, min(60, (int) $trimmed));
        }
        $ts = strtotime($trimmed);
        if ($ts !== false) {
            return max(1, min(60, $ts - time()));
        }

        return $fallback;
    }

    private function sleepSeconds(int $seconds): void
    {
        $seconds = max(0, $seconds);
        $this->recordedSleeps[] = $seconds;
        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    private function extractErrorCode(array $json, int $status): string
    {
        $code = (string) ($json['code'] ?? (is_array($json['error'] ?? null) ? ($json['error']['code'] ?? '') : ''));

        return $code !== '' ? $code : 'http_'.$status;
    }

    private function extractErrorMessage(array $json, int $status): string
    {
        $error = $json['error'] ?? null;
        $text = is_array($error) ? (string) ($error['message'] ?? $error['code'] ?? '') : (string) ($error ?? '');
        if ($text === '') {
            $text = (string) ($json['message'] ?? '');
        }

        return 'Zernio HTTP '.$status.($text !== '' ? ': '.substr($text, 0, 200) : '');
    }
}
