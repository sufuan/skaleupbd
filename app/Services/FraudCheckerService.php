<?php

namespace App\Services;

use App\Models\CourierMethod;
use App\Services\Couriers\DriverFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Independent Central-First Fraud Checker with Authorized Seller-Connected Steadfast Fallback.
 *
 * Execution priority (strictly independent of parcel booking, tracking, or seller delivery history):
 *   1. Platform Central Fraud Checker API (Priority 1 — always attempted first).
 *   2. Authorized Seller-Connected Steadfast API pool (`shared_fraud_checker_enabled = true` & `is_active = true`).
 *   3. Next eligible authorized Seller-Connected Steadfast API on recoverable failure (bounded retries + cooldowns).
 *   4. Clear unavailable response if all available sources fail (never fabricates a clean or 0% fraud result).
 *
 * Strict API scope guarantee:
 *   Shared seller Steadfast credentials ONLY ever call the official read-only phone fraud-score endpoint:
 *   `GET https://portal.packzy.com/api/v1/fraud_check/score/{phone}`.
 *   No parcel booking, tracking, status, balance, payment, or delivery history endpoint is ever called.
 */
class FraudCheckerService
{
    public const STEADFAST_FRAUD_ENDPOINT_BASE = 'https://portal.packzy.com/api/v1/fraud_check/score/';

    public const MAX_FALLBACK_ATTEMPTS = 3;

    public const UNAVAILABLE_MESSAGE = 'Fraud Checker is temporarily unavailable. Please try again later.';

    // Structured internal error codes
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

    /**
     * Validate and normalize a Bangladesh mobile number before calling any provider.
     * Invalid input NEVER consumes Central or Seller fallback resources.
     *
     * @return array{valid: bool, normalized: string, error_code: ?string, message: ?string}
     */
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
     * Execute the full Central-First -> Authorized Seller-Connected Steadfast Fallback flow.
     *
     * Never exposes credential-owner identity, API keys/secrets, or raw upstream error bodies.
     *
     * @param  array{bypass_cooldown?: bool, exclude_business_id?: ?int, max_fallback_attempts?: int}  $options
     * @return array{
     *     ok: bool,
     *     status: string,
     *     has_records: bool,
     *     phone: string,
     *     rate: ?float,
     *     delivered: ?int,
     *     returned: ?int,
     *     label: ?string,
     *     couriers: array<string, array{rate: ?float, delivered: ?int, returned: ?int, label: ?string}>,
     *     message: ?string,
     *     error_code: ?string,
     *     source_tier: string
     * }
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

        // PRIORITY 1: Platform Central Fraud Checker API (ALWAYS attempted first)
        $central = $this->checkCentralProvider($phone, $bypassCooldown);

        if ($central['outcome'] === 'ok_with_data' || $central['outcome'] === 'ok_no_records') {
            return $this->normalizeResponse($phone, $central, 'central');
        }

        // Non-recoverable client input failure from Central must NOT burn seller fallback quota
        if (! ($central['recoverable'] ?? true)) {
            return $this->returnUnavailableResponse($phone, $central['error_code'] ?? self::ERR_INVALID_PHONE);
        }

        // PRIORITY 2: Authorized Seller-Connected Steadfast API Pool (explicit opt-in ONLY)
        $eligible = $this->getEligibleSellerProviders($excludeBizId, $bypassCooldown);
        $attempts = 0;

        foreach ($eligible as $method) {
            if ($attempts >= $maxAttempts) {
                break;
            }
            $attempts++;

            $sellerRes = $this->checkSellerProvider($phone, $method);

            if ($sellerRes['outcome'] === 'ok_with_data' || $sellerRes['outcome'] === 'ok_no_records') {
                return $this->normalizeResponse($phone, $sellerRes, 'fallback');
            }

            // Record temporary cooldown on this seller credential for recoverable/auth failures
            $this->applySellerCooldown($method, (string) ($sellerRes['error_code'] ?? self::ERR_SELLER_UNAVAILABLE));

            if (! ($sellerRes['recoverable'] ?? true)) {
                break;
            }
        }

        return $this->returnUnavailableResponse($phone, self::ERR_ALL_UNAVAILABLE);
    }

    /**
     * Priority 1: Query the Platform Central Fraud Checker API using encrypted platform settings
     * (or environment fallback). Never leaks credentials or secrets.
     *
     * @return array<string, mixed>
     */
    public function checkCentralProvider(string $phone, bool $bypassCooldown = false): array
    {
        $cfg = $this->centralConfig();
        if (! $cfg['enabled'] || ! $cfg['configured']) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => self::ERR_CENTRAL_NOT_CONFIGURED,
            ];
        }

        if (! $bypassCooldown && Cache::has('fraud_central_cooldown')) {
            $reason = (string) Cache::get('fraud_central_cooldown', self::ERR_CENTRAL_UNAVAILABLE);

            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $reason,
            ];
        }

        $url = $this->buildCentralUrl($cfg['endpoint'], $phone);
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];
        if ($cfg['provider'] === 'steadfast') {
            $headers['Api-Key'] = $cfg['api_key'];
            $headers['Secret-Key'] = $cfg['api_secret'];
        } else {
            if ($cfg['api_key'] !== '') {
                $headers['Authorization'] = 'Bearer '.$cfg['api_key'];
                $headers['Api-Key'] = $cfg['api_key'];
            }
            if ($cfg['api_secret'] !== '') {
                $headers['Secret-Key'] = $cfg['api_secret'];
            }
        }

        try {
            $res = Http::timeout(8)->connectTimeout(4)->withHeaders($headers)->get($url);
            $classified = $this->classifyProviderResponse($res, null, 'central');
        } catch (\Throwable $e) {
            $classified = $this->classifyProviderResponse(null, $e, 'central');
        }

        if ($classified['outcome'] === 'error') {
            $code = (string) ($classified['error_code'] ?? self::ERR_CENTRAL_UNAVAILABLE);
            if ($code === self::ERR_CENTRAL_AUTH_FAILURE) {
                Log::warning('Central Fraud Checker authentication failed — admin action required', [
                    'error_code' => $code,
                    'http_status' => $classified['http_status'] ?? null,
                ]);
                Cache::put('fraud_central_cooldown', $code, now()->addMinutes(10));
            } elseif ($code === self::ERR_CENTRAL_QUOTA_EXHAUSTED) {
                Log::warning('Central Fraud Checker quota/rate-limit exhausted — falling back to authorized seller pool', [
                    'error_code' => $code,
                    'http_status' => $classified['http_status'] ?? null,
                ]);
                Cache::put('fraud_central_cooldown', $code, now()->addMinutes(15));
            } elseif ($code === self::ERR_CENTRAL_UNAVAILABLE) {
                Cache::put('fraud_central_cooldown', $code, now()->addMinutes(2));
            }
        }

        return $classified;
    }

    /**
     * Retrieve eligible seller-connected Steadfast credentials that have explicitly opted in
     * (`shared_fraud_checker_enabled = true`) and are currently active, valid, and not in cooldown.
     *
     * @return Collection<int, CourierMethod>
     */
    public function getEligibleSellerProviders(?int $excludeBusinessId = null, bool $bypassCooldown = false): Collection
    {
        if (! Schema::hasTable('courier_methods') || ! Schema::hasColumn('courier_methods', 'shared_fraud_checker_enabled')) {
            return collect();
        }

        $query = CourierMethod::query()
            ->where('courier_type', 'STEADFAST')
            ->where('is_active', true)
            ->where('shared_fraud_checker_enabled', true)
            ->orderBy('id');

        if ($excludeBusinessId !== null && $excludeBusinessId > 0) {
            $query->where('business_id', '!=', $excludeBusinessId);
        }

        $candidates = $query->get()->filter(function (CourierMethod $method) use ($bypassCooldown) {
            if (! config('couriers.mock') && ! DriverFactory::hasRealCredentials($method, ['api_key', 'api_secret'])) {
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

        // Fair lightweight rotation so no single opted-in seller absorbs all fallback traffic
        $cursor = (int) Cache::get('fraud_seller_rr_cursor', 0);
        $offset = $cursor % $candidates->count();
        Cache::put('fraud_seller_rr_cursor', $cursor + 1, now()->addHours(12));

        return $candidates->slice($offset)->merge($candidates->slice(0, $offset))->values();
    }

    /**
     * Priority 2: Execute a read-only phone fraud check via ONE authorized seller Steadfast connection.
     *
     * STRICT SCOPE: Calls ONLY `GET https://portal.packzy.com/api/v1/fraud_check/score/{phone}`.
     * NEVER accesses parcel creation, booking, tracking, delivery status, payments, or delivery history.
     *
     * @return array<string, mixed>
     */
    public function checkSellerProvider(string $phone, CourierMethod $method): array
    {
        // Hard defensive guard: refuse non-Steadfast, inactive, or non-authorized rows even if called directly!
        if (
            $method->courier_type !== 'STEADFAST'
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
        $apiKey = trim((string) ($creds['api_key'] ?? ''));
        $apiSecret = trim((string) ($creds['api_secret'] ?? ''));

        if ($apiKey === '' || $apiSecret === '') {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => self::ERR_SELLER_AUTH_FAILURE,
            ];
        }

        // Strictly locked to the official read-only Steadfast Fraud Checker score endpoint
        $endpoint = self::STEADFAST_FRAUD_ENDPOINT_BASE.rawurlencode($phone);

        try {
            $res = Http::timeout(8)->connectTimeout(4)->withHeaders([
                'Api-Key' => $apiKey,
                'Secret-Key' => $apiSecret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->get($endpoint);

            return $this->classifyProviderResponse($res, null, 'seller');
        } catch (\Throwable $e) {
            return $this->classifyProviderResponse(null, $e, 'seller');
        }
    }

    /**
     * Classify HTTP / network / JSON responses into exact provider outcomes.
     * Never mistakes "valid response with no records" for an API failure,
     * and never mistakes an API failure for a clean 100% or 0% fraud result.
     *
     * @return array<string, mixed>
     */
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

        // 1. Authentication failure (401 / 403 / invalid key message)
        if (in_array($status, [401, 403], true) || str_contains($rawLower, 'unauthorized') || str_contains($rawLower, 'invalid api key')) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isCentral ? self::ERR_CENTRAL_AUTH_FAILURE : self::ERR_SELLER_AUTH_FAILURE,
                'http_status' => $status,
            ];
        }

        // 2. Quota exhausted / Rate limit exceeded (429 or explicit quota message)
        if ($status === 429 || str_contains($rawLower, 'rate limit') || str_contains($rawLower, 'quota') || str_contains($rawLower, 'too many requests') || str_contains($rawLower, 'limit exceeded')) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isCentral ? self::ERR_CENTRAL_QUOTA_EXHAUSTED : self::ERR_SELLER_QUOTA_EXHAUSTED,
                'http_status' => $status,
            ];
        }

        // 3. Client input rejection (400 / 422 without quota/auth wording) -> do NOT burn fallback for bad input
        if (in_array($status, [400, 422], true)) {
            return [
                'outcome' => 'error',
                'recoverable' => false,
                'error_code' => self::ERR_INVALID_PHONE,
                'http_status' => $status,
            ];
        }

        // 4. Server outage / 5xx / 404
        if ($status >= 500 || ! $res->successful()) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => $isCentral ? self::ERR_CENTRAL_UNAVAILABLE : self::ERR_SELLER_UNAVAILABLE,
                'http_status' => $status,
            ];
        }

        // 5. HTTP 2xx: validate actual JSON structure (never assume HTTP 200 === valid fraud check!)
        if (! is_array($body)) {
            return [
                'outcome' => 'error',
                'recoverable' => true,
                'error_code' => self::ERR_MALFORMED_RESPONSE,
                'http_status' => $status,
            ];
        }

        // Provider-level explicit failure indicator inside 200 JSON (e.g. {"status": "error", "message": "quota exceeded"})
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

        // Shape A: Official Steadfast `/fraud_check/score/{phone}` response (`delivery_ratio` present)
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
            $label = trim(($band !== '' ? ucfirst($band).' volume' : '').($reports > 0 ? ' · '.$reports.' fraud report(s)' : '')) ?: null;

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

        // Shape B: Multi-courier Central Aggregator response (e.g. `courierData` / `couriers` / `data.couriers`)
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

        // Unrecognized 200 payload -> malformed response, NEVER treat as clean fraud result!
        return [
            'outcome' => 'error',
            'recoverable' => true,
            'error_code' => self::ERR_MALFORMED_RESPONSE,
            'http_status' => $status,
        ];
    }

    /**
     * Normalize any successful Central or Seller Fallback result into one frontend-compatible structure.
     * Notice: ZERO credential-owner details, keys, or internal provider IDs are ever included.
     *
     * @param  array<string, mixed>  $providerResult
     * @return array<string, mixed>
     */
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
            'source_tier' => $sourceTier, // 'central' | 'fallback' (never exposes seller identity)
        ];
    }

    /**
     * Return a clear, honest unavailable response when all providers fail.
     * Never fabricates a clean or 0% fraud score.
     *
     * @return array<string, mixed>
     */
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

    /** Clear any temporary cooldown for a seller credential (e.g., on reconnect or key rotation). */
    public function clearSellerCooldown(int $courierMethodId): void
    {
        Cache::forget($this->sellerCooldownKey($courierMethodId));
    }

    /** Clear Central cooldown (e.g., when platform admin updates central credentials). */
    public function clearCentralCooldown(): void
    {
        Cache::forget('fraud_central_cooldown');
    }

    /** @return array{enabled: bool, configured: bool, provider: string, endpoint: string, api_key: string, api_secret: string} */
    private function centralConfig(): array
    {
        $sec = $this->platformSettings->section('courier_platform');
        $enabled = array_key_exists('central_fraud_enabled', $sec) ? (bool) $sec['central_fraud_enabled'] : true;
        $provider = trim((string) ($sec['central_fraud_provider'] ?? env('CENTRAL_FRAUD_PROVIDER', 'steadfast'))) ?: 'steadfast';
        $endpoint = trim((string) ($sec['central_fraud_endpoint'] ?? env('CENTRAL_FRAUD_ENDPOINT', '')));

        $apiKey = '';
        if (! empty($sec['central_fraud_api_key_enc'])) {
            try {
                $apiKey = trim(Crypt::decryptString((string) $sec['central_fraud_api_key_enc']));
            } catch (\Throwable) {
                $apiKey = '';
            }
        }
        if ($apiKey === '') {
            $apiKey = trim((string) env('CENTRAL_FRAUD_API_KEY', ''));
        }

        $apiSecret = '';
        if (! empty($sec['central_fraud_api_secret_enc'])) {
            try {
                $apiSecret = trim(Crypt::decryptString((string) $sec['central_fraud_api_secret_enc']));
            } catch (\Throwable) {
                $apiSecret = '';
            }
        }
        if ($apiSecret === '') {
            $apiSecret = trim((string) env('CENTRAL_FRAUD_API_SECRET', ''));
        }

        $configured = $provider === 'steadfast'
            ? ($apiKey !== '' && $apiSecret !== '')
            : ($endpoint !== '' && $apiKey !== '');

        return [
            'enabled' => $enabled,
            'configured' => $configured,
            'provider' => $provider,
            'endpoint' => $endpoint,
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
        ];
    }

    private function buildCentralUrl(string $configuredEndpoint, string $phone): string
    {
        if ($configuredEndpoint === '') {
            return self::STEADFAST_FRAUD_ENDPOINT_BASE.rawurlencode($phone);
        }
        if (str_contains($configuredEndpoint, '{phone}')) {
            return str_replace('{phone}', rawurlencode($phone), $configuredEndpoint);
        }

        return rtrim($configuredEndpoint, '/').'/'.rawurlencode($phone);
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
            'error_code' => $errorCode,
            'cooldown_minutes' => $minutes,
            'method_id' => $method->id,
        ]);
    }

    private function sellerCooldownKey(int $methodId): string
    {
        return 'fraud_seller_cooldown:'.$methodId;
    }
}
