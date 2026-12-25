<?php

namespace App\Jobs;

use App\Models\SmsCampaign;
use App\Services\Sms\SmsOutboxEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes one chunk (25 rows) of a queued SMS campaign from sms_outbox,
 * then chains the next chunk until finished, paused, or cancelled.
 *
 * Sized for cPanel's 55-second queue:work --max-time=55 cron window.
 */
class ProcessSmsCampaignBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 50;

    /** @var array<int, int> */
    public array $backoff = [15, 60];

    public function __construct(
        public readonly int $businessId,
        public readonly int $campaignId,
        public readonly int $batchSize = 25,
    ) {}

    public function handle(SmsOutboxEngine $engine): void
    {
        $campaign = SmsCampaign::where('business_id', $this->businessId)->find($this->campaignId);
        if (! $campaign) {
            return;
        }
        if (in_array($campaign->status, ['paused', 'cancelled', 'sent', 'not_sent'], true)) {
            return;
        }

        $hasMore = $engine->processCampaignBatch($campaign, $this->batchSize);

        if ($hasMore) {
            $fresh = $campaign->fresh();
            if ($fresh && in_array($fresh->status, ['queued', 'sending'], true)) {
                self::dispatch($this->businessId, $this->campaignId, $this->batchSize);
            }
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('sms.campaign_batch.failed', [
            'business_id' => $this->businessId,
            'campaign_id' => $this->campaignId,
            'error' => $e->getMessage(),
        ]);
    }
}
