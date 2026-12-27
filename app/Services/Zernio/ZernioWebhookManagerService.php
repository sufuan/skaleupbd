<?php

namespace App\Services\Zernio;

use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Automatic Zernio Webhook Management (Step 1).
 *
 * Uses Zernio v1 Webhook API (verified against https://zernio.com/openapi.json):
 *  - GET    /v1/webhooks/settings
 *  - POST   /v1/webhooks/settings
 *  - PUT    /v1/webhooks/settings
 *  - DELETE /v1/webhooks/settings?webhookId={id}
 *  - GET    /v1/webhooks/logs?webhookId={id}&limit=5
 *  - POST   /v1/webhooks/test
 *
 * Never exposes or logs API keys or webhook secrets.
 * Requires an account-wide (All Profiles) Read & Write Zernio API key;
 * profile-scoped keys return HTTP 403 insufficient_permissions, which is
 * surfaced honestly with clear remediation guidance.
 */
class ZernioWebhookManagerService
{
    public const WEBHOOK_NAME = 'Scalenow Bd Production';

    /** @var list<string> */
    public const REQUIRED_EVENTS = [
        'message.received',
        'message.sent',
        'message.delivered',
        'message.read',
        'message.failed',
        'conversation.started',
        'comment.received',
        'comment.updated',
        'comment.deleted',
        'account.connected',
        'account.disconnected',
        'account.permissions_changed',
    ];

    public function __construct(
        private readonly ZernioClient $client,
        private readonly ZernioService $zernio,
        private readonly SettingsService $settings,
    ) {}

    public function expectedUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/webhooks/zernio';
    }

    /**
     * Live read-only inspection of Zernio webhook configuration + recent delivery log.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $expectedUrl = $this->expectedUrl();
        $localSecret = $this->zernio->webhookSecret();

        if (! $this->zernio->apiKey()) {
            return [
                'ok' => false,
                'configured' => false,
                'healthy' => false,
                'permission_error' => false,
                'expected_url' => $expectedUrl,
                'local_secret_set' => $localSecret !== null,
                'webhook' => null,
                'stale_webhooks' => [],
                'missing_events' => self::REQUIRED_EVENTS,
                'last_delivery' => null,
                'status' => 0,
                'error' => 'Zernio API key is not configured yet.',
                'error_code' => 'missing_api_key',
            ];
        }

        $listRes = $this->client->get('/webhooks/settings');
        if (! $listRes['ok']) {
            $status = (int) ($listRes['status'] ?? 0);
            $rawErr = (string) ($listRes['error'] ?? '');
            $isProfileScoped = $status === 403
                && (str_contains(strtolower($rawErr), 'profile-scoped')
                    || str_contains(strtolower((string) ($listRes['error_code'] ?? '')), 'insufficient_permissions'));

            $friendlyErr = $isProfileScoped
                ? 'The saved Zernio API key is profile-scoped and cannot manage webhooks (HTTP 403). Create an Account-wide (All Profiles) Read & Write API key in Zernio Dashboard and save it here for automatic webhook setup.'
                : ($rawErr !== '' ? $rawErr : "Zernio webhook API failed (HTTP {$status}).");

            return [
                'ok' => false,
                'configured' => true,
                'healthy' => false,
                'permission_error' => $isProfileScoped,
                'expected_url' => $expectedUrl,
                'local_secret_set' => $localSecret !== null,
                'webhook' => null,
                'stale_webhooks' => [],
                'missing_events' => self::REQUIRED_EVENTS,
                'last_delivery' => null,
                'status' => $status,
                'error' => $friendlyErr,
                'error_code' => $isProfileScoped ? 'profile_scoped_key' : ($listRes['error_code'] ?? 'api_error'),
            ];
        }

        $webhooks = $this->extractWebhooks($listRes['data']);
        $matched = null;
        $stale = [];

        foreach ($webhooks as $wh) {
            $whUrl = rtrim(trim((string) ($wh['url'] ?? '')), '/');
            if ($whUrl === rtrim($expectedUrl, '/')) {
                if ($matched === null || ! empty($wh['isActive'])) {
                    $matched = $wh;
                }
            } elseif ($this->isStaleScalenowWebhook($whUrl)) {
                $stale[] = [
                    'id' => (string) ($wh['_id'] ?? $wh['id'] ?? ''),
                    'name' => (string) ($wh['name'] ?? ''),
                    'url' => $whUrl,
                    'is_active' => (bool) ($wh['isActive'] ?? false),
                    'failure_count' => (int) ($wh['failureCount'] ?? 0),
                ];
            }
        }

        $matchedId = $matched ? (string) ($matched['_id'] ?? $matched['id'] ?? '') : '';
        $events = $matched ? array_values(array_map('strval', (array) ($matched['events'] ?? []))) : [];
        $missingEvents = array_values(array_diff(self::REQUIRED_EVENTS, $events));
        $isActive = $matched !== null && (bool) ($matched['isActive'] ?? false);
        $profileIds = $matched ? array_values(array_filter(array_map('strval', (array) ($matched['profileIds'] ?? [])))) : [];
        $accountIds = $matched ? array_values(array_filter(array_map('strval', (array) ($matched['accountIds'] ?? [])))) : [];
        $isScoped = $profileIds !== [] || $accountIds !== [];

        $remoteSecret = $matched !== null && array_key_exists('secret', $matched) ? (string) ($matched['secret'] ?? '') : null;
        $secretSynced = $localSecret !== null && ($remoteSecret === null || $remoteSecret === '' || hash_equals($localSecret, $remoteSecret));
        if ($matched !== null && $remoteSecret === '') {
            $secretSynced = false;
        }

        // Fetch recent delivery log (for matched webhook, or overall if missing so admin sees stale 404s)
        $logQuery = ['limit' => 5];
        if ($matchedId !== '') {
            $logQuery['webhookId'] = $matchedId;
        }
        $logsRes = $this->client->get('/webhooks/logs', $logQuery);
        $lastDelivery = $logsRes['ok'] ? $this->extractLatestDelivery($logsRes['data']) : null;

        $lastFailed = $lastDelivery !== null && strtolower((string) ($lastDelivery['status'] ?? '')) === 'failed';
        $activeStale = array_values(array_filter($stale, fn ($s) => $s['is_active']));

        $healthy = $matched !== null
            && $isActive
            && $missingEvents === []
            && ! $isScoped
            && $secretSynced
            && ! $lastFailed;

        $issues = [];
        if ($matched === null) {
            $issues[] = "No production webhook found for {$expectedUrl}.";
        } else {
            if (! $isActive) {
                $issues[] = 'Production webhook is inactive in Zernio.';
            }
            if ($missingEvents !== []) {
                $issues[] = 'Missing required events: '.implode(', ', $missingEvents).'.';
            }
            if ($isScoped) {
                $issues[] = 'Webhook is restricted to specific profiles/accounts instead of all shops.';
            }
            if (! $secretSynced) {
                $issues[] = 'Webhook signing secret is missing or out of sync.';
            }
        }
        if ($activeStale !== []) {
            $issues[] = count($activeStale).' old/wrong-URL webhook(s) still active in Zernio.';
        }
        if ($lastFailed) {
            $code = $lastDelivery['status_code'] ?? 'unknown';
            $when = $lastDelivery['created_at'] ?? '';
            $issues[] = "Last webhook delivery failed (HTTP {$code}".($when ? " at {$when}" : '').').';
        }

        return [
            'ok' => true,
            'configured' => true,
            'healthy' => $healthy,
            'permission_error' => false,
            'expected_url' => $expectedUrl,
            'local_secret_set' => $localSecret !== null,
            'total_webhooks' => count($webhooks),
            'webhook' => $matched ? [
                'id' => $matchedId,
                'name' => (string) ($matched['name'] ?? self::WEBHOOK_NAME),
                'url' => (string) ($matched['url'] ?? ''),
                'is_active' => $isActive,
                'events_count' => count($events),
                'required_events_count' => count(self::REQUIRED_EVENTS),
                'missing_events' => $missingEvents,
                'is_scoped' => $isScoped,
                'secret_synced' => $secretSynced,
                'failure_count' => (int) ($matched['failureCount'] ?? 0),
                'last_fired_at' => $matched['lastFiredAt'] ?? null,
            ] : null,
            'stale_webhooks' => $stale,
            'missing_events' => $missingEvents,
            'last_delivery' => $lastDelivery,
            'issues' => $issues,
            'status' => 200,
            'error' => null,
            'error_code' => null,
        ];
    }

    /**
     * Automatically create or repair the production webhook in Zernio, sync the
     * HMAC signing secret on both sides (zero copy-paste), clean up stale
     * simulation/wrong-host Scalenow webhooks, and optionally fire a test event.
     *
     * @return array<string, mixed>
     */
    public function ensureProductionWebhook(?int $actorId = null, bool $fireTest = false): array
    {
        $expectedUrl = $this->expectedUrl();

        if (! $this->zernio->apiKey()) {
            return [
                'ok' => false,
                'action' => 'none',
                'error' => 'Zernio API key is not configured yet.',
                'error_code' => 'missing_api_key',
                'status' => 422,
            ];
        }

        $listRes = $this->client->get('/webhooks/settings');
        if (! $listRes['ok']) {
            $status = (int) ($listRes['status'] ?? 0);
            $rawErr = (string) ($listRes['error'] ?? '');
            $isProfileScoped = $status === 403
                && (str_contains(strtolower($rawErr), 'profile-scoped')
                    || str_contains(strtolower((string) ($listRes['error_code'] ?? '')), 'insufficient_permissions'));

            return [
                'ok' => false,
                'action' => 'none',
                'permission_error' => $isProfileScoped,
                'error' => $isProfileScoped
                    ? 'The saved Zernio API key is profile-scoped and cannot manage webhooks (HTTP 403). Create an Account-wide (All Profiles) Read & Write API key in Zernio Dashboard and save it here.'
                    : ($rawErr !== '' ? $rawErr : "Zernio webhook API failed (HTTP {$status})."),
                'error_code' => $isProfileScoped ? 'profile_scoped_key' : ($listRes['error_code'] ?? 'api_error'),
                'status' => $status ?: 502,
            ];
        }

        $webhooks = $this->extractWebhooks($listRes['data']);
        $matched = null;
        $staleWebhooks = [];

        foreach ($webhooks as $wh) {
            $whUrl = rtrim(trim((string) ($wh['url'] ?? '')), '/');
            if ($whUrl === rtrim($expectedUrl, '/')) {
                if ($matched === null || ! empty($wh['isActive'])) {
                    $matched = $wh;
                }
            } elseif ($this->isStaleScalenowWebhook($whUrl)) {
                $staleWebhooks[] = $wh;
            }
        }

        // Guarantee a strong signing secret synced identically on both sides (zero manual copy-paste).
        $secret = $this->zernio->webhookSecret();
        $secretGenerated = false;
        if ($secret === null || strlen($secret) < 16) {
            $secret = 'whsec_'.bin2hex(random_bytes(24));
            $secretGenerated = true;
        }

        // Save encrypted secret locally BEFORE pushing to Zernio so inbound requests verify immediately.
        $this->settings->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($secret), $actorId);

        $action = 'updated';
        $webhookId = '';

        if ($matched !== null) {
            $webhookId = (string) ($matched['_id'] ?? $matched['id'] ?? '');
            $putRes = $this->client->put('/webhooks/settings', [
                '_id' => $webhookId,
                'webhookId' => $webhookId,
                'name' => self::WEBHOOK_NAME,
                'url' => $expectedUrl,
                'secret' => $secret,
                'events' => self::REQUIRED_EVENTS,
                'isActive' => true,
                'profileIds' => [],
                'accountIds' => [],
            ], 'wh-sync-'.Str::random(10));

            if (! $putRes['ok']) {
                return [
                    'ok' => false,
                    'action' => 'update_failed',
                    'error' => $putRes['error'] ?? 'Failed to update production webhook in Zernio.',
                    'error_code' => $putRes['error_code'] ?? 'update_failed',
                    'status' => (int) ($putRes['status'] ?: 502),
                ];
            }
        } else {
            $action = 'created';
            $postRes = $this->client->post('/webhooks/settings', [
                'name' => self::WEBHOOK_NAME,
                'url' => $expectedUrl,
                'secret' => $secret,
                'events' => self::REQUIRED_EVENTS,
                'isActive' => true,
            ], 'wh-create-'.Str::random(10));

            if (! $postRes['ok']) {
                return [
                    'ok' => false,
                    'action' => 'create_failed',
                    'error' => $postRes['error'] ?? 'Failed to create production webhook in Zernio.',
                    'error_code' => $postRes['error_code'] ?? 'create_failed',
                    'status' => (int) ($postRes['status'] ?: 502),
                ];
            }

            $created = (array) ($postRes['data']['webhook'] ?? $postRes['data'] ?? []);
            $webhookId = (string) ($created['_id'] ?? $created['id'] ?? '');
        }

        if ($webhookId !== '') {
            $this->settings->set('zernio.webhook_id', $webhookId, $actorId);
        }

        // Clean up dead/stale simulation webhooks on other Scalenow hosts so 404 failures stop completely.
        $staleCleaned = [];
        foreach ($staleWebhooks as $st) {
            $sid = (string) ($st['_id'] ?? $st['id'] ?? '');
            if ($sid === '' || $sid === $webhookId) {
                continue;
            }
            $delRes = $this->client->delete('/webhooks/settings', ['webhookId' => $sid]);
            if ($delRes['ok']) {
                $staleCleaned[] = ['id' => $sid, 'url' => (string) ($st['url'] ?? ''), 'action' => 'deleted'];
            } else {
                // Fallback: disable if delete is rejected
                $disRes = $this->client->put('/webhooks/settings', [
                    '_id' => $sid,
                    'webhookId' => $sid,
                    'isActive' => false,
                ]);
                if ($disRes['ok']) {
                    $staleCleaned[] = ['id' => $sid, 'url' => (string) ($st['url'] ?? ''), 'action' => 'disabled'];
                }
            }
        }

        $testResult = null;
        if ($fireTest && $webhookId !== '') {
            $tRes = $this->client->post('/webhooks/test', ['webhookId' => $webhookId]);
            $testResult = [
                'ok' => $tRes['ok'],
                'status' => (int) ($tRes['status'] ?? 0),
                'error' => $tRes['ok'] ? null : ($tRes['error'] ?? 'Test delivery failed'),
            ];
        }

        Log::info('Zernio production webhook synced', [
            'action' => $action,
            'webhook_id' => $webhookId,
            'expected_url' => $expectedUrl,
            'secret_generated' => $secretGenerated,
            'stale_cleaned_count' => count($staleCleaned),
        ]);

        return [
            'ok' => true,
            'action' => $action,
            'webhook_id' => $webhookId,
            'expected_url' => $expectedUrl,
            'secret_generated' => $secretGenerated,
            'stale_cleaned' => $staleCleaned,
            'test_result' => $testResult,
            'webhook_status' => $this->status(),
            'error' => null,
            'error_code' => null,
            'status' => 200,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function extractWebhooks(array $data): array
    {
        $raw = $data['webhooks'] ?? $data['data'] ?? (array_is_list($data) ? $data : []);

        return array_values(array_filter((array) $raw, 'is_array'));
    }

    /** @return array<string, mixed>|null */
    private function extractLatestDelivery(array $data): ?array
    {
        $logs = $data['logs'] ?? $data['data'] ?? (array_is_list($data) ? $data : []);
        $logs = array_values(array_filter((array) $logs, 'is_array'));
        if ($logs === []) {
            return null;
        }
        $latest = $logs[0];

        return [
            'event' => (string) ($latest['event'] ?? ''),
            'url' => (string) ($latest['url'] ?? ''),
            'status' => strtolower((string) ($latest['status'] ?? 'unknown')),
            'status_code' => isset($latest['statusCode']) ? (int) $latest['statusCode'] : null,
            'error_message' => isset($latest['errorMessage']) ? (string) $latest['errorMessage'] : null,
            'response_time' => isset($latest['responseTime']) ? (int) $latest['responseTime'] : null,
            'created_at' => (string) ($latest['createdAt'] ?? ''),
        ];
    }

    private function isStaleScalenowWebhook(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if (! str_ends_with($path, '/api/webhooks/zernio')) {
            return false;
        }
        $expectedHost = strtolower((string) parse_url($this->expectedUrl(), PHP_URL_HOST));

        return $host !== '' && $host !== $expectedHost
            && (str_contains($host, 'scalenowbd.com') || str_contains($host, 'simulation.'));
    }
}
