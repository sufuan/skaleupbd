<?php

namespace App\Jobs\Ai;

use App\Http\Controllers\MetaWebhookController;
use App\Models\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Processes a verified & persisted Meta Direct webhook_events row off the HTTP request
 * thread (Messenger, Instagram, legacy WhatsApp, delivery/read receipts, echoes, feed comments).
 *
 * Signature verification and deduplication happen fail-closed in MetaWebhookController::receive()
 * before this job is dispatched.
 */
class ProcessMetaWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 45];
    }

    public function __construct(public readonly int $webhookEventId) {}

    public function handle(MetaWebhookController $controller): void
    {
        $event = WebhookEvent::find($this->webhookEventId);
        if (! $event || in_array($event->status, ['processed', 'ignored'], true)) {
            return;
        }

        $event->attempts = (int) $event->attempts + 1;

        try {
            $outcome = $controller->processPersistedEvent($event);
            $event->status = $outcome;
            $event->processed_at = now();
            $event->error = null;
            $event->save();
        } catch (\Throwable $e) {
            $event->status = 'failed';
            $event->error = substr($e->getMessage(), 0, 500);
            $event->save();

            Log::error('ProcessMetaWebhookJob failed', [
                'webhook_event_id' => $event->id,
                'business_id' => $event->business_id,
                'error_class' => get_class($e),
            ]);

            throw $e;
        }
    }
}
