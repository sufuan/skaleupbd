<?php
namespace App\Http\Controllers;
use App\Services\MetaAdsService;
use App\Services\PixelService;
use Illuminate\Http\{RedirectResponse, Request};
use Inertia\{Inertia, Response};

/** Ads module (EcomDrive layout): Dashboard / Meta Ads / Record Ad
 *  Spend / Ad Profit / TikTok / Google + Pixel/CAPI settings posts. */
class MetaAdsController extends Controller {
    public function __construct(private readonly MetaAdsService $ads, private readonly PixelService $pixel) {}
    private function biz(Request $r): int { return \App\Support\ShopContext::id($r); }
    private function days(Request $r): int { return in_array((int) $r->query('days', 30), [7, 30, 90], true) ? (int) $r->query('days', 30) : 30; }

    public function index(Request $r): Response {
        return Inertia::render('Ads/Dashboard', ['ads' => $this->ads->summary($this->biz($r), $this->days($r))]);
    }
    public function meta(Request $r): Response {
        $biz = $this->biz($r);
        return Inertia::render('Ads/Meta', ['ads' => $this->ads->summary($biz, $this->days($r))]);
    }
    public function record(Request $r): Response {
        $biz = $this->biz($r);
        return Inertia::render('Ads/RecordSpend', [
            'rows' => $this->ads->spendRows($biz, $this->days($r)),
            'accounts' => $this->ads->accounts($biz), 'days' => $this->days($r),
            'total' => round(array_sum(array_column($this->ads->spendRows($biz, $this->days($r)), 'amount')), 2),
        ]);
    }
    public function profit(Request $r): Response {
        return Inertia::render('Ads/Profit', ['data' => $this->ads->profitByDay($this->biz($r), $this->days($r))]);
    }
    public function platform(Request $r, string $platform): Response {
        abort_unless(in_array($platform, ['tiktok', 'google'], true), 404);
        return Inertia::render('Ads/Platform', [
            'platform' => $platform,
            'config' => $this->ads->platformConfig($this->biz($r), $platform),
            'ads' => $this->ads->summary($this->biz($r), $this->days($r)),
        ]);
    }
    public function connect(Request $r): RedirectResponse {
        $d = $r->validate(['ad_account_id' => 'required|string', 'token' => 'required|string']);
        $res = $this->ads->connect($this->biz($r), $d['ad_account_id'], $d['token'], $r->user());
        return back()->with($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Ad account connected: ' . $res['name'] : $res['error']);
    }
    public function disconnect(Request $r): RedirectResponse {
        $this->ads->disconnect($this->biz($r), $r->user());
        return back()->with('success', 'Ad account disconnected.');
    }
    public function sync(Request $r): RedirectResponse {
        $res = $this->ads->dashboard($this->biz($r));
        if (empty($res['connected'])) return back()->with('error', 'Connect a Meta ad account first, then sync.');
        return back()->with(empty($res['error']) ? 'success' : 'error',
            empty($res['error']) ? 'Synced from Meta: ' . count($res['campaigns']) . ' campaign(s).' : $res['error']);
    }
    public function options(Request $r): RedirectResponse {
        $d = $r->validate(['usd_rate' => 'nullable|numeric|min:1|max:1000',
            'active' => 'nullable|boolean', 'billed_to' => 'nullable|string|max:120']);
        $this->ads->saveOptions($this->biz($r), $d, $r->user());
        return back()->with('success', 'Ads options saved.');
    }
    public function testConnection(Request $r): RedirectResponse {
        $res = $this->ads->testConnection($this->biz($r));
        return back()->with($res['ok'] ? 'success' : 'error',
            $res['ok'] ? "Connection works: {$res['name']} ({$res['currency']})." : $res['error']);
    }
    public function storeSpend(Request $r): RedirectResponse {
        $d = $r->validate(['platform' => 'required|in:Meta,TikTok,Google,Other',
            'amount' => 'required|numeric|min:0.01', 'txn_date' => 'nullable|date',
            'campaign' => 'nullable|string|max:160', 'note' => 'nullable|string|max:300',
            'account_id' => 'nullable|integer']);
        try { $this->ads->recordSpend($this->biz($r), $d, $r->user()); }
        catch (\RuntimeException $e) { return back()->with('error', $e->getMessage()); }
        return back()->with('success', 'Ad spend recorded in Finance expenses.');
    }
    public function destroySpend(Request $r, int $id): RedirectResponse {
        return $this->ads->voidSpend($this->biz($r), $id, $r->user())
            ? back()->with('success', 'Recorded spend voided with a reversal entry.')
            : back()->with('error', 'That recorded spend could not be voided.');
    }
    public function platformConnect(Request $r, string $platform): RedirectResponse {
        abort_unless(in_array($platform, ['tiktok', 'google'], true), 404);
        $d = $r->validate(['advertiser_id' => 'required|string|max:120',
            'token' => 'required|string', 'name' => 'nullable|string|max:120']);
        $this->ads->platformConnect($this->biz($r), $platform, $d['advertiser_id'], $d['token'], $d['name'] ?? null, $r->user());
        return back()->with('success', ucfirst($platform) . ' advertiser saved. Campaign sync for this platform is not live yet - record its spend by hand for now.');
    }
    public function platformDisconnect(Request $r, string $platform): RedirectResponse {
        abort_unless(in_array($platform, ['tiktok', 'google'], true), 404);
        $this->ads->platformDisconnect($this->biz($r), $platform, $r->user());
        return back()->with('success', ucfirst($platform) . ' advertiser disconnected.');
    }
    // ---- Pixel / CAPI (Settings > Website Integration) ----
    public function pixelSave(Request $r, string $provider): RedirectResponse {
        abort_unless(in_array($provider, PixelService::PROVIDERS, true), 404);
        $d = $r->validate(['id' => 'nullable|string|max:120', 'token' => 'nullable|string',
            'test_event_code' => 'nullable|string|max:120', 'clear_token' => 'nullable|boolean']);
        $this->pixel->save($this->biz($r), $provider, $d, $r->user());
        return back()->with('success', strtoupper($provider) . ' pixel settings saved.');
    }
    public function pixelTest(Request $r, string $provider): RedirectResponse {
        abort_unless(in_array($provider, PixelService::PROVIDERS, true), 404);
        $res = $this->pixel->sendTest($this->biz($r), $provider);
        return back()->with($res['ok'] ? 'success' : 'error',
            $res['ok'] ? 'Test event sent: ' . $this->pixel->view($this->biz($r))[$provider]['last']['response']
                       : 'Test event failed: ' . $res['error']);
    }
}
