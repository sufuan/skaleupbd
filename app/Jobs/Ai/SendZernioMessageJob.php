<?php

namespace App\Jobs\Ai;

use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Zernio\WindowGuard;
use App\Services\Zernio\ZernioClient;
use App\Services\ZernioService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Retryable outbound Messenger send job for the NEW AI-first pipeline only.
 * Legacy ZernioService::dispatch() remains untouched for legacy shops.
 *
 * Enforces WindowGuard (strict 24h), attaches Idempotency-Key, retries transient
 * 429/5xx with exponential backoff, and halts cleanly on 402 billing_blocked.
 */
class SendZernioMessageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 60];
    }

    public function __construct(
        public readonly int $chatMessageId,
        public readonly bool $isHumanReply = false,
    ) {}

    public function handle(ZernioClient $client, WindowGuard $windowGuard): void
    {
        $msg = ChatMessage::find($this->chatMessageId);
        if (! $msg || $msg->direction !== 'out' || $msg->status !== 'sent') {
            return;
        }

        $conv = Conversation::find($msg->conversation_id);
        if (! $conv || (int) $conv->business_id !== (int) $msg->business_id) {
            return;
        }

        $conn = $conv->channel_connection_id
            ? ChannelConnection::where('id', $conv->channel_connection_id)
                ->where('business_id', (int) $conv->business_id)
                ->where('channel', ZernioService::CHANNEL)
                ->where('status', '!=', 'disconnected')
                ->first()
            : null;

        if (! $conn) {
            $this->markFailed($msg, 'No active Zernio connection for this conversation');

            return;
        }

        $decision = $windowGuard->check($conv, $this->isHumanReply);
        if (! $decision->allowed) {
            $this->markFailed($msg, $windowGuard->blockMessage($decision));

            return;
        }

        $state = (array) ($conv->state_data ?? []);
        $zernioConvId = (string) ($state['zernio_conversation_id'] ?? '');
        $body = [
            'accountId' => (string) $conn->external_id,
            'message' => (string) $msg->body,
        ];
        if ($zernioConvId !== '') {
            $body['conversationId'] = $zernioConvId;
        } elseif ((string) $conv->external_id !== '') {
            $body['platformConversationId'] = (string) $conv->external_id;
        } else {
            $this->markFailed($msg, 'No Zernio conversation id on this thread yet');

            return;
        }

        if ($decision->messageTag !== null) {
            $body['messageTag'] = $decision->messageTag;
        }

        $eventId = (string) ($state['zernio_last_event_id'] ?? '');
        $idempotencyKey = ($eventId !== '' ? substr($eventId, 0, 180) : 'scalenow-ai').'-'.$msg->id;

        $res = $client->sendMessage($body, $idempotencyKey);
        if ($res['ok']) {
            $meta = (array) ($msg->meta ?? []);
            $meta['send_status'] = 'delivered_to_zernio';
            $meta['transport'] = 'zernio';
            unset($meta['send_error']);
            $msg->meta = $meta;
            $msg->delivery_status = 'sent';
            $sentId = (string) ($res['data']['messageId'] ?? $res['data']['id'] ?? $res['data']['data']['messageId'] ?? '');
            if ($sentId !== '') {
                $msg->external_id = $sentId;
            }
            $msg->save();

            return;
        }

        // Terminal failure (e.g. 402 billing_blocked or 4xx): record cleanly and do not retry.
        if (! $res['retryable']) {
            $this->markFailed($msg, (string) ($res['error'] ?? 'Zernio send rejected'));

            return;
        }

        // Transient 429/5xx after client retries: release back onto queue with job backoff.
        if ($this->attempts() < $this->tries) {
            $delay = $this->backoff()[min($this->attempts() - 1, count($this->backoff()) - 1)];
            $this->release($delay);

            return;
        }

        $this->markFailed($msg, (string) ($res['error'] ?? 'Zernio send failed after retries'));
    }

    private function markFailed(ChatMessage $msg, string $error): void
    {
        $meta = (array) ($msg->meta ?? []);
        $meta['send_status'] = 'failed';
        $meta['send_error'] = substr($error, 0, 240);
        $meta['transport'] = 'zernio';
        $msg->meta = $meta;
        $msg->delivery_status = 'failed';
        $msg->save();

        Log::warning('SendZernioMessageJob failed', [
            'message_id' => $msg->id,
            'business_id' => $msg->business_id,
        ]);
    }
}
