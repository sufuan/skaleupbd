<?php

namespace App\Services\Zernio;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\SellerSetting;
use App\Services\Ai\SchemaGuard;
use App\Services\ZernioService;
use RuntimeException;

/**
 * Enforces the multi-tenant Zernio rule: one seller = one Zernio profile,
 * keyed by externalId = (string) $businessId.
 *
 * Idempotent: checks local seller_settings + existing channel_connections +
 * GET /v1/profiles?externalId=... before ever calling POST /v1/profiles,
 * and handles 409 profile_external_id_conflict cleanly.
 */
class ZernioProfileService
{
    public function __construct(private readonly ZernioClient $client) {}

    /**
     * Resolve or create the Zernio profile owned by $businessId.
     *
     * @return array{ok: bool, profile_id: ?string, error: ?string, error_code: ?string}
     */
    public function ensureProfileForBusiness(int $businessId): array
    {
        $business = Business::find($businessId);
        if (! $business) {
            return ['ok' => false, 'profile_id' => null, 'error' => 'Shop not found', 'error_code' => 'shop_not_found'];
        }

        // 1. Reuse locally recorded profile id (seller_settings or existing zernio connection).
        if (SchemaGuard::hasTable('seller_settings') && SchemaGuard::hasColumn('seller_settings', 'zernio_profile_id')) {
            $setting = SellerSetting::forBusiness($businessId)->first();
            if ($setting && ! empty($setting->zernio_profile_id)) {
                return ['ok' => true, 'profile_id' => (string) $setting->zernio_profile_id, 'error' => null, 'error_code' => null];
            }
        }

        $existingConnProfile = ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL)
            ->whereNotNull('parent_external_id')
            ->where('parent_external_id', '!=', '')
            ->value('parent_external_id');

        if (is_string($existingConnProfile) && $existingConnProfile !== '') {
            $this->storeProfileId($businessId, $existingConnProfile);

            return ['ok' => true, 'profile_id' => $existingConnProfile, 'error' => null, 'error_code' => null];
        }

        // 2. Look up remotely by externalId before creating (strict idempotency).
        $externalId = (string) $businessId;
        $found = $this->findRemoteByExternalId($externalId);
        if ($found['ok'] && $found['profile_id'] !== null) {
            $this->storeProfileId($businessId, $found['profile_id']);

            return $found;
        }
        if (! $found['ok']) {
            return $found;
        }

        // 3. Create the profile once.
        $created = $this->client->post('/profiles', [
            'name' => mb_substr($business->name ?: ('Shop #'.$businessId), 0, 120),
            'externalId' => $externalId,
            'timezone' => 'Asia/Dhaka',
        ], 'profile-create-biz-'.$businessId);

        if ($created['ok']) {
            $profileId = (string) ($created['data']['profile']['_id'] ?? $created['data']['profile']['id'] ?? $created['data']['_id'] ?? '');
            if ($profileId !== '') {
                $this->storeProfileId($businessId, $profileId);

                return ['ok' => true, 'profile_id' => $profileId, 'error' => null, 'error_code' => null];
            }

            return ['ok' => false, 'profile_id' => null, 'error' => 'Zernio profile creation returned no profile id', 'error_code' => 'invalid_profile_response'];
        }

        // Handle concurrent duplicate creation (409 profile_external_id_conflict).
        if ($created['status'] === 409) {
            $retryLookup = $this->findRemoteByExternalId($externalId);
            if ($retryLookup['ok'] && $retryLookup['profile_id'] !== null) {
                $this->storeProfileId($businessId, $retryLookup['profile_id']);

                return $retryLookup;
            }
        }

        return [
            'ok' => false,
            'profile_id' => null,
            'error' => $created['error'] ?? 'Could not create Zernio profile',
            'error_code' => $created['error_code'] ?? 'profile_create_failed',
        ];
    }

    /**
     * Explicit tenant ownership verification: ensures $profileId belongs to
     * $businessId and NEVER to another seller.
     */
    public function assertOwnership(int $businessId, string $profileId): void
    {
        if ($profileId === '') {
            throw new RuntimeException('Missing Zernio profile id');
        }

        if (SchemaGuard::hasTable('seller_settings') && SchemaGuard::hasColumn('seller_settings', 'zernio_profile_id')) {
            $ownerBySetting = SellerSetting::where('zernio_profile_id', $profileId)->value('business_id');
            if ($ownerBySetting !== null && (int) $ownerBySetting !== $businessId) {
                throw new RuntimeException('Zernio profile belongs to another shop');
            }
        }

        $ownerByConn = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('parent_external_id', $profileId)
            ->where('business_id', '!=', $businessId)
            ->exists();
        if ($ownerByConn) {
            throw new RuntimeException('Zernio profile is linked to another shop');
        }
    }

    public function profileIdForBusiness(int $businessId): ?string
    {
        if (SchemaGuard::hasTable('seller_settings') && SchemaGuard::hasColumn('seller_settings', 'zernio_profile_id')) {
            $fromSetting = SellerSetting::forBusiness($businessId)->value('zernio_profile_id');
            if (is_string($fromSetting) && $fromSetting !== '') {
                return $fromSetting;
            }
        }

        $fromConn = ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL)
            ->whereNotNull('parent_external_id')
            ->value('parent_external_id');

        return is_string($fromConn) && $fromConn !== '' ? $fromConn : null;
    }

    /** @return array{ok: bool, profile_id: ?string, error: ?string, error_code: ?string} */
    private function findRemoteByExternalId(string $externalId): array
    {
        $res = $this->client->get('/profiles', ['externalId' => $externalId]);
        if (! $res['ok']) {
            return [
                'ok' => false,
                'profile_id' => null,
                'error' => $res['error'],
                'error_code' => $res['error_code'],
            ];
        }

        $profiles = (array) ($res['data']['profiles'] ?? $res['data']['data'] ?? []);
        foreach ($profiles as $profile) {
            if (! is_array($profile)) {
                continue;
            }
            if ((string) ($profile['externalId'] ?? '') === $externalId) {
                $id = (string) ($profile['_id'] ?? $profile['id'] ?? '');
                if ($id !== '') {
                    return ['ok' => true, 'profile_id' => $id, 'error' => null, 'error_code' => null];
                }
            }
        }

        return ['ok' => true, 'profile_id' => null, 'error' => null, 'error_code' => null];
    }

    private function storeProfileId(int $businessId, string $profileId): void
    {
        if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'zernio_profile_id')) {
            return;
        }

        SellerSetting::updateOrCreate(
            ['business_id' => $businessId],
            ['zernio_profile_id' => $profileId],
        );
    }
}
