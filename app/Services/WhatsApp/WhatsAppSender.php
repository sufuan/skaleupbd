<?php

namespace App\Services\WhatsApp;

use App\Models\AppNotification;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\WhatsAppAccount;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\Zernio\WindowGuard;
use Illuminate\Support\Facades\Cache;

/**
 * Step 5 — Unified outbound sender for direct Meta WhatsApp Cloud API.
 *
 * Used by BOTH the AI pipeline (OutboundReplySender) and order notifications (Step 7).
 * Enforces:
 *   - Kill switches (whatsapp_direct_enabled, account not disconnected)
 *   - Strict simulation allowlist (only owner test numbers on simulation; local never calls Meta)
 *   - WindowGuard strict 24h rule for free-form / interactive replies
 *   - Per-conversation send lock + local dedupe key (never double-sends)
 *   - Records returned wamid on chat_messages.external_id + delivery_status = 'sent'
 *   - Error 190 -> marks account needs_attention + seller alert; rate limit -> alert without blind retry
 */
class WhatsAppSender
{
    public function __construct(
        private readonly WhatsAppCloudClient $client,
        private readonly WindowGuard $windowGuard,
        private readonly SellerAiSettingsService $sellerSettings,
    ) {}

    public function hasActiveAccount(int $businessId): bool
    {
        if ($businessId <= 0 || ! SchemaGuard::hasTable('whatsapp_accounts')) {
            return false;
        }
        if (! $this->sellerSettings->whatsappDirectEnabled($businessId)) {
            return false;
        }

        return WhatsAppAccount::forBusiness($businessId)->active()->exists();
    }

    /**
     * Send an outbound ChatMessage for a direct WhatsApp conversation (inside 24h window).
     *
     * @param  list<array{title: string, payload?: string}>  $quickReplies
     * @return array{0: bool, 1: ?string}  [ok, error]
     */
    public function sendForConversation(
        Conversation $conversation,
        ChatMessage $message,
        array $quickReplies = [],
        ?string $dedupeKey = null,
    ): array {
        $biz = (int) $conversation->business_id;
        if ($biz <= 0 || (int) $message->business_id !== $biz) {
            return [false, 'tenant_mismatch'];
        }
        if (! $this->sellerSettings->whatsappDirectEnabled($biz)) {
            return [false, 'whatsapp_direct_disabled'];
        }

        // Step 9 kill switches: force_legacy_all, ai_panic, and customer opt-out stop AI sends on WhatsApp.
        $isAiSend = ($message->sender === 'ai' || $message->sender === null);
        if ($isAiSend) {
            if (SchemaGuard::hasColumn('conversations', 'ai_opted_out_at') && $conversation->ai_opted_out_at !== null) {
                return [false, 'customer_opted_out'];
            }
            if (($leak = \App\Services\Ai\Pipeline\ToolLeakGuard::detect((string) $message->body)) !== null) {
                AiLog::error('transport_tool_leak_blocked', [
                    'transport' => 'WhatsAppSender',
                    'business_id' => $biz,
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'reason' => $leak,
                ]);

                return [false, 'blocked_tool_leak:'.$leak];
            }
            if ($this->sellerSettings->isForceLegacyAll()) {
                return [false, 'blocked_by_force_legacy_all'];
            }
            $globalAuto = (array) app(\App\Services\SettingsService::class)->get('ai.autonomy', []);
            if (! empty($globalAuto['panic'])) {
                return [false, 'blocked_by_ai_panic'];
            }
        }

        $account = WhatsAppAccount::forBusiness($biz)->active()->latest('id')->first();
        if (! $account) {
            return [false, 'whatsapp_account_not_connected'];
        }

        $toDigits = preg_replace('/\D+/', '', (string) ($conversation->external_id ?: $conversation->customer_phone ?: '')) ?? '';
        if ($toDigits === '') {
            return [false, 'missing_recipient_phone'];
        }

        if (! $this->isRecipientAllowed($toDigits, $biz)) {
            return [false, 'blocked_by_simulation_allowlist'];
        }

        // Strict 24h window enforcement
        $window = $this->windowGuard->check($conversation, false);
        if (! $window->allowed) {
            return [false, 'window_closed_24h'];
        }

        $key = $dedupeKey ?: ('msg:'.$message->id);
        $dedupeCacheKey = "wa:sent:dedupe:{$biz}:".sha1($key);

        $lock = Cache::lock("wa:send:conv:{$conversation->id}", 30);
        if (! $lock->get()) {
            return [false, 'send_lock_busy'];
        }

        try {
            if (Cache::has($dedupeCacheKey)) {
                return [true, null];
            }

            $cleanText = $this->sanitizeWhatsAppText((string) $message->body);
            $attType = strtolower((string) ($message->attachment_type ?? ''));
            $attMeta = (array) ($message->attachment_meta ?? []);
            $attUrl = trim((string) ($attMeta['url'] ?? ''));
            if ($attUrl === '' && ! empty($message->attachment_path)) {
                $attUrl = url('/storage/'.ltrim((string) $message->attachment_path, '/'));
            }
            $attName = trim((string) ($attMeta['name'] ?? $attMeta['title'] ?? ''));

            if ($attUrl !== '' && in_array($attType, ['image', 'document', 'file'], true)) {
                $res = $this->client->sendMediaMessage(
                    $account,
                    $toDigits,
                    $attType === 'image' ? 'image' : 'document',
                    $attUrl,
                    $cleanText !== '' ? $cleanText : null,
                    $attName !== '' ? $attName : null,
                );
            } else {
                $res = $quickReplies !== []
                    ? $this->client->sendInteractiveButtons($account, $toDigits, $cleanText, $quickReplies)
                    : $this->client->sendTextMessage($account, $toDigits, $cleanText);
            }

            if (! $res['ok']) {
                $err = (array) ($res['error'] ?? []);
                $reason = (string) ($err['reason'] ?? 'send_failed');
                $errMsg = (string) ($err['message'] ?? $reason);
                $this->handleSendFailure($account, $reason, $errMsg);

                $meta = (array) ($message->meta ?? []);
                $meta['transport'] = 'whatsapp_direct';
                $meta['send_status'] = 'failed';
                $meta['send_error'] = substr($errMsg, 0, 240);
                $meta['error_code'] = $reason;
                $meta['retryable'] = in_array($reason, ['rate_limit', 'pair_rate_limit', 'network_error'], true);
                $message->meta = $meta;
                if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
                    $message->delivery_status = 'failed';
                }
                $message->save();

                return [false, $reason.':'.$errMsg];
            }

            Cache::put($dedupeCacheKey, (string) $res['wamid'], now()->addHours(24));

            $meta = (array) ($message->meta ?? []);
            $meta['transport'] = 'whatsapp_direct';
            $meta['send_status'] = 'provider_accepted';
            $meta['provider_accepted'] = true;
            $meta['provider_accepted_at'] = now()->toIso8601String();
            unset($meta['send_error'], $meta['error_code'], $meta['retryable']);
            $message->meta = $meta;
            $message->external_id = $res['wamid'];
            if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
                $message->delivery_status = 'sent';
            }
            $message->save();

            return [true, null];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Send an approved utility template message (used outside 24h window or for order updates).
     *
     * @param  list<string>  $bodyParams
     * @return array{ok: bool, wamid: ?string, reason: ?string, message: ?string}
     */
    public function sendTemplate(
        WhatsAppAccount $account,
        string $toPhone,
        string $templateName,
        string $language,
        array $bodyParams = [],
        ?string $dedupeKey = null,
    ): array {
        $biz = (int) $account->business_id;
        if (! $this->sellerSettings->whatsappDirectEnabled($biz) || $account->status === WhatsAppAccount::STATUS_DISCONNECTED) {
            return ['ok' => false, 'wamid' => null, 'reason' => 'whatsapp_direct_disabled', 'message' => 'WhatsApp Direct is disabled or disconnected.'];
        }

        $toDigits = preg_replace('/\D+/', '', $toPhone) ?? '';
        if (strlen($toDigits) === 11 && str_starts_with($toDigits, '01')) {
            $toDigits = '88'.$toDigits;
        }
        if ($toDigits === '') {
            return ['ok' => false, 'wamid' => null, 'reason' => 'missing_recipient_phone', 'message' => 'Missing phone number.'];
        }

        if (! $this->isRecipientAllowed($toDigits, $biz)) {
            return ['ok' => false, 'wamid' => null, 'reason' => 'blocked_by_simulation_allowlist', 'message' => 'Recipient blocked by simulation allowlist.'];
        }

        // Enforce seller-scoped approved non-marketing template policy when templates are synced.
        if (SchemaGuard::hasTable('whatsapp_templates')) {
            $tpl = \App\Models\WhatsAppTemplate::where('business_id', $biz)
                ->where('name', $templateName)
                ->where('language', $language)
                ->first();
            if ($tpl !== null) {
                if (strtoupper((string) $tpl->status) !== 'APPROVED') {
                    return [
                        'ok' => false,
                        'wamid' => null,
                        'reason' => 'template_not_approved',
                        'message' => 'WhatsApp template is not approved (status: '.$tpl->status.').',
                    ];
                }
                if (strtoupper((string) $tpl->category) === 'MARKETING') {
                    return [
                        'ok' => false,
                        'wamid' => null,
                        'reason' => 'marketing_template_disallowed',
                        'message' => 'Marketing templates are not permitted for automated utility sends.',
                    ];
                }
            }
        }

        $dedupeCacheKey = $dedupeKey ? ("wa:tpl:dedupe:{$biz}:".sha1($dedupeKey)) : null;
        if ($dedupeCacheKey && Cache::has($dedupeCacheKey)) {
            return ['ok' => true, 'wamid' => (string) Cache::get($dedupeCacheKey), 'reason' => 'duplicate_skipped', 'message' => null];
        }

        $res = $this->client->sendTemplateMessage($account, $toDigits, $templateName, $language, $bodyParams);
        if (! $res['ok']) {
            $err = (array) ($res['error'] ?? []);
            $reason = (string) ($err['reason'] ?? 'send_failed');
            $this->handleSendFailure($account, $reason, (string) ($err['message'] ?? $reason));

            return ['ok' => false, 'wamid' => null, 'reason' => $reason, 'message' => (string) ($err['message'] ?? $reason)];
        }

        if ($dedupeCacheKey) {
            Cache::put($dedupeCacheKey, (string) $res['wamid'], now()->addDays(7));
        }

        return ['ok' => true, 'wamid' => $res['wamid'], 'reason' => null, 'message' => null];
    }

    public function isRecipientAllowed(string $digits, int $businessId): bool
    {
        if (app()->environment('local')) {
            AiLog::warning('whatsapp_send_blocked_local', ['business_id' => $businessId, 'tail' => substr($digits, -4)]);

            return false;
        }

        if (app()->environment('simulation')) {
            $allow = array_map(fn ($n) => preg_replace('/\D+/', '', (string) $n), (array) config('whatsapp.simulation_allowlist', []));
            if (! in_array($digits, $allow, true)) {
                AiLog::warning('whatsapp_send_blocked_simulation_allowlist', ['business_id' => $businessId, 'tail' => substr($digits, -4)]);

                return false;
            }
        }

        return true;
    }

    private function sanitizeWhatsAppText(string $text): string
    {
        // Strip markdown bold/headers cleanly
        $clean = str_replace('**', '', trim($text));
        $clean = (string) preg_replace('/^#{1,3}\s+/m', '', $clean);

        return mb_substr($clean, 0, (int) config('whatsapp.limits.text_max_chars', 4096), 'UTF-8');
    }

    private function handleSendFailure(WhatsAppAccount $account, string $reason, string $detail): void
    {
        AiLog::warning('whatsapp_send_failed', [
            'business_id' => $account->business_id,
            'account_id' => $account->id,
            'reason' => $reason,
        ]);

        if ($reason === 'token_invalid') {
            $account->status = WhatsAppAccount::STATUS_NEEDS_ATTENTION;
            $account->token_status = 'token_invalid';
            $account->save();
            $this->alertSellerOnce($account, 'whatsapp_token_invalid', 'WhatsApp token invalid', 'WhatsApp reply failed because your System User token is invalid or expired. Reconnect in Settings > Messaging Channels.');
        } elseif (in_array($reason, ['rate_limit', 'pair_rate_limit', 'payment_or_eligibility_problem', 'account_restricted'], true)) {
            $this->alertSellerOnce($account, "whatsapp_{$reason}", 'WhatsApp delivery issue', "WhatsApp message could not be sent ({$reason}): ".mb_substr($detail, 0, 160));
        }
    }

    private function alertSellerOnce(WhatsAppAccount $account, string $kind, string $title, string $body): void
    {
        $cacheKey = "wa:alert:{$account->id}:{$kind}:".now()->format('Y-m-d');
        if (! Cache::add($cacheKey, 1, now()->addHours(24))) {
            return;
        }
        if (SchemaGuard::hasTable('app_notifications')) {
            AppNotification::create([
                'business_id' => $account->business_id,
                'kind' => $kind,
                'title' => $title,
                'body' => $body,
                'link' => '/settings?group=api&section=channels',
            ]);
        }
    }
}
