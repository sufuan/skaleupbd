<?php
namespace App\Http\Controllers;
use App\Services\MetaAdsService;
use Illuminate\Http\{RedirectResponse,Request};
use Inertia\{Inertia,Response};
class MetaAdsController extends Controller {
    public function __construct(private readonly MetaAdsService $ads) {}
    private function biz(Request $r): int { return \App\Support\ShopContext::id($r); }
    public function index(Request $r): Response {
        return Inertia::render('Ads/Index',['ads'=>$this->ads->dashboard($this->biz($r))]);
    }
    public function connect(Request $r): RedirectResponse {
        $d=$r->validate(['ad_account_id'=>'required|string','token'=>'required|string']);
        $res=$this->ads->connect($this->biz($r),$d['ad_account_id'],$d['token'],$r->user());
        return back()->with($res['ok']?'success':'error',$res['ok']?'Ad account connected: '.$res['name']:$res['error']);
    }
    public function disconnect(Request $r): RedirectResponse {
        $this->ads->disconnect($this->biz($r),$r->user()); return back()->with('success','Ad account disconnected.');
    }
}
