<?php

namespace App\Services\Ai;

use App\Models\ChannelConnection;
use App\Models\DataDeletionRequest;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Cache;

/**
 * Meta Platform compliance signed_request verification (Data Deletion Callback
 * and Deauthorize Callback).
 *
 * Official Meta format: `{base64url(HMAC-SHA256(payload, app_secret))}.{base64url(json)}`
 * where JSON contains `algorithm === 'HMAC-SHA256'`, `user_id`, and `issued_at`.
 *
 * Fails CLOSED when no app secret is configured, rejects invalid signatures,
 * and rejects replayed signed_request strings. Never logs secrets.
 */
class MetaComplianceService
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Collect all configured Meta App Secrets (global platform secret plus any
     * per-shop encrypted app_secret_enc) without ever exposing them.
     *
     * @return list<string>
     */
    public function configuredAppSecrets(): array
    {
        $secrets = [];

        if (SchemaGuard::hasTable('settings')) {
            $global = (string) (MetaGraphService::decrypt($this->settings->get('meta.app_secret_enc')) ?? '');
            if ($global !== '') {
                $secrets[] = $global;
            }
        }

        if (SchemaGuard::hasTable('channel_connections') && SchemaGuard::hasColumn('channel_connections', 'app_secret_enc')) {
            $rows = ChannelConnection::whereNotNull('app_secret_enc')->pluck('app_secret_enc');
            foreach ($rows as $enc) {
                $plain = (string) (MetaGraphService::decrypt($enc) ?? '');
                if ($plain !== '' && ! in_array($plain, $secrets, true)) {
                    $secrets[] = $plain;
                }
            }
        }

        return $secrets;
    }

    /**
     * Parse and verify a Meta signed_request.
     *
     * @return array{
     *     ok: bool,
     *     status: int,
     *     error: ?string,
     *     user_id: ?string,
     *     issued_at: ?int,
     *     request_hash: ?string,
     *     payload: ?array<string, mixed>
     * }
     */
    public function verifySignedRequest(?string $signedRequest, string $purpose = 'data_deletion'): array
    {
        $raw = trim((string) $signedRequest);
        if ($raw === '' || ! str_contains($raw, '.')) {
            return $this->fail(400, 'invalid_signed_request');
        }

        $secrets = $this->configuredAppSecrets();
        if ($secrets === []) {
            return $this->fail(503, 'app_secret_not_configured');
        }

        $parts = explode('.', $raw, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return $this->fail(400, 'malformed_signed_request');
        }
        [$encodedSig, $encodedPayload] = $parts;

        $sig = $this->base64UrlDecode($encodedSig);
        $payloadJson = $this->base64UrlDecode($encodedPayload);
        if ($sig === false || $payloadJson === false) {
            return $this->fail(400, 'invalid_base64');
        }

        $data = json_decode($payloadJson, true);
        if (! is_array($data)) {
            return $this->fail(400, 'invalid_json_payload');
        }

        if (strtoupper((string) ($data['algorithm'] ?? '')) !== 'HMAC-SHA256') {
            return $this->fail(400, 'unsupported_algorithm');
        }

        $matched = false;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $encodedPayload, $secret, true);
            if (hash_equals($expected, $sig)) {
                $matched = true;
                break;
            }
        }
        if (! $matched) {
            return $this->fail(403, 'invalid_signature');
        }

        $userId = trim((string) ($data['user_id'] ?? ''));
        if ($userId === '') {
            return $this->fail(400, 'missing_user_id');
        }

        $requestHash = hash('sha256', $purpose.'|'.$raw);

        // Replay protection: reject exact duplicate signed_request strings.
        if ($purpose === 'data_deletion' && SchemaGuard::hasTable('data_deletion_requests')) {
            if (DataDeletionRequest::where('request_hash', $requestHash)->exists()) {
                return $this->fail(409, 'replayed_request');
            }
        }
        $cacheKey = 'meta_signed_req_seen:'.$requestHash;
        if (! Cache::add($cacheKey, 1, now()->addDays(7))) {
            return $this->fail(409, 'replayed_request');
        }

        return [
            'ok' => true,
            'status' => 200,
            'error' => null,
            'user_id' => $userId,
            'issued_at' => isset($data['issued_at']) ? (int) $data['issued_at'] : null,
            'request_hash' => $requestHash,
            'payload' => $data,
        ];
    }

    /**
     * Build a signed_request in-process (for tests and safe simulation command ONLY;
     * never prints or returns the secret).
     *
     * @param  array<string, mixed>  $payload
     */
    public function buildSignedRequest(array $payload, string $secret): string
    {
        $body = array_merge([
            'algorithm' => 'HMAC-SHA256',
            'issued_at' => time(),
        ], $payload);

        $encodedPayload = $this->base64UrlEncode((string) json_encode($body, JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', $encodedPayload, $secret, true);
        $encodedSig = $this->base64UrlEncode($sig);

        return $encodedSig.'.'.$encodedPayload;
    }

    private function base64UrlEncode(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $input): string|false
    {
        $remainder = strlen($input) % 4;
        if ($remainder !== 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($input, '-_', '+/'), true);
    }

    /** @return array{ok: false, status: int, error: string, user_id: null, issued_at: null, request_hash: null, payload: null} */
    private function fail(int $status, string $error): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'error' => $error,
            'user_id' => null,
            'issued_at' => null,
            'request_hash' => null,
            'payload' => null,
        ];
    }
}
