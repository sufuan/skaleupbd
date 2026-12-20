<?php
namespace Tests\Feature;
use App\Models\{Business,PbxSeat,User};
use App\Services\{MetaAdsService,SettingsService};
use App\Services\Pbx\IncomingMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class DedicatedNumberAdsTest extends TestCase {
 use RefreshDatabase;
 private function shop(string $n,string $num): Business {
  $b=Business::create(['name'=>$n,'public_id'=>'dn-'.uniqid(),'status'=>'approved']);
  $u=User::create(['name'=>$n,'email'=>'dn-'.uniqid().'@e.com','password'=>bcrypt('password123'),'role'=>'admin','business_id'=>$b->id,'is_owner'=>true]);
  $s=new PbxSeat(['business_id'=>$b->id,'user_id'=>$u->id,'endpoint'=>PbxSeat::endpointFor($b->id)]); $s->setPassword('x'); $s->save();
  app(SettingsService::class)->set("pbx.{$b->id}.number",$num); return $b;
 }
 public function test_did_routes_unknown_caller_to_owning_shop(): void {
  $a=$this->shop('A','09611111111'); $this->shop('B','09622222222');
  $m=app(IncomingMatcher::class)->match('01999999999','09611111111');
  $this->assertSame($a->id,$m['business_id']);
 }
 public function test_ads_connect_and_dashboard_via_token(): void {
  $b=$this->shop('Ads','09633333333');
  Http::fake(['graph.facebook.com/*'=>Http::sequence()
   ->push(['name'=>'My Ads','currency'=>'BDT'],200)
   ->push(['data'=>[['id'=>'1','name'=>'Eid','status'=>'ACTIVE','objective'=>'OUTCOME_SALES']]],200)
   ->push(['data'=>[['spend'=>'500','impressions'=>'1000','clicks'=>'50']]],200)]);
  $svc=app(MetaAdsService::class);
  $this->assertTrue($svc->connect($b->id,'123','tok',null)['ok']);
  $d=$svc->dashboard($b->id);
  $this->assertTrue($d['connected']); $this->assertSame('Eid',$d['campaigns'][0]['name']);
  $this->assertSame(500.0,$d['insights']['spend']); // daily insight rows are summed now, not passed through as Meta's string
 }
}
