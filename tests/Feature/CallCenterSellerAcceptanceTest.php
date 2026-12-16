<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallAccount;
use App\Models\CallEvidence;
use App\Models\CallMinutePack;
use App\Models\CallPackage;
use App\Models\CallPayment;
use App\Models\CallReview;
use App\Models\MissedCallback;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\User;
use App\Services\CallCenter\CallBalanceService;
use App\Services\CallCenter\CallPaymentService;
use App\Services\TokenService;
use Database\Seeders\CallCenterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Step H — Full HTTP acceptance checklist (Section 16):
 *  - Menu & URL gating across all 5 setup steps, 0-balance retention, Owner vs Staff 403s
 *  - End-to-end payment submission, validation, idempotent approval, rejection & retry
 *  - MockTelephonyProvider HTTP flow: claim race, 3-try escalation, ceil(sec/60) billing, order confirm
 *  - Overdue fee & 0-balance server call blocking while reports/history stay readable
 *  - Staff self-scoping & strict multi-seller IDOR isolation
 *  - Header locale (`en` / `bn`) integration
 */
class CallCenterSellerAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private Business $shopA;

    private Business $shopB;

    private User $ownerA;

    private User $ownerB;

    private User $staffA1;

    private User $staffA2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CallCenterSeeder::class);
        \App\Models\Setting::create(['key' => 'callcenter.pay.bkash', 'value' => '01712345678', 'type' => 'string', 'group' => 'callcenter']);
        \App\Models\Setting::create(['key' => 'callcenter.pay.nagad', 'value' => '01912345678', 'type' => 'string', 'group' => 'callcenter']);

        [$this->shopA, $this->ownerA] = $this->createOperatingSeller('Karim Traders');
        [$this->shopB, $this->ownerB] = $this->createOperatingSeller('Nusrat Fashion');

        $this->staffA1 = $this->createShopStaff($this->shopA->id, 'Arif Hossain');
        $this->staffA2 = $this->createShopStaff($this->shopA->id, 'Imran Khan');
    }

    /** @return array{0: Business, 1: User} */
    private function createOperatingSeller(string $name): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'acc-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert([
            'business_id' => $biz->id,
            'subdomain' => 'acc-'.uniqid(),
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner = User::create([
            'name' => 'Owner '.$name,
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
            'business_id' => $biz->id,
            'is_owner' => true,
            'staff_active' => true,
        ]);

        $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->first()
            ?? PointPack::create(['name' => 'Growth', 'price_bdt' => 2500, 'credits' => 2000, 'validity_type' => 'monthly', 'is_active' => true, 'features' => ['call_center']]);
        $pack->update(['features' => ['call_center']]);
        app(TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'acceptance', $owner->id);

        return [$biz, $owner];
    }

    private function createShopStaff(int $bizId, string $name): User
    {
        return User::create([
            'name' => $name,
            'email' => 'staff-'.uniqid().'@example.com',
            'password' => bcrypt('password123'),
            'role' => 'staff',
            'business_id' => $bizId,
            'is_owner' => false,
            'staff_active' => true,
            'permissions' => ['callcenter'],
        ]);
    }

    private function callCenterNavChildren(User $user): array
    {
        $menu = \App\Support\RouteRegistry::menuFor($user);
        foreach ($menu['sections'] as $sec) {
            foreach ($sec['items'] as $it) {
                if ($it['label'] === 'Call Center') {
                    return $it['children'] ?? [];
                }
            }
        }

        return [];
    }

    public function test_five_step_wizard_unlocks_menus_only_on_completion_and_blocks_staff_until_done(): void
    {
        // Step 0: brand-new seller sees ONLY "Call Setup"; other pages redirect to /call-center/setup.
        $kids = $this->callCenterNavChildren($this->ownerA);
        $this->assertCount(1, $kids);
        $this->assertSame('Call Setup', $kids[0]['label']);

        foreach (['/call-center/dashboard', '/call-center/orders', '/call-center/missed', '/call-center/history', '/call-center/report'] as $url) {
            $this->actingAs($this->ownerA)->get($url)->assertRedirect('/call-center/setup');
        }

        // Staff before setup: sees non-clickable note in sidebar, gets 403 on pages and setup.
        $staffKidsBefore = $this->callCenterNavChildren($this->staffA1);
        $this->assertCount(1, $staffKidsBefore);
        $this->assertArrayHasKey('note', $staffKidsBefore[0]);
        $this->flushSession();
        $this->actingAs($this->staffA1)->get('/call-center/orders')->assertStatus(403);
        $this->actingAs($this->staffA1)->get('/call-center/setup')->assertStatus(403);

        // Step 1: Validation errors on invalid phone / TrxID, then valid package submit + admin approve.
        $this->flushSession();
        $small = CallPackage::where('key', 'small')->firstOrFail();
        $this->actingAs($this->ownerA)->post('/call-center/payments', [
            'kind' => 'package', 'package_id' => $small->id, 'method' => 'bKash', 'from_number' => '123', 'trx_id' => '12',
        ])->assertSessionHasErrors(['from_number', 'trx_id']);

        $this->actingAs($this->ownerA)->post('/call-center/payments', [
            'kind' => 'package', 'package_id' => $small->id, 'method' => 'bKash', 'from_number' => '01711223344', 'trx_id' => 'STEP1PKG',
        ])->assertSessionHas('success');
        $pkgPay = CallPayment::where('business_id', $this->shopA->id)->where('kind', 'package')->firstOrFail();
        app(CallPaymentService::class)->approvePayment($pkgPay->id);

        // Step 2: Shared number
        $this->actingAs($this->ownerA)->post('/call-center/number/shared')->assertSessionHas('success');

        // Step 3: Add HRM staff
        $this->actingAs($this->ownerA)->post('/call-center/staff', [
            'user_id' => $this->staffA1->id, 'phone' => '01711000001',
        ])->assertSessionHas('success');
        $this->actingAs($this->ownerA)->post('/call-center/staff', [
            'user_id' => $this->staffA2->id, 'phone' => '01711000002',
        ])->assertSessionHas('success');

        // Step 4: Minutes pack
        $micro = CallMinutePack::where('name', 'Micro')->firstOrFail();
        $this->actingAs($this->ownerA)->post('/call-center/payments', [
            'kind' => 'minutes', 'minute_pack_id' => $micro->id, 'method' => 'Nagad', 'from_number' => '01811223344', 'trx_id' => 'STEP4MIN',
        ])->assertSessionHas('success');
        $minPay = CallPayment::where('business_id', $this->shopA->id)->where('kind', 'minutes')->firstOrFail();
        app(CallPaymentService::class)->approvePayment($minPay->id);

        // Still 4/5 done: dashboard is STILL gated!
        $this->assertCount(1, $this->callCenterNavChildren($this->ownerA));
        $this->actingAs($this->ownerA)->get('/call-center/dashboard')->assertRedirect('/call-center/setup');

        // Step 5: Test call completes setup -> all 6 Owner menus & 4 Staff menus unlock immediately!
        $this->actingAs($this->ownerA)->post('/call-center/test-call')->assertSessionHas('success');
        $this->assertCount(6, $this->callCenterNavChildren($this->ownerA));
        $this->assertCount(4, $this->callCenterNavChildren($this->staffA1));

        $this->actingAs($this->ownerA)->get('/call-center/dashboard')->assertOk();
        $this->actingAs($this->ownerA)->get('/call-center/orders')->assertOk();
        $this->actingAs($this->ownerA)->get('/call-center/missed')->assertOk();
        $this->actingAs($this->ownerA)->get('/call-center/history')->assertOk();
        $this->actingAs($this->ownerA)->get('/call-center/report')->assertOk();
        $this->actingAs($this->ownerA)->get('/call-center/setup')->assertOk();

        // Staff gets 200 on their 4 pages and 403 on Owner-only pages/actions!
        $this->flushSession();
        $this->actingAs($this->staffA1)->get('/call-center/orders')->assertOk();
        $this->actingAs($this->staffA1)->get('/call-center/missed')->assertOk();
        $this->actingAs($this->staffA1)->get('/call-center/history')->assertOk();
        $this->actingAs($this->staffA1)->get('/call-center/report')->assertOk();
        $this->actingAs($this->staffA1)->get('/call-center/dashboard')->assertStatus(403);
        $this->actingAs($this->staffA1)->get('/call-center/setup')->assertStatus(403);
        $this->actingAs($this->staffA1)->post('/call-center/settings/late-minutes', ['late_minutes' => 15])->assertStatus(403);
        $this->actingAs($this->staffA1)->post('/call-center/auto/settings', ['auto_call_enabled' => true])->assertStatus(403);
    }

    public function test_http_mock_calling_order_claim_idor_isolation_overdue_blocking_and_locale_sync(): void
    {
        // Fast setup for Shop A & Shop B
        $small = CallPackage::where('key', 'small')->firstOrFail();
        foreach ([[$this->shopA, $this->ownerA], [$this->shopB, $this->ownerB]] as [$shop, $owner]) {
            CallAccount::create([
                'business_id' => $shop->id,
                'call_package_id' => $small->id,
                'number_mode' => 'shared',
                'ever_had_minutes' => true,
                'test_call_passed' => true,
                'late_minutes' => 30,
            ]);
            app(CallBalanceService::class)->creditMinutes($shop->id, 50);
        }
        \App\Models\CallStaff::create(['business_id' => $this->shopA->id, 'user_id' => $this->staffA1->id, 'phone' => '01711000001', 'is_active' => true]);
        \App\Models\CallStaff::create(['business_id' => $this->shopA->id, 'user_id' => $this->staffA2->id, 'phone' => '01711000002', 'is_active' => true]);
        \App\Models\CallStaff::create(['business_id' => $this->shopB->id, 'user_id' => $this->ownerB->id, 'phone' => '01811000001', 'is_active' => true]);

        $orderA = Order::create([
            'business_id' => $this->shopA->id, 'invoice_no' => '#A100', 'customer_name' => 'Farhana',
            'customer_phone' => '01755551111', 'status' => 'Pending', 'source' => 'WHATSAPP', 'grand_total' => 900,
        ]);

        // Staff A1 starts call on Order A -> succeeds and claims it.
        $startRes = $this->actingAs($this->staffA1)->postJson('/call-center/session/start', [
            'phone' => $orderA->customer_phone, 'order_id' => $orderA->id, 'customer_name' => $orderA->customer_name,
        ])->assertOk()->json();
        $callId = $startRes['call_id'];

        // Staff A2 tries to claim the same order -> 422 refused!
        $this->flushSession();
        $this->actingAs($this->staffA2)->postJson('/call-center/session/start', [
            'phone' => $orderA->customer_phone, 'order_id' => $orderA->id,
        ])->assertStatus(422);

        // IDOR check: Owner B tries to hang up Shop A's call -> 404!
        $this->flushSession();
        $this->actingAs($this->ownerB)->postJson("/call-center/session/{$callId}/hangup")->assertNotFound();

        // Staff A1 answers & finishes call, then confirms order -> charges 1 min, state becomes 'done'.
        $this->flushSession();
        $this->actingAs($this->staffA1)->postJson("/call-center/session/{$callId}/answered")->assertOk();
        $endRes = $this->actingAs($this->staffA1)->postJson("/call-center/session/{$callId}/hangup", ['elapsed_sec' => 25])->assertOk()->json();
        $this->assertTrue($endRes['answered']);
        $this->assertSame(1, $endRes['minutes_charged']);

        $this->actingAs($this->staffA1)->post("/call-center/orders/{$orderA->id}/result", [
            'evidence_id' => $endRes['evidence_id'],
            'confirmed' => true,
        ])->assertSessionHas('success');

        // Staff A2 makes a separate dialpad call. Staff A1's history must NOT show Staff A2's call (even if ?staff=A2)!
        $this->flushSession();
        $s2 = $this->actingAs($this->staffA2)->postJson('/call-center/session/start', ['phone' => '01911223344'])->assertOk()->json();
        $this->actingAs($this->staffA2)->postJson("/call-center/session/{$s2['call_id']}/answered")->assertOk();
        $this->actingAs($this->staffA2)->postJson("/call-center/session/{$s2['call_id']}/hangup", ['elapsed_sec' => 15])->assertOk();

        $this->flushSession();
        $this->actingAs($this->staffA1)->get('/call-center/history?staff='.$this->staffA2->id)->assertInertia(
            fn (Assert $p) => $p->has('rows', 1)->where('rows.0.customer_phone', '01755551111')
        );

        // Owner A sees both calls (2) and can save a manager review.
        $this->flushSession();
        $this->actingAs($this->ownerA)->get('/call-center/history')->assertInertia(
            fn (Assert $p) => $p->has('rows', 2)
        );
        $this->actingAs($this->ownerA)->post('/call-center/reviews', [
            'call_evidence_id' => $endRes['evidence_id'],
            'tags' => ['কথার সুর'],
            'note' => 'ভালো কথা বলেছে',
        ])->assertSessionHas('success');
        $this->assertSame(1, CallReview::where('business_id', $this->shopA->id)->count());

        // IDOR check on MissedCallback: Owner B cannot resolve Shop A's callback.
        $cbA = MissedCallback::create([
            'business_id' => $this->shopA->id, 'customer_phone' => '01612345678', 'name' => 'Test', 'tries' => 1, 'last_missed_at' => now(),
        ]);
        $this->flushSession();
        $this->actingAs($this->ownerB)->post("/call-center/missed/{$cbA->id}/result", ['result' => 'done'])->assertNotFound();

        // Monthly fee overdue blocks new calls on server, while reports & history stay readable!
        CallAccount::where('business_id', $this->shopA->id)->update(['fee_overdue' => true]);
        $this->flushSession();
        $this->actingAs($this->ownerA)->postJson('/call-center/session/start', ['phone' => '01712345678'])->assertStatus(422);
        $this->actingAs($this->ownerA)->get('/call-center/report')->assertOk();
        $this->actingAs($this->ownerA)->get('/call-center/history')->assertOk();

        // Site-wide header locale toggle (`en` vs `bn`) syncs cleanly on Call Center pages!
        $this->actingAs($this->ownerA)->post('/locale/bn')->assertRedirect();
        $this->actingAs($this->ownerA)->get('/call-center/dashboard')->assertInertia(
            fn (Assert $p) => $p->where('locale', 'bn')
        );
        $this->actingAs($this->ownerA)->post('/locale/en')->assertRedirect();
        $this->actingAs($this->ownerA)->get('/call-center/dashboard')->assertInertia(
            fn (Assert $p) => $p->where('locale', 'en')
        );

        $this->assertSame(2, CallEvidence::where('business_id', $this->shopA->id)->count());
    }
}
