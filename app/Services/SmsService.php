<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Setting;
use App\Models\SmsDoNotSend;
use App\Models\SmsLog;
use App\Models\SmsOutbox;
use App\Models\SmsSetting;
use App\Services\Sms\AmarSmsGateway;
use App\Services\Sms\NishchitGateway;
use App\Services\Sms\SmsGateway;
use App\Services\Sms\SmsOutboxEngine;
use App\Services\Sms\SmsPartCalculator;
use App\Services\Sms\SmsWalletService;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M12's one SMS sender. Every SMS the platform sends for a shop goes through
 * here: parts are priced, the prepaid balance is charged, marketing sends
 * honour the do-not-send list and the frequency cap, and every attempt is
 * written to sms_logs — the SMS Report's attribution is computed from them.
 *
 * Each shop sends through its OWN provider account (Settings → Marketing
 * SMS): per-business keys marketing.{biz}.sms_provider / sms_mode /
 * sms_sender_id / sms_api_key_enc. Demo mode only logs the send; Live mode
 * calls the provider through a SmsGateway driver.
 */
class SmsService
{
    /** Automation flows that count as marketing (cap + do-not-send apply). */
    public const MARKETING_FLOWS = ['reminder', 'winback', 'back_in_stock', 'post_return', 'reorder_reminder', 'review_request'];

    public function __construct(private readonly SettingsService $settings) {}

    public function setting(int $biz, string $name, mixed $default = null): mixed
    {
        return $this->settings->get("marketing.{$biz}.{$name}", $default);
    }

    public function setSetting(int $biz, string $name, mixed $value): void
    {
        $this->settings->set("marketing.{$biz}.{$name}", $value);
    }

    /** Settings → Marketing SMS saves go through the logged setter so the Change History covers them (Hunt W W3). */
    public function setSettingLogged(int $biz, string $name, mixed $value, ?\App\Models\User $actor): void
    {
        $this->settings->setLogged("marketing.{$biz}.{$name}", $value, $actor);
    }

    /** Channel mode: 'own' (seller's own provider, zero Scalenow debit) or 'platform' (Scalenow SMS wallet). */
    public function channelMode(int $biz): string
    {
        if (Schema::hasTable('sms_settings')) {
            $mode = SmsSetting::where('business_id', $biz)->value('mode');
            if (in_array($mode, ['own', 'platform'], true)) {
                return $mode;
            }
        }
        $legacy = (string) $this->setting($biz, 'sms_channel_mode', 'own');

        return in_array($legacy, ['own', 'platform'], true) ? $legacy : 'own';
    }

    /**
     * Per-part rate in BDT:
     * - Platform mode ('platform'): strictly Admin-configured rate (0 when unset — never ৳1.50 placeholder!).
     * - Own provider mode ('own'): 0.0 (own provider never charges Scalenow SMS balance).
     */
    public function rate(int $biz): float
    {
        if ($this->channelMode($biz) === 'platform') {
            return round(app(SmsWalletService::class)->platformRatePaisa() / 100, 2);
        }

        return 0.0;
    }

    public function balance(int $biz): float
    {
        return round(app(SmsWalletService::class)->availablePaisa($biz) / 100, 2);
    }

    /** SMS parts via single source of truth: GSM-7 145/part (extended=2), Unicode 70/67 (UTF-16 units). */
    public function parts(string $body): int
    {
        $p = SmsPartCalculator::parts($body);

        return $p > 0 ? $p : 1;
    }

    public function isMarketing(string $sourceType, string $sourceKey): bool
    {
        return $sourceType === 'campaign'
            || ($sourceType === 'automation' && in_array($sourceKey, self::MARKETING_FLOWS, true));
    }

    public function onDoNotSend(int $biz, string $phone): bool
    {
        $variants = PhoneNormalizer::variants($phone);
        if ($variants === []) {
            return false;
        }

        return SmsDoNotSend::where('business_id', $biz)->whereIn('phone', $variants)->exists();
    }

    /**
     * Why a marketing send to this phone would be skipped right now:
     * 'dnd', 'cap', or null when it would really go out. The campaign
     * preview and the sender share this one check, so the number of
     * recipients the seller is promised is the number the send reaches.
     * With $locked, the counts are taken as locking (current) reads -
     * send() uses that variant inside its balance-lock transaction, so
     * a concurrent send's just-committed log row is always counted
     * (Hunt Z1-2); the preview keeps the plain snapshot read.
     */
    public function marketingSkipReason(int $biz, string $phone, bool $locked = false, ?int $excludeCampaignId = null): ?string
    {
        $phone = PhoneNormalizer::normalize($phone);
        if ($this->onDoNotSend($biz, $phone)) {
            return 'dnd';
        }
        if (app(\App\Services\Sms\SmsControlGroupService::class)->isHeld($biz, $phone, $excludeCampaignId)) {
            return 'control';
        }
        [$today, $week] = $locked ? $this->marketingSentCountsLocked($biz, $phone) : $this->marketingSentCounts($biz, $phone);
        if ($today >= (int) $this->setting($biz, 'cap_day', 1) || $week >= (int) $this->setting($biz, 'cap_week', 3)) {
            return 'cap';
        }

        return null;
    }

    private function marketingSentQuery(int $biz, string $phone)
    {
        $variants = PhoneNormalizer::variants($phone);

        return SmsLog::where('business_id', $biz)
            ->whereIn('phone', $variants ?: [PhoneNormalizer::normalize($phone)])
            ->where('status', 'sent')
            ->where(function ($q) {
                $q->where('source_type', 'campaign')
                    ->orWhereIn('source_key', self::MARKETING_FLOWS);
            });
    }

    /** Marketing sends already delivered to this phone today (Asia/Dhaka) / in the last 7 days. */
    public function marketingSentCounts(int $biz, string $phone): array
    {
        [$dayStart, $dayEnd] = DhakaTime::dayBoundsUtc(DhakaTime::today());
        $base = $this->marketingSentQuery($biz, $phone);
        $today = (clone $base)->whereBetween('created_at', [$dayStart, $dayEnd])->count();
        $week = (clone $base)->where('created_at', '>=', Carbon::now()->subDays(7))->count();

        return [$today, $week];
    }

    /** marketingSentCounts() as locking reads (Asia/Dhaka calendar day). */
    private function marketingSentCountsLocked(int $biz, string $phone): array
    {
        [$dayStart, $dayEnd] = DhakaTime::dayBoundsUtc(DhakaTime::today());
        $base = $this->marketingSentQuery($biz, $phone);
        $today = (clone $base)->whereBetween('created_at', [$dayStart, $dayEnd])->lockForUpdate()->pluck('id')->count();
        $week = (clone $base)->where('created_at', '>=', Carbon::now()->subDays(7))->lockForUpdate()->pluck('id')->count();

        return [$today, $week];
    }

    /**
     * Send one SMS through the unified SmsOutboxEngine.
     * Preserves SmsLog return type for all callers while enforcing dual-mode,
     * integer-paisa wallet ledger, 145/70-67 parts, Dhaka caps, and idempotency.
     */
    public function send(int $biz, string $phone, string $body, array $source, ?int $customerId = null): SmsLog
    {
        $idempotencyKey = isset($source['idempotency_key']) ? (string) $source['idempotency_key'] : null;
        $campaignId = ($source['type'] ?? '') === 'campaign' && is_numeric($source['key'] ?? null)
            ? (int) $source['key']
            : null;

        $res = app(SmsOutboxEngine::class)->sendImmediate(
            $biz,
            $phone,
            $body,
            $source,
            $customerId,
            $idempotencyKey,
            $campaignId,
            sourceKeyOverride: isset($source['key']) ? (string) $source['key'] : null,
        );

        return $res['log'];
    }

    /**
     * The shop's own SMS provider configuration. The API key is stored
     * encrypted (sms_api_key_enc) with a plain 'set' marker (sms_api_key),
     * the same pattern the gateway key used before it became per-seller.
     *
     * OWNERSHIP BOUNDARY (owner rule): customer messages resolve ONLY the
     * shop's own key — never another shop's and never the platform's.
     * Before per-seller keys existed, one gateway key lived in the
     * platform-global settings (marketing.gateway_api_key_enc); that key
     * belongs to the PLATFORM, so it is consulted only when $platform is
     * true — the platform's own sends (sendPlatform: verification codes),
     * resolved against the platform business's configuration.
     */
    public function providerConfig(int $biz, bool $platform = false): array
    {
        $provider = (string) $this->setting($biz, 'sms_provider', 'nishchit');
        $mode = (string) $this->setting($biz, 'sms_mode', 'demo');
        $senderId = (string) $this->setting($biz, 'sms_sender_id', '');
        $enc = (string) $this->setting($biz, 'sms_api_key_enc', '');

        // Live platform SMS/OTP wiring (owner decision 2026-12-20):
        // platform transactional sends (registration/storefront OTPs)
        // consult platform_settings.sms_otp when configured, before
        // falling back to the legacy marketing.gateway_api_key_enc.
        if ($platform) {
            try {
                $dyn = app(PlatformDynamicSettings::class)->section('sms_otp');
                $dynEnc = (string) ($dyn['api_key_enc'] ?? '');
                $dynProvider = strtolower(trim((string) ($dyn['provider'] ?? '')));
                if ($dynEnc !== '' || $dynProvider !== '') {
                    if ($dynProvider !== '') {
                        $provider = $dynProvider;
                    }
                    if (! empty($dyn['mode'])) {
                        $mode = strtolower(trim((string) $dyn['mode']));
                    }
                    if (trim((string) ($dyn['sender_id'] ?? '')) !== '') {
                        $senderId = trim((string) $dyn['sender_id']);
                    }
                    if ($dynEnc !== '') {
                        $enc = $dynEnc;
                    }
                }
            } catch (\Throwable) {
                // Fall back cleanly to shop/legacy settings.
            }
            if ($enc === '') {
                $enc = (string) $this->settings->get('marketing.gateway_api_key_enc', '');
            }
        }
        $key = null;
        if ($enc !== '') {
            try {
                $key = Crypt::decryptString($enc);
            } catch (\Throwable) {
                $key = null;
            }
        }

        return [
            'provider' => $provider,
            'mode' => $mode,
            'sender_id' => $senderId,
            'api_key' => $key,
            'has_key' => $key !== null && $key !== '',
        ];
    }

    /** The gateway driver for a shop; a typed key wins over the saved one. */
    public function gateway(int $biz, ?string $typedKey = null, bool $platform = false): ?SmsGateway
    {
        $cfg = $this->providerConfig($biz, $platform);
        $key = $typedKey !== null && trim($typedKey) !== '' ? trim($typedKey) : (string) ($cfg['api_key'] ?? '');

        return match ($cfg['provider']) {
            'nishchit' => new NishchitGateway($key, $cfg['sender_id'] !== '' ? $cfg['sender_id'] : null),
            'amarsms' => new AmarSmsGateway($key, $cfg['sender_id'] !== '' ? $cfg['sender_id'] : null),
            default => null,
        };
    }

    /**
     * The shop's webhook signing secret for its provider account (stored
     * encrypted as sms_webhook_secret_enc), or null when none is saved.
     * The SMS webhook controller verifies delivery events against it.
     */
    public function webhookSecret(int $biz): ?string
    {
        $secret = $this->ownWebhookSecret($biz);
        if ($secret !== null) {
            return $secret;
        }

        // Platform-dispatched sends (verification codes for a shop with no
        // gateway of its own) go out through the platform business's
        // account (business 1) but are logged under the shop, and their
        // delivery events are signed with the platform account's secret.
        // Mirror the send-side fallback, or those events can never verify
        // (live proof 2026-11-22/23: a Wizard Test Shop storefront OTP
        // report was rejected 8 times with "no webhook secret saved").
        if ($biz !== 1 && ! $this->providerConfig($biz)['has_key']) {
            return $this->ownWebhookSecret(1);
        }

        return null;
    }

    /** The shop's own saved webhook secret, or null when none is saved. */
    private function ownWebhookSecret(int $biz): ?string
    {
        $enc = (string) $this->setting($biz, 'sms_webhook_secret_enc', '');
        if ($enc === '') {
            return null;
        }
        try {
            $secret = Crypt::decryptString($enc);
        } catch (\Throwable) {
            return null;
        }

        return $secret !== '' ? $secret : null;
    }

    /**
     * Settings "Check connection": reads the provider account balance with
     * the saved key (or the key typed into the form, which wins).
     *
     * @return array{ok: bool, balance: ?float, error: ?string}
     */
    public function testConnection(int $biz, ?string $typedKey = null): array
    {
        $cfg = $this->providerConfig($biz);
        $key = $typedKey !== null && trim($typedKey) !== '' ? trim($typedKey) : $cfg['api_key'];
        if (! $key) {
            return ['ok' => false, 'balance' => null, 'error' => 'No API key saved yet'];
        }
        $gateway = $this->gateway($biz, $typedKey);
        if (! $gateway) {
            return ['ok' => false, 'balance' => null, 'error' => 'Unknown SMS provider'];
        }
        if (! $gateway->configured()) {
            return ['ok' => false, 'balance' => null, 'error' => 'Gateway not configured'];
        }
        $balance = $gateway->balance();
        if ($balance === null) {
            return ['ok' => false, 'balance' => null, 'error' => 'Could not read the provider balance — check the API key'];
        }

        return ['ok' => true, 'balance' => $balance, 'error' => null];
    }

    /**
     * Hand one SMS to the outside world. Demo mode: nothing leaves the app,
     * the send is only logged (the long-standing local behaviour). Live mode:
     * the shop's own provider account is called and its answer is mapped
     * onto the log row.
     *
     * @return array{ok: bool, provider: ?string, provider_message_id: ?string, error: ?string, response: ?string}
     */
    /** Public bridge used by SmsOutboxEngine so all gateway dispatches go through one place. */
    public function dispatchRaw(int $biz, string $phone, string $body, bool $platform = false): array
    {
        return $this->dispatch($biz, $phone, $body, $platform);
    }

    private function dispatch(int $biz, string $phone, string $body, bool $platform = false): array
    {
        $cfg = $this->providerConfig($biz, $platform);
        if ($cfg['mode'] !== 'live') {
            return ['ok' => true, 'timeout' => false, 'provider' => null, 'provider_message_id' => null, 'provider_parts' => null, 'error' => null, 'response' => null];
        }
        if (! $cfg['has_key']) {
            return ['ok' => false, 'timeout' => false, 'provider' => $cfg['provider'], 'provider_message_id' => null, 'provider_parts' => null, 'error' => 'SMS gateway API key not saved', 'response' => null];
        }
        $gateway = $this->gateway($biz, null, $platform);
        if (! $gateway) {
            return ['ok' => false, 'timeout' => false, 'provider' => $cfg['provider'], 'provider_message_id' => null, 'provider_parts' => null, 'error' => 'Unknown SMS provider', 'response' => null];
        }
        $result = $gateway->send($phone, $body, $cfg['sender_id'] !== '' ? $cfg['sender_id'] : null);
        $response = $result['response'] ?? null;
        $providerParts = is_array($response) ? ($response['segments'] ?? $response['parts'] ?? null) : null;

        return [
            'ok' => (bool) $result['ok'],
            'timeout' => (bool) ($result['timeout'] ?? false),
            'provider' => $cfg['provider'],
            'provider_message_id' => $result['provider_message_id'] ?? null,
            'provider_parts' => is_numeric($providerParts) ? (int) $providerParts : null,
            'error' => $result['error'] ?? null,
            'response' => $response === null || is_string($response) ? $response : json_encode($response),
        ];
    }

    /**
     * Platform transactional send (verification codes and the like):
     * dispatched through the given business's provider configuration,
     * but NOT gated on — or charged to — that shop's prepaid marketing
     * balance. The in-app balance is a marketing construct; a one-time
     * code must never be blocked by it (a fresh shop has ৳0 and the
     * platform fallback shop may too, while its gateway account is
     * funded). The log row records the gateway's real answer, so the
     * caller can report success/failure truthfully.
     */
    public function sendPlatform(int $biz, string $phone, string $body, array $source, ?int $logBiz = null): SmsLog
    {
        $phone = PhoneNormalizer::normalize($phone);
        // Platform resolution: the platform business's own config, with the
        // platform's legacy global key as ITS fallback — never a seller's.
        $dispatch = $this->dispatch($biz, $phone, $body, platform: true);

        return SmsLog::create([
            'business_id' => $logBiz ?? $biz, 'phone' => $phone, 'customer_id' => null,
            'source_type' => $source['type'], 'source_key' => (string) $source['key'],
            'source_label' => $source['label'] ?? (string) $source['key'], 'ref' => $source['ref'] ?? null,
            'body' => $body, 'parts' => $this->parts($body), 'cost' => 0,
            'status' => $dispatch['ok'] ? 'sent' : 'failed',
            'provider' => $dispatch['provider'],
            'provider_message_id' => $dispatch['provider_message_id'],
            'provider_response' => $dispatch['response'],
            'error' => $dispatch['ok'] ? null : ($dispatch['error'] !== null ? mb_substr($dispatch['error'], 0, 250) : null),
        ]);
    }

    /**
     * Settings test SMS: one message through the shop's current mode,
     * bypassing the frequency caps and the prepaid-balance charge (the
     * seller is testing their own provider account), but still written to
     * sms_logs like every send — source_type 'test', attached to no campaign.
     */
    public function sendTest(int $biz, string $phone, string $body): SmsLog
    {
        $phone = PhoneNormalizer::normalize($phone);
        $usePlatform = $this->channelMode($biz) === 'platform';
        $dispatch = $this->dispatch($biz, $phone, $body, platform: $usePlatform);

        return SmsLog::create([
            'business_id' => $biz, 'phone' => $phone, 'customer_id' => null,
            'source_type' => 'test', 'source_key' => 'settings', 'source_label' => 'Settings test SMS',
            'ref' => null, 'body' => $body, 'parts' => $this->parts($body), 'cost' => 0,
            'status' => $dispatch['ok'] ? 'sent' : 'failed',
            'provider' => $usePlatform ? 'platform' : $dispatch['provider'],
            'provider_message_id' => $dispatch['provider_message_id'],
            'provider_response' => $dispatch['response'],
            'error' => $dispatch['ok'] ? null : ($dispatch['error'] !== null ? mb_substr($dispatch['error'], 0, 250) : null),
        ]);
    }

    /**
     * Ready-made campaign audiences from the shop's own data.
     * Returns key => ['label' => string, 'phones' => string[] (unique, normalized)].
     */
    public function audiences(int $biz): array
    {
        $valid = fn ($q) => $q->where('business_id', $biz)->whereNotIn('status', ['Cancelled']);

        $all = Customer::where('business_id', $biz)->pluck('phone')
            ->map(fn ($p) => PhoneNormalizer::normalize($p))->filter()->unique()->values()->all();

        $bought30 = $valid(Order::query())->where('created_at', '>=', Carbon::now()->subDays(30))
            ->pluck('customer_phone')->unique()->values()->all();

        $lastOrder = $valid(Order::query())->selectRaw('customer_phone, MAX(created_at) as last_at')
            ->groupBy('customer_phone')->pluck('last_at', 'customer_phone');
        $dormantDays = max(1, (int) ($this->setting($biz, 'flows', [])['winback']['timing']['dormant_days'] ?? 60));
        $pendingPhones = Order::where('business_id', $biz)->where('status', 'Pending')
            ->pluck('customer_phone')->map(fn ($p) => PhoneNormalizer::to880((string) $p))->filter()->flip()->all();
        $dormant = $lastOrder->filter(function ($at, $phone) use ($dormantDays, $pendingPhones) {
            if (Carbon::parse($at)->gte(Carbon::now()->subDays($dormantDays))) {
                return false;
            }

            return ! isset($pendingPhones[PhoneNormalizer::to880((string) $phone)]);
        })->keys()->values()->all();

        $returnedBefore = Order::where('business_id', $biz)->where('status', 'Returned')
            ->where('created_at', '>=', Carbon::now()->subDays(90))
            ->pluck('customer_phone')->unique()->values()->all();

        [$dayStart, $dayEnd] = DhakaTime::dayBoundsUtc(DhakaTime::today());
        $unconfirmed = Order::where('business_id', $biz)->where('status', 'Pending')
            ->whereBetween('created_at', [$dayStart, $dayEnd])->pluck('customer_phone')->unique()->values()->all();

        $outside = $valid(Order::query())->whereNotNull('district')->where('district', '!=', 'Dhaka')
            ->pluck('customer_phone')->unique()->values()->all();

        return [
            'dormant_60d' => ['label' => "Sleeping customers ({$dormantDays}+ days)", 'phones' => $dormant],
            'bought_30d' => ['label' => 'Bought in the last 30 days', 'phones' => $bought30],
            'returned_before' => ['label' => 'Returned before (90 days)', 'phones' => $returnedBefore],
            'unconfirmed_today' => ['label' => "Today's unconfirmed orders", 'phones' => $unconfirmed],
            'outside_dhaka' => ['label' => 'Customers outside Dhaka', 'phones' => $outside],
            'all' => ['label' => 'All customers', 'phones' => $all],
        ];
    }

    public function doNotSendCount(int $biz): int
    {
        return SmsDoNotSend::where('business_id', $biz)->count();
    }
}
