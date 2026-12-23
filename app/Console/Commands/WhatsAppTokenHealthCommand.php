<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\WhatsAppAccount;
use App\Services\Ai\SchemaGuard;
use App\Services\WhatsApp\WhatsAppConnectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Daily scheduled health check for all active WhatsApp Cloud API accounts.
 * Marks broken accounts `needs_attention` and notifies the seller once per day.
 * NEVER deletes conversation history or account records.
 */
class WhatsAppTokenHealthCommand extends Command
{
    protected $signature = 'whatsapp:health {--business= : Optional single business_id}';

    protected $description = 'Check token validity, phone reachability, and WABA subscription for connected WhatsApp accounts.';

    public function handle(WhatsAppConnectionService $service): int
    {
        if (! SchemaGuard::hasTable('whatsapp_accounts')) {
            $this->info('whatsapp_accounts table not migrated yet; skipping.');

            return self::SUCCESS;
        }

        $q = WhatsAppAccount::active();
        if ($this->option('business')) {
            $q->where('business_id', (int) $this->option('business'));
        }

        $accounts = $q->get();
        $okCount = 0;
        $warnCount = 0;

        foreach ($accounts as $acc) {
            $report = $service->testConnection($acc, null);
            if ($report['overall_ok']) {
                $okCount++;
            } else {
                $warnCount++;
                $this->notifySellerOncePerDay($acc, $report['checks']);
            }
        }

        $this->info("WhatsApp health checked: total={$accounts->count()}, ok={$okCount}, needs_attention={$warnCount}");

        return self::SUCCESS;
    }

    /** @param array<string, array{status: string, label: string, detail: string}> $checks */
    private function notifySellerOncePerDay(WhatsAppAccount $acc, array $checks): void
    {
        $cacheKey = 'wa:health:alert:'.$acc->id.':'.now()->format('Y-m-d');
        if (! Cache::add($cacheKey, 1, now()->addHours(24))) {
            return;
        }

        $failed = [];
        foreach ($checks as $c) {
            if (($c['status'] ?? '') === 'fail') {
                $failed[] = $c['label'];
            }
        }

        if (SchemaGuard::hasTable('app_notifications')) {
            AppNotification::create([
                'business_id' => $acc->business_id,
                'kind' => 'whatsapp_token_health',
                'title' => 'WhatsApp connection needs attention',
                'body' => 'Failed checks: '.implode(', ', $failed ?: ['Connection check']).'. Open Settings > Messaging Channels to reconnect.',
                'link' => '/settings?group=api&section=channels',
            ]);
        }
    }
}
