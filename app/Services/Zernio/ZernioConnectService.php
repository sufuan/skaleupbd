<?php

namespace App\Services\Zernio;

use App\Models\AppNotification;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\SellerSetting;
use App\Services\Ai\SchemaGuard;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Seller self-connect orchestration for Facebook Page (Messenger) via Zernio.
 *
 * Security & billing guarantees:
 * - Feature switch (seller_settings.zernio_connect_enabled) defaults OFF.
 * - Global account cap (zernio.max_connected_accounts, default 2) blocks new
 *   connections when reached and alerts Platform Admin (deduped 1/hour).
 * - Always requests scopes=messaging ONLY (strictly excludes Ads permissions).
 * - Uses an HMAC-signed, expiring (20 min), single-use `connect_state` token
 *   bound to business_id & user_id (rejects tampered, expired, or replayed state).
 * - Enforces redirect_url host allowlist (zero open redirect).
 * - On callback, fetches live account metadata from Zernio, checks ownership,
 *   updates channel_connections (channel='zernio'), and clears any pending
 *   7-day deletion deadline.
 */
class ZernioConnectService
{
    public const REQUIRED_SCOPES = 'messaging';

    public const STATE_TTL_MINUTES = 20;

    public const DEFAULT_MAX_ACCOUNTS = 2;

    /** Exact Bangla notice shown to sellers before Facebook OAuth redirect. */
    public const BANGLA_CONNECT_NOTICE = 'পরবর্তী ধাপে Facebook-এর অনুমতির পর্দায় অ্যাপের নাম হিসেবে "Marketing Connector" দেখাবে — এতে চিন্তার কিছু নেই, এটি আমাদের অনুমোদিত মেসেঞ্জার সংযোগ মাধ্যম। সেখান থেকে আপনার দোকানের Facebook Page নির্বাচন করুন। আমরা কখনোই আপনার বিজ্ঞাপন বা Ads চালানোর কোনো অনুমতি চাই না — শুধু Messenger মেসেজের অনুমতি নেওয়া হয়।';

    /** Exact English notice shown alongside Bangla before Facebook OAuth redirect. */
    public const ENGLISH_CONNECT_NOTICE = "On the next screen Facebook will show the app name 'Marketing Connector'. This is our approved Messenger connection tool. Select your shop's Facebook Page. We never ask for any Ads permission, only Messenger permission.";

    /** Short notice shown on the reconnect state (Bangla & English). */
    public const BANGLA_RECONNECT_NOTICE = 'পুনরায় সংযোগ করার সময় Facebook-এ "Marketing Connector" দেখাবে — আপনার দোকানের Page নির্বাচন করুন। কোনো Ads অনুমতি চাওয়া হয় না।';

    public const ENGLISH_RECONNECT_NOTICE = "When reconnecting, Facebook will show 'Marketing Connector' — select your shop's Page. We never ask for Ads permission.";

    public function __construct(
        private readonly ZernioClient $client,
        private readonly ZernioProfileService $profiles,
        private readonly SettingsService $settings,
    ) {}

    public function isEnabledForBusiness(int $businessId): bool
    {
        if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'zernio_connect_enabled')) {
            return false;
        }

        return (bool) (SellerSetting::forBusiness($businessId)->value('zernio_connect_enabled') ?? false);
    }

    public function setEnabledForBusiness(int $businessId, bool $enabled): SellerSetting
    {
        if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'zernio_connect_enabled')) {
            throw new \RuntimeException('Pending migrations required before enabling Zernio self-connect. Run php artisan migrate.');
        }

        return SellerSetting::updateOrCreate(
            ['business_id' => $businessId],
            ['zernio_connect_enabled' => $enabled],
        );
    }

    public function maxConnectedAccounts(): int
    {
        return max(0, (int) $this->settings->get('zernio.max_connected_accounts', self::DEFAULT_MAX_ACCOUNTS));
    }

    public function setMaxConnectedAccounts(int $max, ?int $actorId = null): void
    {
        $this->settings->set('zernio.max_connected_accounts', max(0, $max), $actorId);
    }

    public function activeConnectedAccountCount(): int
    {
        return ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('status', '!=', 'disconnected')
            ->count();
    }

    /**
     * Build a seller-safe status payload scoped strictly to $businessId.
     * Never exposes API keys, tokens, or another shop's data.
     *
     * @return array<string, mixed>
     */
    public function statusForBusiness(int $businessId): array
    {
        $enabled = $this->isEnabledForBusiness($businessId);
        // Pick Facebook/Messenger Zernio row (exclude TikTok & Instagram Zernio rows)
        $conn = ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL)
            ->orderByRaw("CASE WHEN status = 'connected' THEN 0 ELSE 1 END")
            ->latest('id')
            ->get()
            ->first(fn (ChannelConnection $c) => ! in_array(strtolower((string) (($c->meta ?? [])['platform'] ?? 'facebook')), ['tiktok', 'instagram'], true));

        $meta = (array) ($conn?->meta ?? []);
        $hasDeleteAfter = SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at');
        $hasDisconnectedAt = SchemaGuard::hasColumn('channel_connections', 'disconnected_at');
        $hasScopes = SchemaGuard::hasColumn('channel_connections', 'scopes_json');

        $deleteAfter = ($conn && $hasDeleteAfter) ? $conn->zernio_delete_after_at : null;
        $disconnectedAt = ($conn && $hasDisconnectedAt) ? $conn->disconnected_at : null;
        $scopes = ($conn && $hasScopes) ? array_values((array) ($conn->scopes_json ?? [])) : [];

        $exp = $conn?->effectiveTokenExpiresAt();
        $isExpired = $conn !== null && $conn->isTokenExpired();
        $isExpiringSoon = $conn !== null && $conn->isTokenExpiringSoon(7);
        $isConnected = $conn !== null && $conn->status !== 'disconnected' && ! $isExpired;
        $needsReconnect = $isExpired
            || ($conn !== null
                && $conn->status === 'disconnected'
                && $deleteAfter === null
                && empty($meta['zernio_deleted_at']));

        return [
            'enabled' => $enabled,
            'billing_blocked' => $this->client->isBillingBlocked(),
            'cap_reached' => ! $isConnected && $this->activeConnectedAccountCount() >= $this->maxConnectedAccounts(),
            'notice_bn' => self::BANGLA_CONNECT_NOTICE,
            'notice_en' => self::ENGLISH_CONNECT_NOTICE,
            'reconnect_notice_bn' => self::BANGLA_RECONNECT_NOTICE,
            'reconnect_notice_en' => self::ENGLISH_RECONNECT_NOTICE,
            'connection' => $conn ? [
                'id' => $conn->id,
                'status' => $isExpired ? 'expired' : $conn->status,
                'is_connected' => $isConnected,
                'is_expired' => $isExpired,
                'is_expiring_soon' => $isExpiringSoon,
                'needs_reconnect' => $needsReconnect,
                'token_expires_at' => $exp?->toIso8601String(),
                'token_expires_at_label' => $exp ? \App\Support\DhakaTime::fmt($exp, 'd/m/Y') : null,
                'display_name' => $conn->display_name,
                'page_id' => (string) ($meta['page_id'] ?? ''),
                'picture_url' => (string) ($meta['picture_url'] ?? ''),
                'username' => (string) ($meta['username'] ?? ''),
                'last_error' => $conn->last_error !== null
                    ? trim((string) preg_replace('/zernio/i', 'Messenger', (string) $conn->last_error))
                    : null,
                'disconnected_at' => $disconnectedAt instanceof \Carbon\CarbonInterface ? $disconnectedAt->toIso8601String() : ($disconnectedAt ? (string) $disconnectedAt : null),
                'delete_after_at' => $deleteAfter instanceof \Carbon\CarbonInterface ? $deleteAfter->toIso8601String() : ($deleteAfter ? (string) $deleteAfter : null),
                'scopes' => $scopes,
            ] : null,
        ];
    }

    /**
     * Build a seller-safe Instagram OAuth status payload scoped strictly to $businessId.
     * Exposes honest states: connected | pending | expired | needs_attention | disconnected | unsupported | configuration_required.
     * Never exposes API keys, tokens, or another shop's data.
     *
     * @return array<string, mixed>
     */
    public function instagramStatusForBusiness(int $businessId): array
    {
        $enabled = $this->isEnabledForBusiness($businessId);
        $conn = ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL)
            ->orderByRaw("CASE WHEN status = 'connected' THEN 0 ELSE 1 END")
            ->latest('id')
            ->get()
            ->first(fn (ChannelConnection $c) => strtolower((string) (($c->meta ?? [])['platform'] ?? '')) === 'instagram');

        $meta = (array) ($conn?->meta ?? []);
        $hasDeleteAfter = SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at');
        $hasDisconnectedAt = SchemaGuard::hasColumn('channel_connections', 'disconnected_at');
        $hasScopes = SchemaGuard::hasColumn('channel_connections', 'scopes_json');

        $deleteAfter = ($conn && $hasDeleteAfter) ? $conn->zernio_delete_after_at : null;
        $disconnectedAt = ($conn && $hasDisconnectedAt) ? $conn->disconnected_at : null;
        $scopes = ($conn && $hasScopes) ? array_values((array) ($conn->scopes_json ?? [])) : [];

        $exp = $conn?->effectiveTokenExpiresAt();
        $isExpired = $conn !== null && $conn->isTokenExpired();
        $isExpiringSoon = $conn !== null && $conn->isTokenExpiringSoon(7);
        $isConnected = $conn !== null && $conn->status === 'connected' && ! $isExpired;
        $needsReconnect = $isExpired
            || ($conn !== null
                && $conn->status === 'disconnected'
                && $deleteAfter === null
                && empty($meta['zernio_deleted_at']));

        $effectiveState = 'configuration_required';
        if ($conn !== null) {
            if ($isExpired) {
                $effectiveState = 'expired';
            } elseif ($conn->status === 'error' || $conn->status === 'needs_attention') {
                $effectiveState = 'needs_attention';
            } elseif ($conn->status === 'disconnected') {
                $effectiveState = 'disconnected';
            } elseif ($conn->status === 'pending') {
                $effectiveState = 'pending';
            } elseif ($isConnected) {
                $effectiveState = 'connected';
            }
        } elseif ($enabled) {
            $effectiveState = 'disconnected';
        }

        return [
            'enabled' => $enabled,
            'state' => $effectiveState,
            'billing_blocked' => $this->client->isBillingBlocked(),
            'cap_reached' => ! $isConnected && $this->activeConnectedAccountCount() >= $this->maxConnectedAccounts(),
            'requirements' => [
                'account_type' => 'Instagram Professional (Business or Creator)',
                'linked_facebook_page' => true,
                'messaging_access' => 'Allow access to messages enabled in Instagram settings',
            ],
            'connection' => $conn ? [
                'id' => $conn->id,
                'status' => $effectiveState,
                'is_connected' => $isConnected,
                'is_expired' => $isExpired,
                'is_expiring_soon' => $isExpiringSoon,
                'needs_reconnect' => $needsReconnect,
                'token_expires_at' => $exp?->toIso8601String(),
                'token_expires_at_label' => $exp ? \App\Support\DhakaTime::fmt($exp, 'd/m/Y') : null,
                'display_name' => $conn->display_name,
                'ig_user_id' => (string) ($meta['ig_user_id'] ?? ($meta['platform_user_id'] ?? '')),
                'linked_page_id' => (string) ($meta['page_id'] ?? ''),
                'account_type' => (string) ($meta['account_type'] ?? 'professional'),
                'picture_url' => (string) ($meta['picture_url'] ?? ''),
                'username' => (string) ($meta['username'] ?? ''),
                'last_error' => $conn->last_error !== null
                    ? trim((string) preg_replace('/zernio/i', 'Instagram', (string) $conn->last_error))
                    : null,
                'disconnected_at' => $disconnectedAt instanceof \Carbon\CarbonInterface ? $disconnectedAt->toIso8601String() : ($disconnectedAt ? (string) $disconnectedAt : null),
                'delete_after_at' => $deleteAfter instanceof \Carbon\CarbonInterface ? $deleteAfter->toIso8601String() : ($deleteAfter ? (string) $deleteAfter : null),
                'scopes' => $scopes,
            ] : null,
        ];
    }

    /**
     * Start the Facebook Page (Messenger-only), TikTok Business, or Instagram Professional OAuth flow for $businessId.
     *
     * @return array{ok: bool, auth_url: ?string, error: ?string, error_code: ?string, status: int}
     */
    public function startConnect(int $businessId, int $userId, string $callbackBaseUrl, ?string $reconnectAccountId = null, string $platform = 'facebook'): array
    {
        $rawPlatform = strtolower(trim($platform));
        $platform = in_array($rawPlatform, ['facebook', 'tiktok', 'instagram'], true) ? $rawPlatform : 'facebook';
        $channelLabel = match ($platform) {
            'tiktok' => 'TikTok',
            'instagram' => 'Instagram Messaging',
            default => 'Facebook Page Messenger',
        };

        $tiktokAllowed = $platform === 'tiktok'
            && SchemaGuard::hasTable('seller_settings')
            && SchemaGuard::hasColumn('seller_settings', 'tiktok_enabled')
            && (bool) (SellerSetting::forBusiness($businessId)->value('tiktok_enabled') ?? false);

        if (! $this->isEnabledForBusiness($businessId) && ! $tiktokAllowed) {
            return [
                'ok' => false,
                'auth_url' => null,
                'error' => "{$channelLabel} self-connect is not enabled for this shop yet.",
                'error_code' => 'feature_disabled',
                'status' => 403,
            ];
        }

        if ($this->client->isBillingBlocked()) {
            return [
                'ok' => false,
                'auth_url' => null,
                'error' => "{$channelLabel} connection is temporarily paused by platform billing. Please contact support.",
                'error_code' => 'billing_blocked',
                'status' => 503,
            ];
        }

        if (! $this->isAllowedCallbackUrl($callbackBaseUrl)) {
            return [
                'ok' => false,
                'auth_url' => null,
                'error' => 'Invalid callback URL.',
                'error_code' => 'invalid_redirect_url',
                'status' => 400,
            ];
        }

        // Verify ownership if reconnecting an explicit account id.
        $existingConn = null;
        if ($reconnectAccountId !== null && trim($reconnectAccountId) !== '') {
            $existingConn = ChannelConnection::where('channel', ZernioService::CHANNEL)
                ->where('external_id', trim($reconnectAccountId))
                ->first();
            if (! $existingConn || (int) $existingConn->business_id !== $businessId) {
                return [
                    'ok' => false,
                    'auth_url' => null,
                    'error' => 'Cannot reconnect an account that does not belong to your shop.',
                    'error_code' => 'forbidden_account',
                    'status' => 403,
                ];
            }
        } else {
            // Auto-detect an existing connection for this shop on the SAME platform so
            // reconnect preserves accountId and never collides across Facebook, TikTok, and Instagram.
            $existingConn = ChannelConnection::where('business_id', $businessId)
                ->where('channel', ZernioService::CHANNEL)
                ->latest('id')
                ->get()
                ->first(function (ChannelConnection $c) use ($platform) {
                    $p = strtolower((string) (($c->meta ?? [])['platform'] ?? 'facebook'));
                    if ($platform === 'facebook') {
                        return ! in_array($p, ['tiktok', 'instagram'], true);
                    }

                    return $p === $platform;
                });
        }

        $alreadyCountedAsActive = $existingConn !== null && $existingConn->status !== 'disconnected';
        if (! $alreadyCountedAsActive && $this->activeConnectedAccountCount() >= $this->maxConnectedAccounts()) {
            $this->notifyAdminCapReached($businessId, $platform);

            return [
                'ok' => false,
                'auth_url' => null,
                'error' => "Maximum connected {$channelLabel} accounts limit reached. Platform admin has been notified.",
                'error_code' => 'account_cap_reached',
                'status' => 429,
            ];
        }

        // 1. Ensure 1 seller = 1 Zernio profile (idempotent).
        $profileRes = $this->profiles->ensureProfileForBusiness($businessId);
        if (! $profileRes['ok'] || ! $profileRes['profile_id']) {
            $safeErr = $profileRes['error']
                ? trim((string) preg_replace('/zernio/i', $channelLabel, (string) $profileRes['error']))
                : "Could not prepare {$channelLabel} connection profile.";

            return [
                'ok' => false,
                'auth_url' => null,
                'error' => $safeErr,
                'error_code' => $profileRes['error_code'] ?? 'profile_error',
                'status' => 502,
            ];
        }

        $profileId = (string) $profileRes['profile_id'];
        $this->profiles->assertOwnership($businessId, $profileId);

        // 2. Build signed, expiring, single-use state token bound to this shop, user & platform.
        $stateToken = $this->issueStateToken($businessId, $userId, $profileId, null, $platform);
        $sep = str_contains($callbackBaseUrl, '?') ? '&' : '?';
        $redirectUrl = $callbackBaseUrl.$sep.'connect_state='.urlencode($stateToken);

        // 3. Request platform-specific OAuth connect URL.
        if ($platform === 'tiktok') {
            $query = [
                'profileId' => $profileId,
                'redirect_url' => $redirectUrl,
            ];
            if ($existingConn && ! empty($existingConn->external_id) && empty(($existingConn->meta ?? [])['zernio_deleted_at'])) {
                $query['reconnectAccountId'] = (string) $existingConn->external_id;
            }
            $res = $this->client->get('/connect/tiktok', $query);
        } elseif ($platform === 'instagram') {
            $scopes = self::REQUIRED_SCOPES;
            if (str_contains(strtolower($scopes), 'ads')) {
                throw new \LogicException('Ads scopes are strictly forbidden in Zernio connect requests.');
            }
            $query = [
                'profileId' => $profileId,
                'redirect_url' => $redirectUrl,
                'scopes' => $scopes,
            ];
            if ($existingConn && ! empty($existingConn->external_id) && empty(($existingConn->meta ?? [])['zernio_deleted_at'])) {
                $query['reconnectAccountId'] = (string) $existingConn->external_id;
            }
            $res = $this->client->get('/connect/instagram', $query);
        } else {
            // Request Facebook Messenger-only connect URL (STRICTLY NO Ads scopes).
            $scopes = self::REQUIRED_SCOPES;
            if (str_contains(strtolower($scopes), 'ads')) {
                throw new \LogicException('Ads scopes are strictly forbidden in Zernio connect requests.');
            }

            $query = [
                'profileId' => $profileId,
                'redirect_url' => $redirectUrl,
                'scopes' => $scopes,
                'welcome' => 'true',
            ];
            if ($existingConn && ! empty($existingConn->external_id) && empty(($existingConn->meta ?? [])['zernio_deleted_at'])) {
                $query['reconnectAccountId'] = (string) $existingConn->external_id;
            }
            $res = $this->client->get('/connect/facebook', $query);
        }

        if (! $res['ok']) {
            $safeErr = $res['error']
                ? trim((string) preg_replace('/zernio/i', $channelLabel, (string) $res['error']))
                : "Could not get {$channelLabel} connect link.";

            return [
                'ok' => false,
                'auth_url' => null,
                'error' => $safeErr,
                'error_code' => $res['error_code'] ?? 'connect_failed',
                'status' => $res['status'] === 402 ? 503 : 502,
            ];
        }

        $authUrl = trim((string) ($res['data']['authUrl'] ?? ''));
        if ($authUrl === '' || ! str_starts_with($authUrl, 'https://')) {
            return [
                'ok' => false,
                'auth_url' => null,
                'error' => "Invalid {$channelLabel} authorization URL returned.",
                'error_code' => 'invalid_auth_url',
                'status' => 502,
            ];
        }

        return [
            'ok' => true,
            'auth_url' => $authUrl,
            'error' => null,
            'error_code' => null,
            'status' => 200,
        ];
    }

    /**
     * Handle OAuth callback from Zernio: validate signed single-use state,
     * verify tenant ownership, fetch Page metadata, and save channel_connections.
     *
     * @param  array<string, mixed>  $queryParams
     * @return array{ok: bool, connection: ?ChannelConnection, error: ?string, error_code: ?string, status: int}
     */
    public function handleCallback(int $authenticatedBusinessId, int $authenticatedUserId, array $queryParams): array
    {
        $stateToken = trim((string) ($queryParams['connect_state'] ?? ''));
        $state = $this->consumeStateToken($stateToken);
        if (! $state['ok']) {
            return [
                'ok' => false,
                'connection' => null,
                'error' => $state['error'],
                'error_code' => $state['error_code'],
                'status' => 403,
            ];
        }

        // Strict tenant & actor verification on callback.
        if ((int) $state['business_id'] !== $authenticatedBusinessId) {
            Log::warning('Zernio OAuth callback cross-tenant state mismatch', [
                'expected_business_id' => (int) $state['business_id'],
                'actual_business_id' => $authenticatedBusinessId,
            ]);

            return [
                'ok' => false,
                'connection' => null,
                'error' => 'Invalid shop state for this connection callback.',
                'error_code' => 'tenant_mismatch',
                'status' => 403,
            ];
        }

        $statePlatform = strtolower((string) ($state['platform'] ?? 'facebook'));
        if (! in_array($statePlatform, ['facebook', 'tiktok', 'instagram'], true)) {
            $statePlatform = 'facebook';
        }
        $label = match ($statePlatform) {
            'tiktok' => 'TikTok',
            'instagram' => 'Instagram',
            default => 'Facebook',
        };

        // Handle upstream OAuth refusal/errors cleanly.
        $upstreamError = trim((string) ($queryParams['error'] ?? ''));
        if ($upstreamError !== '') {
            $detail = trim((string) ($queryParams['error_message'] ?? $queryParams['error_reason'] ?? $upstreamError));

            return [
                'ok' => false,
                'connection' => null,
                'platform' => $statePlatform,
                'error' => "{$label} connection was not completed: ".substr($detail, 0, 200),
                'error_code' => $upstreamError,
                'status' => 422,
            ];
        }

        $accountId = trim((string) ($queryParams['accountId'] ?? ''));
        $returnedProfileId = trim((string) ($queryParams['profileId'] ?? $state['profile_id']));
        if ($accountId === '') {
            return [
                'ok' => false,
                'connection' => null,
                'platform' => $statePlatform,
                'error' => "Missing account information in {$label} callback.",
                'error_code' => 'missing_account_id',
                'status' => 422,
            ];
        }

        if ($returnedProfileId !== '' && $returnedProfileId !== (string) $state['profile_id']) {
            return [
                'ok' => false,
                'connection' => null,
                'platform' => $statePlatform,
                'error' => 'Returned connection profile does not match your shop.',
                'error_code' => 'profile_mismatch',
                'status' => 403,
            ];
        }

        // Prevent hijacking an account actively linked to another business (disconnected rows can be cleanly re-linked).
        $existingOwner = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('external_id', $accountId)
            ->first();
        if ($existingOwner && $existingOwner->status !== 'disconnected' && (int) $existingOwner->business_id !== $authenticatedBusinessId) {
            return [
                'ok' => false,
                'connection' => null,
                'platform' => $statePlatform,
                'error' => "This {$label} account is already linked to another shop.",
                'error_code' => 'account_already_linked',
                'status' => 403,
            ];
        }

        // Fetch live account metadata (name, photo, IDs, granted scopes).
        $acctRes = $this->client->get('/accounts/'.rawurlencode($accountId));
        if (! $acctRes['ok']) {
            return [
                'ok' => false,
                'connection' => null,
                'platform' => $statePlatform,
                'error' => $acctRes['error'] ?? "Could not fetch connected {$label} account details.",
                'error_code' => $acctRes['error_code'] ?? 'account_fetch_failed',
                'status' => 502,
            ];
        }

        $account = (array) ($acctRes['data']['account'] ?? $acctRes['data'] ?? []);
        $rawProfile = $account['profileId'] ?? $state['profile_id'];
        $acctProfileId = is_array($rawProfile)
            ? (string) ($rawProfile['_id'] ?? $rawProfile['id'] ?? $state['profile_id'])
            : (string) $rawProfile;
        if ($acctProfileId !== (string) $state['profile_id']) {
            return [
                'ok' => false,
                'connection' => null,
                'platform' => $statePlatform,
                'error' => 'Connected account profile does not belong to this shop.',
                'error_code' => 'profile_mismatch',
                'status' => 403,
            ];
        }

        $this->profiles->assertOwnership($authenticatedBusinessId, $acctProfileId);

        $detectedPlatform = strtolower((string) ($account['platform'] ?? $statePlatform));
        if ($detectedPlatform === 'ig') {
            $detectedPlatform = 'instagram';
        } elseif ($detectedPlatform === 'tt') {
            $detectedPlatform = 'tiktok';
        } elseif (in_array($detectedPlatform, ['fb', 'messenger'], true)) {
            $detectedPlatform = 'facebook';
        }
        // Prevent cross-platform callback spoofing: returned account platform must match initiated OAuth platform.
        if (in_array($detectedPlatform, ['facebook', 'tiktok', 'instagram'], true) && $detectedPlatform !== $statePlatform) {
            return [
                'ok' => false,
                'connection' => null,
                'platform' => $statePlatform,
                'error' => "Returned account platform ({$detectedPlatform}) does not match expected {$label} connection.",
                'error_code' => 'platform_mismatch',
                'status' => 422,
            ];
        }
        $platform = $statePlatform;

        // Enforce provider account eligibility requirements (no personal accounts for TikTok/Instagram).
        $rawAccountType = strtolower(trim((string) (
            $account['accountType']
            ?? $account['account_type']
            ?? $account['metadata']['accountType']
            ?? $account['metadata']['account_type']
            ?? ''
        )));
        if ($platform === 'tiktok') {
            $rawFlavor = strtolower((string) ($account['metadata']['apiFlavor'] ?? $account['connectionType'] ?? $account['appType'] ?? ''));
            if (in_array($rawAccountType, ['personal', 'creator'], true) || str_contains($rawFlavor, 'developer') || str_contains($rawFlavor, 'personal')) {
                return [
                    'ok' => false,
                    'connection' => null,
                    'platform' => 'tiktok',
                    'error' => 'Only TikTok Business Accounts are supported for Direct Messaging. Personal or Creator accounts cannot be connected.',
                    'error_code' => 'unsupported_account_type',
                    'status' => 422,
                ];
            }
        }
        if ($platform === 'instagram') {
            if (in_array($rawAccountType, ['personal', 'unsupported'], true)) {
                return [
                    'ok' => false,
                    'connection' => null,
                    'platform' => 'instagram',
                    'error' => 'Only Instagram Professional (Business or Creator) accounts are supported for Messaging. Please switch to a Professional account first.',
                    'error_code' => 'unsupported_account_type',
                    'status' => 422,
                ];
            }
            $rawScopes = array_values(array_filter(array_map(fn ($s) => strtolower(trim((string) $s)), (array) ($account['scopeAreas'] ?? $account['scopes'] ?? []))));
            if ($rawScopes !== []) {
                $hasMsgScope = false;
                foreach ($rawScopes as $sc) {
                    if (str_contains($sc, 'messaging') || str_contains($sc, 'message')) {
                        $hasMsgScope = true;
                        break;
                    }
                }
                if (! $hasMsgScope) {
                    return [
                        'ok' => false,
                        'connection' => null,
                        'platform' => 'instagram',
                        'error' => 'Instagram messaging permission was not granted. Please allow message access and try again.',
                        'error_code' => 'missing_messaging_permission',
                        'status' => 422,
                    ];
                }
            }
        }

        $pageId = trim((string) ($account['metadata']['pageId'] ?? $account['metadata']['linkedPageId'] ?? ($platform === 'facebook' ? ($account['platformUserId'] ?? '') : '')));
        $igUserId = trim((string) ($account['platformUserId'] ?? $account['metadata']['igUserId'] ?? $account['metadata']['instagramAccountId'] ?? ''));
        $defaultName = match ($platform) {
            'tiktok' => 'TikTok Account',
            'instagram' => 'Instagram Account',
            default => 'Facebook Page',
        };
        $displayName = trim((string) ($account['displayName'] ?? $account['username'] ?? ($queryParams['username'] ?? $defaultName)));
        $pictureUrl = trim((string) ($account['profilePicture'] ?? ''));
        $username = ltrim(trim((string) ($account['username'] ?? ($queryParams['username'] ?? ''))), '@');
        $profileUrl = trim((string) ($account['profileUrl'] ?? ''));
        $scopeAreas = array_values(array_filter(array_map('strval', (array) ($account['scopeAreas'] ?? $account['scopes'] ?? ($platform === 'tiktok' ? [] : [self::REQUIRED_SCOPES])))));

        $meta = (array) ($existingOwner?->meta ?? []);
        $meta['platform'] = $platform;
        $meta['picture_url'] = $pictureUrl;
        $meta['username'] = $username;
        $meta['profile_url'] = $profileUrl;
        if ($platform === 'tiktok') {
            unset($meta['page_id'], $meta['ig_user_id']);
            if (! empty($account['platformUserId'])) {
                $meta['platform_user_id'] = (string) $account['platformUserId'];
            }
        } elseif ($platform === 'instagram') {
            if ($igUserId !== '') {
                $meta['ig_user_id'] = $igUserId;
                $meta['platform_user_id'] = $igUserId;
            }
            if ($pageId !== '') {
                $meta['page_id'] = $pageId;
            } else {
                unset($meta['page_id']);
            }
            $meta['account_type'] = $rawAccountType !== '' ? $rawAccountType : 'professional';
        } else {
            unset($meta['ig_user_id']);
            $meta['page_id'] = $pageId;
        }
        unset($meta['disconnect_reason'], $meta['zernio_deleted_at']);

        // Upsert & cancel any pending 7-day deletion deadline.
        $attrs = [
            'business_id' => $authenticatedBusinessId,
            'parent_external_id' => $acctProfileId,
            'display_name' => $displayName,
            'connect_method' => 'oauth',
            'status' => 'connected',
            'connected_by' => $authenticatedUserId,
            'last_error' => null,
            'last_checked_at' => now(),
            'meta' => $meta,
        ];
        if (SchemaGuard::hasColumn('channel_connections', 'disconnected_at')) {
            $attrs['disconnected_at'] = null;
        }
        if (SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at')) {
            $attrs['zernio_delete_after_at'] = null;
        }
        if (SchemaGuard::hasColumn('channel_connections', 'scopes_json')) {
            $attrs['scopes_json'] = $scopeAreas;
        }
        if ($platform === 'tiktok') {
            $rawType = strtolower((string) ($account['metadata']['apiFlavor'] ?? $account['connectionType'] ?? $account['appType'] ?? ''));
            $connType = str_contains($rawType, 'developer')
                ? 'developer_app'
                : (str_contains($rawType, 'business') ? 'business_app' : 'unknown');
            if (SchemaGuard::hasColumn('channel_connections', 'tiktok_connection_type')) {
                $attrs['tiktok_connection_type'] = $connType;
            }
            if (SchemaGuard::hasColumn('channel_connections', 'last_verified_at')) {
                $attrs['last_verified_at'] = now();
            }
        }

        $conn = ChannelConnection::updateOrCreate(
            ['channel' => ZernioService::CHANNEL, 'external_id' => $accountId],
            $attrs,
        );

        return [
            'ok' => true,
            'connection' => $conn,
            'platform' => $platform,
            'error' => null,
            'error_code' => null,
            'status' => 200,
        ];
    }

    public function issueStateToken(int $businessId, int $userId, string $profileId, ?int $ttlMinutes = null, string $platform = 'facebook'): string
    {
        $ttl = $ttlMinutes ?? self::STATE_TTL_MINUTES;
        $rawPlat = strtolower(trim($platform));
        $platform = in_array($rawPlat, ['facebook', 'tiktok', 'instagram'], true) ? $rawPlat : 'facebook';
        $nonce = Str::random(32);
        $payload = [
            'nonce' => $nonce,
            'business_id' => $businessId,
            'user_id' => $userId,
            'profile_id' => $profileId,
            'platform' => $platform,
            'exp' => now()->addMinutes($ttl)->timestamp,
        ];

        Cache::put($this->stateCacheKey($nonce), [
            'business_id' => $businessId,
            'user_id' => $userId,
            'profile_id' => $profileId,
            'platform' => $platform,
        ], now()->addMinutes($ttl));

        $encoded = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, $this->signingKey());

        return $encoded.'.'.$sig;
    }

    /** @return array{ok: bool, business_id?: int, user_id?: int, profile_id?: string, platform?: string, error?: string, error_code?: string} */
    public function consumeStateToken(string $token): array
    {
        if ($token === '' || ! str_contains($token, '.')) {
            return ['ok' => false, 'error' => 'Missing or malformed OAuth state.', 'error_code' => 'invalid_state'];
        }

        [$encoded, $givenSig] = explode('.', $token, 2);
        $expectedSig = hash_hmac('sha256', $encoded, $this->signingKey());
        if (! hash_equals($expectedSig, $givenSig)) {
            return ['ok' => false, 'error' => 'Tampered OAuth state rejected.', 'error_code' => 'tampered_state'];
        }

        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
        $payload = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($payload) || empty($payload['nonce']) || empty($payload['business_id']) || empty($payload['exp'])) {
            return ['ok' => false, 'error' => 'Malformed OAuth state payload.', 'error_code' => 'invalid_state'];
        }

        if (now()->timestamp > (int) $payload['exp']) {
            Cache::forget($this->stateCacheKey((string) $payload['nonce']));

            return ['ok' => false, 'error' => 'Connection link expired. Please try connecting again.', 'error_code' => 'expired_state'];
        }

        // Single-use atomic consume: replay returns null and is rejected.
        $cached = Cache::pull($this->stateCacheKey((string) $payload['nonce']));
        if (! is_array($cached) || (int) ($cached['business_id'] ?? 0) !== (int) $payload['business_id']) {
            return ['ok' => false, 'error' => 'Connection state already used or invalid. Please start again.', 'error_code' => 'replayed_state'];
        }

        return [
            'ok' => true,
            'business_id' => (int) $payload['business_id'],
            'user_id' => (int) ($payload['user_id'] ?? 0),
            'profile_id' => (string) ($payload['profile_id'] ?? ''),
            'platform' => (string) ($payload['platform'] ?? $cached['platform'] ?? 'facebook'),
        ];
    }

    public function isAllowedCallbackUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if (! in_array($scheme, ['https', 'http'], true) || $host === '') {
            return false;
        }
        if (app()->environment('production') && $scheme !== 'https') {
            return false;
        }
        if (! in_array($path, ['/settings/zernio/callback', '/settings/channels/tiktok/callback', '/settings/channels/instagram/callback'], true)) {
            return false;
        }

        $allowedHosts = array_values(array_unique(array_filter([
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            strtolower((string) request()?->getHost()),
        ])));

        return in_array($host, $allowedHosts, true);
    }

    private function notifyAdminCapReached(int $businessId, string $platform = 'facebook'): void
    {
        $alreadyAlerted = AppNotification::whereNull('business_id')
            ->where('kind', 'zernio_account_cap_reached')
            ->where('created_at', '>=', now()->subHour())
            ->exists();

        if ($alreadyAlerted) {
            return;
        }

        $shopName = (string) (Business::whereKey($businessId)->value('name') ?? ('Shop #'.$businessId));
        $cap = $this->maxConnectedAccounts();
        $acctLabel = match ($platform) {
            'tiktok' => 'a TikTok account',
            'instagram' => 'an Instagram account',
            default => 'a Facebook Page',
        };
        AppNotification::create([
            'business_id' => null,
            'kind' => 'zernio_account_cap_reached',
            'title' => 'Zernio Connected Account Cap Reached',
            'body' => "{$shopName} tried to connect {$acctLabel}, but the global cap ({$cap} connected Zernio accounts) has been reached. Raise the cap in Settings -> API Connection -> Messaging Channels if billing is ready.",
            'link' => '/settings?group=api&tab=channels',
        ]);
    }

    private function stateCacheKey(string $nonce): string
    {
        return 'zernio_oauth_state:'.hash('sha256', $nonce);
    }

    private function signingKey(): string
    {
        return (string) config('app.key', 'scalenow-zernio-state-key');
    }
}
