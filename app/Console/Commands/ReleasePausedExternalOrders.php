<?php

namespace App\Console\Commands;

use App\Services\Integrations\PausedExternalOrderService;
use Illuminate\Console\Command;

/**
 * Scheduled every minute, beside the WooCommerce inbound sweep:
 * custom-website orders that waited at zero points enter the
 * Order List as soon as the shop has points again.
 */
class ReleasePausedExternalOrders extends Command
{
    protected $signature = 'integrations:release-paused-external-orders';

    protected $description = 'Release custom-website API orders that waited at zero points (top-up recovery)';

    public function handle(PausedExternalOrderService $service): int
    {
        $service->sweep();

        return self::SUCCESS;
    }
}
