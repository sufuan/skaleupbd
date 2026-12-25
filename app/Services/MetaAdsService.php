<?php
namespace App\Services;
use App\Models\AdCampaign;
use App\Models\FinanceAccount;
use App\Models\FinanceAdSpendSnapshot;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Support\DecimalMoney;
use App\Support\DhakaTime;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Per-seller Ads (owner 2026-12-15): Meta via the seller's own token
 *  (no BM verification on our side), TikTok/Google advertiser connect,
 *  recorded spend in Finance expenses (category "Ad"), profit computed
 *  from real orders minus real spend. Tokens encrypted in settings. */
class MetaAdsService {
    /** Canonical names the design keys its breakdown by (TikTok, not Tiktok). */
    private const PLATFORMS = ['meta' => 'Meta', 'tiktok' => 'TikTok', 'google' => 'Google', 'other' => 'Other'];
    public function __construct(private readonly SettingsService $s, private readonly FinanceService $fin) {}

    public function config(int $biz): array {
        return [
            'ad_account_id' => (string) $this->s->get("meta_ads.{$biz}.account", ''),
            'connected' => (string) $this->s->get("meta_ads.{$biz}.token_enc", '') !== '',
            'name' => (string) $this->s->get("meta_ads.{$biz}.name", ''),
            'currency' => (string) $this->s->get("meta_ads.{$biz}.currency", ''),
            'billed_to' => (string) $this->s->get("meta_ads.{$biz}.billed_to", ''),
            'usd_rate' => (float) $this->s->get("meta_ads.{$biz}.usd_rate", 120),
            'active' => (bool) $this->s->get("meta_ads.{$biz}.active", true),
            // Owner 2026-12-21: synced Meta spend enters Finance only if
            // THIS seller turns it on. Default off - Ads pages only.
            'finance_sync' => (bool) $this->s->get("meta_ads.{$biz}.finance_sync", false),
            'last_sync' => $this->s->get("meta_ads.{$biz}.last_sync"),
            'account_extra' => $this->s->get("meta_ads.{$biz}.account_extra"),
            'insights' => $this->s->get("meta_ads.{$biz}.insights"),
        ];
    }
    /** One Graph GET; a network failure is an honest error, never a 500.
     *  @return array{0:?\Illuminate\Http\Client\Response,1:?string} */
    private function graph(string $url, array $query): array {
        try { return [Http::timeout(15)->get($url, $query), null]; }
        catch (\Throwable $e) {
            Log::warning('MetaAdsService graph request failed', [
                'endpoint' => parse_url($url, PHP_URL_PATH) ?: $url,
                'error' => $e->getMessage(),
            ]);
            return [null, 'Meta could not be reached. Check the connection and try again.'];
        }
    }
    /** Token-only connect (owner 2026-12-20): the seller pastes ONLY the
     *  token, Meta itself says which ad accounts it can read, the seller
     *  picks one. Read-only Graph call; the token is never saved, logged
     *  or returned here - saving happens in connect() after the pick. */
    public function listAdAccounts(string $token): array {
        $token = trim($token);
        if ($token === '') return ['ok' => false, 'error' => 'Paste your Meta access token first.'];
        [$r, $net] = $this->graph('https://graph.facebook.com/v21.0/me/adaccounts',
            ['fields' => 'id,name,account_status,currency', 'limit' => 100, 'access_token' => $token]);
        if (!$r) return ['ok' => false, 'error' => $net];
        if (!$r->successful()) {
            $code = (int) $r->json('error.code');
            $msg = (string) ($r->json('error.message') ?? '');
            // 190 = invalid/expired token; 10/200/3 = the token works but
            // was not given ads permission. Say which, in plain words.
            $plain = match (true) {
                $code === 190 => 'This token is not valid, or it has expired. Make a new token with ads_read permission and paste that.',
                in_array($code, [3, 10, 200, 294], true) => 'This token works, but it does not have permission to read ads. Make the token again with ads_read permission and give it access to your ad account.',
                default => 'Meta refused this token.' . ($msg !== '' ? ' Meta said: ' . $msg : ''),
            };
            return ['ok' => false, 'error' => $plain];
        }
        $accounts = collect($r->json('data') ?? [])
            ->filter(fn ($a) => !empty($a['id']))
            ->map(fn ($a) => ['id' => (string) $a['id'],
                'name' => (string) ($a['name'] ?? $a['id']),
                'currency' => (string) ($a['currency'] ?? ''),
                'account_status' => isset($a['account_status']) ? (int) $a['account_status'] : null])
            ->values()->all();
        if ($accounts === []) {
            return ['ok' => false, 'error' => 'This token is valid, but no ad account is attached to it. In Business Settings, give the system user (or your app) access to your ad account, then try again.'];
        }
        return ['ok' => true, 'accounts' => $accounts];
    }
    /** Automatic refresh (owner 2026-12-20: nobody should have to press
     *  Sync). Data older than 15 minutes is stale; a failed attempt is
     *  not retried for 5 minutes, so a broken token never hammers Meta.
     *  Meta's own insights update roughly every 15 minutes, so faster
     *  polling would only spend rate limit. */
    public function syncStale(int $biz): bool {
        if (!$this->config($biz)['connected']) return false;
        $at = (int) $this->s->get("meta_ads.{$biz}.last_sync_at", 0);
        if ($at > 0 && $at > time() - 900) return false;
        $attempt = (int) $this->s->get("meta_ads.{$biz}.last_sync_attempt_at", 0);
        return $attempt <= time() - 300;
    }
    /** Sync only when stale, one sync per shop at a time. Called in the
     *  background after a page has already rendered from cache, and by
     *  the scheduler - a slow Meta never hangs a page. */
    public function syncIfStale(int $biz): array {
        if (!$this->syncStale($biz)) return ['synced' => false];
        $lock = \Illuminate\Support\Facades\Cache::lock("meta_ads_sync_{$biz}", 120);
        if (!$lock->acquire()) return ['synced' => false];
        try {
            $res = $this->dashboard($biz);
            return ['synced' => empty($res['error']), 'error' => $res['error'] ?? null];
        } finally { $lock->release(); }
    }
    /** Every shop with a saved Meta token (the scheduler sweep). */
    public function connectedBusinessIds(): array {
        return \App\Models\Setting::where('key', 'like', 'meta_ads.%.token_enc')->pluck('key')
            ->map(fn ($k) => (int) explode('.', (string) $k)[1])
            ->filter(fn ($id) => $id > 0 && $this->config($id)['connected'])
            ->unique()->values()->all();
    }
    public function connect(int $biz, string $account, string $token, $actor): array {
        $digits = preg_replace('/\D/', '', $account);
        $token = trim($token);
        if ($digits === '' || $token === '') return ['ok' => false, 'error' => 'Enter the numeric ad account ID and the access token.'];
        $account = 'act_' . $digits;
        [$r, $net] = $this->graph("https://graph.facebook.com/v21.0/{$account}",
            ['fields' => 'name,currency,account_status', 'access_token' => $token]);
        if (!$r) return ['ok' => false, 'error' => $net . ' Nothing was saved.'];
        if (!$r->successful()) return ['ok' => false, 'error' => 'Meta refused this token, so nothing was saved. Meta said: '
            . ($r->json('error.message') ?? 'this token cannot read that ad account.')
            . ' Check the ad account ID and that the token has ads_read permission and is not expired.'];
        // A DIFFERENT account must never inherit the old account's synced
        // campaigns/insights as if they were its own; a token refresh for
        // the same account keeps them.
        if ((string) $this->s->get("meta_ads.{$biz}.account", '') !== $account) {
            foreach (['insights', 'insights_days', 'insights_daily', 'last_sync', 'last_sync_at', 'last_sync_attempt_at', 'account_extra'] as $f) $this->s->set("meta_ads.{$biz}.{$f}", '');
            if (Schema::hasTable('ad_campaigns')) AdCampaign::where('business_id', $biz)->where('platform', 'meta')->delete();
        }
        $this->s->setLogged("meta_ads.{$biz}.account", $account, $actor);
        $this->s->setLogged("meta_ads.{$biz}.token_enc", MetaGraphService::encrypt($token), $actor);
        $this->s->setLogged("meta_ads.{$biz}.name", (string) $r->json('name'), $actor);
        $this->s->setLogged("meta_ads.{$biz}.currency", (string) $r->json('currency'), $actor);
        $this->s->setLogged("meta_ads.{$biz}.active", true, $actor);
        return ['ok' => true, 'name' => $r->json('name')];
    }
    public function disconnect(int $biz, $actor): void {
        // The design promises "Synced history stays, but automatic syncing
        // will stop": campaigns, currency (so their taka values still read
        // right) and last-sync stay; the token, account and the spend
        // insights that fed the totals go, so nothing keeps counting.
        foreach (['token_enc', 'account', 'name', 'insights', 'insights_days', 'insights_daily', 'last_sync_at', 'last_sync_attempt_at', 'account_extra'] as $f) {
            $this->s->setLogged("meta_ads.{$biz}.{$f}", '', $actor);
        }
    }
    public function saveOptions(int $biz, array $d, $actor): void {
        if (($d['usd_rate'] ?? null) !== null) $this->s->setLogged("meta_ads.{$biz}.usd_rate", max(1, (float) $d['usd_rate']), $actor);
        if (($d['active'] ?? null) !== null) $this->s->setLogged("meta_ads.{$biz}.active", (bool) $d['active'], $actor);
        if (($d['finance_sync'] ?? null) !== null) $this->s->setLogged("meta_ads.{$biz}.finance_sync", (bool) $d['finance_sync'], $actor);
        // billed_to arrives null when the seller clears the field (empty
        // strings become null) - key presence is the signal, or it could
        // never be cleared. The dashboard options form does not send it.
        if (array_key_exists('billed_to', $d)) $this->s->setLogged("meta_ads.{$biz}.billed_to", trim((string) $d['billed_to']), $actor);
    }
    /** Synced Meta spend in taka for a Dhaka date window, for Finance
     *  (owner 2026-12-21, seller's own choice). Derived from the daily
     *  insights cache every sync overwrites - never ledger rows - so a
     *  re-sync can never double-count, the seller's own USD rate always
     *  applies to the same raw dollars, and switching it off removes
     *  the effect cleanly with nothing to void. Zero unless this shop
     *  turned it on, is connected and active. Daily rows only: an old
     *  undated cache cannot be dated honestly, the next sync fills it. */
    public function syncedSpendBetween(int $biz, string $fromDate, string $toDate): float {
        $cfg = $this->config($biz);
        if (!$cfg['finance_sync'] || !$cfg['active']) return 0.0;

        $total = '0.00';
        $coveredDates = [];
        if (Schema::hasTable('finance_ad_spend_snapshots')) {
            $snaps = FinanceAdSpendSnapshot::where('business_id', $biz)
                ->where('platform', 'meta')
                ->whereDate('spend_date', '>=', $fromDate)
                ->whereDate('spend_date', '<=', $toDate)
                ->get();
            foreach ($snaps as $snap) {
                $dKey = $snap->spend_date->toDateString();
                $coveredDates[$dKey] = true;
                $total = DecimalMoney::add($total, (string) $snap->bdt_amount, 2);
            }
        }

        if ($cfg['connected']) {
            $daily = $this->s->get("meta_ads.{$biz}.insights_daily");
            if (is_array($daily)) {
                $rate = strtoupper((string) $cfg['currency']) === 'USD' ? (float) $cfg['usd_rate'] : 1.0;
                $raw = 0.0;
                foreach ($daily as $date => $amount) {
                    $dKey = (string) $date;
                    if ($dKey >= $fromDate && $dKey <= $toDate && ! isset($coveredDates[$dKey])) {
                        $raw += (float) $amount;
                    }
                }
                if ($raw > 0) {
                    $total = DecimalMoney::add($total, DecimalMoney::normalize($raw * $rate, 2), 2);
                }
            }
        }

        return (float) $total;
    }
    public function testConnection(int $biz): array {
        $cfg = $this->config($biz);
        if (!$cfg['connected']) return ['ok' => false, 'error' => 'No Meta ad account is connected yet.'];
        $token = MetaGraphService::decrypt((string) $this->s->get("meta_ads.{$biz}.token_enc"));
        [$r, $net] = $this->graph("https://graph.facebook.com/v21.0/{$cfg['ad_account_id']}",
            ['fields' => 'name,currency,account_status', 'access_token' => $token]);
        if (!$r) return ['ok' => false, 'error' => $net];
        if (!$r->successful()) return ['ok' => false, 'error' => $r->json('error.message') ?? 'Meta refused the saved token.'];
        return ['ok' => true, 'name' => $r->json('name'), 'currency' => $r->json('currency'),
            'account_status' => $r->json('account_status')];
    }
    /** Live pull from Meta; caches campaigns + insights for the pages.
     *  Campaign rows carry their own last-30-day spend/impressions/clicks
     *  (the table used to show 0 forever - they were never fetched), and
     *  account insights come back daily over 90 days so the 7/30/90 filter
     *  shows that period's real spend, not one 30-day number relabelled.
     *  A failed half never overwrites the last good cache or reads as success. */
    public function dashboard(int $biz): array {
        $cfg = $this->config($biz);
        if (!$cfg['connected']) return ['connected' => false, 'campaigns' => [], 'insights' => null] + $cfg;
        $this->s->set("meta_ads.{$biz}.last_sync_attempt_at", time());
        $token = MetaGraphService::decrypt((string) $this->s->get("meta_ads.{$biz}.token_enc"));
        $base = "https://graph.facebook.com/v21.0/{$cfg['ad_account_id']}";
        [$c, $net] = $this->graph("{$base}/campaigns", ['fields' => 'name,status,objective,daily_budget,insights.date_preset(last_30d){spend,impressions,clicks}', 'limit' => 50, 'access_token' => $token]);
        if (!$c || !$c->successful()) {
            return ['connected' => true, 'campaigns' => $this->cachedCampaigns($biz),
                'error' => $net ?? ($c->json('error.message') ?? 'Meta error')] + $this->config($biz);
        }
        $campaigns = $c->json('data') ?? [];
        if (Schema::hasTable('ad_campaigns')) {
            foreach ($campaigns as $row) {
                if (empty($row['id'])) continue;
                $ins = $row['insights']['data'][0] ?? [];
                AdCampaign::updateOrCreate(
                    ['business_id' => $biz, 'platform' => 'meta', 'external_id' => (string) $row['id']],
                    ['name' => $row['name'] ?? null, 'status' => $row['status'] ?? null,
                     'objective' => $row['objective'] ?? null,
                     'daily_budget' => isset($row['daily_budget']) ? ((float) $row['daily_budget'] / 100) : null,
                     'spend' => round((float) ($ins['spend'] ?? 0), 2),
                     'impressions' => (int) ($ins['impressions'] ?? 0),
                     'clicks' => (int) ($ins['clicks'] ?? 0),
                     'last_synced_at' => now()]);
            }
        }
        [$i, $netI] = $this->graph("{$base}/insights", ['fields' => 'spend,impressions,clicks,actions', 'date_preset' => 'last_90d', 'time_increment' => 1, 'access_token' => $token]);
        if (!$i || !$i->successful()) {
            return ['connected' => true, 'campaigns' => $campaigns,
                'error' => 'Campaigns synced, but Meta refused the spend insights: '
                    . ($netI ?? ($i->json('error.message') ?? 'Meta error'))] + $this->config($biz);
        }
        $rawRows = $i->json('data') ?? [];
        $byDays = $this->insightsByDays($rawRows);
        $daily = [];
        foreach ($rawRows as $row) {
            if (! empty($row['date_start'])) {
                $dKey = (string) $row['date_start'];
                $daily[$dKey] = round(($daily[$dKey] ?? 0.0) + (float) ($row['spend'] ?? 0), 2);
            }
        }
        $this->s->set("meta_ads.{$biz}.insights_daily", $daily);
        // Step 2.6: Persist daily snapshots with a locked per-day FX rate so past months
        // never rewrite when today's USD rate changes and >90d data is preserved permanently.
        if (Schema::hasTable('finance_ad_spend_snapshots') && $daily !== []) {
            $rate = strtoupper((string) $cfg['currency']) === 'USD' ? (float) $cfg['usd_rate'] : 1.0;
            $today = DhakaTime::today();
            foreach ($daily as $dKey => $rawSpend) {
                $existing = FinanceAdSpendSnapshot::where('business_id', $biz)
                    ->where('platform', 'meta')
                    ->whereDate('spend_date', $dKey)
                    ->first();
                if (! $existing) {
                    FinanceAdSpendSnapshot::create([
                        'business_id' => $biz,
                        'platform' => 'meta',
                        'spend_date' => $dKey,
                        'usd_amount' => round((float) $rawSpend, 4),
                        'fx_rate_bdt' => round($rate, 4),
                        'bdt_amount' => round((float) $rawSpend * $rate, 2),
                    ]);
                } else {
                    // Past days keep their locked fx_rate_bdt; today uses current rate.
                    $lockedRate = $dKey < $today ? (float) $existing->fx_rate_bdt : $rate;
                    $existing->update([
                        'usd_amount' => round((float) $rawSpend, 4),
                        'fx_rate_bdt' => round($lockedRate, 4),
                        'bdt_amount' => round((float) $rawSpend * $lockedRate, 2),
                    ]);
                }
            }
        }
        $this->s->set("meta_ads.{$biz}.insights_days", $byDays);
        $this->s->set("meta_ads.{$biz}.insights", $byDays[30]);
        $this->s->set("meta_ads.{$biz}.last_sync", now('Asia/Dhaka')->format('d M Y, h:i A'));
        $this->s->set("meta_ads.{$biz}.last_sync_at", time());
        // Balance / lifetime spend / spend cap / account status, best
        // effort: a refusal here never fails a sync that already worked.
        // Meta reports these in the currency's minor unit (cents/paisa).
        [$x] = $this->graph($base, ['fields' => 'balance,amount_spent,spend_cap,account_status', 'access_token' => $token]);
        if ($x && $x->successful()) {
            $minor = fn ($k) => $x->json($k) === null ? null : round((float) $x->json($k) / 100, 2);
            $this->s->set("meta_ads.{$biz}.account_extra", [
                'balance' => $minor('balance'), 'amount_spent' => $minor('amount_spent'),
                'spend_cap' => $minor('spend_cap'),
                'account_status' => $x->json('account_status') === null ? null : (int) $x->json('account_status')]);
        }
        return ['connected' => true, 'ad_account_id' => $cfg['ad_account_id'],
            'campaigns' => $campaigns, 'insights' => $byDays[30], 'error' => null] + $this->config($biz);
    }
    /** Daily insight rows folded into the design's 7/30/90 windows, ending
     *  on the last day Meta reported. An undated row (never in a real daily
     *  reply) counts as the 30-day figure only. */
    private function insightsByDays(array $rows): array {
        $dated = collect($rows)->filter(fn ($r) => !empty($r['date_start']));
        // Meta-reported results from the same daily rows: 'purchase' is
        // Meta's own aggregated purchase action (summing the pixel and
        // app variants too would double-count), plus conversations the
        // ads started - the result most F-commerce sellers actually buy.
        $act = fn ($rs, $type) => (int) round(collect($rs)->sum(fn ($r) => collect($r['actions'] ?? [])
            ->where('action_type', $type)->sum(fn ($a) => (float) ($a['value'] ?? 0))));
        $sum = fn ($rs) => ['spend' => round(collect($rs)->sum(fn ($r) => (float) ($r['spend'] ?? 0)), 2),
            'impressions' => (int) collect($rs)->sum(fn ($r) => (int) ($r['impressions'] ?? 0)),
            'clicks' => (int) collect($rs)->sum(fn ($r) => (int) ($r['clicks'] ?? 0)),
            'purchases' => $act($rs, 'purchase'),
            'messages' => $act($rs, 'onsite_conversion.messaging_conversation_started_7d')];
        if ($dated->isEmpty()) {
            $zero = ['spend' => 0.0, 'impressions' => 0, 'clicks' => 0, 'purchases' => 0, 'messages' => 0];
            $only = $rows ? $sum($rows) : $zero;
            return [7 => $zero, 30 => $only, 90 => $zero];
        }
        $last = $dated->max('date_start');
        $out = [];
        foreach ([7, 30, 90] as $d) {
            $from = \Illuminate\Support\Carbon::parse($last)->subDays($d - 1)->toDateString();
            $out[$d] = $sum($dated->filter(fn ($r) => $r['date_start'] >= $from && $r['date_start'] <= $last));
        }
        return $out;
    }
    /** The stored insights for one design window (old caches only ever held
     *  the 30-day figure, so they answer 30 until the next sync). */
    private function insightsFor(int $biz, array $cfg, int $days): array {
        $by = $this->s->get("meta_ads.{$biz}.insights_days");
        if (is_array($by) && is_array($by[$days] ?? $by[(string) $days] ?? null)) return $by[$days] ?? $by[(string) $days];
        return $days === 30 && is_array($cfg['insights']) ? $cfg['insights'] : [];
    }
    public function cachedCampaigns(int $biz): array {
        if (!Schema::hasTable('ad_campaigns')) return [];
        // The design prints budget/spend in taka; Meta stored them in the
        // account currency, so a USD account read $5 as 5 taka.
        $cfg = $this->config($biz);
        $rate = strtoupper($cfg['currency']) === 'USD' ? $cfg['usd_rate'] : 1.0;
        return AdCampaign::where('business_id', $biz)->where('platform', 'meta')
            ->orderBy('name')->get()
            ->map(fn ($c) => ['id' => $c->external_id, 'name' => $c->name, 'status' => $c->status,
                'objective' => $c->objective,
                'daily_budget' => $c->daily_budget !== null ? round((float) $c->daily_budget * $rate, 2) : null,
                'spend' => round((float) $c->spend * $rate, 2),
                'impressions' => (int) $c->impressions, 'clicks' => (int) $c->clicks])->all();
    }

    // ---- TikTok / Google advertiser connect (stored honestly; no fake sync) ----
    public function platformConfig(int $biz, string $p): array {
        return ['platform' => $p,
            'advertiser_id' => (string) $this->s->get("ads.{$biz}.{$p}.advertiser_id", ''),
            'connected' => (string) $this->s->get("ads.{$biz}.{$p}.token_enc", '') !== '',
            'name' => (string) $this->s->get("ads.{$biz}.{$p}.name", '')];
    }
    public function platformConnect(int $biz, string $p, string $id, string $token, ?string $name, $actor): void {
        $this->s->setLogged("ads.{$biz}.{$p}.advertiser_id", trim($id), $actor);
        // Blank token = keep the saved one (the design's masked form says so).
        if (trim($token) !== '') $this->s->setLogged("ads.{$biz}.{$p}.token_enc", MetaGraphService::encrypt(trim($token)), $actor);
        $this->s->setLogged("ads.{$biz}.{$p}.name", trim((string) $name), $actor);
    }
    public function platformDisconnect(int $biz, string $p, $actor): void {
        foreach (['advertiser_id', 'token_enc', 'name'] as $f) $this->s->setLogged("ads.{$biz}.{$p}.{$f}", '', $actor);
    }

    // ---- Recorded spend: real Finance expenses, category "Ad" ----
    private function adCategory(int $biz): FinanceCategory {
        $this->fin->ensureCategories($biz);
        return FinanceCategory::firstOrCreate(
            ['business_id' => $biz, 'name' => 'Ad', 'kind' => 'expense'], ['sort' => 0]);
    }
    public function recordSpend(int $biz, array $d, $actor): FinanceTransaction {
        $account = !empty($d['account_id'])
            ? (FinanceAccount::where('business_id', $biz)->where('active', true)->find($d['account_id'])
                ?? throw new \RuntimeException('That account is inactive or does not belong to this shop.'))
            : (FinanceAccount::where('business_id', $biz)->where('active', true)->orderBy('sort')->first()
                ?? FinanceAccount::create(['business_id' => $biz, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0]));
        $platform = self::PLATFORMS[strtolower((string) ($d['platform'] ?? 'Meta'))] ?? 'Other';
        $note = trim($platform . ' ad spend' . (!empty($d['campaign']) ? ' - ' . $d['campaign'] : '')
            . (!empty($d['note']) ? ' · ' . $d['note'] : ''));
        return $this->fin->post($biz, [
            'account_id' => $account->id, 'direction' => 'out', 'type' => 'expense',
            'amount' => $d['amount'], 'category_id' => $this->adCategory($biz)->id,
            'note' => $note, 'source' => 'ads', 'ref_type' => 'ad_spend:' . strtolower($platform),
            'txn_date' => DhakaTime::date($d['txn_date'] ?? null),
            'idempotency_key' => ! empty($d['idempotency_key']) ? trim((string) $d['idempotency_key']) : null,
        ], $actor);
    }
    public function spendRows(int $biz, int $days = 30, ?int $limit = 200): array {
        $from = now('Asia/Dhaka')->subDays($days - 1)->toDateString();
        return FinanceTransaction::where('business_id', $biz)->where('type', 'expense')
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->whereHas('category', fn ($q) => $q->where('name', 'Ad'))
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', now('Asia/Dhaka')->toDateString())
            ->with(['account', 'creator'])->latest('txn_date')->latest('id')
            ->when($limit, fn ($q) => $q->limit($limit))->get()
            ->map(fn ($t) => ['id' => $t->id, 'date' => $t->txn_date->toDateString(),
                'amount' => (float) $t->amount, 'note' => $t->note, 'source' => $t->source,
                'platform' => str_starts_with((string) $t->ref_type, 'ad_spend:')
                    ? (self::PLATFORMS[substr($t->ref_type, 9)] ?? 'Other') : 'Recorded',
                'account' => $t->account?->name, 'by' => $t->creator?->name])->all();
    }
    /** Hand-recorded Ad expenses for a window, straight from the ledger -
     *  never the sum of the capped display list. */
    public function recordedSpend(int $biz, int $days = 30, ?string $platform = null): float {
        return round((float) FinanceTransaction::where('business_id', $biz)->where('type', 'expense')
            ->whereNull('voided_at')->whereNull('reversal_of')
            // A platform page counts only the spend written in under that
            // platform; Other / unmarked hand entries live on the overall
            // dashboard only, never on a page they do not belong to.
            ->when($platform !== null, fn ($q) => $q->where('ref_type', 'ad_spend:' . $platform))
            ->whereHas('category', fn ($q) => $q->where('name', 'Ad'))
            ->whereDate('txn_date', '>=', now('Asia/Dhaka')->subDays($days - 1)->toDateString())
            ->whereDate('txn_date', '<=', now('Asia/Dhaka')->toDateString())->sum('amount'), 2);
    }
    public function voidSpend(int $biz, int $id, $actor): bool {
        $t = FinanceTransaction::where('business_id', $biz)->where('source', 'ads')->find($id);
        if (!$t || $t->voided_at || $t->reversal_of) return false;
        $this->fin->void($t, $actor, allowSystem: true);
        return true;
    }
    public function accounts(int $biz): array {
        return FinanceAccount::where('business_id', $biz)->where('active', true)->orderBy('sort')
            ->get(['id', 'name', 'type'])->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'type' => $a->type])->all();
    }

    // ---- Numbers: orders from ads, spend, ROAS, adjusted profit ----
    /** Delivery COST of a delivered order: the courier's committed
     *  rate-card charge, the same definition Finance prices - never
     *  the delivery charge billed to the customer. Charging 80 while
     *  the courier takes 60 earns the seller 20; subtracting the 80
     *  here erased it and put Ads profit behind the P&L on every such
     *  parcel (money cycle 2026-12-21). */
    private function deliveryCost(Order $o): float {
        return app(SettlementService::class)->committedCharge($o);
    }
    private function adOrders(int $biz, int $days) {
        $from = now('Asia/Dhaka')->subDays($days - 1)->startOfDay()->setTimezone('UTC');
        return Order::where('business_id', $biz)->where('is_history', false)
            ->where('status', 'Delivered')
            ->where('created_at', '>=', $from)
            ->where(function ($q) {
                // IG is the code chat orders actually carry; utm arrives in
                // whatever case the seller typed into the ad link.
                $q->whereIn('source', ['FB', 'INSTAGRAM', 'IG', 'TIKTOK'])
                  ->orWhere(fn ($w) => $w->whereNotNull('fbclid')->where('fbclid', '!=', ''))
                  ->orWhereRaw("lower(coalesce(utm_source, '')) in ('facebook','meta','instagram','tiktok','google')");
            });
    }
    /** Which ad platform an order belongs to - one platform, or none.
     *  Owner 2026-12-20: "Orders from Ads 4" printed identically on the
     *  Meta, TikTok and Google pages, because every page got the overall
     *  summary. A platform page now shows only its own orders, and an
     *  order is never counted on two pages: the utm_source captured from
     *  the ad link itself wins (it is the seller's own tag on the link
     *  the customer clicked), then a Facebook click id, then the order
     *  source code chat / manual orders carry. An utm_source naming no
     *  known ad platform (a YouTube link, a newsletter) is unattributed
     *  here - it still counts in the overall dashboard, and is never
     *  guessed onto Meta just because the order source says FB. */
    private function orderPlatform(Order $o): ?string {
        $utm = mb_strtolower(trim((string) $o->utm_source));
        if ($utm !== '') {
            return ['facebook' => 'meta', 'meta' => 'meta', 'instagram' => 'meta',
                'fb' => 'meta', 'ig' => 'meta',
                'tiktok' => 'tiktok', 'google' => 'google'][$utm] ?? null;
        }
        if (trim((string) $o->fbclid) !== '') return 'meta';
        return ['FB' => 'meta', 'IG' => 'meta', 'INSTAGRAM' => 'meta',
            'FACEBOOK' => 'meta', 'META' => 'meta',
            'TIKTOK' => 'tiktok', 'GOOGLE' => 'google'][mb_strtoupper(trim((string) $o->source))] ?? null;
    }
    /** $platform null = the overall Ads dashboard, everything in one
     *  place, unattributed included. 'meta' / 'tiktok' / 'google' = that
     *  platform's page: only its own orders, revenue and spend. */
    public function summary(int $biz, int $days = 30, ?string $platform = null): array {
        $platform = in_array($platform, ['meta', 'tiktok', 'google'], true) ? $platform : null;
        $cfg = $this->config($biz);
        $ins = $this->insightsFor($biz, $cfg, $days);
        $metaRaw = (float) ($ins['spend'] ?? 0);
        $metaSpend = $cfg['connected'] && $cfg['active']
            ? round(strtoupper($cfg['currency']) === 'USD' ? $metaRaw * $cfg['usd_rate'] : $metaRaw, 2) : 0.0;
        $recorded = $this->recordedSpend($biz, $days, $platform);
        $byPlatform = ['Meta' => $metaSpend, 'TikTok' => 0.0, 'Google' => 0.0];
        // Recorded rows are their own card; platform cards show synced spend only,
        // so a hand-recorded Meta bill is never double-counted into Meta.
        // The design is explicit: recorded spend is TikTok/Google or a Meta
        // bill paid OUTSIDE the synced account, and every total reads
        // "Synced + recorded". Taking one or the other dropped the whole
        // synced Meta bill the moment any hand entry existed.
        // Synced spend exists for Meta only, so the TikTok / Google page
        // total is its own hand-recorded spend - Meta's bill never lands
        // in another platform's profit.
        $spend = round(($platform === null || $platform === 'meta' ? $metaSpend : 0.0) + $recorded, 2);

        $orders = $this->adOrders($biz, $days)->with(['items.product', 'courierMethod'])->get();
        if ($platform !== null) {
            $orders = $orders->filter(fn ($o) => $this->orderPlatform($o) === $platform)->values();
        }
        $revenue = round($orders->sum(fn ($o) => (float) $o->grand_total), 2);
        $cogs = round($orders->sum(fn ($o) => $o->items->sum(fn ($i) => $this->fin->itemUnitCost($i) * (int) $i->qty)), 2);
        $delivery = round($orders->sum(fn ($o) => $this->deliveryCost($o)), 2);
        $profit = round($revenue - $cogs - $delivery - $spend, 2);

        return [
            'days' => $days, 'meta' => $cfg,
            'tiktok' => $this->platformConfig($biz, 'tiktok'),
            'google' => $this->platformConfig($biz, 'google'),
            'campaigns' => $this->cachedCampaigns($biz),
            'spend' => $spend, 'meta_spend' => $metaSpend, 'meta_spend_raw' => $metaRaw,
            'tiktok_spend' => $byPlatform['TikTok'], 'google_spend' => $byPlatform['Google'],
            'recorded_spend' => $recorded, 'revenue' => $revenue,
            'roas' => $spend > 0 ? round($revenue / $spend, 2) : null,
            'profit' => $profit, 'cogs' => $cogs, 'delivery' => $delivery,
            'orders' => $orders->count(),
            'impressions' => (int) ($ins['impressions'] ?? 0), 'clicks' => (int) ($ins['clicks'] ?? 0),
            // Derived from the same synced sums, so they always reconcile
            // with the spend/impressions/clicks printed beside them.
            'ctr' => ($ins['impressions'] ?? 0) > 0 ? round((int) $ins['clicks'] / (int) $ins['impressions'] * 100, 2) : null,
            'cpc' => ($ins['clicks'] ?? 0) > 0 && $metaSpend > 0 ? round($metaSpend / (int) $ins['clicks'], 2) : null,
            'cpm' => ($ins['impressions'] ?? 0) > 0 && $metaSpend > 0 ? round($metaSpend / (int) $ins['impressions'] * 1000, 2) : null,
            // Null on a cache synced before actions were fetched - the
            // page shows a dash, never an invented zero.
            'meta_purchases' => array_key_exists('purchases', $ins) ? (int) $ins['purchases'] : null,
            'meta_messages' => array_key_exists('messages', $ins) ? (int) $ins['messages'] : null,
            'sync_stale' => $this->syncStale($biz),
        ];
    }
    /** Campaign -> orders, the first thing on the Ads dashboard (owner
     *  2026-12-20). Honest attribution only: an order belongs to a
     *  campaign when the utm_campaign captured at order time (storefront
     *  URL params, or the custom-website API) matches that campaign's
     *  name or Meta id - Meta's {{campaign.name}} / {{campaign.id}} URL
     *  tags both land here. A tag that matches no synced campaign keeps
     *  its own row with unknown spend, and orders with no tag sit in one
     *  plain bucket. Nothing is spread or invented across campaigns.
     *  Campaign spend is synced as Meta's last 30 days, so the orders
     *  window is the same 30 days whatever the page filter says.
     *  Revenue/profit count Delivered orders only, like every other
     *  Ads number; the orders count is every order the campaign brought. */
    public function campaignOrders(int $biz): array {
        $from = now('Asia/Dhaka')->subDays(29)->startOfDay()->setTimezone('UTC');
        $orders = Order::where('business_id', $biz)->where('is_history', false)
            ->where('created_at', '>=', $from)->with(['items.product', 'courierMethod'])->get();
        $campaigns = $this->cachedCampaigns($biz);
        $key = fn ($v) => mb_strtolower(trim((string) $v));
        $byTag = [];
        foreach ($campaigns as $c) {
            $byTag[$key($c['id'])] = $c['id'];
            $byTag['act_' . $key($c['id'])] = $c['id'];
            if ($key($c['name']) !== '') $byTag[$key($c['name'])] = $c['id'];
        }
        $bucket = fn () => ['orders' => 0, 'delivered' => 0, 'revenue' => 0.0, 'cogs' => 0.0, 'delivery' => 0.0];
        $per = []; $unmatched = []; $untagged = $bucket();
        foreach ($orders as $o) {
            $tag = trim((string) $o->utm_campaign);
            if ($tag !== '' && isset($byTag[$key($tag)])) {
                $id = $byTag[$key($tag)]; $per[$id] ??= $bucket(); $b = &$per[$id];
            } elseif ($tag !== '') {
                $unmatched[$tag] ??= $bucket(); $b = &$unmatched[$tag];
            } else { $b = &$untagged; }
            $b['orders']++;
            if ($o->status === 'Delivered') {
                $b['delivered']++;
                $b['revenue'] += (float) $o->grand_total;
                $b['delivery'] += $this->deliveryCost($o);
                $b['cogs'] += $o->items->sum(fn ($i) => $this->fin->itemUnitCost($i) * (int) $i->qty);
            }
            unset($b);
        }
        $row = function (array $b, ?float $spend) {
            $revenue = round($b['revenue'], 2);
            return ['orders' => $b['orders'], 'delivered' => $b['delivered'], 'revenue' => $revenue,
                'spend' => $spend,
                'profit' => $spend === null ? null : round($revenue - $b['cogs'] - $b['delivery'] - $spend, 2),
                'cost_per_order' => $spend === null || $b['orders'] === 0 ? null : round($spend / $b['orders'], 2)];
        };
        $rows = collect($campaigns)
            ->map(fn ($c) => ['id' => $c['id'], 'name' => $c['name'], 'status' => $c['status']]
                + $row($per[$c['id']] ?? $bucket(), (float) $c['spend']))
            ->sortByDesc('spend')->values()->all();
        return ['days' => 30, 'rows' => $rows,
            'unmatched' => collect($unmatched)->map(fn ($b, $tag) => ['tag' => $tag] + $row($b, null))->values()->all(),
            'untagged' => $row($untagged, null),
            'attributed_orders' => collect($per)->sum('orders')];
    }
    /** Ad Profit page: one row per day, orders minus synced Meta + recorded spend. */
    public function profitByDay(int $biz, int $days = 30): array {
        $summary = $this->summary($biz, $days);
        $orders = $this->adOrders($biz, $days)->with(['items.product', 'courierMethod'])->get()
            ->groupBy(fn ($o) => $o->created_at->timezone('Asia/Dhaka')->toDateString());
        $spend = collect($this->spendRows($biz, $days, null))->groupBy('date'); // uncapped: daily totals must reconcile

        // Daily synced Meta spend (same currency conversion & window as summary()).
        $cfg = $summary['meta'];
        $metaDaily = [];
        if (($cfg['connected'] ?? false) && ($cfg['active'] ?? false)) {
            $rate = strtoupper((string) ($cfg['currency'] ?? '')) === 'USD' ? (float) ($cfg['usd_rate'] ?? 120) : 1.0;
            $rawDaily = $this->s->get("meta_ads.{$biz}.insights_daily");
            if (is_array($rawDaily) && $rawDaily !== []) {
                $last = max(array_keys($rawDaily));
                $from = \Illuminate\Support\Carbon::parse($last)->subDays($days - 1)->toDateString();
                foreach ($rawDaily as $dKey => $rawAmt) {
                    if ($dKey >= $from && $dKey <= $last && (float) $rawAmt > 0) {
                        $metaDaily[$dKey] = round((float) $rawAmt * $rate, 2);
                    }
                }
            } elseif ((float) ($summary['meta_spend'] ?? 0) > 0) {
                // Legacy cached total without per-day rows: attach to today so daily total still equals summary.
                $metaDaily[now('Asia/Dhaka')->toDateString()] = (float) $summary['meta_spend'];
            }
        }

        $dates = collect($orders->keys())->merge($spend->keys())->merge(array_keys($metaDaily))->unique()->sortDesc()->values();
        $rows = $dates->map(function ($date) use ($orders, $spend, $metaDaily) {
            $os = $orders->get($date, collect());
            $rev = round($os->sum(fn ($o) => (float) $o->grand_total), 2);
            $cogs = round($os->sum(fn ($o) => $o->items->sum(fn ($i) => $this->fin->itemUnitCost($i) * (int) $i->qty)), 2);
            $del = round($os->sum(fn ($o) => $this->deliveryCost($o)), 2);
            $sp = round(collect($spend->get($date, []))->sum('amount') + (float) ($metaDaily[$date] ?? 0), 2);
            return ['date' => $date, 'orders' => $os->count(), 'revenue' => $rev, 'cogs' => $cogs,
                'delivery' => $del, 'spend' => $sp, 'profit' => round($rev - $cogs - $del - $sp, 2),
                'roas' => $sp > 0 ? round($rev / $sp, 2) : null];
        })->all();
        return ['days' => $days, 'rows' => $rows, 'summary' => $summary];
    }
}
