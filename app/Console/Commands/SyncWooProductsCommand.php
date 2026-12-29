<?php

namespace App\Console\Commands;

use App\Jobs\Integrations\ImportWooProductsJob;
use App\Models\IntegrationConnection;
use Illuminate\Console\Command;

/**
 * Syncs WooCommerce products (including images, gallery, descriptions,
 * categories, prices, and attributes) into local Inventory for active
 * WooCommerce connections.
 */
class SyncWooProductsCommand extends Command
{
    protected $signature = 'integrations:sync-woo-products
        {--connection= : Specific integration_connections.id to sync}
        {--sync : Run synchronously instead of dispatching to the queue}';

    protected $description = 'Import/backfill WooCommerce product photos and details into local Inventory';

    public function handle(): int
    {
        $query = IntegrationConnection::query()
            ->where('platform', 'woo')
            ->where('status', 'active');

        if ($id = $this->option('connection')) {
            $query->where('id', (int) $id);
        }

        $connections = $query->get();

        if ($connections->isEmpty()) {
            $this->info('No active WooCommerce connections found.');

            return self::SUCCESS;
        }

        foreach ($connections as $conn) {
            if ($this->option('sync')) {
                $this->info("Syncing connection #{$conn->id} ({$conn->site_url}) synchronously...");
                ImportWooProductsJob::dispatchSync($conn->id);
            } else {
                $this->info("Queued product sync for connection #{$conn->id} ({$conn->site_url}).");
                ImportWooProductsJob::dispatch($conn->id);
            }
        }

        return self::SUCCESS;
    }
}
