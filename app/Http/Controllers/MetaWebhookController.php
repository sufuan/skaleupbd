<?php

namespace App\Http\Controllers;

use App\Jobs\Ai\ProcessMetaWebhookJob;
use App\Models\AiActivity;
use App\Models\AiFollowUp;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\WebhookEvent;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\WebhookEventStore;
use App\Services\MetaGraphService;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Meta webhook: receives Messenger, WhatsApp and Instagram events,
 * feeds them into the Rule Brain, and sends auto replies back out
 * through the Graph API. Comments arrive as Page feed changes.
 */
class MetaWebhookController extends Controller
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly RuleBrainService $brain,
        private readonly MetaGraphService $graph,
    ) {}

    public function verify(Request $request): Response
    {
        $expected = (string) $this->settings->get('meta.verify_token', '');
        $given = (string) $request->query('hub_verify_token', '');
        // The platform's global token, or a shop's OWN verify token
        // (each shop's Meta app is set up with the one its Settings
        // page shows - the global one is never shared with a seller).
        $ok = $request->query('hub_mode') === 'subscribe'
            && (($expected !== '' && hash_equals($expected, $given))
                || \App\Services\ChannelConnectionService::shopVerifyTokenMatches($given));
        if ($ok) {
            return response((string) $request->query('hub_challenge', ''), 200);
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request): Response
    {
        // Per-entry tenant-scoped signature verification:
        // A single Meta webhook POST is signed by ONE Meta App secret.
        // Every entry in the payload is authorized ONLY if the request
        // signature matches THAT entry's required secret (the shop's own
        // app_secret_enc if set, otherwise the platform's global
        // meta.app_secret_enc). Shop A signing with Shop A's secret can
        // NEVER authorize an entry belonging to Shop B.
        $rawBody = $request->getContent();
        if (strlen($rawBody) > 1048576) {
            return response('Payload Too Large', 413);
        }
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $peek = json_decode($rawBody, true);
        if (! is_array($peek)) {
            return response('Bad Request', 400);
        }
        $globalSecret = (string) (\App\Services\MetaGraphService::decrypt($this->settings->get('meta.app_secret_enc')) ?? '');
        $globalMatched = $globalSecret !== ''
            && hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $globalSecret), $signature);

        $authError = $this->authorizePayloadEntries($peek, $rawBody, $signature, $globalSecret, $globalMatched);
        if ($authError !== null) {
            return response($authError, 403);
        }

        $payload = $peek;
        $object = (string) ($payload['object'] ?? '');
        $resolved = $this->resolvedPayloadConnections($payload);
        $bizIds = array_values(array_unique(array_filter(array_map(fn ($r) => (int) ($r['biz'] ?? 0), $resolved))));
        $primaryBizId = count($bizIds) === 1 ? $bizIds[0] : null;

        try {
            if (SchemaGuard::hasTable('webhook_events')) {
                $eventId = $this->deriveMetaEventId($payload, $rawBody);
                $recorded = app(WebhookEventStore::class)->record(
                    provider: 'meta',
                    eventId: $eventId,
                    eventType: $object !== '' ? $object : 'meta',
                    payload: $payload,
                    businessId: $primaryBizId,
                );
                if (! $recorded['duplicate'] && $recorded['event'] !== null) {
                    ProcessMetaWebhookJob::dispatch((int) $recorded['event']->id);
                }
            } else {
                $this->processAuthorizedPayload($payload);
            }
        } catch (\Throwable $e) {
            Log::error('Meta webhook persistence/dispatch failed', [
                'object' => $object,
                'error_class' => get_class($e),
            ]);

            return response('Webhook persistence failed', 500);
        }

        return response('EVENT_RECEIVED', 200);
    }

    /**
     * Entry point invoked by ProcessMetaWebhookJob after signature verification & persistence.
     */
    public function processPersistedEvent(WebhookEvent $event): string
    {
        $payload = (array) ($event->payload_enc ?? []);

        return $this->processAuthorizedPayload($payload);
    }

    /**
     * Process an already signature-verified Meta webhook payload idempotently.
     */
    private function processAuthorizedPayload(array $payload): string
    {
        $object = (string) ($payload['object'] ?? '');
        $handledAny = false;

        if ($object === 'whatsapp_business_account') {
            $handledAny = $this->handleWhatsAppPayload($payload);
        } elseif ($object === 'page' || $object === 'instagram') {
            $channel = $object === 'instagram' ? 'instagram' : 'facebook';
            foreach ((array) ($payload['entry'] ?? []) as $entry) {
                $entryId = (string) ($entry['id'] ?? '');
                $route = $this->resolvePageEntry($channel, $entryId);
                if (! $route || (int) $route['biz'] <= 0) {
                    Log::warning('Meta webhook for unknown connection', ['channel' => $channel, 'external_id' => $entryId]);
                    continue; // not one of our shops' Pages/IG accounts — drop, never guess a shop
                }
                $handledAny = true;

                // One Page / IG account, one DM door: if a live Zernio mapping already carries this
                // Page or IG account, Zernio owns DMs so we never double-process them here.
                $zernioOwnsDms = ($channel === 'facebook' && \App\Services\ZernioService::linkedForPage($route['biz'], $entryId) !== null)
                    || ($channel === 'instagram' && \App\Services\ZernioService::linkedForInstagram($route['biz'], $entryId) !== null);
                if (! $zernioOwnsDms) {
                    foreach ((array) ($entry['messaging'] ?? []) as $event) {
                        $this->handleMessagingEvent($channel, (array) $event, $route['biz'], $route['conn']);
                    }
                }
                foreach ((array) ($entry['changes'] ?? []) as $change) {
                    if (($change['field'] ?? '') === 'feed') {
                        $this->handleFeedChange((array) ($change['value'] ?? []), $route['biz'], $route['conn']);
                    }
                }
            }
        }

        return $handledAny ? 'processed' : 'ignored';
    }

    /**
     * Deterministic event deduplication key across all entries/events in a Meta webhook POST.
     */
    private function deriveMetaEventId(array $payload, string $rawBody): string
    {
        $object = (string) ($payload['object'] ?? 'meta');
        $keys = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            $eid = (string) ($entry['id'] ?? '');
            foreach ((array) ($entry['messaging'] ?? []) as $ev) {
                if (! empty($ev['message']['mid'])) {
                    $keys[] = 'm:'.$eid.':'.$ev['message']['mid'];
                } elseif (! empty($ev['delivery']['mids'])) {
                    $keys[] = 'd:'.$eid.':'.implode(',', (array) $ev['delivery']['mids']);
                } elseif (! empty($ev['read']['watermark'])) {
                    $keys[] = 'r:'.$eid.':'.($ev['sender']['id'] ?? '').':'.$ev['read']['watermark'];
                } elseif (! empty($ev['reaction']['mid'])) {
                    $keys[] = 'x:'.$eid.':'.$ev['reaction']['mid'].':'.($ev['reaction']['action'] ?? 'react');
                }
            }
            foreach ((array) ($entry['changes'] ?? []) as $chg) {
                $val = (array) ($chg['value'] ?? []);
                if (! empty($val['comment_id'])) {
                    $keys[] = 'c:'.$eid.':'.$val['comment_id'].':'.($val['verb'] ?? '');
                }
                foreach ((array) ($val['messages'] ?? []) as $wm) {
                    if (! empty($wm['id'])) {
                        $keys[] = 'wm:'.$eid.':'.$wm['id'];
                    }
                }
                foreach ((array) ($val['statuses'] ?? []) as $ws) {
                    if (! empty($ws['id'])) {
                        $keys[] = 'ws:'.$eid.':'.$ws['id'].':'.($ws['status'] ?? '');
                    }
                }
            }
        }

        if (count($keys) === 1 && strlen($keys[0]) <= 180) {
            return $object.':'.$keys[0];
        }
        if ($keys !== []) {
            return $object.':batch:'.hash('sha256', implode('|', $keys));
        }

        return $object.':raw:'.hash('sha256', $rawBody);
    }

    /**
     * Authorize every resolved entry in the webhook payload before any
     * processing happens. Returns null when authorized, or a 403 reason
     * string when rejected.
     */
    private function authorizePayloadEntries(array $payload, string $rawBody, string $signature, string $globalSecret, bool $globalMatched): ?string
    {
        $entries = $this->resolvedPayloadConnections($payload);
        $anyShopSecretUsed = false;

        foreach ($entries as $item) {
            $ownSecret = $this->connectionSecret($item['conn']);
            if ($ownSecret !== '') {
                $anyShopSecretUsed = true;
                if (! hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $ownSecret), $signature)) {
                    Log::warning('Meta webhook rejected: shop app secret mismatch', [
                        'business_id' => $item['biz'],
                        'channel' => $item['channel'],
                    ]);

                    return 'Bad signature';
                }
            } elseif ($globalSecret !== '') {
                if (! $globalMatched) {
                    Log::warning('Meta webhook rejected: global app secret mismatch for shop entry', [
                        'business_id' => $item['biz'],
                        'channel' => $item['channel'],
                    ]);

                    return 'Bad signature';
                }
            } elseif (app()->environment('production')) {
                Log::error('Meta webhook rejected in production: no app secret configured', [
                    'business_id' => $item['biz'],
                    'channel' => $item['channel'],
                ]);

                return 'Webhook secret not configured';
            }
        }

        // Cross-tenant guard: if any entry in this POST required a
        // shop-specific secret, then EVERY resolved entry in the same POST
        // must also carry a matching shop-specific secret (prevents Shop A
        // signing with Shop A's secret and sneaking an unprotected Shop B
        // entry in the same request even in non-production environments).
        if ($anyShopSecretUsed) {
            foreach ($entries as $item) {
                if ($this->connectionSecret($item['conn']) === '') {
                    Log::warning('Meta webhook rejected: mixed shop-secret and non-secret entries', [
                        'business_id' => $item['biz'],
                        'channel' => $item['channel'],
                    ]);

                    return 'Bad signature';
                }
            }
        }

        if ($entries === []) {
            if ($globalSecret !== '') {
                return $globalMatched ? null : 'Bad signature';
            }
            if (app()->environment('production')) {
                Log::error('Meta webhook rejected in production: no global app secret configured');

                return 'Webhook secret not configured';
            }
            Log::warning('Meta webhook received with no app secret saved - signature not verified');
        } elseif (! $anyShopSecretUsed && $globalSecret === '') {
            Log::warning('Meta webhook received with no app secret saved - signature not verified');
        }

        return null;
    }

    private function connectionSecret(?ChannelConnection $conn): string
    {
        if (! $conn || ! \Illuminate\Support\Facades\Schema::hasColumn('channel_connections', 'app_secret_enc')) {
            return '';
        }

        return (string) (\App\Services\MetaGraphService::decrypt($conn->app_secret_enc) ?? '');
    }

    private function connectionAuthorized(?ChannelConnection $conn, string $rawBody, string $signature, string $globalSecret, bool $globalMatched): bool
    {
        $ownSecret = $this->connectionSecret($conn);
        if ($ownSecret !== '') {
            return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $ownSecret), $signature);
        }
        if ($globalSecret !== '') {
            return $globalMatched;
        }

        return ! app()->environment('production');
    }

    /**
     * Peek at every entry in the payload and collect the resolved
     * ChannelConnection (if any) without mutating state.
     *
     * @return list<array{biz: int, channel: string, conn: ?ChannelConnection}>
     */
    private function resolvedPayloadConnections(array $payload): array
    {
        $object = (string) ($payload['object'] ?? '');
        $items = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if ($object === 'whatsapp_business_account') {
                foreach ((array) ($entry['changes'] ?? []) as $change) {
                    $route = $this->whatsAppRoute((array) $entry, (array) ($change['value'] ?? []));
                    if ($route) {
                        $items[] = ['biz' => $route['biz'], 'channel' => 'whatsapp', 'conn' => $route['conn']];
                    }
                }
            } elseif ($object === 'page' || $object === 'instagram') {
                $channel = $object === 'instagram' ? 'instagram' : 'facebook';
                $route = $this->resolvePageEntry($channel, (string) ($entry['id'] ?? ''));
                if ($route) {
                    $items[] = ['biz' => $route['biz'], 'channel' => $channel, 'conn' => $route['conn']];
                }
            }
        }

        return $items;
    }

    /**
     * Resolve legacy single-connection owner shop FAIL-CLOSED.
     *
     * Security rule (Phase 8):
     * - If `channels.business_id` is configured, that exact Business MUST still exist.
     *   If it was deleted/nonexistent, log and return 0 (NEVER fall back to lowest existing Business ID!).
     * - If `channels.business_id` is unconfigured, allow fallback ONLY in a single-tenant DB (count === 1).
     */
    private function legacyBusinessId(): int
    {
        $configured = (int) $this->settings->get('channels.business_id', 0);
        if ($configured > 0) {
            if (\App\Models\Business::whereKey($configured)->exists()) {
                return $configured;
            }
            Log::warning('Meta legacy channels.business_id references a deleted/nonexistent business; failing closed', [
                'configured_business_id' => $configured,
            ]);

            return 0;
        }

        if (\App\Models\Business::count() === 1) {
            return (int) (\App\Models\Business::orderBy('id')->value('id') ?? 0);
        }

        Log::warning('Meta legacy webhook routing refused: channels.business_id unconfigured in multi-tenant database');

        return 0;
    }

    /**
     * Resolve a Messenger/Instagram entry to a shop. First the
     * connection row for the entry's Page/IG id. As a transition
     * fallback, an EXACT match with the legacy global config's
     * account_id routes to the verified legacy shop — failing closed
     * if the legacy Business ID is missing or deleted.
     *
     * @return array{biz: int, conn: ?ChannelConnection}|null
     */
    private function resolvePageEntry(string $channel, string $entryId): ?array
    {
        $conn = ChannelConnection::forWebhook($channel, $entryId);
        if ($conn) {
            return ['biz' => (int) $conn->business_id, 'conn' => $conn];
        }
        $legacy = (array) $this->settings->get("channels.{$channel}", []);
        if ($entryId !== '' && (string) ($legacy['account_id'] ?? '') === $entryId) {
            $legacyBiz = $this->legacyBusinessId();
            if ($legacyBiz <= 0) {
                return null;
            }

            return ['biz' => $legacyBiz, 'conn' => null];
        }

        return null;
    }

    /**
     * WhatsApp routing: the change's phone_number_id is the key (row
     * first, then the legacy exact match); the WABA id (entry id) is
     * only a fallback when exactly one live connection sits under
     * that WABA. Unknown or deleted legacy business = null (log + drop).
     *
     * @return array{biz: int, conn: ?ChannelConnection}|null
     */
    private function whatsAppRoute(array $entry, array $value): ?array
    {
        $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');
        $conn = ChannelConnection::forWebhook('whatsapp', $phoneId);
        if ($conn) {
            return ['biz' => (int) $conn->business_id, 'conn' => $conn];
        }
        $legacy = (array) $this->settings->get('channels.whatsapp', []);
        if ($phoneId !== '' && (string) ($legacy['account_id'] ?? '') === $phoneId) {
            $legacyBiz = $this->legacyBusinessId();
            if ($legacyBiz <= 0) {
                return null;
            }

            return ['biz' => $legacyBiz, 'conn' => null];
        }
        $waba = (string) ($entry['id'] ?? '');
        if ($waba !== '') {
            $candidates = ChannelConnection::where('channel', 'whatsapp')
                ->where('parent_external_id', $waba)
                ->where('status', '!=', 'disconnected')
                ->get();
            if ($candidates->count() === 1) {
                $only = $candidates->first();

                return ['biz' => (int) $only->business_id, 'conn' => $only];
            }
            if ($candidates->isEmpty() && (string) ($legacy['waba_id'] ?? '') === $waba) {
                $legacyBiz = $this->legacyBusinessId();
                if ($legacyBiz <= 0) {
                    return null;
                }

                return ['biz' => $legacyBiz, 'conn' => null];
            }
        }
        Log::warning('Meta webhook for unknown connection', ['channel' => 'whatsapp', 'external_id' => $phoneId, 'waba_id' => $waba]);

        return null;
    }

    private function handleMessagingEvent(string $channel, array $event, int $biz, ?ChannelConnection $conn): void
    {
        $message = (array) ($event['message'] ?? []);
        $mid = (string) ($message['mid'] ?? '');
        if ($mid !== '') {
            // Meta redelivers an event when the first delivery is slow;
            // two copies can be in flight at once and both pass the
            // stored-mid check below before either commits. One delivery
            // per message id, enforced with a lock keyed on the mid.
            $lock = \Illuminate\Support\Facades\Cache::lock('meta-mid-' . sha1($mid), 60);
            if (! $lock->acquire()) {
                return; // the twin delivery is processing this message now
            }
            try {
                $this->handleMessagingEventLocked($channel, $event, $message, $mid, $biz, $conn);
            } finally {
                $lock->release();
            }

            return;
        }
        $this->handleMessagingEventLocked($channel, $event, $message, $mid, $biz, $conn);
    }

    private function handleMessagingEventLocked(string $channel, array $event, array $message, string $mid, int $biz, ?ChannelConnection $conn): void
    {
        if (! empty($message['is_echo'])) {
            $this->handleEcho($channel, $event, $message, $mid, $biz);

            return;
        }
        // Messenger delivery receipts, read receipts & message reactions:
        // update our message metadata cleanly without generating a reply.
        if (! empty($event['delivery']) && is_array($event['delivery'])) {
            $this->handleDeliveryOrRead($channel, $event, $biz, 'delivered');

            return;
        }
        if (! empty($event['read']) && is_array($event['read'])) {
            $this->handleDeliveryOrRead($channel, $event, $biz, 'read');

            return;
        }
        if (! empty($event['reaction']) && is_array($event['reaction'])) {
            $this->handleReaction($channel, $event, $biz);

            return;
        }
        $senderId = (string) ($event['sender']['id'] ?? '');
        if ($senderId === '') {
            return;
        }
        if ($mid !== '' && ChatMessage::where('business_id', $biz)->where('external_id', $mid)->exists()) {
            return; // Meta redelivered this event — it was processed once already
        }
        $text = trim((string) ($message['text'] ?? ''));
        // A quick-reply tap carries a payload — translate ours into the
        // words the brain already understands (the tap also echoes the
        // button title as text, but the payload is the certain signal).
        $qrPayload = (string) ($message['quick_reply']['payload'] ?? '');
        if ($qrPayload === 'IMG_CONFIRM_YES') {
            $text = 'হ্যাঁ';
        } elseif ($qrPayload === 'IMG_CONFIRM_NO') {
            $text = 'না';
        }
        $attachment = app(\App\Services\Messaging\AttachmentNormalizer::class)->extractFromMeta($message);
        if ($attachment !== null) {
            $attType = (string) ($attachment['type'] ?? 'file');
            $attMeta = (array) ($attachment['meta'] ?? []);
            if ($attType === 'audio') {
                $attMeta['voice'] = true;
                $attMeta['voice_status'] = 'audio_pending';
                $attMeta['transcript_status'] = 'pending';
                $attachment['meta'] = $attMeta;
            }
            if ($attType === 'location' && $text === '') {
                $locTitle = trim((string) ($attMeta['title'] ?? ''));
                $lat = $attMeta['lat'] ?? null;
                $lng = $attMeta['long'] ?? null;
                $text = $locTitle !== ''
                    ? "📍 Location: {$locTitle}" . ($lat !== null ? " ({$lat}, {$lng})" : '')
                    : ($lat !== null ? "📍 Location: {$lat}, {$lng}" : '📍 Location shared');
            }
        }
        // A sticker (the big Like is the common one) is a reaction, not a
        // photo: never send it to the image pipeline. Give it the text form
        // the brain's reaction rule understands.
        $stickerId = $message['sticker_id'] ?? ($attachment['meta']['sticker_id'] ?? null);
        if ($stickerId !== null && $attachment !== null) {
            $attachment['type'] = 'sticker';
            if ($text === '') {
                $text = '👍';
            }
        }
        if ($text === '' && $attachment === null) {
            return;
        }
        $conv = Conversation::firstOrCreate(
            ['business_id' => $biz, 'channel' => $channel, 'external_id' => $senderId],
            ['customer_name' => $this->graph->senderName($channel, $senderId, $conn?->config()) ?? 'Messenger user', 'channel_connection_id' => $conn?->id],
        );
        if ($conn && ! $conv->channel_connection_id) {
            // A conversation opened before stamping (or before this
            // shop connected) learns its connection from this event.
            $conv->channel_connection_id = $conn->id;
            $conv->save();
        }
        // Pass verified ad/post referral metadata straight into the Unified AI v2 Pipeline
        // (MessageNormalizer + ProductResolver handle ref=product:ID, ad_id, post_id centrally).
        $referral = $event['referral'] ?? ($event['postback']['referral'] ?? null);
        $opts = [
            'external_id' => $mid !== '' ? $mid : null,
            'attachment' => $attachment,
            'referral' => is_array($referral) ? $referral : null,
        ];
        // Unified AI v2 Commerce Pipeline: all Facebook/Messenger & Instagram events route
        // exclusively through storeIncoming -> RunAiPipelineJob (no legacy brain or media/voice jobs).
        $this->brain->storeIncoming($conv, $text, $opts);
    }

    private function debounceSeconds(int $biz): int
    {
        // The shop's own behaviour save wins; the platform-global
        // ai.behavior is the fallback until the shop saves its own.
        $behavior = (array) $this->settings->bizGet($biz, "ai.{$biz}.behavior", 'ai.behavior', []);

        return max(0, (int) ($behavior['debounce_seconds'] ?? 0));
    }

    /** Record Meta delivery / read receipts on outbound ChatMessages (idempotent, never sends a reply). */
    private function handleDeliveryOrRead(string $channel, array $event, int $biz, string $kind): void
    {
        $senderId = (string) ($event['sender']['id'] ?? '');
        if ($senderId === '') {
            return;
        }
        $conv = Conversation::where('business_id', $biz)
            ->where('channel', $channel)
            ->where('external_id', $senderId)
            ->first();
        if (! $conv) {
            return;
        }
        $node = (array) ($event[$kind === 'delivered' ? 'delivery' : 'read'] ?? []);
        $mids = array_values(array_filter((array) ($node['mids'] ?? [])));
        $watermarkMs = (int) ($node['watermark'] ?? 0);

        $query = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out');
        if ($mids !== []) {
            $query->whereIn('external_id', $mids);
        } elseif ($watermarkMs > 0) {
            $query->where('created_at', '<=', \Carbon\Carbon::createFromTimestampMs($watermarkMs));
        } else {
            return;
        }

        $nowIso = now()->toIso8601String();
        $hasDeliveryCol = SchemaGuard::hasColumn('chat_messages', 'delivery_status');
        foreach ($query->limit(30)->get() as $m) {
            $meta = (array) ($m->meta ?? []);
            $current = strtolower((string) ($hasDeliveryCol ? ($m->delivery_status ?: ($meta['delivery_status'] ?? '')) : ($meta['delivery_status'] ?? '')));
            // Never downgrade 'read' back to 'delivered'
            $effective = ($kind === 'read' || $current !== 'read') ? $kind : 'read';
            $meta['delivery_status'] = $effective;
            $meta[$kind . '_at'] = $meta[$kind . '_at'] ?? $nowIso;
            $m->meta = $meta;
            if ($hasDeliveryCol) {
                $m->delivery_status = $effective;
            }
            $m->save();

            AiFollowUp::syncDeliveryReceipt($biz, (int) $m->id, $effective);
        }
    }

    /** Record a customer reaction (👍/❤️/😡) on the target message without creating a bogus reply. */
    private function handleReaction(string $channel, array $event, int $biz): void
    {
        $reaction = (array) ($event['reaction'] ?? []);
        $targetMid = (string) ($reaction['mid'] ?? '');
        if ($targetMid === '') {
            return;
        }
        $msg = ChatMessage::where('business_id', $biz)->where('external_id', $targetMid)->first();
        if (! $msg) {
            return;
        }
        $meta = (array) ($msg->meta ?? []);
        $action = (string) ($reaction['action'] ?? 'react');
        if ($action === 'unreact') {
            unset($meta['customer_reaction']);
        } else {
            $meta['customer_reaction'] = [
                'emoji' => (string) ($reaction['emoji'] ?? ($reaction['reaction'] ?? '👍')),
                'reaction' => (string) ($reaction['reaction'] ?? ''),
                'at' => now()->toIso8601String(),
            ];
        }
        $msg->meta = $meta;
        $msg->save();
    }

    /**
     * An echo is a message the Page sent. If it is one of ours (sent by this
     * app, or a message id we recorded when sending) it is ignored. Anything
     * else is a human replying from the Facebook app / Business Suite:
     * record it as a staff message and pause the AI on that conversation,
     * so a human and the AI never answer the same customer at once.
     */
    private function handleEcho(string $channel, array $event, array $message, string $mid, int $biz): void
    {
        $appId = (string) ($message['app_id'] ?? '');
        $ourApp = (string) $this->settings->get('meta.app_id', '');
        if ($appId !== '' && $ourApp !== '' && $appId === $ourApp) {
            return;
        }
        if ($mid !== '' && ChatMessage::where('business_id', $biz)->where('external_id', $mid)->exists()) {
            return; // our own recorded send coming back
        }
        $customerId = (string) ($event['recipient']['id'] ?? '');
        $text = trim((string) ($message['text'] ?? ''));
        if ($customerId === '' || $text === '') {
            return;
        }
        $conv = Conversation::where('business_id', $biz)->where('channel', $channel)->where('external_id', $customerId)->first();
        if (! $conv) {
            return;
        }
        // Race-condition protection: if this echo matches an AI reply sent within the last 45 seconds
        // (arriving before external_id was stamped), stamp its external_id and do NOT misclassify as staff!
        $recentAi = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->where('status', 'sent')
            ->where('created_at', '>=', now()->subSeconds(45))
            ->orderByDesc('id')
            ->limit(5)
            ->get();
        foreach ($recentAi as $aiRow) {
            if (trim((string) $aiRow->body) === $text) {
                if ($mid !== '' && empty($aiRow->external_id)) {
                    $aiRow->external_id = $mid;
                    $aiRow->save();
                }

                return;
            }
        }
        ChatMessage::create([
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => $text,
            'status' => 'sent',
            'external_id' => $mid !== '' ? $mid : null,
        ]);
        // Use PolicyEngine's timed human_takeover_pause_minutes (via sender='staff' message)
        // instead of permanently locking ai_paused = true, so AI resumes cleanly after staff finishes!
        $conv->last_message_at = now();
        $conv->save();
        AiActivity::create([
            'business_id' => $biz,
            'action' => 'human_takeover',
            'detail' => $conv->customer_name . ' - staff replied from Facebook; AI temporarily paused',
            'conversation_id' => $conv->id,
            'source' => 'echo',
        ]);
        // Pause any pending Phase 7 automatic follow-ups when a human agent replies directly from Meta.
        try {
            app(\App\Services\Ai\FollowUp\FollowUpSchedulerService::class)
                ->pauseForHumanHandoff($biz, (int) $conv->id, 'meta_echo_human_takeover');
        } catch (\Throwable) {
            // Never block echo ingestion.
        }
    }

    private function handleWhatsAppPayload(array $payload): bool
    {
        $handledAny = false;
        $hasDeliveryCol = SchemaGuard::hasColumn('chat_messages', 'delivery_status');
        $statusRank = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $route = $this->whatsAppRoute((array) $entry, $value);
                if (! $route || (int) $route['biz'] <= 0) {
                    continue; // unknown number or deleted legacy business — dropped cleanly
                }
                $handledAny = true;
                $biz = $route['biz'];
                $conn = $route['conn'];

                foreach ((array) ($value['statuses'] ?? []) as $st) {
                    $wamid = trim((string) ($st['id'] ?? ''));
                    $state = strtolower(trim((string) ($st['status'] ?? '')));
                    if ($wamid === '' || ! isset($statusRank[$state])) {
                        continue;
                    }
                    $outMsg = ChatMessage::where('business_id', $biz)
                        ->where('direction', 'out')
                        ->where('external_id', $wamid)
                        ->first();
                    if (! $outMsg) {
                        continue;
                    }
                    $cur = strtolower((string) ($outMsg->delivery_status ?? ''));
                    if ($state !== 'failed' && ($statusRank[$cur] ?? 0) >= $statusRank[$state]) {
                        continue;
                    }
                    $mMeta = (array) ($outMsg->meta ?? []);
                    $mMeta['delivery_status'] = $state;
                    if ($state === 'failed') {
                        $errTitle = (string) ($st['errors'][0]['title'] ?? ($st['errors'][0]['message'] ?? 'delivery_failed'));
                        $mMeta['send_error'] = substr($errTitle, 0, 240);
                    }
                    $outMsg->meta = $mMeta;
                    if ($hasDeliveryCol) {
                        $outMsg->delivery_status = $state;
                    }
                    $outMsg->save();

                    AiFollowUp::syncDeliveryReceipt($biz, (int) $outMsg->id, $state, $state === 'failed' ? ($mMeta['send_error'] ?? null) : null);
                }
                $names = [];
                foreach ((array) ($value['contacts'] ?? []) as $contact) {
                    $names[(string) ($contact['wa_id'] ?? '')] = (string) ($contact['profile']['name'] ?? '');
                }
                foreach ((array) ($value['messages'] ?? []) as $msg) {
                    $from = (string) ($msg['from'] ?? '');
                    if ($from === '') {
                        continue;
                    }
                    $waId = (string) ($msg['id'] ?? '');
                    if ($waId !== '' && ChatMessage::where('business_id', $biz)->where('external_id', $waId)->exists()) {
                        continue; // redelivery — processed once already
                    }
                    $type = (string) ($msg['type'] ?? 'text');
                    $text = '';
                    $attachment = null;
                    if ($type === 'text') {
                        $text = trim((string) ($msg['text']['body'] ?? ''));
                    } elseif (in_array($type, ['image', 'audio', 'video', 'document', 'sticker'], true)) {
                        $media = (array) ($msg[$type] ?? []);
                        $text = trim((string) ($media['caption'] ?? ''));
                        $attachment = [
                            'type' => $type,
                            'path' => null,
                            'meta' => array_filter(['media_id' => (string) ($media['id'] ?? ''), 'mime' => (string) ($media['mime_type'] ?? '')]),
                        ];
                    } elseif ($type === 'location') {
                        $loc = (array) ($msg['location'] ?? []);
                        $lat = $loc['latitude'] ?? null;
                        $lng = $loc['longitude'] ?? null;
                        $locName = trim((string) ($loc['name'] ?? ($loc['address'] ?? '')));
                        $text = $locName !== ''
                            ? "📍 Location: {$locName}" . ($lat !== null ? " ({$lat}, {$lng})" : '')
                            : ($lat !== null ? "📍 Location: {$lat}, {$lng}" : '📍 Location shared');
                        $attachment = [
                            'type' => 'location',
                            'path' => null,
                            'meta' => array_filter([
                                'title' => $locName,
                                'lat' => $lat,
                                'long' => $lng,
                                'address' => (string) ($loc['address'] ?? ''),
                            ], fn ($v) => $v !== null && $v !== ''),
                        ];
                    } else {
                        continue;
                    }
                    if ($text === '' && $attachment === null) {
                        continue;
                    }
                    $conv = Conversation::firstOrCreate(
                        ['business_id' => $biz, 'channel' => 'whatsapp', 'external_id' => $from],
                        ['customer_name' => $names[$from] ?: 'WhatsApp user', 'customer_phone' => '+' . $from, 'channel_connection_id' => $conn?->id],
                    );
                    if ($conn && ! $conv->channel_connection_id) {
                        $conv->channel_connection_id = $conn->id;
                        $conv->save();
                    }
                    if (! $conv->customer_phone) {
                        $conv->update(['customer_phone' => '+' . $from]);
                    }
                    $waReferral = is_array($msg['referral'] ?? null) ? $msg['referral'] : null;
                    $waOpts = [
                        'external_id' => $waId !== '' ? $waId : null,
                        'attachment' => $attachment,
                        'referral' => $waReferral,
                    ];
                    // Unified AI v2 Commerce Pipeline: WhatsApp routes exclusively through
                    // storeIncoming -> RunAiPipelineJob (no legacy brain or media/voice jobs).
                    $this->brain->storeIncoming($conv, $text, $waOpts);
                }
            }
        }

        return $handledAny;
    }

    private function handleFeedChange(array $value, int $biz, ?ChannelConnection $conn): void
    {
        // One line per feed delivery (no body, no token): when a comment
        // "never arrives" this log is the proof of whether Meta sent it
        // at all - in Development mode / Standard Access Meta only
        // delivers for people with a role on the app, and drops the
        // rest silently, which no code here can fix.
        Log::info('Meta feed webhook', ['business_id' => $biz, 'item' => (string) ($value['item'] ?? ''), 'verb' => (string) ($value['verb'] ?? '')]);
        if (($value['item'] ?? '') !== 'comment' || ($value['verb'] ?? '') !== 'add') {
            return;
        }
        if ($conn && (string) ($value['from']['id'] ?? '') === (string) $conn->external_id) {
            return; // the Page's own comment/reply - never answer ourselves
        }
        $commentId = (string) ($value['comment_id'] ?? '');
        if ($commentId === '') {
            return;
        }
        if (Comment::where('business_id', $biz)->where('external_id', $commentId)->exists()) {
            return; // duplicate delivery
        }
        $comment = Comment::create([
            'business_id' => $biz,
            'channel' => 'facebook',
            'channel_connection_id' => $conn?->id,
            'post_label' => 'Facebook post ' . substr((string) ($value['post_id'] ?? ''), -6),
            'post_ref' => (string) ($value['post_id'] ?? ''),
            'external_id' => $commentId,
            'author_name' => (string) ($value['from']['name'] ?? 'Facebook user'),
            'author_ref' => (string) ($value['from']['id'] ?? ''),
            'body' => (string) ($value['message'] ?? ''),
            'status' => 'awaiting',
        ]);
        $this->brain->handleComment($comment);
        $comment->refresh();
        foreach ($comment->replies()->where('status', 'sent')->get() as $replyRow) {
            [$ok] = $replyRow->kind === 'private'
                ? $this->graph->privateReplyToComment($comment, (string) $replyRow->body)
                : $this->graph->replyToComment($comment, (string) $replyRow->body);
            if (! $ok) {
                // A refused auto reply is a waiting draft, never a
                // public reply that exists only in our panel.
                $replyRow->status = 'draft';
                $replyRow->save();
                $comment->status = 'awaiting';
                $comment->save();
            }
        }
        if ($comment->status === 'hidden') {
            $this->graph->setCommentHidden($comment, true);
        }
    }
}
