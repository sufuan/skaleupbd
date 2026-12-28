<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use App\Services\Ai\AiLog;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Single HTTP client for all direct Meta WhatsApp Cloud API Graph calls.
 *
 * Rules:
 *   - Uses config('whatsapp.graph_base_url') and config('whatsapp.graph_version').
 *   - Retries with exponential backoff ONLY on idempotent GETs (429 / 5xx).
 *   - NEVER blind-retries POST /messages (Meta has no Idempotency-Key).
 *   - Never logs tokens, secrets, or full message bodies; masks phone numbers.
 */
class WhatsAppCloudClient
{
    public const REQUIRED_PERMISSIONS = [
        'whatsapp_business_messaging',
        'whatsapp_business_management',
    ];

    public function graphBaseUrl(): string
    {
        $base = rtrim((string) config('whatsapp.graph_base_url', 'https://graph.facebook.com'), '/');
        $ver = trim((string) config('whatsapp.graph_version', 'v27.0'), '/');

        return "{$base}/{$ver}";
    }

    /**
     * Central Meta Graph error-code parser (official Cloud API codes).
     *
     * @param  array<string, mixed>  $body
     * @return array{reason: string, code: ?int, message: string, fbtrace_id: ?string}
     */
    public function parseError(array $body, int $httpStatus): array
    {
        $err = is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = isset($err['code']) && is_numeric($err['code']) ? (int) $err['code'] : null;
        $message = trim((string) ($err['error_data']['details'] ?? $err['message'] ?? "HTTP {$httpStatus}"));
        $trace = isset($err['fbtrace_id']) ? (string) $err['fbtrace_id'] : null;

        $reason = match ($code) {
            102, 190, 463, 467, 2500 => 'token_invalid',
            4, 17, 80007, 130429 => 'rate_limit',
            131056 => 'pair_rate_limit',
            131047 => 'window_closed',
            131026 => 'recipient_undeliverable',
            131042 => 'payment_or_eligibility_problem',
            131031 => 'account_restricted',
            132000, 132001, 132005, 132007, 132012, 132015, 132016 => 'template_problem',
            100 => 'invalid_parameter',
            default => $httpStatus === 401 ? 'token_invalid' : ($httpStatus === 429 ? 'rate_limit' : 'graph_error'),
        };

        return [
            'reason' => $reason,
            'code' => $code,
            'message' => mb_substr($message, 0, 240),
            'fbtrace_id' => $trace,
        ];
    }

    /**
     * Check 1: Validate System User token & required scopes via /debug_token (or /me fallback if app_id absent).
     *
     * @return array{ok: bool, valid: bool, scopes: list<string>, missing_scopes: list<string>, reason: ?string, detail: string}
     */
    public function debugToken(WhatsAppAccount $account): array
    {
        $token = (string) ($account->access_token_enc ?? '');
        if ($token === '') {
            return ['ok' => false, 'valid' => false, 'scopes' => [], 'missing_scopes' => self::REQUIRED_PERMISSIONS, 'reason' => 'token_missing', 'detail' => 'Access token is empty.'];
        }

        $appId = trim((string) ($account->app_id ?? ''));
        $appSecret = (string) ($account->app_secret_enc ?? '');

        if ($appId !== '' && $appSecret !== '') {
            $res = $this->getWithRetry($this->graphBaseUrl().'/debug_token', [
                'input_token' => $token,
                'access_token' => "{$appId}|{$appSecret}",
            ]);
            if (! $res['ok']) {
                return [
                    'ok' => false,
                    'valid' => false,
                    'scopes' => [],
                    'missing_scopes' => self::REQUIRED_PERMISSIONS,
                    'reason' => $res['error']['reason'] ?? 'graph_error',
                    'detail' => $res['error']['message'] ?? 'Token check failed.',
                ];
            }
            $data = (array) ($res['body']['data'] ?? []);
            $isValid = (bool) ($data['is_valid'] ?? false);
            $scopes = array_values(array_map('strval', (array) ($data['scopes'] ?? [])));
            $missing = array_values(array_diff(self::REQUIRED_PERMISSIONS, $scopes));

            return [
                'ok' => $isValid && $missing === [],
                'valid' => $isValid,
                'scopes' => $scopes,
                'missing_scopes' => $missing,
                'reason' => ! $isValid ? 'token_invalid' : ($missing !== [] ? 'missing_permissions' : null),
                'detail' => ! $isValid
                    ? 'Token is invalid or expired.'
                    : ($missing !== [] ? 'Missing permissions: '.implode(', ', $missing) : 'Token valid with required permissions.'),
            ];
        }

        // Fallback when app_id is not entered: verify token against /me with Bearer header.
        $res = $this->getWithRetry($this->graphBaseUrl().'/me', ['fields' => 'id,name'], $token);
        if (! $res['ok']) {
            return [
                'ok' => false,
                'valid' => false,
                'scopes' => [],
                'missing_scopes' => [],
                'reason' => $res['error']['reason'] ?? 'token_invalid',
                'detail' => $res['error']['message'] ?? 'Token verification failed.',
            ];
        }

        return [
            'ok' => true,
            'valid' => true,
            'scopes' => [],
            'missing_scopes' => [],
            'reason' => null,
            'detail' => 'Token accepted by Meta Graph API (add Meta App ID for full scope inspection).',
        ];
    }

    /**
     * Check 2: Fetch phone number details from Graph API.
     *
     * @return array{ok: bool, data: array<string, mixed>, error: ?array<string, mixed>}
     */
    public function fetchPhoneNumber(WhatsAppAccount $account): array
    {
        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->phone_number_id);

        return $this->getWithRetry($url, [
            'fields' => 'display_phone_number,verified_name,quality_rating,messaging_limit_tier,status,webhook_configuration',
        ], (string) $account->access_token_enc);
    }

    /**
     * Check 3: Read WABA subscribed_apps.
     *
     * @return array{ok: bool, subscribed: bool, apps: list<array<string, mixed>>, error: ?array<string, mixed>}
     */
    public function getSubscribedApps(WhatsAppAccount $account): array
    {
        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->waba_id).'/subscribed_apps';
        $res = $this->getWithRetry($url, [], (string) $account->access_token_enc);
        if (! $res['ok']) {
            return ['ok' => false, 'subscribed' => false, 'apps' => [], 'error' => $res['error']];
        }
        $apps = array_values((array) ($res['body']['data'] ?? []));

        return ['ok' => true, 'subscribed' => count($apps) > 0, 'apps' => $apps, 'error' => null];
    }

    /**
     * Subscribe the seller's Meta App to their WABA.
     *
     * @return array{ok: bool, body: array<string, mixed>, error: ?array<string, mixed>}
     */
    public function subscribeApp(WhatsAppAccount $account): array
    {
        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->waba_id).'/subscribed_apps';

        return $this->postOnce($url, [], (string) $account->access_token_enc);
    }

    /**
     * Fetch message templates belonging to the seller's WABA (paginated, max 5 pages).
     *
     * @return array{ok: bool, templates: list<array<string, mixed>>, error: ?array<string, mixed>}
     */
    public function fetchMessageTemplates(WhatsAppAccount $account, int $limit = 100): array
    {
        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->waba_id).'/message_templates';
        $query = [
            'fields' => 'id,name,language,category,status,components,rejected_reason,quality_score',
            'limit' => max(1, min(100, $limit)),
        ];

        $all = [];
        $pages = 0;
        $nextUrl = $url;
        $nextQuery = $query;

        while ($nextUrl !== '' && $pages < 5) {
            $pages++;
            $res = $this->getWithRetry($nextUrl, $nextQuery, (string) $account->access_token_enc);
            if (! $res['ok']) {
                return ['ok' => false, 'templates' => $all, 'error' => $res['error']];
            }
            foreach ((array) ($res['body']['data'] ?? []) as $row) {
                if (is_array($row)) {
                    $all[] = $row;
                }
            }
            $next = trim((string) ($res['body']['paging']['next'] ?? ''));
            if ($next !== '' && str_starts_with($next, 'https://graph.facebook.com/')) {
                $nextUrl = $next;
                $nextQuery = [];
            } else {
                break;
            }
        }

        return ['ok' => true, 'templates' => $all, 'error' => null];
    }

    /**
     * Send a plain text WhatsApp message (NEVER blind-retried).
     *
     * @return array{ok: bool, wamid: ?string, body: array<string, mixed>, error: ?array<string, mixed>}
     */
    public function sendTextMessage(WhatsAppAccount $account, string $toE164, string $text): array
    {
        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->phone_number_id).'/messages';
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => preg_replace('/\D+/', '', $toE164),
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => mb_substr($text, 0, (int) config('whatsapp.limits.text_max_chars', 4096)),
            ],
        ];

        $res = $this->postOnce($url, $payload, (string) $account->access_token_enc);
        $wamid = $res['ok'] ? (string) ($res['body']['messages'][0]['id'] ?? '') : '';

        return [
            'ok' => $res['ok'] && $wamid !== '',
            'wamid' => $wamid !== '' ? $wamid : null,
            'body' => $res['body'],
            'error' => $res['error'],
        ];
    }

    /**
     * Send an image or document attachment by public URL (NEVER blind-retried).
     *
     * @return array{ok: bool, wamid: ?string, body: array<string, mixed>, error: ?array<string, mixed>}
     */
    public function sendMediaMessage(
        WhatsAppAccount $account,
        string $toE164,
        string $mediaType,
        string $mediaUrl,
        ?string $caption = null,
        ?string $filename = null,
    ): array {
        $type = $mediaType === 'image' ? 'image' : 'document';
        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->phone_number_id).'/messages';
        $mediaPayload = ['link' => $mediaUrl];
        if ($caption !== null && trim($caption) !== '') {
            $mediaPayload['caption'] = mb_substr(trim($caption), 0, 1024, 'UTF-8');
        }
        if ($type === 'document' && $filename !== null && trim($filename) !== '') {
            $mediaPayload['filename'] = mb_substr(trim($filename), 0, 240, 'UTF-8');
        }
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => preg_replace('/\D+/', '', $toE164),
            'type' => $type,
            $type => $mediaPayload,
        ];

        $res = $this->postOnce($url, $payload, (string) $account->access_token_enc);
        $wamid = $res['ok'] ? (string) ($res['body']['messages'][0]['id'] ?? '') : '';

        return [
            'ok' => $res['ok'] && $wamid !== '',
            'wamid' => $wamid !== '' ? $wamid : null,
            'body' => $res['body'],
            'error' => $res['error'],
        ];
    }

    /**
     * Send interactive reply buttons (strictly max 3 buttons, max 20-char unique titles).
     * Automatically falls back to plain text if buttons are empty or invalid.
     *
     * @param  list<array{title: string, payload?: string, id?: string}>  $buttons
     * @return array{ok: bool, wamid: ?string, body: array<string, mixed>, error: ?array<string, mixed>}
     */
    public function sendInteractiveButtons(WhatsAppAccount $account, string $toE164, string $bodyText, array $buttons): array
    {
        $maxBtns = (int) config('whatsapp.limits.reply_buttons_max', 3);
        $maxTitle = (int) config('whatsapp.limits.reply_button_title_max', 20);

        $cleanButtons = [];
        $seenTitles = [];
        foreach ($buttons as $idx => $b) {
            $title = trim((string) ($b['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $title = mb_substr($title, 0, $maxTitle, 'UTF-8');
            $lower = mb_strtolower($title, 'UTF-8');
            if (isset($seenTitles[$lower])) {
                continue;
            }
            $seenTitles[$lower] = true;
            $id = trim((string) ($b['id'] ?? $b['payload'] ?? ('btn_'.($idx + 1))));
            $cleanButtons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => substr($id, 0, 256),
                    'title' => $title,
                ],
            ];
            if (count($cleanButtons) >= $maxBtns) {
                break;
            }
        }

        if ($cleanButtons === [] || mb_strlen($bodyText, 'UTF-8') > 1024) {
            return $this->sendTextMessage($account, $toE164, $bodyText);
        }

        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->phone_number_id).'/messages';
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => preg_replace('/\D+/', '', $toE164),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => mb_substr($bodyText, 0, 1024, 'UTF-8')],
                'action' => ['buttons' => $cleanButtons],
            ],
        ];

        $res = $this->postOnce($url, $payload, (string) $account->access_token_enc);
        $wamid = $res['ok'] ? (string) ($res['body']['messages'][0]['id'] ?? '') : '';

        return [
            'ok' => $res['ok'] && $wamid !== '',
            'wamid' => $wamid !== '' ? $wamid : null,
            'body' => $res['body'],
            'error' => $res['error'],
        ];
    }

    /**
     * Send an approved WhatsApp message template (NEVER blind-retried).
     *
     * @param  list<string>  $bodyParams
     * @return array{ok: bool, wamid: ?string, body: array<string, mixed>, error: ?array<string, mixed>}
     */
    public function sendTemplateMessage(
        WhatsAppAccount $account,
        string $toE164,
        string $templateName,
        string $language,
        array $bodyParams = [],
    ): array {
        $url = $this->graphBaseUrl().'/'.rawurlencode((string) $account->phone_number_id).'/messages';
        $template = [
            'name' => $templateName,
            'language' => ['code' => $language],
        ];
        if ($bodyParams !== []) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(
                    fn ($val) => ['type' => 'text', 'text' => (string) $val],
                    array_values($bodyParams)
                ),
            ]];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => preg_replace('/\D+/', '', $toE164),
            'type' => 'template',
            'template' => $template,
        ];

        $res = $this->postOnce($url, $payload, (string) $account->access_token_enc);
        $wamid = $res['ok'] ? (string) ($res['body']['messages'][0]['id'] ?? '') : '';

        return [
            'ok' => $res['ok'] && $wamid !== '',
            'wamid' => $wamid !== '' ? $wamid : null,
            'body' => $res['body'],
            'error' => $res['error'],
        ];
    }

    /**
     * Idempotent GET with exponential backoff on 429 and 5xx only.
     *
     * @param  array<string, mixed>  $query
     * @return array{ok: bool, status: int, body: array<string, mixed>, data: array<string, mixed>, error: ?array<string, mixed>}
     */
    private function getWithRetry(string $url, array $query = [], ?string $bearer = null): array
    {
        $delays = [0, 1, 2];
        $last = ['ok' => false, 'status' => 0, 'body' => [], 'data' => [], 'error' => ['reason' => 'network_error', 'code' => null, 'message' => 'Request failed', 'fbtrace_id' => null]];

        foreach ($delays as $attempt => $sleepSec) {
            if ($sleepSec > 0) {
                sleep($sleepSec);
            }
            try {
                $req = Http::timeout(10)->acceptJson();
                if ($bearer !== null && $bearer !== '') {
                    $req = $req->withToken($bearer);
                }
                /** @var Response $resp */
                $resp = $req->get($url, $query);
                $body = is_array($resp->json()) ? $resp->json() : [];

                if ($resp->successful()) {
                    return ['ok' => true, 'status' => $resp->status(), 'body' => $body, 'data' => $body, 'error' => null];
                }

                $parsed = $this->parseError($body, $resp->status());
                $last = ['ok' => false, 'status' => $resp->status(), 'body' => $body, 'data' => [], 'error' => $parsed];

                if (! in_array($resp->status(), [429, 500, 502, 503, 504], true)) {
                    break;
                }
            } catch (\Throwable $e) {
                AiLog::warning('whatsapp_graph_get_exception', ['attempt' => $attempt + 1, 'error_class' => get_class($e)]);
                $last['error'] = ['reason' => 'network_error', 'code' => null, 'message' => get_class($e), 'fbtrace_id' => null];
            }
        }

        return $last;
    }

    /**
     * Single-shot POST (NEVER blind-retries sends).
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, status: int, body: array<string, mixed>, error: ?array<string, mixed>}
     */
    private function postOnce(string $url, array $payload, string $bearer): array
    {
        try {
            /** @var Response $resp */
            $resp = Http::timeout(10)
                ->acceptJson()
                ->withToken($bearer)
                ->post($url, $payload);

            $body = is_array($resp->json()) ? $resp->json() : [];
            if ($resp->successful()) {
                return ['ok' => true, 'status' => $resp->status(), 'body' => $body, 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $resp->status(),
                'body' => $body,
                'error' => $this->parseError($body, $resp->status()),
            ];
        } catch (\Throwable $e) {
            AiLog::warning('whatsapp_graph_post_exception', ['error_class' => get_class($e)]);

            return [
                'ok' => false,
                'status' => 0,
                'body' => [],
                'error' => ['reason' => 'network_error', 'code' => null, 'message' => get_class($e), 'fbtrace_id' => null],
            ];
        }
    }
}
