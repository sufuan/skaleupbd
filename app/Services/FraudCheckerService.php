<?php

namespace App\Services;

use App\Models\CourierMethod;
use App\Services\Couriers\DriverFactory;
use App\Services\Couriers\PathaoDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Independent Multi-Courier Central-First Fraud Checker with Authorized Seller Fallback Pool.
 *
 * Covers ALL fraud-capable couriers independently (`STEADFAST`, `PATHAO`, `PAPERFLY`, `ECOURIER`,
 * plus optional `CUSTOM_AGGREGATOR` covering multi-courier results including RedX/Carrybee):
 *
 *   For EACH courier:
 *     Priority 1: Platform Central credentials for that courier (always attempted first).
 *     Priority 2: Explicitly opted-in Seller-Connected API pool (`shared_fraud_checker_enabled = true`
 *                 AND `is_active = true`) for THAT courier — rotating Seller 1 -> Seller 2 -> Seller 3
 *                 with cooldowns & bounded retries.
 *     Fallback:   If all providers across all couriers fail -> clear unavailable response (never fabricated).
 *
 * Strict API Scope Guarantee:
 *   Shared seller credentials ONLY ever call the read-only phone fraud-check endpoint for that courier:
 *     - Steadfast: GET  https://portal.packzy.com/api/v1/fraud_check/score/{phone}
 *     - Pathao:    POST https://merchant.pathao.com/api/v1/login -> POST /api/v1/user/success
 *     - Paperfly:  POST https://go-app.paperfly.com.bd/merchant/api/react/smart-check/smart-check-v2.php
 *     - eCourier:  POST https://backoffice.ecourier.com.bd/api/fraud-status-check
 *   NEVER calls parcel creation, booking, tracking, status, payments, or seller delivery history!
 */
class FraudCheckerService
{
    public const STEADFAST_FRAUD_ENDPOINT_BASE = 'https://portal.packzy.com/api/v1/fraud_check/score/';

    public const PAPERFLY_PANEL_BASE = 'https://go-app.paperfly.com.bd/merchant/api/react';

    public const PAPERFLY_DEFAULT_KEY = 'Paperfly_~La?Rj73FcLm';

    public const ECOURIER_BASE = 'https://backoffice.ecourier.com.bd/api';

    /** All couriers supporting direct phone-number fraud checks. */
    public const SUPPORTED_COURIERS = ['STEADFAST', 'PATHAO', 'PAPERFLY', 'ECOURIER'];

    public const MAX_FALLBACK_ATTEMPTS = 3;

    public const UNAVAILABLE_MESSAGE = 'Fraud Checker is temporarily unavailable. Please try again later.';

    public const ERR_INVALID_PHONE = 'INVALID_PHONE_NUMBER';

    public const ERR_CENTRAL_NOT_CONFIGURED = 'CENTRAL_NOT_CONFIGURED';

    public const ERR_CENTRAL_AUTH_FAILURE = 'CENTRAL_AUTH_FAILURE';

    public const ERR_CENTRAL_QUOTA_EXHAUSTED = 'CENTRAL_QUOTA_EXHAUSTED';

    public const ERR_CENTRAL_UNAVAILABLE = 'CENTRAL_PROVIDER_UNAVAILABLE';

    public const ERR_SELLER_AUTH_FAILURE = 'SELLER_PROVIDER_AUTH_FAILURE';

    public const ERR_SELLER_QUOTA_EXHAUSTED = 'SELLER_PROVIDER_QUOTA_EXHAUSTED';

    public const ERR_SELLER_TIMEOUT = 'SELLER_PROVIDER_TIMEOUT';

    public const ERR_SELLER_UNAVAILABLE = 'SELLER_PROVIDER_UNAVAILABLE';

    public const ERR_MALFORMED_RESPONSE = 'MALFORMED_PROVIDER_RESPONSE';

    public const ERR_ALL_UNAVAILABLE = 'ALL_PROVIDERS_UNAVAILABLE';

    public function __construct(
        private readonly PlatformDynamicSettings $platformSettings,
    ) {}

    /** @return array{valid: bool, normalized: string, error_code: ?string, message: ?string} */
    public function validatePhoneNumber(string $raw): array
    {
        $normalized = PhoneNormalizer::normalize($raw);
        if (! preg_match('/^01[3-9]\d{8}$/', $normalized)) {
            return [
                'valid' => false,
                'normalized' => $normalized,
                'error_code' => self::ERR_INVALID_PHONE,
                'message' => 'Please enter a valid 11-digit Bangladesh mobile number (e.g. 017XXXXXXXX).',
            ];
        }

        return [
            'valid' => true,
            'normalized' => $normalized,
            'error_code' => null,
            'message' => null,
        ];
    }

    /**
     * Execute full Multi-Courier Central-First -> Authorized Seller Fallback check.
     *
     * Never exposes credential-owner identity, API keys/secrets, or raw upstream error bodies.
     *
     * @param  array{bypass_cooldown?: bool, exclude_business_id?: ?int, max_fallback_attempts?: int, couriers?: list<string>}  $options
     * @return array<string, mixed>
     */
    public function executeFraudCheck(string $rawPhone, ?int $requestingBusinessId = null, array $options = []): array
    {
        $phoneCheck = $this->validatePhoneNumber($rawPhone);
        if (! $phoneCheck['valid']) {
            return [
                'ok' => false,
                'status' => 'invalid_input',
                'has_records' => false,
                'phone' => $phoneCheck['normalized'],
                'rate' => null,
                'delivered' => null,
                'returned' => null,
                'label' => null,
                'couriers' => [],
                'message' => $phoneCheck['message'],
                'error_code' => self::ERR_INVALID_PHONE,
                'source_tier' => 'none',
            ];
        }

        $phone = $phoneCheck['normalized'];
        $bypassCooldown = (bool) ($options['bypass_cooldown'] ?? false);
        $excludeBizId = array_key_exists('exclude_business_id', $options)
            ? ($options['exclude_business_id'] !== null ? (int) $options['exclude_business_id'] : null)
            : null;
        $maxAttempts = max(1, min(10, (int) ($options['max_fallback_attempts'] ?? self::MAX_FALLBACK_ATTEMPTS)));
        $targetCouriers = is_array($options['couriers'] ?? null) && $options['couriers'] !== []
            ? array_values(array_intersect(array_map('strtoupper', $options['couriers']), self::SUPPORTED_COURIERS))
            : self::SUPPORTED_COURIERS;

        $aggregatedCouriers = [];
        $anySuccess = false;
        $anyCentralSuccess = false;
        $anyFallbackSuccess = false;

        // STEP 1: Optional Custom Multi-Courier Central Aggregator (if configured & enabled)
        $aggCfg = $this->centralCourierConfig('CUSTOM_AGGREGATOR');
        if ($aggCfg['enabled'] && $aggCfg['configured']) {
            $aggRes = $this->callCentralCourier('CUSTOM_AGGREGATOR', $phone, $aggCfg, $bypassCooldown);
            if ($aggRes['outcome'] === 'ok_with_data' || $aggRes['outcome'] === 'ok_no_records') {
                $anySuccess = true;
                $anyCentralSuccess = true;
                foreach ((array) ($aggRes['couriers'] ?? []) as $cKey => $cData) {
                    $aggregatedCouriers[$cKey] = $cData;
                }
            }
        }

        // STEP 2: Per-Courier Central-First -> Authorized Seller Fallback Pool (1st -> 2nd -> 3rd seller)
        foreach ($targetCouriers as $courierType) {
            if (isset($aggregatedCouriers[$courierType])) {
                continue; // Already answered cleanly by Custom Central Aggregator
            }

            // Priority 1: Platform Central credentials for THIS courier
            $centralCfg = $this->centralCourierConfig($courierType);
            $centralRes = $centralCfg['enabled'] && $centralCfg['configured']
                ? $this->callCentralCourier($courierType, $phone, $centralCfg, $bypassCooldown)
                : ['outcome' => 'error', 'recoverable' => true, 'error_code' => self::ERR_CENTRAL_NOT_CONFIGURED];

            if ($centralRes['outcome'] === 'ok_with_data') {
                $anySuccess = true;
                $anyCentralSuccess = true;
                foreach ((array) ($centralRes['couriers'] ?? []) as $cKey => $cData) {
                    $aggregatedCouriers[$cKey] = $cData;
                }
                continue;
            }
            if ($centralRes['outcome'] === 'ok_no_records') {
                $anySuccess = true;
                $anyCentralSuccess = true;
                continue; // Valid "no history" answer — NEVER fallback on valid no_records!
            }
            if (! ($centralRes['recoverable'] ?? true)) {
                continue; // Non-recoverable input error — do not burn seller pool
            }

            // Priority 2: Explicitly Opted-In Seller Fallback Pool for THIS courier (Seller 1 -> Seller 2 -> Seller 3)
            $eligible = $this->getEligibleSellerProviders($excludeBizId, $bypassCooldown, $courierType);
            $attempts = 0;

            foreach ($eligible as $method) {
                if ($attempts >= $maxAttempts) {
                    break;
                }
                $attempts++;

                $sellerRes = $this->checkSellerProvider($phone, $method);

                if ($sellerRes['outcome'] === 'ok_with_data') {
                    $anySuccess = true;
                    $anyFallbackSuccess = true;
                    foreach ((array) ($sellerRes['couriers'] ?? []) as $cKey => $cData) {
                        $aggregatedCouriers[$cKey] = $cData;
                    }
                    break;
                }
                if ($sellerRes['outcome'] === 'ok_no_records') {
                    $anySuccess = true;
                    $anyFallbackSuccess = true;
                    break;
                }

                $this->applySellerCooldown($method, (string) ($sellerRes['error_code'] ?? self::ERR_SELLER_UNAVAILABLE));
                if (! ($sellerRes['recoverable'] ?? true)) {
                    break;
                }
            }
        }

        if (! $anySuccess) {
            return $this->returnUnavailableResponse($phone, self::ERR_ALL_UNAVAILABLE);
        }

        $sourceTier = $anyCentralSuccess && ! $anyFallbackSuccess
            ? 'central'
            : ($anyFallbackSuccess && ! $anyCentralSuccess ? 'fallback' : 'mixed');

        $rated = collect($aggregatedCouriers)->filter(fn ($c) => isset($c['rate']) && $c['rate'] !== null);
        if ($rated->isEmpty()) {
            return $this->normalizeResponse($phone, [
                'outcome' => 'ok_no_records',
                'rate' => null,
                'delivered' => null,
                'returned' => null,
                'label' => null,
                'couriers' => $aggregatedCouriers,
            ], $sourceTier);
        }

        $avgRate = round((float) $rated->avg('rate'), 1);
        $hasCounts = $rated->contains(fn ($c) => ($c['delivered'] ?? null) !== null || ($c['returned'] ?? null) !== null);
        $sumDel = $hasCounts ? (int) $rated->sum(fn ($c) => (int) ($c['delivered'] ?? 0)) : null;
        $sumRet = $hasCounts ? (int) $rated->sum(fn ($c) => (int) ($c['returned'] ?? 0)) : null;
        $firstLabel = $rated->pluck('label')->filter()->first();

        return $this->normalizeResponse($phone, [
            'outcome' => 'ok_with_data',
            'rate' => $avgRate,
            'delivered' => $sumDel,
            'returned' => $sumRet,
            'label' => $firstLabel,
            'couriers' => $aggregatedCouriers,
        ], $sourceTier);
    }

    /**
     * Backward-compatible Priority 1 check for Steadfast Central (used in unit tests).
     *
     * @return array<string, mixed>
     */
    public function checkCentralProvider(string $phone, bool $bypassCooldown = false, string $courierType = 'STEADFAST'): array
    {
        $cfg = $this->centralCourierConfig($courierType);
        if (! $cfg['enabled'] || ! $cfg['configured']) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => self::ERR_CENTRAL_NOT_CONFIGURED,
            ];
        }

        return $this->callCentralCourier($courierType, $phone, $cfg, $bypassCooldown);
    }

    /**
     * Live admin connection test for ANY Central Fraud Checker courier (saved OR unsaved form credentials).
     * Uses read-only fraud/ping endpoints ONLY and NEVER leaks credentials or secrets.
     *
     * @param  array<string, mixed>  $overrideCreds
     * @return array{ok: bool, courier: string, http_status: int, latency_ms: int, detail: string, error_code: ?string}
     */
    public function testCentralCourierConnection(string $courierType, array $overrideCreds = [], string $testPhone = '01700000000'): array
    {
        $type = strtoupper(trim($courierType));
        $saved = $this->centralCourierConfig($type);

        // Merge non-blank overrides from modal/form over saved encrypted values
        $cfg = $saved;
        foreach (['api_key', 'api_secret', 'client_email', 'username', 'password', 'user_id', 'endpoint'] as $k) {
            if (isset($overrideCreds[$k]) && trim((string) $overrideCreds[$k]) !== '') {
                $cfg[$k] = trim((string) $overrideCreds[$k]);
            }
        }
        $cfg['enabled'] = true;
        $cfg['configured'] = $this->isCentralConfigComplete($type, $cfg);

        if (! $cfg['configured']) {
            return [
                'ok' => false,
                'courier' => $type,
                'http_status' => 0,
                'latency_ms' => 0,
                'detail' => "Please enter the required {$type} Central credentials before testing.",
                'error_code' => self::ERR_CENTRAL_NOT_CONFIGURED,
            ];
        }

        $phone = $this->validatePhoneNumber($testPhone)['normalized'] ?: '01700000000';
        $started = hrtime(true);
        $res = $this->callCentralCourier($type, $phone, $cfg, bypassCooldown: true, isTest: true);
        $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
        $httpStatus = (int) ($res['http_status'] ?? 0);

        if ($res['outcome'] === 'ok_with_data' || $res['outcome'] === 'ok_no_records') {
            $this->clearCentralCooldown($type);
            $note = $res['outcome'] === 'ok_with_data'
                ? 'Valid fraud score returned'
                : 'Authenticated cleanly (no history for test phone)';

            return [
                'ok' => true,
                'courier' => $type,
                'http_status' => $httpStatus ?: 200,
                'latency_ms' => $latencyMs,
                'detail' => "{$type} Central Fraud Checker connected — {$note} ({$latencyMs} ms).",
                'error_code' => null,
            ];
        }

        $errCode = (string) ($res['error_code'] ?? self::ERR_CENTRAL_UNAVAILABLE);
        $friendly = match ($errCode) {
            self::ERR_CENTRAL_AUTH_FAILURE => "Authentication failed (HTTP {$httpStatus}) — check your {$type} API credentials.",
            self::ERR_CENTRAL_QUOTA_EXHAUSTED => "Rate limit / quota exhausted (HTTP {$httpStatus}) — seller fallback will automatically activate.",
            self::ERR_MALFORMED_RESPONSE => "Endpoint responded (HTTP {$httpStatus}) with an unrecognized payload format.",
            default => "Could not verify {$type} Central API (HTTP {$httpStatus}, {$errCode}).",
        };

        return [
            'ok' => false,
            'courier' => $type,
            'http_status' => $httpStatus,
            'latency_ms' => $latencyMs,
            'detail' => $friendly,
            'error_code' => $errCode,
        ];
    }

    /**
     * Retrieve eligible opted-in seller courier credentials for ONE courier type (defaults to STEADFAST).
     *
     * @return Collection<int, CourierMethod>
     */
    public function getEligibleSellerProviders(?int $excludeBusinessId = null, bool $bypassCooldown = false, string $courierType = 'STEADFAST'): Collection
    {
        $type = strtoupper(trim($courierType));
        if (! in_array($type, self::SUPPORTED_COURIERS, true)) {
            return collect();
        }
        if (! Schema::hasTable('courier_methods') || ! Schema::hasColumn('courier_methods', 'shared_fraud_checker_enabled')) {
            return collect();
        }

        $requiredByType = [
            'STEADFAST' => ['api_key', 'api_secret'],
            'PATHAO' => ['client_email', 'password'],
            'PAPERFLY' => ['username', 'password'],
            'ECOURIER' => ['api_key', 'api_secret', 'user_id'],
        ];

        $query = CourierMethod::query()
            ->where('courier_type', $type)
            ->where('is_active', true)
            ->where('shared_fraud_checker_enabled', true)
            ->orderBy('id');

        if ($excludeBusinessId !== null && $excludeBusinessId > 0) {
            $query->where('business_id', '!=', $excludeBusinessId);
        }

        $candidates = $query->get()->filter(function (CourierMethod $method) use ($bypassCooldown, $requiredByType, $type) {
            if (! config('couriers.mock') && ! DriverFactory::hasRealCredentials($method, $requiredByType[$type])) {
                return false;
            }
            if (! $bypassCooldown && Cache::has($this->sellerCooldownKey($method->id))) {
                return false;
            }

            return true;
        })->values();

        if ($candidates->count() <= 1) {
            return $candidates;
        }

        $cursorKey = 'fraud_seller_rr_cursor:' . $type;
        $cursor = (int) Cache::get($cursorKey, 0);
        $offset = $cursor % $candidates->count();
        Cache::put($cursorKey, $cursor + 1, now()->addHours(12));

        return $candidates->slice($offset)->merge($candidates->slice(0, $offset))->values();
    }

    /**
     * Priority 2: Execute a strictly read-only phone fraud check via ONE opted-in seller courier connection.
     * NEVER accesses parcel booking, tracking, status, payments, or seller delivery history!
     *
     * @return array<string, mixed>
     */
    public function checkSellerProvider(string $phone, CourierMethod $method): array
    {
        $type = strtoupper((string) $method->courier_type);
        if (
            ! in_array($type, self::SUPPORTED_COURIERS, true)
            || ! $method->is_active
            || ! $method->shared_fraud_checker_enabled
        ) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => self::ERR_SELLER_UNAVAILABLE,
            ];
        }

        $creds = is_array($method->credentials) ? $method->credentials : [];

        return match ($type) {
            'STEADFAST' => $this->executeSteadfastCall($phone, (string) ($creds['api_key'] ?? ''), (string) ($creds['api_secret'] ?? ''), 'seller'),
            'PATHAO' => $this->executePathaoCall($phone, (string) ($creds['client_email'] ?? ''), (string) ($creds['password'] ?? ''), 'pathao_shared_token_' . $method->id, 'seller'),
            'PAPERFLY' => $this->executePaperflyCall($phone, (string) ($creds['username'] ?? ''), (string) ($creds['password'] ?? ''), (string) ($creds['api_key'] ?? ''), 'paperfly_shared_token_' . $method->id, 'seller'),
            'ECOURIER' => $this->executeECourierCall($phone, (string) ($creds['api_key'] ?? ''), (string) ($creds['api_secret'] ?? ''), (string) ($creds['user_id'] ?? ''), 'seller'),
            default => ['outcome' => 'error', 'recoverable' => true, 'error_code' => self::ERR_SELLER_UNAVAILABLE],
        };
    }

    /** @return array<string, mixed> */
    private function callCentralCourier(string $type, string $phone, array $cfg, bool $bypassCooldown = false, bool $isTest = false): array
    {
        $cdKey = $this->centralCooldownKey($type);
        if (! $bypassCooldown && Cache::has($cdKey)) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => (string) Cache::get($cdKey, self::ERR_CENTRAL_UNAVAILABLE),
            ];
        }

        $classified = match ($type) {
            'STEADFAST' => $this->executeSteadfastCall($phone, $cfg['api_key'], $cfg['api_secret'], 'central', $cfg['endpoint']),
            'PATHAO' => $this->executePathaoCall($phone, $cfg['client_email'], $cfg['password'], 'pathao_central_panel_token', 'central'),
            'PAPERFLY' => $this->executePaperflyCall($phone, $cfg['username'], $cfg['password'], $cfg['api_key'], 'paperfly_central_token', 'central'),
            'ECOURIER' => $this->executeECourierCall($phone, $cfg['api_key'], $cfg['api_secret'], $cfg['user_id'], 'central'),
            'CUSTOM_AGGREGATOR' => $this->executeCustomAggregatorCall($phone, $cfg['endpoint'], $cfg['api_key'], $cfg['api_secret']),
            default => ['outcome' => 'error', 'recoverable' => true, 'error_code' => self::ERR_CENTRAL_NOT_CONFIGURED],
        };

        if (! $isTest && ($classified['outcome'] ?? '') === 'error') {
            $code = (string) ($classified['error_code'] ?? self::ERR_CENTRAL_UNAVAILABLE);
            if ($code === self::ERR_CENTRAL_AUTH_FAILURE) {
                Log::warning("Central Fraud Checker ({$type}) authentication failed — admin action required", [
                    'courier' => $type,
                    'error_code' => $code,
                    'http_status' => $classified['http_status'] ?? null,
                ]);
                Cache::put($cdKey, $code, now()->addMinutes(10));
            } elseif ($code === self::ERR_CENTRAL_QUOTA_EXHAUSTED) {
                Log::warning("Central Fraud Checker ({$type}) quota exhausted — falling back to opted-in seller pool", [
                    'courier' => $type,
                    'error_code' => $code,
                    'http_status' => $classified['http_status'] ?? null,
                ]);
                Cache::put($cdKey, $code, now()->addMinutes(15));
            } elseif ($code === self::ERR_CENTRAL_UNAVAILABLE) {
                Cache::put($cdKey, $code, now()->addMinutes(2));
            }
        }

        return $classified;
    }

    /** Strictly read-only Steadfast `/fraud_check/score/{phone}`. */
    private function executeSteadfastCall(string $phone, string $apiKey, string $apiSecret, string $role, string $customEndpoint = ''): array
    {
        $apiKey = trim($apiKey);
        $apiSecret = trim($apiSecret);
        if ($apiKey === '' || $apiSecret === '') {
            return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE];
        }

        $url = ($role === 'central' && trim($customEndpoint) !== '')
            ? $this->buildCentralUrl($customEndpoint, $phone)
            : (self::STEADFAST_FRAUD_ENDPOINT_BASE . rawurlencode($phone));

        try {
            $res = Http::timeout(8)->connectTimeout(4)->withHeaders([
                'Api-Key' => $apiKey,
                'Secret-Key' => $apiSecret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->get($url);

            return $this->classifyProviderResponse($res, null, $role);
        } catch (\Throwable $e) {
            return $this->classifyProviderResponse(null, $e, $role);
        }
    }

    /** Strictly read-only Pathao Merchant Panel `/api/v1/user/success` (Section 19). */
    private function executePathaoCall(string $phone, string $email, string $password, string $cacheKey, string $role): array
    {
        if (trim($email) === '' || trim($password) === '') {
            return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE];
        }
        $r = PathaoDriver::fraudCheckWithPanelCredentials($phone, trim($email), trim($password), $cacheKey);
        if ($r['outcome'] === 'ok_with_data' && is_array($r['data'])) {
            return [
                'outcome' => 'ok_with_data',
                'recoverable' => false,
                'rate' => $r['data']['rate'],
                'delivered' => $r['data']['delivered'],
                'returned' => $r['data']['returned'],
                'label' => $r['data']['label'],
                'couriers' => ['PATHAO' => $r['data']],
                'http_status' => $r['http_status'],
            ];
        }
        if ($r['outcome'] === 'ok_no_records') {
            return ['outcome' => 'ok_no_records', 'recoverable' => false, 'couriers' => [], 'http_status' => $r['http_status']];
        }
        $mapped = match ($r['error_code']) {
            'AUTH_FAILED' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE,
            'QUOTA_EXHAUSTED' => $role === 'central' ? self::ERR_CENTRAL_QUOTA_EXHAUSTED : self::ERR_SELLER_QUOTA_EXHAUSTED,
            'TIMEOUT' => $role === 'central' ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_TIMEOUT,
            default => $role === 'central' ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_UNAVAILABLE,
        };

        return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $mapped, 'http_status' => $r['http_status']];
    }

    /** Strictly read-only Paperfly Smart Check v2 (`/smart-check/smart-check-v2.php`). */
    private function executePaperflyCall(string $phone, string $username, string $password, string $apiKey, string $cacheKey, string $role): array
    {
        if (trim($username) === '' || trim($password) === '') {
            return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE];
        }
        try {
            $token = Cache::get($cacheKey);
            if (! $token) {
                $login = Http::timeout(8)->connectTimeout(4)->acceptJson()
                    ->post(self::PAPERFLY_PANEL_BASE . '/authentication/login_using_password.php', [
                        'username' => trim($username),
                        'password' => trim($password),
                    ]);
                if (in_array($login->status(), [401, 403], true)) {
                    return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE, 'http_status' => $login->status()];
                }
                $token = $login->json('token');
                if (! $login->successful() || ! $token) {
                    return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_UNAVAILABLE, 'http_status' => $login->status()];
                }
                Cache::put($cacheKey, $token, now()->addMinutes(55));
            }
            $res = Http::timeout(8)->connectTimeout(4)->withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'paperflykey' => trim($apiKey) !== '' ? trim($apiKey) : self::PAPERFLY_DEFAULT_KEY,
                'Accept' => 'application/json, text/plain, */*',
                'Origin' => 'https://go.paperfly.com.bd',
                'Referer' => 'https://go.paperfly.com.bd/',
            ])->post(self::PAPERFLY_PANEL_BASE . '/smart-check/smart-check-v2.php?search_text=' . rawurlencode($phone), [
                'search_text' => $phone,
            ]);

            if (in_array($res->status(), [401, 403], true)) {
                Cache::forget($cacheKey);

                return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE, 'http_status' => $res->status()];
            }
            if ($res->status() === 429) {
                return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_QUOTA_EXHAUSTED : self::ERR_SELLER_QUOTA_EXHAUSTED, 'http_status' => 429];
            }
            $body = $res->json();
            if (! $res->successful() || ! is_array($body) || ! array_key_exists('total', $body)) {
                return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $res->successful() ? self::ERR_MALFORMED_RESPONSE : ($role === 'central' ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_UNAVAILABLE), 'http_status' => $res->status()];
            }
            $delivered = (int) ($body['delivered'] ?? 0);
            $returned = (int) ($body['returned'] ?? 0);
            $total = (int) $body['total'];
            if ($total === 0 || ($delivered + $returned) === 0) {
                return ['outcome' => 'ok_no_records', 'recoverable' => false, 'couriers' => [], 'http_status' => $res->status()];
            }
            $rate = isset($body['smart_check']['delivery_rate']) && is_numeric($body['smart_check']['delivery_rate'])
                ? round((float) $body['smart_check']['delivery_rate'], 1)
                : round($delivered / ($delivered + $returned) * 100, 1);
            $data = ['rate' => $rate, 'delivered' => $delivered, 'returned' => $returned, 'label' => 'Smart Check · ' . $total . ' record(s)'];

            return ['outcome' => 'ok_with_data', 'recoverable' => false, 'rate' => $rate, 'delivered' => $delivered, 'returned' => $returned, 'label' => $data['label'], 'couriers' => ['PAPERFLY' => $data], 'http_status' => $res->status()];
        } catch (\Throwable $e) {
            return $this->classifyProviderResponse(null, $e, $role);
        }
    }

    /** Strictly read-only eCourier `/fraud-status-check`. */
    private function executeECourierCall(string $phone, string $apiKey, string $apiSecret, string $userId, string $role): array
    {
        if (trim($apiKey) === '' || trim($apiSecret) === '' || trim($userId) === '') {
            return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE];
        }
        try {
            $res = Http::timeout(8)->connectTimeout(4)->withHeaders([
                'API-KEY' => trim($apiKey),
                'API-SECRET' => trim($apiSecret),
                'USER-ID' => trim($userId),
                'Content-Type' => 'application/json',
            ])->post(self::ECOURIER_BASE . '/fraud-status-check', ['number' => $phone]);

            if (in_array($res->status(), [401, 403], true)) {
                return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE, 'http_status' => $res->status()];
            }
            if ($res->status() === 429) {
                return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_QUOTA_EXHAUSTED : self::ERR_SELLER_QUOTA_EXHAUSTED, 'http_status' => 429];
            }
            $body = $res->json();
            if (! $res->successful() || ! is_array($body)) {
                return ['outcome' => 'error', 'recoverable' => true, 'error_code' => $role === 'central' ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_UNAVAILABLE, 'http_status' => $res->status()];
            }
            $label = $body['customer_status'] ?? $body['status'] ?? $body['data']['status'] ?? null;
            if (! $label) {
                return ['outcome' => 'ok_no_records', 'recoverable' => false, 'couriers' => [], 'http_status' => $res->status()];
            }
            $data = ['rate' => null, 'delivered' => null, 'returned' => null, 'label' => (string) $label];

            return ['outcome' => 'ok_with_data', 'recoverable' => false, 'rate' => null, 'delivered' => null, 'returned' => null, 'label' => (string) $label, 'couriers' => ['ECOURIER' => $data], 'http_status' => $res->status()];
        } catch (\Throwable $e) {
            return $this->classifyProviderResponse(null, $e, $role);
        }
    }

    /** Optional Custom Multi-Courier Central Aggregator HTTP endpoint. */
    private function executeCustomAggregatorCall(string $phone, string $endpoint, string $apiKey, string $apiSecret): array
    {
        if (trim($endpoint) === '' || trim($apiKey) === '') {
            return ['outcome' => 'error', 'recoverable' => true, 'error_code' => self::ERR_CENTRAL_NOT_CONFIGURED];
        }
        $url = $this->buildCentralUrl($endpoint, $phone);
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . trim($apiKey),
            'Api-Key' => trim($apiKey),
        ];
        if (trim($apiSecret) !== '') {
            $headers['Secret-Key'] = trim($apiSecret);
        }
        try {
            $res = Http::timeout(8)->connectTimeout(4)->withHeaders($headers)->get($url);

            return $this->classifyProviderResponse($res, null, 'central');
        } catch (\Throwable $e) {
            return $this->classifyProviderResponse(null, $e, 'central');
        }
    }

    /** @return array<string, mixed> */
    public function classifyProviderResponse(?Response $res, ?\Throwable $ex, string $role): array
    {
        $isCentral = $role === 'central';

        if ($ex !== null || $res === null) {
            $isTimeout = $ex instanceof ConnectionException
                || str_contains(strtolower((string) $ex?->getMessage()), 'timed out')
                || str_contains(strtolower((string) $ex?->getMessage()), 'timeout');

            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isCentral
                    ? self::ERR_CENTRAL_UNAVAILABLE
                    : ($isTimeout ? self::ERR_SELLER_TIMEOUT : self::ERR_SELLER_UNAVAILABLE),
                'http_status' => 0,
            ];
        }

        $status = $res->status();
        $body = $res->json();
        $rawLower = strtolower(substr((string) $res->body(), 0, 400));

        if (in_array($status, [401, 403], true) || str_contains($rawLower, 'unauthorized') || str_contains($rawLower, 'invalid api key')) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isCentral ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE,
                'http_status' => $status,
            ];
        }

        if ($status === 429 || str_contains($rawLower, 'rate limit') || str_contains($rawLower, 'quota') || str_contains($rawLower, 'too many requests') || str_contains($rawLower, 'limit exceeded')) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isCentral ? self::ERR_CENTRAL_QUOTA_EXHAUSTED : self::ERR_SELLER_QUOTA_EXHAUSTED,
                'http_status' => $status,
            ];
        }

        if (in_array($status, [400, 422], true)) {
            return [
                'outcome' => 'error',
                'recoverable' => false,
                'error_code' => self::ERR_INVALID_PHONE,
                'http_status' => $status,
            ];
        }

        if ($status >= 500 || ! $res->successful()) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isCentral ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_UNAVAILABLE,
                'http_status' => $status,
            ];
        }

        if (! is_array($body)) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => self::ERR_MALFORMED_RESPONSE,
                'http_status' => $status,
            ];
        }

        if (($body['status'] ?? null) === 'error' || ($body['success'] ?? null) === false) {
            $msgLow = strtolower((string) ($body['message'] ?? $body['error'] ?? ''));
            $isQuota = str_contains($msgLow, 'quota') || str_contains($msgLow, 'limit');
            $isAuth = str_contains($msgLow, 'unauth') || str_contains($msgLow, 'credential') || str_contains($msgLow, 'api key');

            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isAuth
                    ? ($isCentral ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE)
                    : ($isQuota
                        ? ($isCentral ? self::ERR_CENTRAL_QUOTA_EXHAUSTED : self::ERR_SELLER_QUOTA_EXHAUSTED)
                        : ($isCentral ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_UNAVAILABLE)),
                'http_status' => $status,
            ];
        }

        if (array_key_exists('delivery_ratio', $body)) {
            if ($body['delivery_ratio'] === null) {
                return [
                    'outcome' => 'ok_no_records',
                    'recoverable' => false,
                    'rate' => null,
                    'delivered' => isset($body['delivered_count']) ? (int) $body['delivered_count'] : null,
                    'returned' => isset($body['cancelled_count']) ? (int) $body['cancelled_count'] : null,
                    'label' => null,
                    'couriers' => [],
                    'http_status' => $status,
                ];
            }

            $rate = round((float) $body['delivery_ratio'], 1);
            $delivered = isset($body['delivered_count']) && is_numeric($body['delivered_count']) ? (int) $body['delivered_count'] : null;
            $returned = isset($body['cancelled_count']) && is_numeric($body['cancelled_count']) ? (int) $body['cancelled_count'] : null;
            $band = trim((string) ($body['volume_band'] ?? ''));
            $reports = (int) ($body['total_reports'] ?? 0);
            $label = trim(($band !== '' ? ucfirst($band) . ' volume' : '') . ($reports > 0 ? ' · ' . $reports . ' fraud report(s)' : '')) ?: null;

            return [
                'outcome' => 'ok_with_data',
                'recoverable' => false,
                'rate' => $rate,
                'delivered' => $delivered,
                'returned' => $returned,
                'label' => $label,
                'couriers' => [
                    'STEADFAST' => [
                        'rate' => $rate,
                        'delivered' => $delivered,
                        'returned' => $returned,
                        'label' => $label,
                    ],
                ],
                'http_status' => $status,
            ];
        }

        $courierMap = $body['courierData'] ?? $body['couriers'] ?? ($body['data']['couriers'] ?? null);
        if (is_array($courierMap)) {
            $parsedCouriers = [];
            $typeMap = [
                'steadfast' => 'STEADFAST',
                'pathao' => 'PATHAO',
                'redx' => 'REDX',
                'carrybee' => 'CARRYBEE',
                'paperfly' => 'PAPERFLY',
                'ecourier' => 'ECOURIER',
            ];
            foreach ($courierMap as $rawKey => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $normKey = strtolower(preg_replace('/[^a-z]/i', '', (string) $rawKey) ?: '');
                if (! isset($typeMap[$normKey])) {
                    continue;
                }
                $cDel = isset($entry['success_parcel']) ? (int) $entry['success_parcel']
                    : (isset($entry['delivered']) ? (int) $entry['delivered'] : null);
                $cCan = isset($entry['cancelled_parcel']) ? (int) $entry['cancelled_parcel']
                    : (isset($entry['returned']) ? (int) $entry['returned'] : null);
                $cRate = isset($entry['success_ratio']) && is_numeric($entry['success_ratio'])
                    ? round((float) $entry['success_ratio'], 1)
                    : (isset($entry['rate']) && is_numeric($entry['rate'])
                        ? round((float) $entry['rate'], 1)
                        : ($cDel !== null && $cCan !== null && ($cDel + $cCan) > 0 ? round($cDel / ($cDel + $cCan) * 100, 1) : null));
                if ($cRate !== null) {
                    $parsedCouriers[$typeMap[$normKey]] = [
                        'rate' => $cRate,
                        'delivered' => $cDel,
                        'returned' => $cCan,
                        'label' => isset($entry['label']) ? (string) $entry['label'] : null,
                    ];
                }
            }

            if ($parsedCouriers === []) {
                return [
                    'outcome' => 'ok_no_records',
                    'recoverable' => false,
                    'rate' => null,
                    'delivered' => null,
                    'returned' => null,
                    'label' => null,
                    'couriers' => [],
                    'http_status' => $status,
                ];
            }

            $avgRate = round(collect($parsedCouriers)->avg('rate'), 1);
            $sumDel = collect($parsedCouriers)->filter(fn ($c) => $c['delivered'] !== null)->sum('delivered');
            $sumRet = collect($parsedCouriers)->filter(fn ($c) => $c['returned'] !== null)->sum('returned');

            return [
                'outcome' => 'ok_with_data',
                'recoverable' => false,
                'rate' => $avgRate,
                'delivered' => $sumDel,
                'returned' => $sumRet,
                'label' => null,
                'couriers' => $parsedCouriers,
                'http_status' => $status,
            ];
        }

        return [
            'outcome' => 'error',
            'recoverable' => true,
            'error_code' => self::ERR_MALFORMED_RESPONSE,
            'http_status' => $status,
        ];
    }

    /** @return array<string, mixed> */
    public function normalizeResponse(string $phone, array $providerResult, string $sourceTier): array
    {
        $hasRecords = ($providerResult['outcome'] ?? '') === 'ok_with_data';

        return [
            'ok' => true,
            'status' => $hasRecords ? 'checked' : 'no_records',
            'has_records' => $hasRecords,
            'phone' => $phone,
            'rate' => $hasRecords && isset($providerResult['rate']) ? (float) $providerResult['rate'] : null,
            'delivered' => $providerResult['delivered'] ?? null,
            'returned' => $providerResult['returned'] ?? null,
            'label' => $providerResult['label'] ?? null,
            'couriers' => is_array($providerResult['couriers'] ?? null) ? $providerResult['couriers'] : [],
            'message' => $hasRecords ? null : 'No delivery history found for this number.',
            'error_code' => null,
            'source_tier' => $sourceTier,
        ];
    }

    /** @return array<string, mixed> */
    public function returnUnavailableResponse(string $phone, string $errorCode = self::ERR_ALL_UNAVAILABLE): array
    {
        return [
            'ok' => false,
            'status' => 'unavailable',
            'has_records' => false,
            'phone' => $phone,
            'rate' => null,
            'delivered' => null,
            'returned' => null,
            'label' => null,
            'couriers' => [],
            'message' => self::UNAVAILABLE_MESSAGE,
            'error_code' => $errorCode,
            'source_tier' => 'unavailable',
        ];
    }

    public function clearSellerCooldown(int $courierMethodId): void
    {
        Cache::forget($this->sellerCooldownKey($courierMethodId));
    }

    public function clearCentralCooldown(?string $courierType = null): void
    {
        if ($courierType !== null) {
            Cache::forget($this->centralCooldownKey(strtoupper($courierType)));

            return;
        }
        Cache::forget('fraud_central_cooldown');
        foreach (array_merge(self::SUPPORTED_COURIERS, ['CUSTOM_AGGREGATOR']) as $t) {
            Cache::forget($this->centralCooldownKey($t));
        }
    }

    /** @return array<string, mixed> */
    private function centralCourierConfig(string $type): array
    {
        $sec = $this->platformSettings->section('courier_platform');
        $globalEnabled = array_key_exists('central_fraud_enabled', $sec) ? (bool) $sec['central_fraud_enabled'] : true;
        $map = is_array($sec['central_couriers'] ?? null) ? $sec['central_couriers'] : [];
        $entry = is_array($map[$type] ?? null) ? $map[$type] : [];

        $dec = function (?string $enc): string {
            if (! $enc) {
                return '';
            }
            try {
                return trim(Crypt::decryptString($enc));
            } catch (\Throwable) {
                return '';
            }
        };

        $apiKey = $dec($entry['api_key_enc'] ?? null);
        $apiSecret = $dec($entry['api_secret_enc'] ?? null);
        $password = $dec($entry['password_enc'] ?? null);
        $clientEmail = trim((string) ($entry['client_email'] ?? ''));
        $username = trim((string) ($entry['username'] ?? ''));
        $userId = trim((string) ($entry['user_id'] ?? ''));
        $endpoint = trim((string) ($entry['endpoint'] ?? ''));
        $courierEnabled = $globalEnabled && (array_key_exists('enabled', $entry) ? (bool) $entry['enabled'] : true);

        // Backward-compatible fallback to top-level Steadfast/Custom fields & env vars
        if ($type === 'STEADFAST') {
            if ($apiKey === '') {
                $apiKey = $dec($sec['central_fraud_api_key_enc'] ?? null) ?: trim((string) env('CENTRAL_FRAUD_API_KEY', ''));
            }
            if ($apiSecret === '') {
                $apiSecret = $dec($sec['central_fraud_api_secret_enc'] ?? null) ?: trim((string) env('CENTRAL_FRAUD_API_SECRET', ''));
            }
            if ($endpoint === '' && ($sec['central_fraud_provider'] ?? 'steadfast') === 'steadfast') {
                $endpoint = trim((string) ($sec['central_fraud_endpoint'] ?? env('CENTRAL_FRAUD_ENDPOINT', '')));
            }
        } elseif ($type === 'CUSTOM_AGGREGATOR' && ($sec['central_fraud_provider'] ?? '') === 'custom_http') {
            if ($endpoint === '') {
                $endpoint = trim((string) ($sec['central_fraud_endpoint'] ?? ''));
            }
            if ($apiKey === '') {
                $apiKey = $dec($sec['central_fraud_api_key_enc'] ?? null);
            }
            if ($apiSecret === '') {
                $apiSecret = $dec($sec['central_fraud_api_secret_enc'] ?? null);
            }
        }

        $cfg = [
            'enabled' => $courierEnabled,
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'client_email' => $clientEmail,
            'username' => $username,
            'password' => $password,
            'user_id' => $userId,
            'endpoint' => $endpoint,
        ];
        $cfg['configured'] = $this->isCentralConfigComplete($type, $cfg);

        return $cfg;
    }

    private function isCentralConfigComplete(string $type, array $cfg): bool
    {
        return match ($type) {
            'STEADFAST' => $cfg['api_key'] !== '' && $cfg['api_secret'] !== '',
            'PATHAO' => $cfg['client_email'] !== '' && $cfg['password'] !== '',
            'PAPERFLY' => $cfg['username'] !== '' && $cfg['password'] !== '',
            'ECOURIER' => $cfg['api_key'] !== '' && $cfg['api_secret'] !== '' && $cfg['user_id'] !== '',
            'CUSTOM_AGGREGATOR' => $cfg['endpoint'] !== '' && $cfg['api_key'] !== '',
            default => false,
        };
    }

    private function buildCentralUrl(string $configuredEndpoint, string $phone): string
    {
        if ($configuredEndpoint === '') {
            return self::STEADFAST_FRAUD_ENDPOINT_BASE . rawurlencode($phone);
        }
        if (str_contains($configuredEndpoint, '{phone}')) {
            return str_replace('{phone}', rawurlencode($phone), $configuredEndpoint);
        }

        return rtrim($configuredEndpoint, '/') . '/' . rawurlencode($phone);
    }

    private function applySellerCooldown(CourierMethod $method, string $errorCode): void
    {
        $minutes = match ($errorCode) {
            self::ERR_SELLER_AUTH_FAILURE => 30,
            self::ERR_SELLER_QUOTA_EXHAUSTED => 15,
            default => 3,
        };
        Cache::put($this->sellerCooldownKey($method->id), $errorCode, now()->addMinutes($minutes));
        Log::warning('Seller fallback Fraud Checker credential placed on temporary cooldown', [
            'courier' => $method->courier_type,
            'error_code' => $errorCode,
            'cooldown_minutes' => $minutes,
            'method_id' => $method->id,
        ]);
    }

    private function sellerCooldownKey(int $methodId): string
    {
        return 'fraud_seller_cooldown:' . $methodId;
    }

    private function centralCooldownKey(string $courierType): string
    {
        return 'fraud_central_cooldown:' . strtoupper($courierType);
    }
}
