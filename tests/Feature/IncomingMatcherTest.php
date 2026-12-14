<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\PbxSeat;
use App\Models\User;
use App\Services\Pbx\IncomingMatcher;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Incoming routing on the shared 096 (owner 2026-12-14: his SIM
 * call rang 2-3s then cut - app + directory both returned no seat
 * for a caller with no open order / outgoing call on file).
 */
class IncomingMatcherTest extends TestCase
{
    use RefreshDatabase;

    private function shopWithSeat(string $name): Business
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'im-'.uniqid(), 'status' => 'approved']);
        $user = User::create([
            'name' => $name.' Owner', 'email' => 'im-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $biz->id, 'is_owner' => true,
        ]);
        $seat = new PbxSeat(['business_id' => $biz->id, 'user_id' => $user->id, 'endpoint' => PbxSeat::endpointFor($biz->id)]);
        $seat->setPassword('seat-pass');
        $seat->save();
        app(SettingsService::class)->set("pbx.{$biz->id}.number", '09639224864');

        return $biz;
    }

    public function test_unknown_caller_rings_the_sole_seat_shop(): void
    {
        $biz = $this->shopWithSeat('Only Shop');

        $m = app(IncomingMatcher::class)->match('01315775550');

        $this->assertSame($biz->id, $m['business_id']);
        $this->assertNull($m['order_id']);
    }

    public function test_admin_junk_seat_zero_does_not_block_sole_seat_fallback(): void
    {
        $biz = $this->shopWithSeat('Only Real Shop');
        // Live junk: seat-0 / business_id 0 from platform admin,
        // with a PBX number setting - must never count as a shop.
        $admin = User::create([
            'name' => 'Platform Admin', 'email' => 'im-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'superadmin',
            'business_id' => null, 'is_owner' => false,
        ]);
        $junk = new PbxSeat(['business_id' => 0, 'user_id' => $admin->id, 'endpoint' => 'seat-0']);
        $junk->setPassword('seat-pass');
        $junk->save();
        app(SettingsService::class)->set('pbx.0.number', '09639224864');

        $m = app(IncomingMatcher::class)->match('01315775550');

        $this->assertSame($biz->id, $m['business_id']);
    }

    public function test_unknown_caller_never_rings_when_two_shops_have_seats(): void
    {
        $this->shopWithSeat('Shop A');
        $this->shopWithSeat('Shop B');

        $this->assertNull(app(IncomingMatcher::class)->match('01315775550'));
    }

    public function test_open_order_with_international_phone_format_matches(): void
    {
        $biz = $this->shopWithSeat('Order Shop');
        $this->shopWithSeat('Other Shop'); // no sole-shop fallback in play
        Order::create(['business_id' => $biz->id, 'invoice_no' => 'IM-1', 'customer_name' => 'Buyer', 'customer_phone' => '+8801712345678', 'customer_address' => 'Dhaka', 'status' => 'Pending', 'source' => 'WEB', 'subtotal' => 500, 'delivery_charge' => 60, 'grand_total' => 560]);

        $m = app(IncomingMatcher::class)->match('01712345678');

        $this->assertSame($biz->id, $m['business_id']);
        $this->assertNotNull($m['order_id']);
    }
}
