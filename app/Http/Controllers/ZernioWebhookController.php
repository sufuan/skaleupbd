<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use App\Services\MetaGraphService;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Zernio v1 webhook intake (message.received + comment.received).
 * Zernio is only the door Meta will not open for our own app yet:
 * the event is mapped to a shop, stored exactly like a Meta event,
 * and the EXISTING Rule Brain / Gemini pipeline decides the reply
 * with every guard it already has. The finished reply goes back out
 * through ZernioService because the thread is stamped with the
 * shop's Zernio connection row.
 *
 * Contract (docs.zernio.com): answer 2xx JSON within 5 seconds,
 * dedupe on the event/message id, X-Zernio-Signature is the hex
 * HMAC-SHA256 of the raw body keyed by the secret WE supplied.
 * Queueing follows the Meta webhook exactly: a debounce window or a
 * non-sync queue stores first and answers on the queue; a sync
 * install answers inline, as Meta deliveries already do here.
 */
class ZernioWebhookController extends Controller
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly RuleBrainService $brain,
        private readonly MetaGraphService $graph,
        private readonly ZernioService $zernio,
    ) {}

    public function receive(Request $request): JsonResponse
    {
        $secret = $this->zernio->webhookSecret();
        if ($secret !== null) {
            // Fail closed whenever a secret is saved: an unsigned or
            // wrongly signed delivery is never processed.
            $given = (string) $request->header('X-Zernio-Signature', '');
            if (! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $given)) {
                return response()->json(['ok' => false, 'error' => 'Bad signature'], 403);
            }
        } elseif (app()->environment('production')) {
            Log::error('Zernio webhook rejected in production: no webhook secret configured');

            return response()->json(['ok' => false, 'error' => 'Webhook secret not configured'], 403);
        } else {
            Log::warning('Zernio webhook received with no webhook secret saved - signature not verified');
        }

        $payload = (array) $request->json()->all();
        $event = (string) ($payload['event'] ?? $request->header('X-Zernio-Event', ''));
        try {
            if ($event === 'message.received') {
                $this->handleMessage($payload);
            } elseif ($event === 'comment.received') {
                $this->handleComment($payload);
            }
            // Any other event (webhook.test included) is acknowledged
            // and ignored, so Zernio never retries it.
        } catch (\Throwable $e) {
            Log::error('Zernio webhook processing failed', ['event' => $event, 'error' => $e->getMessage()]);
        }

        return response()->json(['ok' => true]);
    }

    /** The shop mapping an event's account block names, or null (logged, dropped). */
    private function mapping(array $payload): ?ChannelConnection
    {
        $account = (array) ($payload['account'] ?? []);
        $profileId = (string) ($account['profileId'] ?? (((array) ($payload['profiles'] ?? []))[0]['id'] ?? ''));
        $conn = $this->zernio->resolveMapping(
            (string) ($account['accountId'] ?? $account['id'] ?? ''),
            (string) ($account['pageId'] ?? ''),
            $profileId,
        );
        if (! $conn) {
            Log::warning('Zernio webhook for unmapped account', [
                'account_id' => (string) ($account['accountId'] ?? $account['id'] ?? ''),
                'page_id' => (string) ($account['pageId'] ?? ''),
            ]);
        }

        return $conn;
    }

    private function channel(array $payload, string $fallback = 'facebook'): string
    {
        $platform = strtolower((string) ($payload['account']['platform']
            ?? $payload['message']['platform'] ?? $payload['comment']['platform'] ?? $fallback));

        return in_array($platform, ['facebook', 'instagram', 'whatsapp'], true) ? $platform : $fallback;
    }

    private function handleMessage(array $payload): void
    {
        $conn = $this->mapping($payload);
        if (! $conn) {
            return;
        }
        $biz = (int) $conn->business_id;
        $message = (array) ($payload['message'] ?? []);
        if (isset($message['direction']) && $message['direction'] !== 'incoming') {
            return; // our own / outgoing echo - never answer ourselves
        }
        $senderId = (string) ($message['sender']['id'] ?? '');
        $pageId = (string) (($conn->meta ?? [])['page_id'] ?? '');
        if ($senderId === '' || ($pageId !== '' && $senderId === $pageId)) {
            return;
        }
        // Dedupe on Zernio's message id (the event id when a payload
        // carries no message id): delivery is at-least-once, and two
        // copies can be in flight at once, so one lock per id exactly
        // like the Meta mid lock.
        $externalId = (string) ($message['id'] ?? $payload['id'] ?? '');
        if ($externalId !== '') {
            $lock = \Illuminate\Support\Facades\Cache::lock('zernio-msg-' . sha1($externalId), 60);
            if (! $lock->acquire()) {
                return;
            }
            try {
                $this->handleMessageLocked($payload, $conn, $biz, $message, $senderId, $externalId);
            } finally {
                $lock->release();
            }

            return;
        }
        $this->handleMessageLocked($payload, $conn, $biz, $message, $senderId, $externalId);
    }

    private function handleMessageLocked(array $payload, ChannelConnection $conn, int $biz, array $message, string $senderId, string $externalId): void
    {
        if ($externalId !== '' && ChatMessage::where('business_id', $biz)->where('external_id', $externalId)->exists()) {
            return; // redelivery - processed once already
        }
        $channel = $this->channel($payload);
        $text = trim((string) ($message['text'] ?? $message['content'] ?? ''));
        $attachment = null;
        $first = (array) (((array) ($message['attachments'] ?? []))[0] ?? []);
        if (! empty($first)) {
            $attachment = [
                'type' => (string) ($first['type'] ?? 'file'),
                'path' => null,
                'meta' => array_filter([
                    'url' => (string) ($first['url'] ?? ''),
                    'mime' => (string) ($first['mimeType'] ?? ''),
                ], fn ($v) => $v !== ''),
            ];
        }
        if ($text === '' && $attachment === null) {
            return;
        }
        $conv = Conversation::firstOrCreate(
            ['business_id' => $biz, 'channel' => $channel, 'external_id' => $senderId],
            ['customer_name' => (string) ($message['sender']['name'] ?? 'Messenger user'), 'channel_connection_id' => $conn->id],
        );
        // This thread arrived through Zernio, so its replies leave
        // through Zernio too - even when the row predates the mapping
        // (the Meta app could receive this customer but never answer).
        $state = (array) ($conv->state_data ?? []);
        $conversationId = (string) ($message['conversationId'] ?? $payload['conversation']['id'] ?? '');
        if ($conversationId !== '') {
            $state['zernio_conversation_id'] = $conversationId;
        }
        $state['zernio_last_event_id'] = (string) ($payload['id'] ?? $externalId);
        $conv->channel_connection_id = $conn->id;
        $conv->state_data = $state;
        $conv->save();

        $opts = ['external_id' => $externalId !== '' ? $externalId : null, 'attachment' => $attachment];
        $debounce = $this->debounceSeconds($biz);
        if ($debounce > 0 || (string) config('queue.default', 'sync') !== 'sync') {
            $stored = $this->brain->storeIncoming($conv, $text, $opts);
            if (($attachment['type'] ?? null) === 'image') {
                \App\Jobs\ProcessMediaMessageJob::dispatch($stored->id);
            }
            if (in_array($attachment['type'] ?? null, ['audio', 'voice'], true)) {
                \App\Jobs\ProcessVoiceMessageJob::dispatch($stored->id);
            }
            $job = \App\Jobs\ProcessAiReplyJob::dispatch($conv->id);
            if ($debounce > 0) {
                $job->delay(now()->addSeconds($debounce));
            }

            return;
        }
        $reply = $this->brain->handleIncoming($conv, $text, $opts);
        if ($reply) {
            // dispatch() routes by the thread's stamp: Zernio here.
            $this->graph->dispatch($reply);
        }
    }

    private function debounceSeconds(int $biz): int
    {
        $behavior = (array) $this->settings->bizGet($biz, "ai.{$biz}.behavior", 'ai.behavior', []);

        return max(0, (int) ($behavior['debounce_seconds'] ?? 0));
    }

    private function handleComment(array $payload): void
    {
        $conn = $this->mapping($payload);
        if (! $conn) {
            return;
        }
        $biz = (int) $conn->business_id;
        // The mirror of MetaWebhookController's DM rule: when this
        // Page is also connected directly, comments arrive there
        // too (and public replies work free on that path), so this
        // copy is dropped. A Zernio-only shop keeps its comments.
        $mappedPage = (string) (($conn->meta ?? [])['page_id'] ?? '');
        if ($mappedPage !== '' && ChannelConnection::where('business_id', $biz)
            ->where('channel', 'facebook')->where('external_id', $mappedPage)
            ->where('status', '!=', 'disconnected')->exists()) {
            return;
        }
        $c = (array) ($payload['comment'] ?? []);
        // Meta re-delivers the Page's own replies as comment events;
        // Zernio marks them isOwnAccount. Never answer ourselves.
        $pageId = (string) (($conn->meta ?? [])['page_id'] ?? '');
        if (! empty($c['author']['isOwnAccount'])
            || ($pageId !== '' && (string) ($c['author']['id'] ?? '') === $pageId)) {
            return;
        }
        $commentId = (string) ($c['id'] ?? '');
        if ($commentId === '' || Comment::where('business_id', $biz)->where('external_id', $commentId)->exists()) {
            return; // duplicate delivery, or nothing to reply to
        }
        // The v2 reply id needs the PLATFORM post id, not Zernio's.
        $postRef = (string) ($c['platformPostId'] ?? $payload['post']['platformPostId'] ?? $c['postId'] ?? '');
        $comment = Comment::create([
            'business_id' => $biz,
            'channel' => $this->channel($payload),
            'channel_connection_id' => $conn->id,
            'post_label' => 'Facebook post ' . substr($postRef, -6),
            'post_ref' => $postRef,
            'external_id' => $commentId,
            'author_name' => (string) ($c['author']['name'] ?? $c['author']['username'] ?? 'Facebook user'),
            'author_ref' => (string) ($c['author']['id'] ?? ''),
            'body' => (string) ($c['text'] ?? ''),
            'status' => 'awaiting',
        ]);
        $this->brain->handleComment($comment);
        $comment->refresh();
        foreach ($comment->replies()->where('status', 'sent')->get() as $replyRow) {
            [$ok, $err] = $replyRow->kind === 'private'
                ? $this->graph->privateReplyToComment($comment, (string) $replyRow->body)
                : $this->graph->replyToComment($comment, (string) $replyRow->body);
            if (! $ok) {
                // A refused auto reply is a waiting draft, never a
                // public reply that exists only in our panel.
                Log::warning('Zernio comment reply refused', ['comment_id' => $comment->id, 'error' => $err]);
                $replyRow->status = 'draft';
                $replyRow->save();
                $comment->status = 'awaiting';
                $comment->save();
            }
        }
    }
}
