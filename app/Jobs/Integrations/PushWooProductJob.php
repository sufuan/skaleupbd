<?php

declare(strict_types=1);

namespace App\Jobs\Integrations;

use App\Models\IntegrationConnection;
use App\Models\Product;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceProductPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Queued job to push a newly created or updated local Inventory product
 * (name, price, details, stock, public HTTPS images) to connected
 * WooCommerce store(s).
 */
final class PushWooProductJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 1800];

    public function __construct(
        public readonly int $connectionId,
        public readonly int $productId,
        public readonly bool $createIfMissing = true,
    ) {}

    public static function dispatchForProduct(int $businessId, int $productId, bool $createIfMissing = true, int $delaySeconds = 5): void
    {
        try {
            $connections = IntegrationConnection::query()
                ->where('business_id', $businessId)
                ->where('platform', 'woo')
                ->where('status', 'active')
                ->get(['id']);

            foreach ($connections as $conn) {
                static::dispatch($conn->id, $productId, $createIfMissing)
                    ->delay(now()->addSeconds($delaySeconds))
                    ->afterCommit();
            }
        } catch (\Throwable $e) {
            Log::warning('PushWooProductJob: dispatch skipped', [
                'business_id' => $businessId,
                'product_id'  => $productId,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    public function handle(IntegrationHost $host, WooCommerceProductPushService $service): void
    {
        $conn = IntegrationConnection::find($this->connectionId);
        if (! $conn || $conn->status !== 'active' || $conn->platform !== 'woo') {
            return;
        }

        if (! $host->pointsAvailable((int) $conn->business_id)) {
            return;
        }

        $product = Product::where('business_id', (int) $conn->business_id)->find($this->productId);
        if (! $product) {
            return;
        }

        $service->pushProduct($conn, $product, $this->createIfMissing);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('PushWooProductJob: failed permanently', [
            'connection_id' => $this->connectionId,
            'product_id'    => $this->productId,
            'error'         => $e->getMessage(),
        ]);
    }
}
