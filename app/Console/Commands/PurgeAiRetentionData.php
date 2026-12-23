<?php

namespace App\Console\Commands;

use App\Models\AiRun;
use App\Models\SellerSetting;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled privacy & data-retention purge (owner-approved windows):
 * - Raw webhook_events payloads older than 30 days (or seller override)
 * - Encrypted ai_runs.context_snapshot_enc older than 90 days (or seller override)
 *
 * NEVER touches conversations, chat_messages, or orders.
 */
class PurgeAiRetentionData extends Command
{
    protected $signature = 'ai:purge-retention {--dry-run : Report eligible rows without mutating any data}';

    protected $description = 'Purge raw webhook_events older than 30 days and ai_runs context snapshots older than 90 days';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $defaultWebhookDays = 30;
        $defaultSnapshotDays = 90;

        $customSettings = SellerSetting::all(['business_id', 'webhook_retention_days', 'snapshot_retention_days'])
            ->keyBy('business_id');

        $webhookCutoffGlobal = now()->subDays($defaultWebhookDays);
        $snapshotCutoffGlobal = now()->subDays($defaultSnapshotDays);

        // 1. Raw webhook_events eligible for purge (keep pending events untouched).
        $webhookIds = [];
        WebhookEvent::whereIn('status', ['processed', 'ignored', 'failed'])
            ->where('received_at', '<=', now()->subDays(1))
            ->select(['id', 'business_id', 'received_at'])
            ->chunkById(500, function ($rows) use ($customSettings, $defaultWebhookDays, &$webhookIds) {
                foreach ($rows as $row) {
                    $days = $row->business_id && isset($customSettings[$row->business_id])
                        ? max(1, (int) $customSettings[$row->business_id]->webhook_retention_days)
                        : $defaultWebhookDays;
                    if ($row->received_at && $row->received_at->lte(now()->subDays($days))) {
                        $webhookIds[] = $row->id;
                    }
                }
            });

        // 2. Encrypted ai_runs.context_snapshot_enc eligible for nullification (preserve aggregate run/cost row).
        $snapshotRunIds = [];
        AiRun::whereNotNull('context_snapshot_enc')
            ->select(['id', 'business_id', 'created_at'])
            ->chunkById(500, function ($rows) use ($customSettings, $defaultSnapshotDays, &$snapshotRunIds) {
                foreach ($rows as $row) {
                    $days = isset($customSettings[$row->business_id])
                        ? max(1, (int) $customSettings[$row->business_id]->snapshot_retention_days)
                        : $defaultSnapshotDays;
                    if ($row->created_at && $row->created_at->lte(now()->subDays($days))) {
                        $snapshotRunIds[] = $row->id;
                    }
                }
            });

        // 3. Expired WhatsApp cached media files older than 30 days (safe within storage/app/whatsapp-media).
        $expiredWaMedia = [];
        $waMediaDir = storage_path('app/whatsapp-media');
        if (is_dir($waMediaDir)) {
            $cutoffTs = $webhookCutoffGlobal->timestamp;
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($waMediaDir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if ($file->isFile() && $file->getMTime() <= $cutoffTs) {
                    $expiredWaMedia[] = $file->getPathname();
                }
            }
        }

        if ($dryRun) {
            $this->info('[DRY-RUN] AI Data Retention Purge');
            $this->line('Raw webhook_events eligible for deletion (default >30d): '.count($webhookIds));
            $this->line('ai_runs context_snapshot_enc eligible to clear (default >90d): '.count($snapshotRunIds));
            $this->line('WhatsApp cached media files eligible for deletion (>30d): '.count($expiredWaMedia));
            $this->line('conversations, chat_messages, and orders are NEVER touched.');

            return self::SUCCESS;
        }

        $deletedWebhooks = 0;
        foreach (array_chunk($webhookIds, 500) as $chunk) {
            $deletedWebhooks += WebhookEvent::whereIn('id', $chunk)->delete();
        }

        $clearedSnapshots = 0;
        foreach (array_chunk($snapshotRunIds, 500) as $chunk) {
            $clearedSnapshots += AiRun::whereIn('id', $chunk)->update(['context_snapshot_enc' => null]);
        }

        $deletedWaMedia = 0;
        foreach ($expiredWaMedia as $path) {
            if (is_file($path) && @unlink($path)) {
                $deletedWaMedia++;
            }
        }

        Log::info('AI retention purge completed', [
            'deleted_webhook_events' => $deletedWebhooks,
            'cleared_ai_run_snapshots' => $clearedSnapshots,
            'deleted_whatsapp_media_files' => $deletedWaMedia,
            'webhook_cutoff_default' => $webhookCutoffGlobal->toIso8601String(),
            'snapshot_cutoff_default' => $snapshotCutoffGlobal->toIso8601String(),
        ]);

        $this->info("AI retention purge done: deleted {$deletedWebhooks} webhook_events, cleared {$clearedSnapshots} ai_runs snapshots, deleted {$deletedWaMedia} WhatsApp media files.");

        return self::SUCCESS;
    }
}
