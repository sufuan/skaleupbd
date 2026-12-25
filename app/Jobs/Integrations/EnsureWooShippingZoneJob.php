<?php

// Goes in: app/Jobs/Integrations/EnsureWooShippingZoneJob.php (new file).
// Queued once by WooCommerceConnectService::saveAndQueue() at connect
// time. If the seller's WooCommerce store has no shipping method at
// all, creates ONE Bangladesh flat-rate zone (rate = the seller's own
// outside-Dhaka delivery charge from the one usual settings place).
// Best-effort: failures are logged by the service, never surfaced.

namespace App\Jobs\Integrations;

use App\Models\IntegrationConnection;
use App\Services\Integrations\WooCommerceConnectService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class EnsureWooShippingZoneJob implements ShouldQueue
{
    use Queueable;

    public int $tries   = 2;
    /** @var array<int, int> */
    public array $backoff = [30, 120];
    public int $timeout = 60;

    public function __construct(public int $connectionId)
    {
    }

    public function handle(WooCommerceConnectService $service): void
    {
        $conn = IntegrationConnection::find($this->connectionId);

        if (! $conn || $conn->status === 'disabled' || $conn->status === 'failed') {
            return;
        }

        $result = $service->ensureShippingZone($conn);
        Log::info('integration.woo.shipping_zone.checked', [
            'connection_id' => $this->connectionId,
            'result'        => $result,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('EnsureWooShippingZoneJob failed permanently', [
            'connection_id' => $this->connectionId,
            'error' => $e->getMessage(),
        ]);
    }
}
