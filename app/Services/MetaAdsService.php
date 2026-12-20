<?php
namespace App\Services;
use App\Models\AdCampaign;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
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
            'last_sync' => $this->s->get("meta_ads.{$biz}.last_sync"),
            'insights' => $this->s->get("meta_ads.{$biz}.insights"),
        ];
    }
    /** One Graph GET; a network failure is an honest error, never a 500.
     *  @return array{0:?\Illuminate\Http\Client\Response,1:?string} */
    private function graph(string $url, array $query): array {
        try { return [Http::timeout(15)->get($url, $query), null]; }
        catch (\Throwable) { return [null, 'Meta could not be reached. Check the connection and try again.']; }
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
            foreach (['insights', 'insights_days', 'last_sync'] as $f) $this->s->set("meta_ads.{$biz}.{$f}", '');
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
        foreach (['token_enc', 'account', 'name', 'insights', 'insights_days', 'insights_daily'] as $f) {
            $this->s->setLogged("meta_ads.{$biz}.{$f}", '', $actor);
        }
    }
    public function saveOptions(int $biz, array $d, $actor): void {
        if (($d['usd_rate'] ?? null) !== null) $this->s->setLogged("meta_ads.{$biz}.usd_rate", max(1, (float) $d['usd_rate']), $actor);
        if (($d['active'] ?? null) !== null) $this->s->setLogged("meta_ads.{$biz}.active", (bool) $d['active'], $actor);
        // billed_to arrives null when the seller clears the field (empty
        // strings become null) - key presence is the signal, or it could
        // never be cleared. The dashboard options form does not send it.
        if (array_key_exists('billed_to', $d)) $this->s->setLogged("meta_ads.{$biz}.billed_to", trim((string) $d['billed_to']), $actor);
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
        [$i, $netI] = $this->graph("{$base}/insights", ['fields' => 'spend,impressions,clicks', 'date_preset' => 'last_90d', 'time_increment' => 1, 'access_token' => $token]);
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
        $this->s->set("meta_ads.{$biz}.insights_days", $byDays);
        $this->s->set("meta_ads.{$biz}.insights", $byDays[30]);
        $this->s->set("meta_ads.{$biz}.last_sync", now('Asia/Dhaka')->format('d M Y, h:i A'));
        return ['connected' => true, 'ad_account_id' => $cfg['ad_account_id'],
            'campaigns' => $campaigns, 'insights' => $byDays[30], 'error' => null] + $this->config($biz);
    }
    /** Daily insight rows folded into the design's 7/30/90 windows, ending
     *  on the last day Meta reported. An undated row (never in a real daily
     *  reply) counts as the 30-day figure only. */
    private function insightsByDays(array $rows): array {
        $dated = collect($rows)->filter(fn ($r) => !empty($r['date_start']));
        $sum = fn ($rs) => ['spend' => round(collect($rs)->sum(fn ($r) => (float) ($r['spend'] ?? 0)), 2),
            'impressions' => (int) collect($rs)->sum(fn ($r) => (int) ($r['impressions'] ?? 0)),
            'clicks' => (int) collect($rs)->sum(fn ($r) => (int) ($r['clicks'] ?? 0))];
        if ($dated->isEmpty()) {
            $only = $rows ? $sum($rows) : ['spend' => 0.0, 'impressions' => 0, 'clicks' => 0];
            $zero = ['spend' => 0.0, 'impressions' => 0, 'clicks' => 0];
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
            ? (FinanceAccount::where('business_id', $biz)->find($d['account_id'])
                ?? throw new \RuntimeException('That account does not belong to this shop.'))
            : (FinanceAccount::where('business_id', $biz)->where('active', true)->orderBy('sort')->first()
                ?? FinanceAccount::create(['business_id' => $biz, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0]));
        $platform = self::PLATFORMS[strtolower((string) ($d['platform'] ?? 'Meta'))] ?? 'Other';
        $note = trim($platform . ' ad spend' . (!empty($d['campaign']) ? ' - ' . $d['campaign'] : '')
            . (!empty($d['note']) ? ' · ' . $d['note'] : ''));
        return $this->fin->post($biz, [
            'account_id' => $account->id, 'direction' => 'out', 'type' => 'expense',
            'amount' => $d['amount'], 'category_id' => $this->adCategory($biz)->id,
            'note' => $note, 'source' => 'ads', 'ref_type' => 'ad_spend:' . strtolower($platform),
            'txn_date' => $d['txn_date'] ?? now('Asia/Dhaka')->toDateString(),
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
    public function recordedSpend(int $biz, int $days = 30): float {
        return round((float) FinanceTransaction::where('business_id', $biz)->where('type', 'expense')
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->whereHas('category', fn ($q) => $q->where('name', 'Ad'))
            ->whereDate('txn_date', '>=', now('Asia/Dhaka')->subDays($days - 1)->toDateString())
            ->whereDate('txn_date', '<=', now('Asia/Dhaka')->toDateString())->sum('amount'), 2);
    }
    public function voidSpend(int $biz, int $id, $actor): bool {
        $t = FinanceTransaction::where('business_id', $biz)->where('source', 'ads')->find($id);
        if (!$t || $t->voided_at || $t->reversal_of) return false;
        $this->fin->void($t, $actor);
        return true;
    }
    public function accounts(int $biz): array {
        return FinanceAccount::where('business_id', $biz)->where('active', true)->orderBy('sort')
            ->get(['id', 'name', 'type'])->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'type' => $a->type])->all();
    }

    // ---- Numbers: orders from ads, spend, ROAS, adjusted profit ----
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
    public function summary(int $biz, int $days = 30): array {
        $cfg = $this->config($biz);
        $ins = $this->insightsFor($biz, $cfg, $days);
        $metaRaw = (float) ($ins['spend'] ?? 0);
        $metaSpend = $cfg['connected'] && $cfg['active']
            ? round(strtoupper($cfg['currency']) === 'USD' ? $metaRaw * $cfg['usd_rate'] : $metaRaw, 2) : 0.0;
        $recorded = $this->recordedSpend($biz, $days);
        $byPlatform = ['Meta' => $metaSpend, 'TikTok' => 0.0, 'Google' => 0.0];
        // Recorded rows are their own card; platform cards show synced spend only,
        // so a hand-recorded Meta bill is never double-counted into Meta.
        // The design is explicit: recorded spend is TikTok/Google or a Meta
        // bill paid OUTSIDE the synced account, and every total reads
        // "Synced + recorded". Taking one or the other dropped the whole
        // synced Meta bill the moment any hand entry existed.
        $spend = round($metaSpend + $recorded, 2);

        $orders = $this->adOrders($biz, $days)->with('items.product')->get();
        $revenue = round($orders->sum(fn ($o) => (float) $o->grand_total), 2);
        $cogs = round($orders->sum(fn ($o) => $o->items->sum(fn ($i) => $this->fin->itemUnitCost($i) * (int) $i->qty)), 2);
        $delivery = round($orders->sum(fn ($o) => (float) $o->delivery_charge), 2);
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
        ];
    }
    /** Ad Profit page: one row per day, orders minus synced Meta + recorded spend. */
    public function profitByDay(int $biz, int $days = 30): array {
        $summary = $this->summary($biz, $days);
        $orders = $this->adOrders($biz, $days)->with('items.product')->get()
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
            $del = round($os->sum(fn ($o) => (float) $o->delivery_charge), 2);
            $sp = round(collect($spend->get($date, []))->sum('amount') + (float) ($metaDaily[$date] ?? 0), 2);
            return ['date' => $date, 'orders' => $os->count(), 'revenue' => $rev, 'cogs' => $cogs,
                'delivery' => $del, 'spend' => $sp, 'profit' => round($rev - $cogs - $del - $sp, 2),
                'roas' => $sp > 0 ? round($rev / $sp, 2) : null];
        })->all();
        return ['days' => $days, 'rows' => $rows, 'summary' => $summary];
    }
}
