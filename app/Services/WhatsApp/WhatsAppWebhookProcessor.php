<?php

namespace App\Services\WhatsApp;

use App\Jobs\ProcessMediaMessageJob;
use App\Jobs\ProcessVoiceMessageJob;
use App\Models\AppNotification;
use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\WebhookEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\RuleBrainService;

/**
 * Step 4 — Full inbound processor for direct Meta WhatsApp Cloud API webhooks.
 *
 * Handles:
 *   - All message types: text, image, audio/voice, video, document, sticker,
 *     location, contacts, reaction, interactive (button/list), order, referral, unsupported
 *   - Immediate media download & permanent cache via WhatsAppMediaService
 *   - Contact/Customer upsert by normalized E.164 wa_id + Conversation upsert
 *   - Delivery status updates (sent -> delivered -> read / failed) with monotonic ordering
 *   - Template status/quality webhooks -> whatsapp_templates
 *   - Phone number quality drops -> whatsapp_accounts + seller alert
 *   - Opt-out detection (stop, বন্ধ করো, আর মেসেজ দিবেন না) -> pause AI
 */
class WhatsAppWebhookProcessor
{
    /** @var array<string, int> */
    private const STATUS_RANK = [
        'sent' => 1,
        'delivered' => 2,
        'read' => 3,
        'failed' => 4,
    ];

    /** @var list<string> */
    private const OPT_OUT_PATTERNS = [
        '/^\s*(stop|unsubscribe|opt\s*out|cancel\s+messages)\s*[.!]?$/iu',
        '/বন্ধ\s*করো|বন্ধ\s*করুন|আর\s*মেসেজ\s*দিবেন\s*না|মেসেজ\s*দিবেন\s*না/u',
    ];

    public function __construct(
        private readonly WhatsAppMediaService $media,
        private readonly RuleBrainService $brain,
        private readonly SellerAiSettingsService $sellerSettings,
    ) {}

    public function process(WebhookEvent $event): void
    {
        $payload = (array) ($event->payload_enc ?? []);
        $biz = (int) ($event->business_id ?? 0);
        if ($biz <= 0) {
            return;
        }

        $account = WhatsAppAccount::forBusiness($biz)->latest('id')->first();

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = (array) ($change['value'] ?? []);

                if ($field === 'messages') {
                    $this->handleMessagesField($biz, $account, $value);
                } elseif (in_array($field, ['message_template_status_update', 'message_template_quality_update'], true)) {
                    $this->handleTemplateUpdate($biz, $account, $value);
                } elseif ($field === 'phone_number_quality_update') {
                    $this->handleQualityUpdate($biz, $account, $value);
                }
            }
        }
    }

    /** @param array<string, mixed> $value */
    private function handleMessagesField(int $biz, ?WhatsAppAccount $account, array $value): void
    {
        // Build wa_id -> profile name map from contacts[]
        $contactNames = [];
        foreach ((array) ($value['contacts'] ?? []) as $c) {
            $waId = $this->normalizeWaId((string) ($c['wa_id'] ?? ''));
            $name = trim((string) ($c['profile']['name'] ?? ''));
            if ($waId !== '' && $name !== '') {
                $contactNames[$waId] = $name;
            }
        }

        foreach ((array) ($value['messages'] ?? []) as $msg) {
            $this->handleInboundMessage($biz, $account, (array) $msg, $contactNames);
        }

        foreach ((array) ($value['statuses'] ?? []) as $st) {
            $this->handleDeliveryStatus($biz, (array) $st);
        }
    }

    /**
     * @param  array<string, mixed>  $msg
     * @param  array<string, string>  $contactNames
     */
    private function handleInboundMessage(int $biz, ?WhatsAppAccount $account, array $msg, array $contactNames): void
    {
        $wamid = trim((string) ($msg['id'] ?? ''));
        if ($wamid !== '' && ChatMessage::where('business_id', $biz)->where('external_id', $wamid)->exists()) {
            return;
        }

        $waId = $this->normalizeWaId((string) ($msg['from'] ?? ''));
        if ($waId === '') {
            return;
        }

        $profileName = $contactNames[$waId] ?? ('WhatsApp '.substr($waId, -4));
        $type = strtolower(trim((string) ($msg['type'] ?? 'unsupported')));

        // Upsert Customer (phone = E.164 digits)
        $customer = Customer::firstOrCreate(
            ['business_id' => $biz, 'phone' => $waId],
            ['name' => $profileName]
        );
        if ($profileName !== '' && ($customer->name === '' || str_starts_with((string) $customer->name, 'WhatsApp '))) {
            $customer->name = $profileName;
            $customer->save();
        }

        // Upsert Conversation (keyed by business_id + channel='whatsapp' + external_id=wa_id)
        $conv = Conversation::firstOrCreate(
            ['business_id' => $biz, 'channel' => 'whatsapp', 'external_id' => $waId],
            [
                'customer_id' => $customer->id,
                'customer_name' => $profileName,
                'customer_phone' => $waId,
                'channel_connection_id' => $account?->channel_connection_id,
            ]
        );

        $dirty = false;
        if (! $conv->customer_id) {
            $conv->customer_id = $customer->id;
            $dirty = true;
        }
        if (! $conv->customer_phone) {
            $conv->customer_phone = $waId;
            $dirty = true;
        }
        if ($profileName !== '' && ($conv->customer_name === '' || str_starts_with((string) $conv->customer_name, 'WhatsApp '))) {
            $conv->customer_name = $profileName;
            $dirty = true;
        }
        $conv->last_inbound_at = now();
        $conv->window_expires_at = now()->addHours(24);
        $dirty = true;
        if ($dirty) {
            $conv->save();
        }

        // Extract normalized text & attachment by message type
        [$body, $attachment, $skipReply] = $this->normalizeMessage($account, $type, $msg, $conv);

        // Referral (Click-to-WhatsApp ad/post) -> context_sources
        $referral = is_array($msg['referral'] ?? null) ? $msg['referral'] : null;
        if ($referral !== null && SchemaGuard::hasTable('context_sources')) {
            ContextSource::create([
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'source_type' => (string) ($referral['source_type'] ?? 'ad'),
                'external_ref' => substr((string) ($referral['source_id'] ?? $referral['source_url'] ?? ''), 0, 191) ?: null,
                'meta_json' => array_filter([
                    'headline' => $referral['headline'] ?? null,
                    'body' => $referral['body'] ?? null,
                    'source_url' => $referral['source_url'] ?? null,
                ]) ?: null,
                'captured_at' => now(),
            ]);
        }

        // Opt-out detection -> pause automation & record opt-out timestamp
        if ($body !== '' && $this->isOptOut($body)) {
            $conv->ai_paused = true;
            if (SchemaGuard::hasColumn('conversations', 'ai_opted_out_at')) {
                $conv->ai_opted_out_at = now();
            }
            $conv->save();
            $skipReply = true;
        }

        $opts = [
            'external_id' => $wamid !== '' ? $wamid : null,
            'attachment' => $attachment,
            'referral' => $referral,
            'meta' => array_filter([
                'wa_type' => $type,
                'wa_id_tail' => substr($waId, -4),
            ]),
        ];

        // Reactions & opt-outs are stored without triggering a reply storm
        if ($skipReply) {
            ChatMessage::create([
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'direction' => 'in',
                'sender' => 'customer',
                'body' => $body,
                'status' => 'sent',
                'external_id' => $wamid !== '' ? $wamid : null,
                'attachment_type' => $attachment['type'] ?? null,
                'attachment_path' => $attachment['path'] ?? null,
                'attachment_meta' => $attachment['meta'] ?? null,
                'meta' => $opts['meta'],
            ]);
            $conv->last_message_at = now();
            $conv->save();

            return;
        }

        // Feed into existing storeIncoming (which dispatches RunAiPipelineJob for ai_first/shadow shops)
        $stored = $this->brain->storeIncoming($conv, $body, $opts);
        if (($attachment['type'] ?? null) === 'image' && ! $this->sellerSettings->isAiFirst($biz)) {
            ProcessMediaMessageJob::dispatch($stored->id);
        }
        if (in_array($attachment['type'] ?? null, ['audio', 'voice'], true) && ! $this->sellerSettings->isAiFirst($biz)) {
            ProcessVoiceMessageJob::dispatch($stored->id);
        }
    }

    /**
     * @param  array<string, mixed>  $msg
     * @return array{0: string, 1: ?array<string, mixed>, 2: bool}
     */
    private function normalizeMessage(?WhatsAppAccount $account, string $type, array $msg, Conversation $conv): array
    {
        if ($type === 'text') {
            return [trim((string) ($msg['text']['body'] ?? '')), null, false];
        }

        if (in_array($type, ['image', 'audio', 'video', 'document', 'sticker'], true)) {
            $node = (array) ($msg[$type] ?? []);
            $mediaId = trim((string) ($node['id'] ?? ''));
            $mime = trim((string) ($node['mime_type'] ?? ''));
            $caption = trim((string) ($node['caption'] ?? $node['filename'] ?? ''));
            $cached = ($account && $mediaId !== '')
                ? $this->media->downloadAndCache($account, $mediaId, $mime ?: null)
                : ['ok' => false, 'path' => null, 'mime' => $mime, 'error' => 'no_account'];

            $att = [
                'type' => $type === 'audio' && ! empty($node['voice']) ? 'audio' : $type,
                'path' => $cached['path'],
                'meta' => array_filter([
                    'media_id' => $mediaId ?: null,
                    'mime' => $cached['mime'] ?: null,
                    'caption' => $caption ?: null,
                    'voice' => ! empty($node['voice']) ? true : null,
                    'download_error' => $cached['ok'] ? null : $cached['error'],
                ], fn ($v) => $v !== null && $v !== ''),
            ];
            $label = $caption !== '' ? $caption : "[{$type}]";

            return [$label, $att, false];
        }

        if ($type === 'location') {
            $loc = (array) ($msg['location'] ?? []);
            $addr = trim(implode(', ', array_filter([
                (string) ($loc['name'] ?? ''),
                (string) ($loc['address'] ?? ''),
            ])));
            $coords = isset($loc['latitude'], $loc['longitude']) ? "({$loc['latitude']}, {$loc['longitude']})" : '';
            $body = $addr !== '' ? "[location] {$addr} {$coords}" : "[location] {$coords}";
            if ($addr !== '' && empty($conv->customer_address)) {
                $conv->customer_address = $addr;
                $conv->save();
            }

            return [trim($body), null, false];
        }

        if ($type === 'interactive') {
            $inter = (array) ($msg['interactive'] ?? []);
            $br = (array) ($inter['button_reply'] ?? []);
            $lr = (array) ($inter['list_reply'] ?? []);
            $title = trim((string) ($br['title'] ?? $lr['title'] ?? ''));
            $id = trim((string) ($br['id'] ?? $lr['id'] ?? ''));

            return [$title !== '' ? $title : ($id !== '' ? "[button:{$id}]" : '[interactive]'), null, false];
        }

        if ($type === 'button') {
            return [trim((string) ($msg['button']['text'] ?? $msg['button']['payload'] ?? '[button]')), null, false];
        }

        if ($type === 'reaction') {
            $emoji = trim((string) ($msg['reaction']['emoji'] ?? ''));

            return [$emoji !== '' ? "[reaction: {$emoji}]" : '[reaction removed]', null, true];
        }

        if ($type === 'contacts') {
            $first = (array) (($msg['contacts'] ?? [])[0] ?? []);
            $cName = trim((string) ($first['name']['formatted_name'] ?? 'Contact'));

            return ["[contact shared: {$cName}]", null, false];
        }

        if ($type === 'order') {
            $items = (array) ($msg['order']['product_items'] ?? []);

            return ['[whatsapp_catalog_order: '.count($items).' item(s)]', null, false];
        }

        return ["[unsupported_message_type: {$type}]", null, false];
    }

    /** @param array<string, mixed> $st */
    private function handleDeliveryStatus(int $biz, array $st): void
    {
        $wamid = trim((string) ($st['id'] ?? ''));
        $newStatus = strtolower(trim((string) ($st['status'] ?? '')));
        if ($wamid === '' || ! isset(self::STATUS_RANK[$newStatus])) {
            return;
        }

        $msg = ChatMessage::where('business_id', $biz)->where('external_id', $wamid)->first();
        if (! $msg || ! SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
            return;
        }

        $curStatus = strtolower(trim((string) ($msg->delivery_status ?? '')));
        $curRank = self::STATUS_RANK[$curStatus] ?? 0;
        $newRank = self::STATUS_RANK[$newStatus];

        // Monotonic ordering: e.g., late 'sent' never overwrites 'delivered' or 'read'
        if ($newRank < $curRank && $newStatus !== 'failed') {
            return;
        }

        $msg->delivery_status = $newStatus;
        if ($newStatus === 'failed' && ! empty($st['errors'])) {
            $meta = is_array($msg->meta) ? $msg->meta : [];
            $firstErr = (array) (($st['errors'] ?? [])[0] ?? []);
            $meta['delivery_error_code'] = $firstErr['code'] ?? null;
            $meta['delivery_error_title'] = $firstErr['title'] ?? null;
            $msg->meta = $meta;
        }
        $msg->save();
    }

    /** @param array<string, mixed> $value */
    private function handleTemplateUpdate(int $biz, ?WhatsAppAccount $account, array $value): void
    {
        if (! $account || ! SchemaGuard::hasTable('whatsapp_templates')) {
            return;
        }
        $name = trim((string) ($value['message_template_name'] ?? ''));
        $lang = trim((string) ($value['message_template_language'] ?? ''));
        if ($name === '' || $lang === '') {
            return;
        }

        $attrs = [
            'business_id' => $biz,
            'last_synced_at' => now(),
        ];
        if (! empty($value['event'])) {
            $attrs['status'] = strtoupper((string) $value['event']);
        }
        if (! empty($value['reason'])) {
            $attrs['rejected_reason'] = (string) $value['reason'];
        }
        if (! empty($value['new_quality_score'])) {
            $attrs['quality_score'] = strtoupper((string) $value['new_quality_score']);
        }

        WhatsAppTemplate::updateOrCreate(
            ['whatsapp_account_id' => $account->id, 'name' => $name, 'language' => $lang],
            $attrs
        );
    }

    /** @param array<string, mixed> $value */
    private function handleQualityUpdate(int $biz, ?WhatsAppAccount $account, array $value): void
    {
        if (! $account) {
            return;
        }
        $newLimit = trim((string) ($value['current_limit'] ?? ''));
        $event = strtoupper(trim((string) ($value['event'] ?? '')));
        if ($newLimit !== '') {
            $account->messaging_limit_tier = $newLimit;
        }
        if (in_array($event, ['FLAGGED', 'DOWNGRADE', 'RESTRICTED'], true)) {
            $account->quality_rating = $event;
            if (SchemaGuard::hasTable('app_notifications')) {
                AppNotification::create([
                    'business_id' => $biz,
                    'kind' => 'whatsapp_quality_alert',
                    'title' => 'WhatsApp quality warning',
                    'body' => "Meta reported phone quality event: {$event}. Review recent templates and customer feedback.",
                    'link' => '/settings?group=api&section=channels',
                ]);
            }
        }
        $account->save();
    }

    private function normalizeWaId(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '01')) {
            return '88'.$digits;
        }

        return $digits;
    }

    private function isOptOut(string $text): bool
    {
        foreach (self::OPT_OUT_PATTERNS as $pat) {
            if (preg_match($pat, $text)) {
                return true;
            }
        }

        return false;
    }
}
