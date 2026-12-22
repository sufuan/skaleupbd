<?php

namespace App\Console\Commands;

use App\Models\ChannelConnection;
use App\Services\Zernio\ZernioClient;
use App\Services\ZernioService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes remote Zernio accounts whose 7-day post-disconnect grace period
 * has elapsed (set ONLY by explicit seller Disconnect or subscription end —
 * NEVER by token expiry / account.disconnected webhooks).
 */
class DeleteExpiredZernioAccounts extends Command
{
    protected $signature = 'zernio:delete-expired-accounts {--dry-run : List eligible accounts without calling Zernio or modifying the database}';

    protected $description = 'Delete remote Zernio accounts past their 7-day disconnect grace deadline';

    public function handle(ZernioClient $client): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $due = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('status', 'disconnected')
            ->whereNotNull('zernio_delete_after_at')
            ->where('zernio_delete_after_at', '<=', now())
            ->orderBy('id')
            ->get();

        if ($due->isEmpty()) {
            $this->info('No expired Zernio accounts due for deletion.');

            return self::SUCCESS;
        }

        $deleted = 0;
        $failed = 0;

        foreach ($due as $conn) {
            $accountId = trim((string) $conn->external_id);
            if ($accountId === '') {
                continue;
            }

            if ($dryRun) {
                $this->line("[DRY-RUN] Would delete Zernio account {$accountId} (connection #{$conn->id}, shop #{$conn->business_id}, due {$conn->zernio_delete_after_at})");
                $deleted++;

                continue;
            }

            $res = $client->delete('/accounts/'.rawurlencode($accountId), [], 'delete-acct-'.$conn->id.'-'.$accountId);

            // Treat 200 (deleted) and 404 (already deleted upstream) as cleanly completed.
            if ($res['ok'] || $res['status'] === 404) {
                $meta = (array) ($conn->meta ?? []);
                $meta['zernio_deleted_at'] = now()->toIso8601String();
                $meta['zernio_delete_status'] = $res['ok'] ? 'deleted' : 'already_absent';
                $conn->meta = $meta;
                $conn->zernio_delete_after_at = null;
                $conn->save();

                Log::info('Deleted expired Zernio account after 7-day grace window', [
                    'connection_id' => $conn->id,
                    'business_id' => $conn->business_id,
                    'account_id' => $accountId,
                    'http_status' => $res['status'],
                ]);
                $this->info("Deleted Zernio account {$accountId} (connection #{$conn->id}, shop #{$conn->business_id})");
                $deleted++;
            } else {
                Log::warning('Failed to delete expired Zernio account', [
                    'connection_id' => $conn->id,
                    'business_id' => $conn->business_id,
                    'account_id' => $accountId,
                    'http_status' => $res['status'],
                    'error_code' => $res['error_code'],
                ]);
                $this->warn("Failed to delete Zernio account {$accountId}: {$res['error']}");
                $failed++;

                if ($res['error_code'] === 'billing_blocked') {
                    break;
                }
            }
        }

        $mode = $dryRun ? 'dry-run' : 'live';
        $this->line("Summary ({$mode}): {$deleted} eligible/deleted, {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
