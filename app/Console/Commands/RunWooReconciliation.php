<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\Integrations\WooReconciliationJob;
use App\Models\IntegrationConnection;
use Illuminate\Console\Command;

/**
 * Console command that fans out WooReconciliationJob for every active WooCommerce connection.
 *
 * Place in: app/Console/Commands/RunWooReconciliation.php
 *
 * Register in routes/console.php:
 *   Schedule::command('integrations:reconcile-woo')->everyFifteenMinutes()->withoutOverlapping(10);
 */
final class RunWooReconciliation extends Command
{
    protected $signature   = 'integrations:reconcile-woo {--connection= : Reconcile a single connection ID only}';
    protected $description = 'Reconcile WooCommerce connections: re-register dead webhooks and pull missed orders.';

    public function handle(): int
    {
        $single = $this->option('connection');

        $query = IntegrationConnection::query()
            ->where('platform', 'woo')
            ->whereNotNull('credentials_enc');

        if ($single) {
            $query->where('id', (int) $single)
                ->where('status', '!=', 'disabled');
        } else {
            $query->where(function ($q) {
                $q->where('status', 'active')
                    ->orWhere(function ($recover) {
                        // A store whose connect check hit a temporary shared-host
                        // limit (e.g. HTTP 508) recovers on the 15-minute sweep
                        // via a real light API verification — skipping only
                        // permanent bad-key (401/403) errors, with no failure_count
                        // cap so an existing high counter or longer host outage
                        // never locks a working store forever.
                        $recover->where('status', 'failed')
                            ->where(function ($err) {
                                $err->whereNull('last_error')
                                    ->orWhere('last_error', 'not like', '%key or secret is wrong%');
                            });
                    });
            });
        }

        $connections = $query->get(['id']);

        if ($connections->isEmpty()) {
            $this->line('No active WooCommerce connections found.');
            return self::SUCCESS;
        }

        foreach ($connections as $conn) {
            WooReconciliationJob::dispatch($conn->id);
            $this->line("Dispatched reconciliation for connection #{$conn->id}.");
        }

        $this->info("Dispatched {$connections->count()} reconciliation job(s).");
        return self::SUCCESS;
    }
}
