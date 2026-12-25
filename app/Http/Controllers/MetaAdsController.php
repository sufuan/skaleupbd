<?php
namespace App\Http\Controllers;
use App\Services\MetaAdsService;
use App\Services\PixelService;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Inertia\{Inertia, Response};

/** Ads module (EcomDrive layout): Dashboard / Meta Ads / Record Ad
 *  Spend / Ad Profit / TikTok / Google + Pixel/CAPI settings posts. */
class MetaAdsController extends Controller {
    public function __construct(private readonly MetaAdsService $ads, private readonly PixelService $pixel) {}
    private function biz(Request $r): int { return \App\Support\ShopContext::id($r); }
    /** A refused action must carry Inertia errors, not only a flash toast:
     *  the design's onSuccess handlers otherwise run on failure too and
     *  print "Meta Graph API answered OK" / "Test event sent cleanly" for a
     *  token Meta just refused. */
    private function refused(string $key, string $message): RedirectResponse {
        return back()->withErrors([$key => $message])->with('error', $message);
    }
    /** $r->validate() was the silent no-op browser QA found (2026-12-20):
     *  it bounces with the error bag only, and NO Ads page renders
     *  form.errors (Meta / Platform show a client-side message,
     *  PixelSettings shows test feedback) - the one error surface the
     *  design has is AppLayout's flash.error toast. So a validation
     *  refusal carries the same flash every other refusal here does,
     *  in plain words naming the field, and the error bag rides along
     *  so the design's onSuccess handlers never run on a failure.
     *  @return array|RedirectResponse the validated data, or the refusal */
    private function valid(Request $r, array $rules, array $messages = []): array|RedirectResponse {
        $v = \Illuminate\Support\Facades\Validator::make($r->all(), $rules, $messages);
        if ($v->fails()) {
            $key = (string) array_key_first($v->errors()->toArray());
            return back()->withErrors($v->errors())->with('error', $v->errors()->first($key))->withInput($r->except('token'));
        }
        return $v->validated();
    }
    private function days(Request $r): int { return in_array((int) $r->query('days', 30), [7, 30, 90], true) ? (int) $r->query('days', 30) : 30; }

    public function index(Request $r): Response {
        $biz = $this->biz($r);
        return Inertia::render('Ads/Dashboard', ['ads' => $this->ads->summary($biz, $this->days($r))
            + ['campaign_orders' => $this->ads->campaignOrders($biz)]]);
    }
    public function meta(Request $r): Response {
        $biz = $this->biz($r);
        // Meta's own orders only - the overall number lives on the Ads
        // dashboard (owner 2026-12-20).
        return Inertia::render('Ads/Meta', ['ads' => $this->ads->summary($biz, $this->days($r), 'meta')]);
    }
    public function record(Request $r): Response {
        $biz = $this->biz($r);
        return Inertia::render('Ads/RecordSpend', [
            'rows' => $this->ads->spendRows($biz, $this->days($r)),
            'accounts' => $this->ads->accounts($biz), 'days' => $this->days($r),
            'total' => $this->ads->recordedSpend($biz, $this->days($r)), // ledger sum, not the capped list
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
            'ads' => $this->ads->summary($this->biz($r), $this->days($r), $platform),
        ]);
    }
    /** Token-only connect, step one: which ad accounts can this token
     *  read? JSON for the page's own fetch; the token is used for this
     *  one read-only Graph call and is never saved or logged here. */
    public function accounts(Request $r): JsonResponse {
        $token = trim((string) $r->input('token', ''));
        if ($token === '') return response()->json(['ok' => false, 'error' => 'Paste your Meta access token first.'], 422);
        if (mb_strlen($token) > 4000) return response()->json(['ok' => false, 'error' => 'That access token is too long to be valid - check what you pasted.'], 422);
        if (mb_strlen($token) < 20) return response()->json(['ok' => false, 'error' => 'That token looks incomplete. Meta access tokens are usually over 100 characters long.'], 422);
        $res = $this->ads->listAdAccounts($token);
        return response()->json($res, $res['ok'] ? 200 : 422);
    }
    /** Background refresh the Ads pages call after rendering from cache:
     *  syncs only when the data is stale, so a slow Meta never hangs a
     *  page and nobody has to press Sync (owner 2026-12-20). */
    public function autoSync(Request $r): JsonResponse {
        return response()->json($this->ads->syncIfStale($this->biz($r)));
    }
    public function connect(Request $r): RedirectResponse {
        $d = $this->valid($r, ['ad_account_id' => 'required|string|max:60', 'token' => 'required|string|max:4000'], [
            'ad_account_id.required' => 'Enter your Meta ad account ID (numbers only, without act_).',
            'token.required' => 'Paste your Meta access token with ads_read permission.',
            'token.max' => 'That access token is too long to be valid - check what you pasted. Nothing was saved.']);
        if ($d instanceof RedirectResponse) return $d;
        // The design's own shape rules (validateMetaConnect), said again
        // at the HTTP door in the same words: the browser check is a
        // courtesy, never the gate, and a half-pasted ID/token must be
        // refused by name instead of spending a Graph call to learn
        // nothing the seller can act on.
        $digits = preg_replace('/\D/', '', $d['ad_account_id']);
        if (!preg_match('/^\d{5,22}$/', $digits)) {
            return $this->refused('ad_account_id', 'Ad account ID should contain digits only (for example 1234567890) - nothing was saved.');
        }
        if (mb_strlen(trim($d['token'])) < 20) {
            return $this->refused('token', 'That token looks incomplete. Meta access tokens are usually over 100 characters long - nothing was saved.');
        }
        $res = $this->ads->connect($this->biz($r), $d['ad_account_id'], $d['token'], $r->user());
        if (!$res['ok']) return $this->refused('token', $res['error']);
        // Connect means the numbers show NOW (owner 2026-12-20) - the
        // first sync runs here, nobody is sent hunting for a Sync
        // button. A failed first sync never undoes the connection; it
        // is said plainly and the automatic refresh retries it.
        $sync = $this->ads->dashboard($this->biz($r));
        return back()->with('success', empty($sync['error'])
            ? 'Ad account connected: ' . $res['name'] . ' - ' . count($sync['campaigns'] ?? []) . ' campaign(s) synced. From now on it refreshes by itself.'
            : 'Ad account connected: ' . $res['name'] . '. The first sync did not finish (' . $sync['error'] . ') - it will retry by itself within a few minutes.');
    }
    public function disconnect(Request $r): RedirectResponse {
        $this->ads->disconnect($this->biz($r), $r->user());
        return back()->with('success', 'Ad account disconnected.');
    }
    public function sync(Request $r): RedirectResponse {
        $res = $this->ads->dashboard($this->biz($r));
        if (empty($res['connected'])) return $this->refused('ads', 'Connect a Meta ad account first, then sync.');
        return empty($res['error'])
            ? back()->with('success', 'Synced from Meta: ' . count($res['campaigns']) . ' campaign(s).')
            : $this->refused('ads', $res['error']);
    }
    public function options(Request $r): RedirectResponse {
        $d = $this->valid($r, ['usd_rate' => 'nullable|numeric|min:1|max:1000',
            'active' => 'nullable|boolean', 'finance_sync' => 'nullable|boolean',
            'billed_to' => 'nullable|string|max:120'], [
            'usd_rate.min' => 'The USD rate must be at least 1 taka per dollar - nothing was saved.',
            'usd_rate.numeric' => 'The USD rate must be a number - nothing was saved.']);
        if ($d instanceof RedirectResponse) return $d;
        $this->ads->saveOptions($this->biz($r), $d, $r->user());
        return back()->with('success', 'Ads options saved.');
    }
    public function testConnection(Request $r): RedirectResponse {
        $res = $this->ads->testConnection($this->biz($r));
        return $res['ok'] ? back()->with('success', "Connection works: {$res['name']} ({$res['currency']}).")
            : $this->refused('ads', $res['error']);
    }
    public function storeSpend(Request $r): RedirectResponse {
        $d = $this->valid($r, ['platform' => 'required|in:Meta,TikTok,Google,Other',
            'amount' => 'required|numeric|min:0.01', 'txn_date' => 'nullable|date',
            'campaign' => 'nullable|string|max:160', 'note' => 'nullable|string|max:300',
            'account_id' => 'nullable|integer']);
        if ($d instanceof RedirectResponse) return $d;
        try { $this->ads->recordSpend($this->biz($r), $d, $r->user()); }
        catch (\RuntimeException $e) {
            return $this->refused('amount', \App\Support\UserError::report($e, 'ads.storeSpend', 'Ad spend could not be recorded right now.', ['business_id' => $this->biz($r)]));
        }
        $resp = back()->with('success', 'Ad spend recorded in Finance expenses.');
        if (strtolower((string) ($d['platform'] ?? '')) === 'meta') {
            $cfg = $this->ads->config($this->biz($r));
            if ($cfg['finance_sync'] && $cfg['active'] && $cfg['connected']) {
                $resp->with('warning', __('Meta Auto-Sync is already active for Finance. To avoid double counting, synced Meta spend is automatically offset by your manual Meta entries for the same period.'));
            }
        }
        return $resp;
    }
    public function destroySpend(Request $r, int $id): RedirectResponse {
        try { $ok = $this->ads->voidSpend($this->biz($r), $id, $r->user()); }
        catch (\RuntimeException $e) {
            return $this->refused('ads', \App\Support\UserError::report($e, 'ads.destroySpend', 'That recorded spend could not be voided right now.', ['business_id' => $this->biz($r), 'spend_id' => $id]));
        }
        return $ok ? back()->with('success', 'Recorded spend voided with a reversal entry.')
            : $this->refused('ads', 'That recorded spend could not be voided.');
    }
    public function platformConnect(Request $r, string $platform): RedirectResponse {
        abort_unless(in_array($platform, ['tiktok', 'google'], true), 404);
        $d = $this->valid($r, ['advertiser_id' => 'required|string|max:120',
            'token' => 'nullable|string|max:4000', 'name' => 'nullable|string|max:120'], [
            'advertiser_id.required' => 'Enter your advertiser or customer ID - nothing was saved.',
            'token.max' => 'That access token is too long to be valid - check what you pasted. Nothing was saved.']);
        if ($d instanceof RedirectResponse) return $d;
        // The masked form says "leave blank to keep it" once saved; a first
        // save still needs the token.
        if (trim((string) ($d['token'] ?? '')) === ''
            && !$this->ads->platformConfig($this->biz($r), $platform)['connected']) {
            return $this->refused('token', 'Paste your access token to save this account.');
        }
        $this->ads->platformConnect($this->biz($r), $platform, $d['advertiser_id'], (string) ($d['token'] ?? ''), $d['name'] ?? null, $r->user());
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
        $d = $this->valid($r, ['id' => 'nullable|string|max:120', 'token' => 'nullable|string|max:4000',
            'test_event_code' => 'nullable|string|max:120', 'clear_token' => 'nullable|boolean'], [
            'id.max' => 'That Pixel / Dataset ID is too long to be an ID - check the paste. Nothing was saved.',
            'token.max' => 'That access token is too long to be valid - check the paste. Nothing was saved.']);
        if ($d instanceof RedirectResponse) return $d;
        // A token with no ID used to save into a card that still read
        // "Not configured", under a green "settings saved" toast: the
        // seller had pasted a real secret and had nothing working.
        // Blank-everything is the clear road and stays allowed.
        if (trim((string) ($d['token'] ?? '')) !== '' && trim((string) ($d['id'] ?? '')) === '') {
            return $this->refused('id', 'Enter the Pixel / Dataset ID as well as the token - a token alone cannot send events, so nothing was saved.');
        }
        $this->pixel->save($this->biz($r), $provider, $d, $r->user());
        return back()->with('success', strtoupper($provider) . ' pixel settings saved.');
    }
    public function pixelTest(Request $r, string $provider): RedirectResponse {
        abort_unless(in_array($provider, PixelService::PROVIDERS, true), 404);
        $res = $this->pixel->sendTest($this->biz($r), $provider);
        return $res['ok']
            ? back()->with('success', 'Test event sent: ' . ($this->pixel->view($this->biz($r))[$provider]['last']['response'] ?? ''))
            : $this->refused('pixel', 'Test event failed: ' . $res['error']);
    }
}
