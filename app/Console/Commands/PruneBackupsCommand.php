<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Phase 6 Task G5 — Safe database backup retention pruner.
 *
 * Proposes a 14-day retention policy for off-webroot backup directories
 * (e.g. /home/scalenow/sim_backups). Only touches .sql / .sql.gz files,
 * refuses web-root or project paths, and defaults to --dry-run unless
 * explicitly executed with --force after owner approval.
 */
class PruneBackupsCommand extends Command
{
    protected $signature = 'app:prune-backups
        {--dir= : Absolute path to the backup directory outside web root}
        {--days=14 : Keep backups newer than this many days}
        {--dry-run : List candidate files without deleting anything (safe preview)}
        {--force : Actually delete expired backup files (only when --dry-run is not passed)}';

    protected $description = 'Inspect or prune expired .sql/.sql.gz backup files outside the web root (supports --dry-run)';

    public function handle(): int
    {
        $dir = trim((string) $this->option('dir'));
        if ($dir === '' || ! File::isDirectory($dir)) {
            $this->error('Provide a valid --dir path pointing to the backup directory.');

            return self::FAILURE;
        }

        $realDir = realpath($dir);
        $realBase = realpath(base_path());
        $realPublic = realpath(public_path());
        if ($realDir === false
            || ($realPublic && str_starts_with($realDir, $realPublic))
            || ($realBase && $realDir === $realBase)) {
            $this->error('Refusing to operate inside the web root or application root.');

            return self::FAILURE;
        }

        $days = max(1, min(365, (int) $this->option('days')));
        $dryRun = (bool) $this->option('dry-run') || ! (bool) $this->option('force');
        $cutoff = now()->subDays($days)->getTimestamp();

        $kept = [];
        $expired = [];
        foreach (File::files($realDir) as $file) {
            $name = $file->getFilename();
            if (! preg_match('/\.sql(\.gz)?$/i', $name)) {
                continue;
            }
            $row = [
                'name' => $name,
                'size_bytes' => $file->getSize(),
                'modified_at' => date('Y-m-d H:i:s', $file->getMTime()),
                'path' => $file->getRealPath(),
            ];
            if ($file->getMTime() < $cutoff) {
                $expired[] = $row;
            } else {
                $kept[] = $row;
            }
        }

        $this->info('Backup Retention Check ('.($dryRun ? 'DRY RUN — zero files deleted' : 'LIVE DELETE').')');
        $this->line("Directory: {$realDir} | Retention: {$days} days | Kept: ".count($kept).' | Expired: '.count($expired));

        if ($expired !== []) {
            $this->table(
                ['File', 'Size (bytes)', 'Modified', 'Action'],
                array_map(fn ($r) => [$r['name'], $r['size_bytes'], $r['modified_at'], $dryRun ? 'would delete' : 'deleted'], $expired)
            );
            if (! $dryRun) {
                foreach ($expired as $r) {
                    @unlink($r['path']);
                }
            }
        }

        return self::SUCCESS;
    }
}
