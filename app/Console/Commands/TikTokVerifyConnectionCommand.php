<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Services\Ai\SchemaGuard;
use App\Services\Zernio\ZernioClient;
use App\Services\ZernioService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Step 2: Verify TikTok connection facts against Zernio (read-only by default,
 * optional --send-test ONLY to an allowlisted test conversation on non-production).
 *
 * Never connects a third Zernio account, never prints secrets, never runs in production.
 */
class TikTokVerifyConnectionCommand extends Command
{
    protected $signature = 'tiktok:verify-connection
        {business : Business ID (e.g. 1 for Demo Shop)}
        {--send-test : Send ONE short test reply to an allowlisted inbound TikTok conversation}
        {--conversation= : Specific conversation ID to probe with --send-test}';

    protected $description = 'Inspect TikTok account connection type & access level via Zernio (read-only + optional allowlisted --send-test)';

    public function handle(ZernioClient $client): int
    {
        if (app()->environment('production')) {
            $this->error('REFUSED: tiktok:verify-connection cannot run in production.');

            return self::FAILURE;
        }

        $bizId = (int) $this->argument('business');
        $business = Business::find($bizId);
        if (! $business) {
            $this->error("Business #{$bizId} not found.");

            return self::FAILURE;
        }

        // 1. Fetch all accounts visible to the configured Zernio API key
        $listRes = $client->get('/accounts');
        if (! $listRes['ok']) {
            $this->error('Failed to query Zernio /accounts: '.($listRes['error'] ?? 'unknown_error').' (HTTP '.$listRes['status'].')');

            return self::FAILURE;
        }

        $accounts = (array) ($listRes['data']['accounts'] ?? $listRes['data']['data'] ?? $listRes['data'] ?? []);
        $tiktokAccounts = array_values(array_filter(
            $accounts,
            fn ($a) => is_array($a) && strtolower((string) ($a['platform'] ?? '')) === 'tiktok'
        ));

        $this->info('Zernio accounts total: '.count($accounts).' | TikTok accounts: '.count($tiktokAccounts));

        // Find existing TikTok connection row for this shop, or match the TikTok account returned by Zernio
        $conn = ChannelConnection::where('business_id', $bizId)
            ->where('channel', ZernioService::CHANNEL)
            ->get()
            ->first(fn (ChannelConnection $c) => strtolower((string) (($c->meta ?? [])['platform'] ?? '')) === 'tiktok');

        $remote = null;
        if ($conn) {
            foreach ($tiktokAccounts as $a) {
                $aid = (string) ($a['_id'] ?? $a['id'] ?? $a['accountId'] ?? '');
                if ($aid === (string) $conn->external_id) {
                    $remote = $a;
                    break;
                }
            }
        }
        if ($remote === null && count($tiktokAccounts) === 1) {
            $remote = $tiktokAccounts[0];
        }

        if ($remote === null) {
            $this->warn("No TikTok account found in Zernio for business #{$bizId}.");

            return self::FAILURE;
        }

        $accountId = (string) ($remote['_id'] ?? $remote['id'] ?? $remote['accountId'] ?? '');
        $rawProfile = $remote['profileId'] ?? '';
        $profileId = is_array($rawProfile)
            ? (string) ($rawProfile['_id'] ?? $rawProfile['id'] ?? '')
            : (string) $rawProfile;
        $username = (string) ($remote['username'] ?? $remote['displayName'] ?? '');
        $displayName = (string) ($remote['displayName'] ?? $username ?: 'TikTok Account');
        $scopes = array_values(array_filter(array_map('strval', (array) ($remote['permissions'] ?? $remote['scopeAreas'] ?? $remote['scopes'] ?? []))));
        $rawType = strtolower((string) ($remote['metadata']['apiFlavor'] ?? $remote['connectionType'] ?? $remote['appType'] ?? $remote['authType'] ?? $remote['metadata']['connectionType'] ?? ''));

        $connType = str_contains($rawType, 'developer')
            ? 'developer_app'
            : (str_contains($rawType, 'business') ? 'business_app' : 'unknown');

        $tiktokAcctType = strtolower((string) ($remote['tiktokAccountType'] ?? ''));
        $isBizFlag = $remote['metadata']['profileData']['extraData']['isBusinessAccount'] ?? null;
        $rawAccess = strtolower((string) ($remote['accessLevel'] ?? $remote['messagingAccess'] ?? $remote['metadata']['accessLevel'] ?? ''));
        $accessLevel = match (true) {
            $tiktokAcctType === 'personal' || $isBizFlag === false => 'personal_account',
            str_contains($rawAccess, 'verified') => 'verified',
            str_contains($rawAccess, 'advanced') => 'advanced',
            str_contains($rawAccess, 'standard') => 'standard',
            default => 'unknown',
        };

        $maskedAccountId = strlen($accountId) > 6 ? substr($accountId, 0, 3).'***'.substr($accountId, -3) : '***';
        $this->line("TikTok Account: {$displayName} (@{$username}) | accountId={$maskedAccountId} | type={$connType} | tiktokAccountType=".($tiktokAcctType ?: 'unknown')." | access={$accessLevel}");
        $this->line('Scopes: '.($scopes !== [] ? implode(', ', $scopes) : '(none returned)'));

        // Upsert or update connection metadata cleanly (never connects a new Zernio account)
        $meta = (array) ($conn?->meta ?? []);
        $meta['platform'] = 'tiktok';
        $meta['username'] = $username;
        if (! empty($remote['platformUserId'])) {
            $meta['platform_user_id'] = (string) $remote['platformUserId'];
        }
        if (! empty($remote['profilePicture'])) {
            $meta['picture_url'] = (string) $remote['profilePicture'];
        }

        $attrs = [
            'business_id' => $bizId,
            'parent_external_id' => $profileId !== '' ? $profileId : ($conn?->parent_external_id),
            'display_name' => $displayName,
            'connect_method' => $conn?->connect_method ?? 'manual',
            'status' => 'connected',
            'last_checked_at' => now(),
            'meta' => $meta,
        ];
        if (SchemaGuard::hasColumn('channel_connections', 'tiktok_connection_type')) {
            $attrs['tiktok_connection_type'] = $connType;
        }
        if (SchemaGuard::hasColumn('channel_connections', 'tiktok_access_level')) {
            $attrs['tiktok_access_level'] = $accessLevel;
        }
        if (SchemaGuard::hasColumn('channel_connections', 'last_verified_at')) {
            $attrs['last_verified_at'] = now();
        }

        $conn = ChannelConnection::updateOrCreate(
            ['channel' => ZernioService::CHANNEL, 'external_id' => $accountId],
            $attrs,
        );

        if (! $this->option('send-test')) {
            $this->info('Read-only probe completed. Stored metadata on channel_connection #'.$conn->id.'.');

            return self::SUCCESS;
        }

        // Optional --send-test: strictly allowlisted inbound TikTok conversation ONLY!
        $convIdOpt = (int) ($this->option('conversation') ?? 0);
        $convQuery = Conversation::where('business_id', $bizId)->where('channel', 'tiktok');
        $conv = $convIdOpt > 0 ? $convQuery->find($convIdOpt) : $convQuery->latest('last_message_at')->first();

        if (! $conv) {
            $this->warn('No inbound TikTok conversation found yet. Ask the owner to send a DM from the allowlisted test account first.');

            return self::FAILURE;
        }

        $allowlist = (array) config('tiktok.simulation_allowlist', []);
        $senderCandidates = array_filter([
            strtolower(ltrim((string) $conv->external_id, '@')),
            strtolower(ltrim((string) $conv->customer_name, '@')),
            strtolower(ltrim((string) (($conv->state_data ?? [])['tiktok_username'] ?? ''), '@')),
        ]);
        $allowed = false;
        foreach ($senderCandidates as $cand) {
            if ($cand !== '' && in_array($cand, $allowlist, true)) {
                $allowed = true;
                break;
            }
        }
        if (! $allowed) {
            $this->error('BLOCKED: Conversation #'.$conv->id.' sender is NOT on TIKTOK_SIMULATION_ALLOWLIST.');

            return self::FAILURE;
        }

        $zernioConvId = (string) (($conv->state_data ?? [])['zernio_conversation_id'] ?? '');
        if ($zernioConvId === '') {
            $this->error('Conversation #'.$conv->id.' has no zernio_conversation_id yet.');

            return self::FAILURE;
        }

        $idempKey = 'tt-probe-'.$conv->id.'-'.Str::random(8);
        $sendRes = $client->post(
            '/inbox/conversations/'.rawurlencode($zernioConvId).'/messages',
            [
                'accountId' => $accountId,
                'message' => 'Test reply from Scalenow Bd (probe OK).',
            ],
            $idempKey,
            false
        );

        $this->line('SEND_PROBE HTTP='.$sendRes['status'].' OK='.($sendRes['ok'] ? 'true' : 'false').' CODE='.($sendRes['error_code'] ?? 'none').' ERR='.($sendRes['error'] ?? ''));

        if ($sendRes['ok']) {
            if (SchemaGuard::hasColumn('channel_connections', 'tiktok_access_level')) {
                $conn->tiktok_access_level = 'advanced';
            }
            if (SchemaGuard::hasColumn('channel_connections', 'tiktok_connection_type') && $conn->tiktok_connection_type === 'unknown') {
                $conn->tiktok_connection_type = 'business_app';
            }
            if (SchemaGuard::hasColumn('channel_connections', 'last_verified_at')) {
                $conn->last_verified_at = now();
            }
            $conn->save();
            $this->info('OUTCOME A: TikTok DM reply succeeded (Advanced Access / Verified confirmed).');

            return self::SUCCESS;
        }

        $errCode = strtoupper((string) ($sendRes['error_code'] ?? ''));
        $errMsg = strtolower((string) ($sendRes['error'] ?? ''));
        if ($sendRes['status'] === 400 && ($errCode === 'PLATFORM_LIMITATION' || str_contains($errMsg, 'platform_limitation'))) {
            if (SchemaGuard::hasColumn('channel_connections', 'tiktok_connection_type') && str_contains($errMsg, 'developer')) {
                $conn->tiktok_connection_type = 'developer_app';
            }
            if (SchemaGuard::hasColumn('channel_connections', 'tiktok_access_level')) {
                $conn->tiktok_access_level = 'standard';
            }
            if (SchemaGuard::hasColumn('channel_connections', 'last_verified_at')) {
                $conn->last_verified_at = now();
            }
            $conn->save();
            $this->warn('OUTCOME B: 400 PLATFORM_LIMITATION (wrong connection type or missing Advanced Access).');

            return self::FAILURE;
        }

        $this->warn('OUTCOME C: Send failed with HTTP '.$sendRes['status'].' ('.$errCode.').');

        return self::FAILURE;
    }
}
