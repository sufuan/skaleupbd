<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('ai:process-pending')->everyMinute()->withoutOverlapping(5);
// cPanel-compatible continuous-minute queue worker: polls every 1s for 55s per cron minute
// instead of --stop-when-empty (which caused 50-68s idle waits between cron ticks).
Schedule::command('queue:work --max-time=55 --sleep=1 --tries=2 --timeout=90')->everyMinute()->withoutOverlapping(2);
Schedule::command('workinbox:run')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('pricing:expire-cycles')->daily();
Schedule::command('storefront:lapse-sweep')->daily()->withoutOverlapping(10);
Schedule::command('orders:auto-archive')->daily()->withoutOverlapping();
Schedule::command('growth:rollup')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('growth:tasks')->hourly()->withoutOverlapping(10);
Schedule::command('growth:reconcile')->daily()->withoutOverlapping(10);
Schedule::command('marketing:run')->everyFiveMinutes()->withoutOverlapping(10);
// Website integrations: retry outbound webhook deliveries, process
// parked WooCommerce inbound events, reconcile WooCommerce state.
// (The zip's integrations:prune-webhook-log line is intentionally not
// scheduled: that command class does not exist in the kit.)
Schedule::command('integrations:sweep-webhooks')->everyMinute()->withoutOverlapping();
Schedule::command('integrations:sweep-woo-inbound')->everyMinute()->withoutOverlapping();
Schedule::command('integrations:release-paused-external-orders')->everyMinute()->withoutOverlapping();
Schedule::command('integrations:reconcile-woo')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('pbx:maintain')->everyMinute()->withoutOverlapping();
// Courier delivery statuses: sellers never register webhook URLs or
// sync webhook secrets in a courier panel - this sweep pulls each
// in-flight parcel's live status from the courier's own API and
// applies it automatically (owner order 2026-12-10).
Schedule::command('courier:sync-statuses')->everyFifteenMinutes()->withoutOverlapping(10);
// Meta Ads refresh themselves (owner 2026-12-20): every connected shop
// whose data is older than 15 minutes syncs in the background, so the
// Ads pages are already current when opened and nobody presses Sync.
Schedule::command('ads:sync-meta')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('zernio:delete-expired-accounts')->daily()->withoutOverlapping();
Schedule::command('ai:purge-retention')->daily()->withoutOverlapping();
Schedule::command('ai:handoff-sla')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ai:silence-audit')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ai:process-followups')->everyMinute()->withoutOverlapping(5);
Schedule::command('whatsapp:health')->dailyAt('06:00')->withoutOverlapping();
Schedule::call(function () {
    \Illuminate\Support\Facades\Cache::put('ai:heartbeat:scheduler', now()->toDateTimeString(), now()->addHours(24));
})->everyMinute()->name('ai-scheduler-heartbeat');
Schedule::command('monitor:health --alert')->everyFifteenMinutes()->withoutOverlapping(5);

Artisan::command('growth:rollup', function () {
    $svc = app(\App\Services\InsightService::class);
    $ids = \App\Models\ConversationStage::distinct()->pluck('business_id');
    foreach ($ids as $biz) {
        $svc->rollup((int) $biz);
    }
    $this->comment('Sales Growth rollups: '.count($ids).' business(es)');
})->purpose('Recompute Sales Growth daily rollups (last 35 days) from the stage layer');

Artisan::command('growth:tasks', function () {
    $svc = app(\App\Services\InsightService::class);
    $ids = \App\Models\ConversationStage::distinct()->pluck('business_id');
    foreach ($ids as $biz) {
        $svc->generateTasks((int) $biz);
    }
    $this->comment('Sales Growth tasks: '.count($ids).' business(es)');
})->purpose('Generate today\'s Sales Growth action tasks (complaint, ready, interested)');

Artisan::command('growth:reconcile', function () {
    $svc = app(\App\Services\InsightService::class);
    $ids = \App\Models\ConversationStage::distinct()->pluck('business_id');
    $bad = 0;
    foreach ($ids as $biz) {
        if (! $svc->reconcile((int) $biz)['ok']) {
            $bad++;
        }
    }
    $this->comment('Sales Growth reconciliation: '.count($ids).' checked, '.$bad.' failed');
})->purpose('Independently re-derive Sales Growth counts from messages + orders and hide any that do not reconcile');

Artisan::command('growth:backfill {--business=}', function () {
    $svc = app(\App\Services\InsightService::class);
    $ids = $this->option('business')
        ? [(int) $this->option('business')]
        : \App\Models\Business::pluck('id')->all();
    foreach ($ids as $biz) {
        $stats = $svc->backfill((int) $biz);
        $this->comment('Backfill business '.$biz.': '.json_encode($stats));
    }
})->purpose('Derive Sales Growth stages for conversations that predate the stage layer (idempotent)');

Artisan::command('storefront:lapse-sweep', function () {
    $stats = app(\App\Services\StorefrontService::class)->lapseSweep();
    $this->comment('Storefront lapse sweep: '.json_encode($stats));
})->purpose('Unpublish storefronts whose points pack ended beyond the grace window');

Artisan::command('pricing:expire-cycles', function () {
    $stats = app(\App\Services\TokenService::class)->expireCycles();
    $this->comment('Pricing cycles: '.json_encode($stats));
})->purpose('Expire M19 monthly point buckets and yearly wallets whose time has run out');

Artisan::command('pbx:maintain', function () {
    $reaped = 0;
    $tick = ['queued' => 0, 'dialed' => 0];
    $synced = 0;
    $pulled = 0;
    $dirEntries = 0;

    // Skip remote bridge polling cleanly while Call Center has no active seats or
    // in-flight calls (no code removed; resumes automatically once a seat/call exists).
    $hasActiveSeats = \Illuminate\Support\Facades\Schema::hasTable('pbx_seats')
        && \App\Models\PbxSeat::where('business_id', '>', 0)->exists();
    $hasActiveCalls = \Illuminate\Support\Facades\Schema::hasTable('call_logs')
        && \App\Models\CallLog::active()->exists();

    if (! $hasActiveSeats && ! $hasActiveCalls) {
        $this->comment('PBX maintain: skipped (no active Call Center seats or calls)');

        return;
    }

    try {
        $reaped = app(\App\Services\Pbx\CallService::class)->reapStuck();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('PBX reaper failed: '.$e->getMessage());
    }
    try {
        $tick = app(\App\Services\Pbx\AutoCallService::class)->tick();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('PBX auto call tick failed: '.$e->getMessage());
    }

    // Circuit-breaker backoff when the remote PBX bridge is unreachable so the
    // scheduler never blocks for 10-20s every minute or floods laravel.log.
    if (\Illuminate\Support\Facades\Cache::has('pbx:maintain:bridge_backoff')) {
        $this->comment("PBX maintain: {$reaped} stuck call(s) closed, bridge sync in cooldown");

        return;
    }

    $bridgeFailed = false;
    try {
        $synced = app(\App\Services\Pbx\SeatService::class)->syncPending();
    } catch (\Throwable $e) {
        $bridgeFailed = true;
        if (\Illuminate\Support\Facades\Cache::add('pbx:maintain:warned', true, now()->addHour())) {
            \Illuminate\Support\Facades\Log::warning('PBX seat sync paused (bridge unreachable): '.$e->getMessage());
        }
    }
    if (! $bridgeFailed) {
        try {
            $pulled = app(\App\Services\Pbx\PbxSync::class)->pullEvents();
        } catch (\Throwable $e) {
            $bridgeFailed = true;
            if (\Illuminate\Support\Facades\Cache::add('pbx:maintain:warned', true, now()->addHour())) {
                \Illuminate\Support\Facades\Log::warning('PBX event pull paused (bridge unreachable): '.$e->getMessage());
            }
        }
    }
    if (! $bridgeFailed) {
        try {
            $dirEntries = app(\App\Services\Pbx\PbxSync::class)->pushDirectory();
        } catch (\Throwable $e) {
            $bridgeFailed = true;
            if (\Illuminate\Support\Facades\Cache::add('pbx:maintain:warned', true, now()->addHour())) {
                \Illuminate\Support\Facades\Log::warning('PBX directory sync paused (bridge unreachable): '.$e->getMessage());
            }
        }
    }
    if ($bridgeFailed) {
        \Illuminate\Support\Facades\Cache::put('pbx:maintain:bridge_backoff', now()->toDateTimeString(), now()->addMinutes(15));
    }

    $this->comment("PBX maintain: {$reaped} stuck call(s) closed, {$tick['queued']} queued, {$tick['dialed']} dialled, {$synced} seat(s) synced, {$pulled} event(s) pulled, {$dirEntries} directory entries");
})->purpose('Call Center engine upkeep: close stuck calls, run auto calls, sync browser-phone seats');

Artisan::command('orders:auto-archive', function () {
    $stats = app(\App\Services\OrderArchiveService::class)->sweep();
    $this->comment('Order auto-archive: '.json_encode($stats));
})->purpose('Archive Delivered orders past each shop\'s archive age (visibility only, money untouched)');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('marketing:run', function () {
    $stats = app(\App\Services\AutomationService::class)->runDue();
    $this->comment('Marketing automation: '.json_encode($stats));
})->purpose('Run due marketing automation SMS (reminders, win-back, post-return, back-in-stock)');

Artisan::command('workinbox:run', function () {
    $stats = app(\App\Services\WorkInboxService::class)->evaluateAll();
    $this->comment('Work Inbox: '.json_encode($stats));
})->purpose('Run the Work Inbox rules: create problem tasks, auto-close resolved ones, escalate overdue ones');

Artisan::command('ai:process-pending', function () {
    $ids = \App\Models\ChatMessage::where('direction', 'in')
        ->where('sender', 'customer')
        ->where('created_at', '>=', now()->subDay())
        ->where('created_at', '<=', now()->subSeconds(12))
        ->distinct()
        ->pluck('conversation_id');
    $dispatched = 0;
    foreach ($ids as $cid) {
        $conv = \App\Models\Conversation::find($cid);
        if (! $conv || $conv->ai_paused) {
            continue;
        }
        $biz = (int) $conv->business_id;
        $lastRunInbound = (int) (\App\Models\AiRun::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->whereIn('final_action', ['shadow', 'sent', 'draft', 'handoff', 'fallback', 'skipped', 'ignored'])
            ->max('inbound_message_id') ?? 0);
        if ($lastRunInbound > 0) {
            $lastHumanOut = (int) (\App\Models\ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'out')
                ->where('sender', '!=', 'ai')
                ->max('id') ?? 0);
            $afterId = max($lastRunInbound, $lastHumanOut);
        } else {
            $afterId = (int) (\App\Models\ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'out')
                ->max('id') ?? 0);
        }
        $latestInbound = (int) (\App\Models\ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->max('id') ?? 0);
        if ($latestInbound > $afterId) {
            \App\Jobs\Ai\RunAiPipelineJob::dispatch($conv->id, $latestInbound);
            $dispatched++;
        }
    }
    $this->comment('AI v2 pending sweep: '.$dispatched.' conversation(s) queued');
})->purpose('Safety net sweep: queue Unified AI v2 pipeline for any unprocessed customer message bursts');

Artisan::command('ai:process-followups', function () {
    $scheduler = app(\App\Services\Ai\FollowUp\FollowUpSchedulerService::class);
    $discovered = $scheduler->discoverInactiveConversations();
    $swept = $scheduler->sweepDue();
    $this->comment('AI follow-ups: '.json_encode(['discovered' => $discovered, 'swept' => $swept]));
})->purpose('Discover qualifying inactive conversations for opted-in sellers and dispatch due AI follow-up jobs');

Artisan::command('ads:sync-meta', function () {
    $svc = app(\App\Services\MetaAdsService::class);
    $done = 0;
    foreach ($svc->connectedBusinessIds() as $biz) {
        try {
            if ($svc->syncIfStale((int) $biz)['synced']) {
                $done++;
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Meta Ads auto-sync failed for business '.$biz.': '.$e->getMessage());
        }
    }
    $this->comment('Meta Ads auto-sync: '.$done.' shop(s) refreshed');
})->purpose('Refresh connected Meta ad accounts whose data is older than 15 minutes');
