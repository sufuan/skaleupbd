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
    public function connect(int $biz, string $account, string $token, $actor): array {
        $account = 'act_' . preg_replace('/\D/', '', $account);
        $r = Http::timeout(15)->get("https://graph.facebook.com/v21.0/{$account}",
            ['fields' => 'name,currency,account_status', 'access_token' => $token]);
        if (!$r->successful()) return ['ok' => false, 'error' => $r->json('error.message') ?? 'Meta refused this token/account.'];
        $this->s->setLogged("meta_ads.{$biz}.account", $account, $actor);
        $this->s->setLogged("meta_ads.{$biz}.token_enc", MetaGraphService::encrypt($token), $actor);
        $this->s->setLogged("meta_ads.{$biz}.name", (string) $r->json('name'), $actor);
        $this->s->setLogged("meta_ads.{$biz}.currency", (string) $r->json('currency'), $actor);
        $this->s->setLogged("meta_ads.{$biz}.active", true, $actor);
        return ['ok' => true, 'name' => $r->json('name')];
    }
    public function disconnect(int $biz, $actor): void {
        foreach (['token_enc', 'account', 'name', 'currency', 'insights', 'last_sync'] as $f) {
            $this->s->setLogged("meta_ads.{$biz}.{$f}", '', $actor);
        }
        if (Schema::hasTable('ad_campaigns')) AdCampaign::where('business_id', $biz)->where('platform', 'meta')->delete();
    }
    public function saveOptions(int $biz, array $d, $actor): void {
        if (isset($d['usd_rate'])) $this->s->setLogged("meta_ads.{$biz}.usd_rate", max(1, (float) $d['usd_rate']), $actor);
        if (isset($d['active'])) $this->s->setLogged("meta_ads.{$biz}.active", (bool) $d['active'], $actor);
        if (isset($d['billed_to'])) $this->s->setLogged("meta_ads.{$biz}.billed_to", trim((string) $d['billed_to']), $actor);
    }
    public function testConnection(int $biz): array {
        $cfg = $this->config($biz);
        if (!$cfg['connected']) return ['ok' => false, 'error' => 'No Meta ad account is connected yet.'];
        $token = MetaGraphService::decrypt((string) $this->s->get("meta_ads.{$biz}.token_enc"));
        $r = Http::timeout(15)->get("https://graph.facebook.com/v21.0/{$cfg['ad_account_id']}",
            ['fields' => 'name,currency,account_status', 'access_token' => $token]);
        if (!$r->successful()) return ['ok' => false, 'error' => $r->json('error.message') ?? 'Meta refused the saved token.'];
        return ['ok' => true, 'name' => $r->json('name'), 'currency' => $r->json('currency'),
            'account_status' => $r->json('account_status')];
    }
    /** Live pull from Meta; caches campaigns + insights for the pages. */
    public function dashboard(int $biz): array {
        $cfg = $this->config($biz);
        if (!$cfg['connected']) return ['connected' => false, 'campaigns' => [], 'insights' => null] + $cfg;
        $token = MetaGraphService::decrypt((string) $this->s->get("meta_ads.{$biz}.token_enc"));
        $base = "https://graph.facebook.com/v21.0/{$cfg['ad_account_id']}";
        $c = Http::timeout(15)->get("{$base}/campaigns", ['fields' => 'name,status,objective,daily_budget', 'limit' => 50, 'access_token' => $token]);
        $i = Http::timeout(15)->get("{$base}/insights", ['fields' => 'spend,impressions,clicks,ctr,cpc', 'date_preset' => 'last_30d', 'access_token' => $token]);
        $campaigns = $c->successful() ? ($c->json('data') ?? []) : [];
        $insights = $i->successful() ? (($i->json('data') ?? [])[0] ?? null) : null;
        if ($c->successful()) {
            if (Schema::hasTable('ad_campaigns')) {
                foreach ($campaigns as $row) {
                    AdCampaign::updateOrCreate(
                        ['business_id' => $biz, 'platform' => 'meta', 'external_id' => (string) $row['id']],
                        ['name' => $row['name'] ?? null, 'status' => $row['status'] ?? null,
                         'objective' => $row['objective'] ?? null,
                         'daily_budget' => isset($row['daily_budget']) ? ((float) $row['daily_budget'] / 100) : null,
                         'last_synced_at' => now()]);
                }
            }
            $this->s->set("meta_ads.{$biz}.insights", $insights);
            $this->s->set("meta_ads.{$biz}.last_sync", now('Asia/Dhaka')->format('d M Y, h:i A'));
        }
        return ['connected' => true, 'ad_account_id' => $cfg['ad_account_id'],
            'campaigns' => $campaigns, 'insights' => $insights,
            'error' => $c->successful() ? null : ($c->json('error.message') ?? 'Meta error')] + $this->config($biz);
    }
    public function cachedCampaigns(int $biz): array {
        if (!Schema::hasTable('ad_campaigns')) return [];
        return AdCampaign::where('business_id', $biz)->where('platform', 'meta')
            ->orderBy('name')->get()
            ->map(fn ($c) => ['id' => $c->external_id, 'name' => $c->name, 'status' => $c->status,
                'objective' => $c->objective, 'daily_budget' => $c->daily_budget !== null ? (float) $c->daily_budget : null,
                'spend' => (float) $c->spend, 'impressions' => (int) $c->impressions, 'clicks' => (int) $c->clicks])->all();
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
        $this->s->setLogged("ads.{$biz}.{$p}.token_enc", MetaGraphService::encrypt(trim($token)), $actor);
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
            ? FinanceAccount::where('business_id', $biz)->findOrFail($d['account_id'])
            : (FinanceAccount::where('business_id', $biz)->where('active', true)->orderBy('sort')->first()
                ?? FinanceAccount::create(['business_id' => $biz, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0]));
        $platform = ucfirst(strtolower($d['platform'] ?? 'Meta'));
        $note = trim($platform . ' ad spend' . (!empty($d['campaign']) ? ' - ' . $d['campaign'] : '')
            . (!empty($d['note']) ? ' · ' . $d['note'] : ''));
        return $this->fin->post($biz, [
            'account_id' => $account->id, 'direction' => 'out', 'type' => 'expense',
            'amount' => $d['amount'], 'category_id' => $this->adCategory($biz)->id,
            'note' => $note, 'source' => 'ads', 'ref_type' => 'ad_spend:' . strtolower($platform),
            'txn_date' => $d['txn_date'] ?? now('Asia/Dhaka')->toDateString(),
        ], $actor);
    }
    public function spendRows(int $biz, int $days = 30): array {
        $from = now('Asia/Dhaka')->subDays($days - 1)->toDateString();
        return FinanceTransaction::where('business_id', $biz)->where('type', 'expense')
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->whereHas('category', fn ($q) => $q->where('name', 'Ad'))
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', now('Asia/Dhaka')->toDateString())
            ->with(['account', 'creator'])->latest('txn_date')->latest('id')->limit(200)->get()
            ->map(fn ($t) => ['id' => $t->id, 'date' => $t->txn_date->toDateString(),
                'amount' => (float) $t->amount, 'note' => $t->note, 'source' => $t->source,
                'platform' => str_starts_with((string) $t->ref_type, 'ad_spend:')
                    ? ucfirst(substr($t->ref_type, 9)) : 'Recorded',
                'account' => $t->account?->name, 'by' => $t->creator?->name])->all();
    }
    public function voidSpend(int $biz, int $id, $actor): bool {
        $t = FinanceTransaction::where('business_id', $biz)->where('source', 'ads')->find($id);
        if (!$t || $t->voided_at) return false;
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
                $q->whereIn('source', ['FB', 'INSTAGRAM', 'TIKTOK'])
                  ->orWhereNotNull('fbclid')
                  ->orWhereIn('utm_source', ['facebook', 'meta', 'instagram', 'tiktok', 'google']);
            });
    }
    public function summary(int $biz, int $days = 30): array {
        $cfg = $this->config($biz);
        $ins = is_array($cfg['insights']) ? $cfg['insights'] : [];
        $metaRaw = (float) ($ins['spend'] ?? 0);
        $metaSpend = $cfg['connected'] && $cfg['active']
            ? round(strtoupper($cfg['currency']) === 'USD' ? $metaRaw * $cfg['usd_rate'] : $metaRaw, 2) : 0.0;
        $rows = $this->spendRows($biz, $days);
        $recorded = round((float) FinanceTransaction::where('business_id', $biz)->where('type', 'expense')
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->whereHas('category', fn ($q) => $q->where('name', 'Ad'))
            ->whereDate('txn_date', '>=', now('Asia/Dhaka')->subDays($days - 1)->toDateString())
            ->whereDate('txn_date', '<=', now('Asia/Dhaka')->toDateString())->sum('amount'), 2);
        $byPlatform = ['Meta' => $metaSpend, 'TikTok' => 0.0, 'Google' => 0.0];
        // Recorded rows are their own card; platform cards show synced spend only,
        // so a hand-recorded Meta bill is never double-counted into Meta.
        $spend = round($recorded > 0 ? $recorded : $metaSpend, 2); // recorded = same bill, never double-count

        $orders = $this->adOrders($biz, $days)->with('items')->get();
        $revenue = round($orders->sum(fn ($o) => (float) $o->grand_total), 2);
        $cogs = round($orders->sum(fn ($o) => $o->items->sum(fn ($i) => (float) $i->cost * (int) $i->qty)), 2);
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
    /** Ad Profit page: one row per day, orders minus spend, from raw rows. */
    public function profitByDay(int $biz, int $days = 30): array {
        $orders = $this->adOrders($biz, $days)->with('items')->get()
            ->groupBy(fn ($o) => $o->created_at->timezone('Asia/Dhaka')->toDateString());
        $spend = collect($this->spendRows($biz, $days))->groupBy('date');
        $dates = collect($orders->keys())->merge($spend->keys())->unique()->sortDesc()->values();
        $rows = $dates->map(function ($date) use ($orders, $spend) {
            $os = $orders->get($date, collect());
            $rev = round($os->sum(fn ($o) => (float) $o->grand_total), 2);
            $cogs = round($os->sum(fn ($o) => $o->items->sum(fn ($i) => (float) $i->cost * (int) $i->qty)), 2);
            $del = round($os->sum(fn ($o) => (float) $o->delivery_charge), 2);
            $sp = round(collect($spend->get($date, []))->sum('amount'), 2);
            return ['date' => $date, 'orders' => $os->count(), 'revenue' => $rev, 'cogs' => $cogs,
                'delivery' => $del, 'spend' => $sp, 'profit' => round($rev - $cogs - $del - $sp, 2),
                'roas' => $sp > 0 ? round($rev / $sp, 2) : null];
        })->all();
        return ['days' => $days, 'rows' => $rows, 'summary' => $this->summary($biz, $days)];
    }
}
