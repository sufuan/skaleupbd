<?php

namespace App\Services\WhatsApp;

use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Services\Ai\AiAuditService;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use Illuminate\Support\Str;

/**
 * Manages seller-owned WhatsApp Cloud API credentials, 5-check connection tests,
 * WABA subscription, reconnect (token rotation), and non-destructive disconnect.
 */
class WhatsAppConnectionService
{
    public function __construct(
        private readonly WhatsAppCloudClient $client,
        private readonly AiAuditService $audit,
    ) {}

    public function forBusiness(int $businessId): ?WhatsAppAccount
    {
        if ($businessId <= 0 || ! SchemaGuard::hasTable('whatsapp_accounts')) {
            return null;
        }

        return WhatsAppAccount::forBusiness($businessId)->latest('id')->first();
    }

    public function callbackUrl(WhatsAppAccount $account): string
    {
        $base = rtrim((string) config('app.url', ''), '/');

        return "{$base}/api/webhooks/whatsapp/{$account->webhook_key}";
    }

    /**
     * Save or update seller WhatsApp credentials (generates unique webhook_key & verify_token on first connect).
     *
     * @param  array<string, mixed>  $data
     */
    public function saveCredentials(int $businessId, array $data, ?User $actor = null): WhatsAppAccount
    {
        $existing = $this->forBusiness($businessId);
        $settings = app(\App\Services\SettingsService::class);
        $sharedAppId = trim((string) $settings->get("channels.{$businessId}.meta_app_id", ''));
        $sharedSecretEnc = (string) $settings->get("channels.{$businessId}.meta_app_secret_enc", '');
        $sharedSecretPlain = $sharedSecretEnc !== ''
            ? (string) (\App\Services\MetaGraphService::decrypt($sharedSecretEnc) ?? '')
            : '';

        $incomingAppId = trim((string) ($data['app_id'] ?? ''));
        $resolvedAppId = $incomingAppId !== ''
            ? $incomingAppId
            : ($existing?->app_id ?: ($sharedAppId !== '' ? $sharedAppId : null));

        $attrs = [
            'business_id' => $businessId,
            'app_id' => $resolvedAppId,
            'waba_id' => trim((string) $data['waba_id']),
            'phone_number_id' => trim((string) $data['phone_number_id']),
            'status' => WhatsAppAccount::STATUS_PENDING,
            'connected_by' => $actor?->id ?? $existing?->connected_by,
            'disconnected_at' => null,
        ];

        $newToken = trim((string) ($data['access_token'] ?? ''));
        if ($newToken !== '') {
            $attrs['access_token_enc'] = $newToken;
        }

        $newSecret = trim((string) ($data['app_secret'] ?? ''));
        if ($newSecret !== '') {
            $attrs['app_secret_enc'] = $newSecret;
        } elseif (! $existing?->app_secret_enc && $sharedSecretPlain !== '') {
            $attrs['app_secret_enc'] = $sharedSecretPlain;
        }

        if ($existing) {
            $existing->fill($attrs)->save();
            $account = $existing->fresh();
        } else {
            $attrs['webhook_key'] = Str::random(48);
            $attrs['verify_token_enc'] = 'wa_vt_'.Str::random(32);
            $account = WhatsAppAccount::create($attrs);
        }

        // Sync App ID & App Secret back to the shop's shared Meta App store so Messenger & WhatsApp share one entry.
        if ($incomingAppId !== '') {
            $settings->set("channels.{$businessId}.meta_app_id", $incomingAppId);
        }
        if ($newSecret !== '') {
            $settings->set("channels.{$businessId}.meta_app_secret_enc", \App\Services\MetaGraphService::encrypt($newSecret));
        }

        $this->audit->record(
            action: $existing ? 'whatsapp_credentials_updated' : 'whatsapp_credentials_saved',
            actor: $actor,
            businessId: $businessId,
            targetType: 'whatsapp_account',
            targetId: $account->id,
            from: $existing?->status,
            to: $account->status,
        );

        return $account;
    }

    /**
     * Run the five honest connection checks and return each separately.
     *
     * @return array{
     *     overall_ok: bool,
     *     account_status: string,
     *     checks: array<string, array{status: string, label: string, detail: string}>
     * }
     */
    public function testConnection(WhatsAppAccount $account, ?string $testRecipient = null): array
    {
        $checks = [];

        // Check 1: Token valid & has required permissions
        $c1 = $this->client->debugToken($account);
        $checks['token'] = [
            'status' => $c1['ok'] ? 'pass' : 'fail',
            'label' => 'System User token & permissions',
            'detail' => $c1['detail'],
        ];

        // Check 2: Phone number reachable
        $c2 = $this->client->fetchPhoneNumber($account);
        if ($c2['ok']) {
            $d = $c2['data'];
            $account->display_phone_number = (string) ($d['display_phone_number'] ?? $account->display_phone_number);
            $account->verified_name = (string) ($d['verified_name'] ?? $account->verified_name);
            $account->quality_rating = (string) ($d['quality_rating'] ?? $account->quality_rating);
            $account->messaging_limit_tier = (string) ($d['messaging_limit_tier'] ?? $account->messaging_limit_tier);
            $checks['phone'] = [
                'status' => 'pass',
                'label' => 'Phone number reachable',
                'detail' => trim(($account->display_phone_number ?: 'OK').' · '.($account->verified_name ?: '').' · Quality: '.($account->quality_rating ?: 'N/A')),
            ];
        } else {
            $checks['phone'] = [
                'status' => 'fail',
                'label' => 'Phone number reachable',
                'detail' => (string) ($c2['error']['message'] ?? 'Could not reach phone number ID.'),
            ];
        }

        // Check 3: WABA subscribed to app.
        // Primary: GET /{waba_id}/subscribed_apps (needs the System User to hold the WABA asset).
        // Fallback (token-verified directly): the phone number's own webhook_configuration.application
        // pointing at THIS account's callback URL proves Meta delivers to us even when the token cannot read the WABA node.
        $c3 = $this->client->getSubscribedApps($account);
        $phoneHookUrl = $c2['ok'] ? trim((string) ($c2['data']['webhook_configuration']['application'] ?? '')) : '';
        $phoneHookMatches = $phoneHookUrl !== '' && $phoneHookUrl === $this->callbackUrl($account);
        $outboundReady = false;
        if ($c3['ok'] && $c3['subscribed']) {
            $account->app_subscribed_at = $account->app_subscribed_at ?? now();
            $outboundReady = true;
            $checks['subscribed'] = [
                'status' => 'pass',
                'label' => 'WABA subscribed to app',
                'detail' => 'WABA is subscribed to your Meta app.',
            ];
        } elseif (! $c3['ok'] && $phoneHookMatches) {
            $account->app_subscribed_at = $account->app_subscribed_at ?? now();
            $checks['subscribed'] = [
                'status' => 'warn',
                'label' => 'WABA subscribed to app',
                'detail' => 'Inbound webhook is verified at phone-number level (Meta delivers to your Callback URL). '
                    .'But this System User token cannot read the WABA itself, so SENDING replies and template sync will fail with Meta error #10 until the System User is assigned WABA '.$account->waba_id.' (Full control) in the SAME business portfolio that owns the WABA, and a new token is generated.',
            ];
        } else {
            $checks['subscribed'] = [
                'status' => 'fail',
                'label' => 'WABA subscribed to app',
                'detail' => $c3['ok'] ? 'WABA is not subscribed yet — click "Subscribe WABA".' : (string) ($c3['error']['message'] ?? 'Subscription check failed.'),
            ];
        }

        // Check 4: At least one webhook received from Meta
        $checks['webhook'] = [
            'status' => $account->last_webhook_at !== null ? 'pass' : 'pending',
            'label' => 'Webhook received from Meta',
            'detail' => $account->last_webhook_at !== null
                ? 'Last webhook received at '.$account->last_webhook_at->toDateTimeString()
                : 'No webhook received yet — paste Callback URL & Verify Token into Meta and send a message.',
        ];

        // Check 5: Optional test message (allowlist enforced; local never sends to Meta)
        $cleanRecipient = preg_replace('/\D+/', '', (string) ($testRecipient ?? '')) ?? '';
        if ($cleanRecipient === '') {
            $checks['test_message'] = [
                'status' => 'skipped',
                'label' => 'Optional test message',
                'detail' => 'No test recipient entered.',
            ];
        } elseif (! $this->isRecipientAllowedForTest($cleanRecipient)) {
            AiLog::warning('whatsapp_test_send_blocked_allowlist', [
                'business_id' => $account->business_id,
                'recipient_tail' => substr($cleanRecipient, -4),
            ]);
            $checks['test_message'] = [
                'status' => 'fail',
                'label' => 'Optional test message',
                'detail' => app()->environment('local')
                    ? 'Blocked in local environment (never calls Meta from local).'
                    : 'Blocked: recipient is not in simulation_allowlist.',
            ];
        } else {
            $send = $this->client->sendTextMessage($account, $cleanRecipient, 'Scalenow Bd WhatsApp connection test OK.');
            $checks['test_message'] = [
                'status' => $send['ok'] ? 'pass' : 'fail',
                'label' => 'Optional test message',
                'detail' => $send['ok']
                    ? 'Test message accepted by Meta (wamid: '.substr((string) $send['wamid'], 0, 18).'…).'
                    : (string) ($send['error']['message'] ?? 'Test message failed.'),
            ];
        }

        $coreOk = $checks['token']['status'] === 'pass'
            && $checks['phone']['status'] === 'pass'
            && in_array($checks['subscribed']['status'], ['pass', 'warn'], true);

        $account->token_last_checked_at = now();
        $account->token_status = $c1['ok'] ? 'valid' : ($c1['reason'] ?: 'invalid');
        if ($account->status !== WhatsAppAccount::STATUS_DISCONNECTED) {
            $account->status = $coreOk
                ? WhatsAppAccount::STATUS_CONNECTED
                : WhatsAppAccount::STATUS_NEEDS_ATTENTION;
        }
        $account->save();

        return [
            'overall_ok' => $coreOk,
            'outbound_ready' => $coreOk && $outboundReady,
            'account_status' => $account->status,
            'checks' => $checks,
        ];
    }

    /** @return array{ok: bool, detail: string} */
    public function subscribeWaba(WhatsAppAccount $account): array
    {
        $res = $this->client->subscribeApp($account);
        if ($res['ok']) {
            $account->app_subscribed_at = now();
            $account->save();

            return ['ok' => true, 'detail' => 'WABA subscribed to your Meta app successfully.'];
        }

        return ['ok' => false, 'detail' => (string) ($res['error']['message'] ?? 'Failed to subscribe WABA.')];
    }

    public function disconnect(WhatsAppAccount $account, ?User $actor = null): WhatsAppAccount
    {
        $from = $account->status;
        $account->status = WhatsAppAccount::STATUS_DISCONNECTED;
        $account->disconnected_at = now();
        $account->save();

        $this->audit->record(
            action: 'whatsapp_disconnected',
            actor: $actor,
            businessId: (int) $account->business_id,
            targetType: 'whatsapp_account',
            targetId: $account->id,
            from: $from,
            to: WhatsAppAccount::STATUS_DISCONNECTED,
        );

        return $account;
    }

    public function isRecipientAllowedForTest(string $digits): bool
    {
        if (app()->environment('local')) {
            return false;
        }
        if (app()->environment('simulation')) {
            $allow = array_map(fn ($n) => preg_replace('/\D+/', '', (string) $n), (array) config('whatsapp.simulation_allowlist', []));

            return in_array($digits, $allow, true);
        }

        return true;
    }

    /**
     * Safe Inertia/JSON summary for Settings > Channels (NEVER exposes raw access_token or app_secret).
     *
     * @return array<string, mixed>|null
     */
    public function safeSummary(?WhatsAppAccount $account): ?array
    {
        if (! $account) {
            return null;
        }

        return [
            'id' => (int) $account->id,
            'app_id' => $account->app_id,
            'waba_id' => $account->waba_id,
            'phone_number_id' => $account->phone_number_id,
            'display_phone_number' => $account->display_phone_number,
            'verified_name' => $account->verified_name,
            'quality_rating' => $account->quality_rating,
            'messaging_limit_tier' => $account->messaging_limit_tier,
            'status' => $account->status,
            'token_status' => $account->token_status,
            'token_last4' => $account->maskedTokenTail(),
            'secret_last4' => $account->maskedSecretTail(),
            'callback_url' => $this->callbackUrl($account),
            'verify_token' => (string) ($account->verify_token_enc ?? ''),
            'token_last_checked_at' => $account->token_last_checked_at?->toDateTimeString(),
            'app_subscribed_at' => $account->app_subscribed_at?->toDateTimeString(),
            'last_webhook_at' => $account->last_webhook_at?->toDateTimeString(),
            'disconnected_at' => $account->disconnected_at?->toDateTimeString(),
        ];
    }
}
