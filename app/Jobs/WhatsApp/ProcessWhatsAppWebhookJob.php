<?php

namespace App\Jobs\WhatsApp;

use App\Models\WebhookEvent;
use App\Services\Ai\AiLog;
use App\Services\WhatsApp\WhatsAppWebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queued processor for direct WhatsApp Cloud API webhooks.
 */
class ProcessWhatsAppWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 90];

    public function __construct(public readonly int $webhookEventId) {}

    public function handle(WhatsAppWebhookProcessor $processor): void
    {
        $event = WebhookEvent::find($this->webhookEventId);
        if (! $event || $event->status === 'processed') {
            return;
        }

        try {
            $processor->process($event);
            $event->attempts = (int) $event->attempts + 1;
            $event->status = 'processed';
            $event->processed_at = now();
            $event->save();
        } catch (\Throwable $e) {
            $event->attempts = (int) $event->attempts + 1;
            $event->status = 'failed';
            $event->error = get_class($e);
            $event->save();

            AiLog::error('whatsapp_webhook_job_failed', [
                'webhook_event_id' => $this->webhookEventId,
                'error_class' => get_class($e),
            ]);
        }
    }
}
