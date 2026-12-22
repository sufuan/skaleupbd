<?php

namespace App\Jobs\Ai;

use App\Models\WebhookEvent;
use App\Services\Zernio\ZernioWebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Processes a persisted Zernio webhook_events row off the HTTP request thread
 * so POST /api/webhooks/zernio returns 200 OK well within Zernio's 5s SLA.
 */
class ProcessZernioWebhookJob implements ShouldQueue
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

    public function handle(ZernioWebhookProcessor $processor): void
    {
        $event = WebhookEvent::find($this->webhookEventId);
        if (! $event) {
            return;
        }

        $processor->process($event);
    }
}
