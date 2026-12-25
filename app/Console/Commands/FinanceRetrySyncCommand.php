<?php

namespace App\Console\Commands;

use App\Models\FinanceSyncFailure;
use App\Services\FinanceService;
use Illuminate\Console\Command;

/**
 * Step 1.9 (P0-9): Idempotently retry unresolved Finance sync failures recorded
 * in `finance_sync_failures` (e.g., after a locked month is resolved or an account activated).
 */
class FinanceRetrySyncCommand extends Command
{
    protected $signature = 'finance:retry-sync
        {--business= : Limit retry to one business ID}
        {--dry-run : List unresolved sync failures without posting anything}';

    protected $description = 'Idempotently replay unresolved finance_sync_failures rows';

    public function handle(FinanceService $fin): int
    {
        $biz = $this->option('business') ? (int) $this->option('business') : null;
        $dryRun = (bool) $this->option('dry-run');

        $query = FinanceSyncFailure::unresolved()
            ->when($biz, fn ($q) => $q->where('business_id', $biz))
            ->orderBy('id');

        $failures = $query->get();
        if ($failures->isEmpty()) {
            $this->info('No unresolved finance sync failures found.');

            return self::SUCCESS;
        }

        $resolved = 0;
        $stillFailed = 0;

        foreach ($failures as $failure) {
            if ($dryRun) {
                $this->line("[DRY-RUN] #{$failure->id} biz={$failure->business_id} {$failure->event_type} ({$failure->reference_type}:{$failure->reference_id}) reason={$failure->reason}");

                continue;
            }

            if ($fin->retrySyncFailure($failure)) {
                $resolved++;
                $this->info("Resolved #{$failure->id} ({$failure->event_type} {$failure->reference_type}:{$failure->reference_id})");
            } else {
                $stillFailed++;
                $this->warn("Still failing #{$failure->id} ({$failure->event_type} {$failure->reference_type}:{$failure->reference_id})");
            }
        }

        if ($dryRun) {
            $this->info("Dry run complete: {$failures->count()} unresolved row(s). No changes written.");
        } else {
            $this->info("Retry complete: {$resolved} resolved, {$stillFailed} still failing.");
        }

        return self::SUCCESS;
    }
}
