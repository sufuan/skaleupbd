<?php

namespace App\Console\Commands;

use App\Services\HealthMonitorService;
use Illuminate\Console\Command;

/**
 * Automated 3-stage end-to-end health monitor for Scalenow Bd.
 * Writes clean secret-free JSON to storage/logs/health-latest.json and
 * storage/logs/health-alerts.jsonl, and optionally sends deduplicated alerts.
 */
class MonitorHealthCommand extends Command
{
    protected $signature = 'monitor:health
        {--json : Output full JSON report to stdout}
        {--alert : Send deduplicated email/webhook alerts when status is WARN or CRITICAL}
        {--no-write : Skip writing storage/logs/health-latest.json}';

    protected $description = 'Run end-to-end Finance, Stock, Points, Orders, WooCommerce, Courier, AI, Messaging, Email, Queue, and Backup health checks';

    public function handle(HealthMonitorService $monitor): int
    {
        if (! config('monitoring.enabled', true)) {
            $this->line('Health monitor is disabled via MONITOR_ENABLED=false.');

            return self::SUCCESS;
        }

        $report = $monitor->run(
            writeFiles: ! (bool) $this->option('no-write'),
            sendAlerts: (bool) $this->option('alert'),
        );

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info("Scalenow Bd Health Monitor [{$report['status']}] @ {$report['checked_at_dhaka']} ({$report['env']})");
            if ($report['alerts'] === []) {
                $this->line('All modules healthy (0 critical, 0 warnings).');
            } else {
                foreach ($report['alerts'] as $a) {
                    $line = "[{$a['severity']}] ({$a['module']}) {$a['code']}: {$a['message']}";
                    $a['severity'] === 'CRITICAL' ? $this->error($line) : $this->warn($line);
                }
            }
            $this->line('JSON written to: storage/logs/health-latest.json');
        }

        // Scheduled `--alert` runs already persist health-latest.json and send alerts;
        // returning non-zero makes Laravel's scheduler log a fake production.ERROR every 15m
        // which then feeds back into APP_LOG_ERRORS_30M.
        if ((bool) $this->option('alert')) {
            return self::SUCCESS;
        }

        return $report['status'] === 'CRITICAL' ? self::FAILURE : self::SUCCESS;
    }
}
