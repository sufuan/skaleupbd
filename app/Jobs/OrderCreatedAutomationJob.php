<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\AutomationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the "order created" marketing automation (the thank-you SMS flow)
 * off the request path. Safe to retry up to 3 times because
 * AutomationService passes a deterministic idempotency_key per order.
 */
class OrderCreatedAutomationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60];

    public function __construct(public int $orderId)
    {
    }

    public function handle(AutomationService $automation): void
    {
        $order = Order::find($this->orderId);
        if (! $order || $order->status === 'Cancelled') {
            return;
        }
        $automation->onOrderCreated($order);
    }

    public function failed(Throwable $e): void
    {
        Log::warning('order.created.automation_failed', [
            'order_id' => $this->orderId,
            'exception' => $e::class,
        ]);
    }
}
