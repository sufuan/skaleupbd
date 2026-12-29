<?php

namespace App\Services;

use App\Services\Ai\SellerAiSettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * End-to-end automated platform health & integrity monitor.
 * Inspects Finance, Wallets/Points, Orders/Stock, WooCommerce/Courier,
 * AI/Messaging, Email/SMS/PBX, Queue, Logs, Disk, and Backups.
 * Never reads or outputs passwords, tokens, keys, or customer PII.
 */
class HealthMonitorService
{
    /** @var list<array{severity: string, module: string, code: string, message: string, count: int|float}> */
    private array $alerts = [];

    public function run(bool $writeFiles = true, bool $sendAlerts = false): array
    {
        $this->alerts = [];
        $now = now();
        $isProd = app()->environment('production');

        $checks = [
            'finance' => $this->checkFinance(),
            'points' => $this->checkPoints(),
            'orders_stock' => $this->checkOrdersAndStock(),
            'integrations_delivery' => $this->checkIntegrationsAndDelivery(),
            'ai_messaging' => $this->checkAiAndMessaging($isProd),
            'comms_pbx' => $this->checkCommsAndPbx(),
            'infra' => $this->checkInfra($isProd),
        ];

        $hasCritical = collect($this->alerts)->contains(fn ($a) => $a['severity'] === 'CRITICAL');
        $hasWarn = collect($this->alerts)->contains(fn ($a) => $a['severity'] === 'WARN');
        $status = $hasCritical ? 'CRITICAL' : ($hasWarn ? 'WARN' : 'OK');

        $report = [
            'app' => config('app.name', 'Scalenow Bd'),
            'env' => app()->environment(),
            'checked_at' => $now->toIso8601String(),
            'checked_at_dhaka' => $now->copy()->timezone('Asia/Dhaka')->format('Y-m-d H:i:s'),
            'status' => $status,
            'alert_count' => count($this->alerts),
            'critical_count' => collect($this->alerts)->where('severity', 'CRITICAL')->count(),
            'warn_count' => collect($this->alerts)->where('severity', 'WARN')->count(),
            'alerts' => $this->alerts,
            'checks' => $checks,
        ];

        if ($writeFiles) {
            $this->writeReportFiles($report);
        }

        if ($sendAlerts && $status !== 'OK') {
            $report['alert_delivery'] = $this->dispatchAlerts($report);
        }

        return $report;
    }

    private function flag(string $severity, string $module, string $code, string $message, int|float $count = 1): void
    {
        $this->alerts[] = [
            'severity' => $severity,
            'module' => $module,
            'code' => $code,
            'message' => $message,
            'count' => $count,
        ];
    }

    private function checkFinance(): array
    {
        $syncFails = Schema::hasTable('finance_sync_failures')
            ? DB::table('finance_sync_failures')->whereNull('resolved_at')->count()
            : 0;
        if ($syncFails > 0) {
            $this->flag('CRITICAL', 'finance', 'FINANCE_SYNC_FAILURES', "{$syncFails} unresolved finance sync failure(s).", $syncFails);
        }

        $dupPostings = 0;
        $negAmounts = 0;
        $unbalancedTransfers = 0;
        if (Schema::hasTable('finance_transactions')) {
            $dupPostings = count(DB::select("
                SELECT business_id, idempotency_key, COUNT(*) AS c
                FROM finance_transactions
                WHERE voided_at IS NULL AND idempotency_key IS NOT NULL AND idempotency_key != ''
                GROUP BY business_id, idempotency_key
                HAVING COUNT(*) > 1
            "));
            $negAmounts = DB::table('finance_transactions')->where('amount', '<', 0)->count();
            $unbalancedTransfers = count(DB::select("
                SELECT transfer_pair_id, COUNT(*) AS c
                FROM finance_transactions
                WHERE voided_at IS NULL AND transfer_pair_id IS NOT NULL AND transfer_pair_id != ''
                GROUP BY transfer_pair_id
                HAVING COUNT(*) != 2
            "));
        }
        if ($dupPostings > 0) {
            $this->flag('CRITICAL', 'finance', 'DUPLICATE_FINANCE_POSTING', "{$dupPostings} duplicate active finance idempotency posting(s).", $dupPostings);
        }
        if ($negAmounts > 0) {
            $this->flag('CRITICAL', 'finance', 'NEGATIVE_FINANCE_AMOUNT', "{$negAmounts} finance transaction(s) with negative amount.", $negAmounts);
        }
        if ($unbalancedTransfers > 0) {
            $this->flag('CRITICAL', 'finance', 'UNBALANCED_TRANSFER', "{$unbalancedTransfers} transfer pair(s) missing matching leg.", $unbalancedTransfers);
        }

        $totalCashBank = 0.0;
        $negAccounts = 0;
        if (Schema::hasTable('finance_accounts') && Schema::hasTable('finance_transactions')) {
            $rows = DB::select("
                SELECT fa.id, ROUND(fa.opening_balance + COALESCE(t.net, 0), 2) AS bal
                FROM finance_accounts fa
                LEFT JOIN (
                    SELECT account_id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) AS net
                    FROM finance_transactions
                    WHERE voided_at IS NULL
                    GROUP BY account_id
                ) t ON t.account_id = fa.id
                WHERE fa.active = 1
            ");
            foreach ($rows as $r) {
                $bal = (float) $r->bal;
                $totalCashBank += $bal;
                if ($bal < -0.01) {
                    $negAccounts++;
                }
            }
            $totalCashBank = round($totalCashBank, 2);
        }
        if ($negAccounts > 0) {
            $this->flag('WARN', 'finance', 'NEGATIVE_ACCOUNT_BALANCE', "{$negAccounts} active finance account(s) have a negative balance.", $negAccounts);
        }

        return [
            'sync_failures' => $syncFails,
            'duplicate_postings' => $dupPostings,
            'negative_amounts' => $negAmounts,
            'unbalanced_transfers' => $unbalancedTransfers,
            'negative_balance_accounts' => $negAccounts,
            'total_cash_bank_bdt' => $totalCashBank,
        ];
    }

    private function checkPoints(): array
    {
        $mismatches = 0;
        $negWallets = 0;
        $dupOrderDeductions = 0;

        if (Schema::hasTable('business_wallets') && Schema::hasTable('token_ledger')) {
            $mismatches = (int) (DB::select('
                SELECT COUNT(*) AS c
                FROM business_wallets bw
                LEFT JOIN (
                    SELECT business_id, SUM(amount) AS s
                    FROM token_ledger
                    GROUP BY business_id
                ) tl ON bw.business_id = tl.business_id
                WHERE bw.balance != COALESCE(tl.s, 0)
            ')[0]->c ?? 0);
            $negWallets = DB::table('business_wallets')->where('balance', '<', 0)->count();
            $dupOrderDeductions = count(DB::select('
                SELECT business_id, order_id, COUNT(*) AS c
                FROM token_ledger
                WHERE order_id IS NOT NULL AND amount < 0
                GROUP BY business_id, order_id
                HAVING COUNT(*) > 1
            '));
        }

        if ($mismatches > 0) {
            $this->flag('CRITICAL', 'points', 'WALLET_LEDGER_MISMATCH', "{$mismatches} shop wallet(s) do not match token_ledger sum.", $mismatches);
        }
        if ($negWallets > 0) {
            $this->flag('CRITICAL', 'points', 'NEGATIVE_WALLET', "{$negWallets} shop wallet(s) have negative balance.", $negWallets);
        }
        if ($dupOrderDeductions > 0) {
            $this->flag('CRITICAL', 'points', 'DUPLICATE_POINT_DEDUCTION', "{$dupOrderDeductions} order(s) deducted points more than once.", $dupOrderDeductions);
        }

        return [
            'wallet_ledger_mismatches' => $mismatches,
            'negative_wallets' => $negWallets,
            'duplicate_order_deductions' => $dupOrderDeductions,
        ];
    }

    private function checkOrdersAndStock(): array
    {
        $dupInvoices = 0;
        $badOrderMoney = 0;
        if (Schema::hasTable('orders')) {
            $dupInvoices = count(DB::select('
                SELECT business_id, invoice_no, COUNT(*) AS c
                FROM orders
                GROUP BY business_id, invoice_no
                HAVING COUNT(*) > 1
            '));
            $badOrderMoney = DB::table('orders')
                ->where(function ($q) {
                    $q->where('grand_total', '<', 0)
                        ->orWhere('advance', '<', 0)
                        ->orWhereRaw('advance > grand_total + 0.01');
                })
                ->count();
        }

        $negProducts = Schema::hasTable('products') ? DB::table('products')->where('stock_qty', '<', 0)->count() : 0;
        $overResProducts = Schema::hasTable('products')
            ? DB::table('products')->where(fn ($q) => $q->whereColumn('reserved_qty', '>', 'stock_qty')->orWhere('reserved_qty', '<', 0))->count()
            : 0;
        $negVariants = Schema::hasTable('product_variants') ? DB::table('product_variants')->where('stock_qty', '<', 0)->count() : 0;
        $overResVariants = Schema::hasTable('product_variants')
            ? DB::table('product_variants')->where(fn ($q) => $q->whereColumn('reserved_qty', '>', 'stock_qty')->orWhere('reserved_qty', '<', 0))->count()
            : 0;

        if ($dupInvoices > 0) {
            $this->flag('CRITICAL', 'orders_stock', 'DUPLICATE_INVOICE', "{$dupInvoices} duplicate invoice number(s) detected.", $dupInvoices);
        }
        if ($badOrderMoney > 0) {
            $this->flag('CRITICAL', 'orders_stock', 'INVALID_ORDER_MONEY', "{$badOrderMoney} order(s) have negative total/advance or advance > grand_total.", $badOrderMoney);
        }
        if ($negProducts > 0 || $negVariants > 0) {
            $tot = $negProducts + $negVariants;
            $this->flag('CRITICAL', 'orders_stock', 'NEGATIVE_STOCK', "{$tot} product/variant row(s) have negative stock_qty.", $tot);
        }
        if ($overResProducts > 0 || $overResVariants > 0) {
            $tot = $overResProducts + $overResVariants;
            $this->flag('CRITICAL', 'orders_stock', 'OVER_RESERVED_STOCK', "{$tot} product/variant row(s) have reserved_qty > stock_qty or < 0.", $tot);
        }

        return [
            'duplicate_invoices' => $dupInvoices,
            'invalid_order_money' => $badOrderMoney,
            'negative_product_stock' => $negProducts,
            'negative_variant_stock' => $negVariants,
            'over_reserved_products' => $overResProducts,
            'over_reserved_variants' => $overResVariants,
        ];
    }

    private function checkIntegrationsAndDelivery(): array
    {
        $since = now()->subDay();
        $wooFailing = 0;
        $wooFailedEvents = 0;
        if (Schema::hasTable('integration_connections')) {
            $wooFailing = DB::table('integration_connections')
                ->where(fn ($q) => $q->where('failure_count', '>', 0)->orWhereNotIn('status', ['active', 'disconnected', 'paused']))
                ->count();
        }
        if (Schema::hasTable('integration_events')) {
            $wooFailedEvents = DB::table('integration_events')
                ->where('created_at', '>=', $since)
                ->where('status', 'failed')
                ->count();
        }
        $courierFailed = Schema::hasTable('orders')
            ? DB::table('orders')->where('updated_at', '>=', $since)->where('booking_status', 'failed')->count()
            : 0;

        if ($wooFailing > 0) {
            $this->flag('WARN', 'integrations_delivery', 'WOO_CONNECTION_ERRORS', "{$wooFailing} WooCommerce/website connection(s) reporting failures.", $wooFailing);
        }
        if ($wooFailedEvents > 0) {
            $this->flag('WARN', 'integrations_delivery', 'WOO_FAILED_EVENTS_24H', "{$wooFailedEvents} failed integration webhook event(s) in last 24h.", $wooFailedEvents);
        }
        if ($courierFailed > 0) {
            $this->flag('WARN', 'integrations_delivery', 'COURIER_BOOKING_FAILED_24H', "{$courierFailed} courier booking(s) failed in last 24h.", $courierFailed);
        }

        return [
            'woo_failing_connections' => $wooFailing,
            'woo_failed_events_24h' => $wooFailedEvents,
            'courier_booking_failed_24h' => $courierFailed,
        ];
    }

    private function checkAiAndMessaging(bool $isProd): array
    {
        $since = now()->subDay();
        $heartbeat = Cache::get('ai:heartbeat:scheduler');
        $heartbeatAgeMin = null;
        if (is_string($heartbeat) && $heartbeat !== '') {
            try {
                $heartbeatAgeMin = (int) Carbon::parse($heartbeat)->diffInMinutes(now());
            } catch (\Throwable) {
                $heartbeatAgeMin = null;
            }
        }
        if ($isProd && ($heartbeatAgeMin === null || $heartbeatAgeMin > 5)) {
            $this->flag('CRITICAL', 'ai_messaging', 'SCHEDULER_HEARTBEAT_STALE', 'Scheduler heartbeat is missing or older than 5 minutes.', $heartbeatAgeMin ?? 999);
        }

        $forceLegacy = false;
        try {
            $forceLegacy = app(SellerAiSettingsService::class)->isForceLegacyAll();
        } catch (\Throwable) {
            $forceLegacy = false;
        }
        if ($forceLegacy) {
            $this->flag('WARN', 'ai_messaging', 'AI_FORCE_LEGACY_ON', 'Global AI force_legacy_all switch is ON.', 1);
        }

        $aiRuns24h = Schema::hasTable('ai_runs') ? DB::table('ai_runs')->where('created_at', '>=', $since)->count() : 0;
        $aiCostBdt24h = Schema::hasTable('ai_usage_logs') ? round((float) DB::table('ai_usage_logs')->where('created_at', '>=', $since)->sum('cost_bdt'), 2) : 0.0;
        // Only count real unrecovered errors (status='fallback' is a SUCCEEDED fallback call, not an error!).
        // Also exclude primary 'failed' rows that were immediately recovered by a 'fallback' row within 15s.
        $aiUsageErrors24h = 0;
        $aiUsageFallbacks24h = 0;
        if (Schema::hasTable('ai_usage_logs')) {
            $aiUsageFallbacks24h = DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->where('status', 'fallback')
                ->count();
            $failedRows = DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->whereIn('status', ['failed', 'error', 'unsafe_output'])
                ->get(['id', 'business_id', 'task_type', 'status', 'created_at']);
            $fallbackRows = DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->where('status', 'fallback')
                ->get(['business_id', 'task_type', 'created_at']);
            foreach ($failedRows as $fr) {
                $recovered = false;
                if ($fr->status === 'failed') {
                    $fTs = strtotime((string) $fr->created_at) ?: 0;
                    foreach ($fallbackRows as $fb) {
                        $fbTs = strtotime((string) $fb->created_at) ?: 0;
                        if ((int) $fb->business_id === (int) $fr->business_id
                            && (string) $fb->task_type === (string) $fr->task_type
                            && $fbTs >= $fTs && ($fbTs - $fTs) <= 20) {
                            $recovered = true;
                            break;
                        }
                    }
                }
                if (! $recovered) {
                    $aiUsageErrors24h++;
                }
            }
        }
        if ($aiUsageErrors24h > 0) {
            $sev = $aiUsageErrors24h >= 10 ? 'CRITICAL' : 'WARN';
            $this->flag($sev, 'ai_messaging', 'AI_LLM_ERRORS_24H', "{$aiUsageErrors24h} unrecovered AI LLM call error(s) in last 24h.", $aiUsageErrors24h);
        }

        $slaBreached = Schema::hasTable('handoffs')
            ? DB::table('handoffs')->whereNull('resolved_at')->whereNotNull('sla_due_at')->where('sla_due_at', '<', now())->count()
            : 0;
        if ($slaBreached > 0) {
            $this->flag('WARN', 'ai_messaging', 'HANDOFF_SLA_BREACHED', "{$slaBreached} open customer handoff(s) breached SLA.", $slaBreached);
        }

        $chErrors = Schema::hasTable('channel_connections')
            ? DB::table('channel_connections')->whereNull('disconnected_at')->whereNotNull('last_error')->where('last_error', '!=', '')->count()
            : 0;
        $waBad = Schema::hasTable('whatsapp_accounts')
            ? DB::table('whatsapp_accounts')->whereNull('disconnected_at')->whereNotNull('token_status')->where('token_status', '!=', 'valid')->count()
            : 0;
        if ($chErrors > 0) {
            $this->flag('WARN', 'ai_messaging', 'CHANNEL_CONNECTION_ERRORS', "{$chErrors} messaging channel connection(s) reporting errors.", $chErrors);
        }
        if ($waBad > 0) {
            $this->flag('WARN', 'ai_messaging', 'WHATSAPP_TOKEN_ISSUE', "{$waBad} WhatsApp account(s) have invalid/expired tokens.", $waBad);
        }

        $zernioWebhook = $this->checkZernioWebhookHealth();

        return [
            'scheduler_heartbeat' => $heartbeat,
            'scheduler_heartbeat_age_min' => $heartbeatAgeMin,
            'ai_force_legacy_all' => $forceLegacy,
            'ai_runs_24h' => $aiRuns24h,
            'ai_usage_errors_24h' => $aiUsageErrors24h,
            'ai_usage_fallbacks_24h' => $aiUsageFallbacks24h,
            'ai_cost_bdt_24h' => $aiCostBdt24h,
            'sla_breached_handoffs' => $slaBreached,
            'channel_errors' => $chErrors,
            'whatsapp_token_issues' => $waBad,
            'zernio_webhook' => $zernioWebhook,
        ];
    }

    /**
     * Step 4: Verify live Zernio production webhook health when Zernio is configured.
     * Never leaks API keys or webhook secrets.
     *
     * @return array<string, mixed>
     */
    private function checkZernioWebhookHealth(): array
    {
        try {
            $zernioSvc = app(\App\Services\ZernioService::class);
            if ($zernioSvc->apiKey() === null) {
                return ['configured' => false, 'healthy' => true, 'skipped' => 'api_key_not_set'];
            }

            $activeZernioCount = Schema::hasTable('channel_connections')
                ? DB::table('channel_connections')
                    ->where('channel', \App\Services\ZernioService::CHANNEL)
                    ->where('status', '!=', 'disconnected')
                    ->count()
                : 0;

            $wh = app(\App\Services\Zernio\ZernioWebhookManagerService::class)->status();
            $status = (int) ($wh['status'] ?? 0);
            $last = is_array($wh['last_delivery'] ?? null) ? $wh['last_delivery'] : null;
            $staleCount = count((array) ($wh['stale_webhooks'] ?? []));
            $issues = array_values((array) ($wh['issues'] ?? []));

            if (! ($wh['ok'] ?? false)) {
                if ($status === 401) {
                    $this->flag('CRITICAL', 'ai_messaging', 'ZERNIO_API_KEY_INVALID', 'Zernio API key rejected (HTTP 401). Replace key in Settings -> Meta App Webhook & Channels.', 1);
                } elseif (! empty($wh['permission_error'])) {
                    $sev = $activeZernioCount > 0 ? 'CRITICAL' : 'WARN';
                    $this->flag($sev, 'ai_messaging', 'ZERNIO_WEBHOOK_KEY_SCOPED', 'Zernio API key is profile-scoped (HTTP 403) and cannot manage production webhooks. Switch to an Account-wide Read & Write key.', 1);
                } else {
                    $this->flag('WARN', 'ai_messaging', 'ZERNIO_WEBHOOK_API_ERROR', (string) ($wh['error'] ?? "Zernio webhook API check failed (HTTP {$status})."), 1);
                }
            } elseif (! ($wh['healthy'] ?? false)) {
                $matched = $wh['webhook'] ?? null;
                $lastFailed = $last !== null && strtolower((string) ($last['status'] ?? '')) === 'failed';

                if ($matched === null || empty($matched['is_active'])) {
                    $sev = $activeZernioCount > 0 ? 'CRITICAL' : 'WARN';
                    $this->flag($sev, 'ai_messaging', 'ZERNIO_WEBHOOK_MISSING_OR_INACTIVE', 'Production Zernio webhook is missing or inactive for '.($wh['expected_url'] ?? 'production').'. Click Fix Webhook Now in Admin Settings.', 1);
                }
                if ($lastFailed) {
                    $code = $last['status_code'] ?? 'unknown';
                    $when = $last['created_at'] ?? '';
                    $sev = $activeZernioCount > 0 ? 'CRITICAL' : 'WARN';
                    $this->flag($sev, 'ai_messaging', 'ZERNIO_WEBHOOK_DELIVERY_FAILED', "Last Zernio webhook delivery failed (HTTP {$code}".($when ? " at {$when}" : '').').', 1);
                }
                if ($matched !== null && ! empty($matched['is_active']) && ! $lastFailed) {
                    $this->flag('WARN', 'ai_messaging', 'ZERNIO_WEBHOOK_MISCONFIGURED', implode(' ', $issues), max(1, count($issues)));
                }
            }

            return [
                'configured' => true,
                'ok' => (bool) ($wh['ok'] ?? false),
                'healthy' => (bool) ($wh['healthy'] ?? false),
                'http_status' => $status,
                'permission_error' => (bool) ($wh['permission_error'] ?? false),
                'expected_url' => (string) ($wh['expected_url'] ?? ''),
                'webhook_active' => (bool) ($wh['webhook']['is_active'] ?? false),
                'secret_synced' => (bool) ($wh['webhook']['secret_synced'] ?? false),
                'stale_webhooks' => $staleCount,
                'last_delivery_status' => $last['status'] ?? null,
                'last_delivery_code' => $last['status_code'] ?? null,
                'last_delivery_at' => $last['created_at'] ?? null,
                'active_linked_accounts' => $activeZernioCount,
                'issues' => $issues,
            ];
        } catch (\Throwable $e) {
            Log::warning('HealthMonitor Zernio webhook check failed: '.$e->getMessage());

            return ['configured' => true, 'ok' => false, 'healthy' => false, 'error' => 'exception'];
        }
    }

    private function checkCommsAndPbx(): array
    {
        $since24h = now()->subDay();
        $smsFailed = Schema::hasTable('sms_logs')
            ? DB::table('sms_logs')->where('created_at', '>=', $since24h)->where('status', 'failed')->count()
            : 0;
        if ($smsFailed >= 5) {
            $this->flag('WARN', 'comms_pbx', 'SMS_FAILURES_24H', "{$smsFailed} SMS send failure(s) in last 24h.", $smsFailed);
        }

        $pbxSeats = Schema::hasTable('pbx_seats') ? DB::table('pbx_seats')->where('business_id', '>', 0)->count() : 0;
        $pbxStuck = Schema::hasTable('call_logs')
            ? DB::table('call_logs')->whereIn('state', ['dialing', 'ringing', 'in_call'])->where('created_at', '<', now()->subHours(2))->count()
            : 0;
        if ($pbxStuck > 0) {
            $this->flag('WARN', 'comms_pbx', 'PBX_STUCK_CALLS', "{$pbxStuck} call(s) stuck active for over 2 hours.", $pbxStuck);
        }

        $pbxBackoff = Cache::has('pbx:maintain:bridge_backoff');
        // Call center / PBX is not live yet unless PBX_MONITOR_ALERT=true; keep all PBX code &
        // telemetry intact without raising noisy false WARN alerts while PBX is parked.
        if ($pbxSeats > 0 && $pbxBackoff && (bool) config('monitoring.pbx_alert_enabled', false)) {
            $this->flag('WARN', 'comms_pbx', 'PBX_BRIDGE_UNREACHABLE', 'PBX bridge is currently in cooldown (unreachable) while seats are active.', 1);
        }

        $mailErrors1h = $this->countRecentLogMatches(60, '/Symfony\\\\Component\\\\Mailer|Swift_Transport|SMTP|Connection could not be established with host|Failed to authenticate on SMTP/i');
        if ($mailErrors1h > 0) {
            $this->flag('CRITICAL', 'comms_pbx', 'MAIL_SMTP_ERRORS_1H', "{$mailErrors1h} email/SMTP delivery error(s) in the last 60 minutes.", $mailErrors1h);
        }

        return [
            'mail_mailer' => config('mail.default'),
            'mail_errors_1h' => $mailErrors1h,
            'sms_failed_24h' => $smsFailed,
            'pbx_active_seats' => $pbxSeats,
            'pbx_stuck_calls' => $pbxStuck,
            'pbx_bridge_backoff' => $pbxBackoff,
        ];
    }

    private function checkInfra(bool $isProd): array
    {
        $failedJobsCount = 0;
        $failedJobsSample = [];
        if (Schema::hasTable('failed_jobs')) {
            $failedJobsCount = DB::table('failed_jobs')->count();
            if ($failedJobsCount > 0) {
                $rows = DB::table('failed_jobs')->orderByDesc('id')->limit(5)->get(['id', 'queue', 'payload', 'exception', 'failed_at']);
                foreach ($rows as $r) {
                    $p = json_decode((string) $r->payload, true);
                    $failedJobsSample[] = [
                        'id' => $r->id,
                        'queue' => $r->queue,
                        'job' => $p['displayName'] ?? 'unknown',
                        'failed_at' => $r->failed_at,
                        'error' => mb_substr(strtok((string) $r->exception, "\n") ?: '', 0, 180),
                    ];
                }
                $this->flag('CRITICAL', 'infra', 'FAILED_JOBS_PRESENT', "{$failedJobsCount} failed queue job(s) in failed_jobs.", $failedJobsCount);
            }
        }

        $appErrors30m = $this->countRecentLogMatches(30, '/\.(ERROR|CRITICAL|EMERGENCY):/', '/Scheduled command .*monitor:health/');
        if ($appErrors30m > 0) {
            $sev = $appErrors30m >= 10 ? 'CRITICAL' : 'WARN';
            $this->flag($sev, 'infra', 'APP_LOG_ERRORS_30M', "{$appErrors30m} application ERROR/CRITICAL log entries in last 30 minutes.", $appErrors30m);
        }

        $diskTotal = @disk_total_space(base_path()) ?: 0;
        $diskFree = @disk_free_space(base_path()) ?: 0;
        $diskUsedPct = $diskTotal > 0 ? round((1 - ($diskFree / $diskTotal)) * 100, 1) : 0.0;
        $diskWarn = (int) config('monitoring.disk_warn_pct', 85);
        $diskCrit = (int) config('monitoring.disk_critical_pct', 93);
        if ($diskUsedPct >= $diskCrit) {
            $this->flag('CRITICAL', 'infra', 'DISK_CRITICAL', "Disk usage at {$diskUsedPct}% (>= {$diskCrit}%).", $diskUsedPct);
        } elseif ($diskUsedPct >= $diskWarn) {
            $this->flag('WARN', 'infra', 'DISK_HIGH', "Disk usage at {$diskUsedPct}% (>= {$diskWarn}%).", $diskUsedPct);
        }

        $backupDir = (string) config('monitoring.backup_dir', '/home/scalenow/backups');
        $backupAgeHours = null;
        $backupSizeBytes = null;
        $backupFile = null;
        if (is_dir($backupDir)) {
            $files = glob(rtrim($backupDir, '/\\').'/prod_db_*.sql.gz') ?: [];
            if ($files !== []) {
                usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
                $latest = $files[0];
                $backupFile = basename($latest);
                $backupSizeBytes = (int) @filesize($latest);
                $backupAgeHours = round((time() - (int) @filemtime($latest)) / 3600, 1);
            }
        }
        $maxAge = (int) config('monitoring.backup_max_age_hours', 26);
        if ($isProd && ($backupAgeHours === null || $backupAgeHours > $maxAge || ($backupSizeBytes ?? 0) < 1024)) {
            $this->flag('CRITICAL', 'infra', 'BACKUP_MISSING_OR_STALE', 'Latest production DB backup is missing, empty, or older than '.$maxAge.' hours.', $backupAgeHours ?? 999);
        }

        return [
            'failed_jobs' => $failedJobsCount,
            'failed_jobs_sample' => $failedJobsSample,
            'app_errors_30m' => $appErrors30m,
            'disk_used_pct' => $diskUsedPct,
            'disk_free_gb' => round($diskFree / 1073741824, 2),
            'latest_backup_file' => $backupFile,
            'latest_backup_age_hours' => $backupAgeHours,
            'latest_backup_size_kb' => $backupSizeBytes !== null ? round($backupSizeBytes / 1024, 1) : null,
        ];
    }

    /** Tail last 256 KB of laravel.log and count lines matching $pattern within the last $minutes. */
    private function countRecentLogMatches(int $minutes, string $pattern, ?string $ignorePattern = null): int
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path) || ! is_readable($path)) {
            return 0;
        }
        $size = (int) @filesize($path);
        if ($size <= 0) {
            return 0;
        }
        $readBytes = min($size, 262144);
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return 0;
        }
        if ($size > $readBytes) {
            fseek($fh, -$readBytes, SEEK_END);
        }
        $chunk = (string) fread($fh, $readBytes);
        fclose($fh);

        $cutoff = now()->subMinutes($minutes)->timestamp;
        $count = 0;
        foreach (preg_split('/\r?\n/', $chunk) as $line) {
            if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/', $line, $m)) {
                continue;
            }
            $ts = strtotime($m[1]);
            if ($ts === false || $ts < $cutoff) {
                continue;
            }
            if ($ignorePattern !== null && preg_match($ignorePattern, $line)) {
                continue;
            }
            if (preg_match($pattern, $line)) {
                $count++;
            }
        }

        return $count;
    }

    private function writeReportFiles(array $report): void
    {
        $logDir = storage_path('logs');
        if (! is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        $latestPath = $logDir.DIRECTORY_SEPARATOR.'health-latest.json';
        $tmpPath = $latestPath.'.tmp';
        @file_put_contents($tmpPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        @rename($tmpPath, $latestPath);

        if ($report['status'] !== 'OK') {
            $alertsPath = $logDir.DIRECTORY_SEPARATOR.'health-alerts.jsonl';
            $entry = [
                'checked_at' => $report['checked_at'],
                'checked_at_dhaka' => $report['checked_at_dhaka'],
                'status' => $report['status'],
                'alerts' => $report['alerts'],
            ];
            @file_put_contents(
                $alertsPath,
                json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
                FILE_APPEND | LOCK_EX
            );
        }
    }

    private function dispatchAlerts(array $report): array
    {
        $codes = collect($report['alerts'])->pluck('code')->sort()->values()->implode(',');
        $fingerprint = 'monitor:alert:'.sha1($report['status'].'|'.$codes);
        $cooldownMin = max(1, (int) config('monitoring.cooldown_minutes', 60));

        if (! Cache::add($fingerprint, now()->toIso8601String(), now()->addMinutes($cooldownMin))) {
            return ['sent' => false, 'reason' => 'cooldown_active'];
        }

        $delivered = ['email' => false, 'webhook' => false];

        $email = trim((string) config('monitoring.alert_email', ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                $lines = [
                    "Scalenow Bd Automated Health Alert [{$report['status']}]",
                    "Environment: {$report['env']} | Time (Dhaka): {$report['checked_at_dhaka']}",
                    "Critical: {$report['critical_count']} | Warnings: {$report['warn_count']}",
                    '',
                    'Detected Issues:',
                ];
                foreach ($report['alerts'] as $a) {
                    $lines[] = "- [{$a['severity']}] ({$a['module']}) {$a['code']}: {$a['message']}";
                }
                $lines[] = '';
                $lines[] = 'Full JSON report: storage/logs/health-latest.json';

                Mail::raw(implode("\n", $lines), function ($m) use ($email, $report) {
                    $m->to($email)->subject("[{$report['status']}] Scalenow Bd Health Alert ({$report['alert_count']} issue(s))");
                });
                $delivered['email'] = true;
            } catch (\Throwable $e) {
                Log::warning('Health monitor email alert failed: '.$e->getMessage());
            }
        }

        $webhookUrl = trim((string) config('monitoring.webhook_url', ''));
        if ($webhookUrl !== '' && filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            try {
                $body = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'ScalenowBd-HealthMonitor/1.0'];
                $secret = (string) config('monitoring.webhook_secret', '');
                if ($secret !== '') {
                    $headers['X-Monitor-Signature'] = hash_hmac('sha256', (string) $body, $secret);
                }
                $resp = Http::timeout(8)->withHeaders($headers)->withBody((string) $body, 'application/json')->post($webhookUrl);
                $delivered['webhook'] = $resp->successful();
            } catch (\Throwable $e) {
                Log::warning('Health monitor webhook alert failed: '.$e->getMessage());
            }
        }

        return ['sent' => $delivered['email'] || $delivered['webhook'], 'channels' => $delivered];
    }
}
