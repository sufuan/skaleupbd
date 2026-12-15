<?php
namespace App\Services;
use Illuminate\Support\Facades\Http;
/** Per-seller Meta Ads via the seller's own token - no BM verification
 *  on our side (owner 2026-12-15). Token encrypted in settings. */
class MetaAdsService {
    public function __construct(private readonly SettingsService $s) {}
    public function config(int $biz): array {
        return ['ad_account_id'=>(string)$this->s->get("meta_ads.{$biz}.account",''),
            'connected'=>(string)$this->s->get("meta_ads.{$biz}.token_enc",'')!==''];
    }
    public function connect(int $biz,string $account,string $token,$actor): array {
        $account='act_'.preg_replace('/\D/','',$account);
        $r=Http::timeout(15)->get("https://graph.facebook.com/v21.0/{$account}",['fields'=>'name,currency,account_status','access_token'=>$token]);
        if(!$r->successful()) return ['ok'=>false,'error'=>$r->json('error.message')??'Meta refused this token/account.'];
        $this->s->setLogged("meta_ads.{$biz}.account",$account,$actor);
        $this->s->setLogged("meta_ads.{$biz}.token_enc",MetaGraphService::encrypt($token),$actor);
        return ['ok'=>true,'name'=>$r->json('name')];
    }
    public function disconnect(int $biz,$actor): void {
        $this->s->setLogged("meta_ads.{$biz}.token_enc",'',$actor);
        $this->s->setLogged("meta_ads.{$biz}.account",'',$actor);
    }
    public function dashboard(int $biz): array {
        $cfg=$this->config($biz); if(!$cfg['connected']) return ['connected'=>false,'campaigns'=>[],'insights'=>null];
        $token=MetaGraphService::decrypt($this->s->get("meta_ads.{$biz}.token_enc"));
        $base="https://graph.facebook.com/v21.0/{$cfg['ad_account_id']}";
        $c=Http::timeout(15)->get("{$base}/campaigns",['fields'=>'name,status,objective,daily_budget','limit'=>50,'access_token'=>$token]);
        $i=Http::timeout(15)->get("{$base}/insights",['fields'=>'spend,impressions,clicks,ctr,cpc','date_preset'=>'last_30d','access_token'=>$token]);
        return ['connected'=>true,'ad_account_id'=>$cfg['ad_account_id'],
            'campaigns'=>$c->successful()?($c->json('data')??[]):[],
            'insights'=>$i->successful()?(($i->json('data')??[])[0]??null):null,
            'error'=>$c->successful()?null:($c->json('error.message')??'Meta error')];
    }
}
