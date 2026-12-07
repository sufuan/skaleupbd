<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CourierMethod;
use App\Models\PointPack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Owner finding (2026-12-02): the Send to Courier modal listed only
 * the couriers a shop had already connected, so Steadfast / RedX /
 * Carrybee looked unsupported. Implemented-but-unconnected couriers
 * must stay discoverable as "Not connected" cards, computed in one
 * place: CourierMethod::unconnectedImplemented().
 */
class CourierDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function registerShop(string $email, string $shopName): Business
    {
        if (auth()->check()) {
            $this->post(route('logout'));
        }

        $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();

        $response = $this->post(route('register.store'), [
            'name' => 'Discovery Seller',
            'shop_name' => $shopName,
            'email' => $email,
            'mobile' => '01712345678',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'pack_id' => $pack->id,
        ]);
        $response->assertRedirect(route('dashboard', absolute: false));

        return Business::where('email', $email)->firstOrFail();
    }

    private function types(array $rows): array
    {
        return array_column($rows, 'type');
    }

    public function test_fresh_shop_sees_every_api_courier_as_unconnected(): void
    {
        $biz = $this->registerShop('disc-fresh@example.com', 'Discovery Fresh Shop');

        $types = $this->types(CourierMethod::unconnectedImplemented($biz->id));

        $this->assertSame(
            ['PATHAO', 'STEADFAST', 'CARRYBEE', 'PAPERFLY'],
            $types,
            'a fresh shop (only the default manual method) must see the four implemented API couriers as connectable (owner order 2026-12-08: only implemented couriers are listed)'
        );
    }

    public function test_connected_and_inactive_connections_are_handled(): void
    {
        $biz = $this->registerShop('disc-mixed@example.com', 'Discovery Mixed Shop');

        CourierMethod::create([
            'business_id' => $biz->id, 'courier_type' => 'PATHAO', 'name' => 'Pathao',
            'is_active' => true, 'credentials' => [],
        ]);
        CourierMethod::create([
            'business_id' => $biz->id, 'courier_type' => 'STEADFAST', 'name' => 'Steadfast',
            'is_active' => false, 'credentials' => [],
        ]);

        $types = $this->types(CourierMethod::unconnectedImplemented($biz->id));

        $this->assertNotContains('PATHAO', $types, 'an active connection is connected');
        $this->assertContains('STEADFAST', $types, 'an inactive connection still counts as not connected');
        $this->assertNotContains('REDX', $types, 'RedX is not in the implemented list (owner order 2026-12-08)');
        $this->assertNotContains('ECOURIER', $types, 'eCourier is not in the implemented list (owner order 2026-12-08)');
        $this->assertNotContains('BAHOK', $types, 'Bahok is not implemented (owner order 2026-12-08)');
        $this->assertContains('CARRYBEE', $types);
    }

    public function test_ready_to_ship_page_carries_the_unconnected_list(): void
    {
        $biz = $this->registerShop('disc-ready@example.com', 'Discovery Ready Shop');
        $biz->forceFill(['status' => 'approved', 'approved_at' => now()])->save();
        // An operating shop: it finished store setup (hosted store),
        // so the StoreSetupGate lets it reach the delivery pages. A
        // fresh shop's auto-seeded manual courier method alone no
        // longer counts as setup (owner spec 2026-12-07).
        \Illuminate\Support\Facades\DB::table('storefronts')->insert([
            'business_id' => $biz->id,
            'subdomain'   => 'disc-ready',
            'status'      => 'draft',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        $owner = \App\Models\User::where('business_id', $biz->id)->firstOrFail();

        $this->actingAs($owner)
            ->get('/delivery/ready')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Delivery/ReadyToShip')
                ->has('unconnectedCouriers', 4)
                ->where('unconnectedCouriers.0.type', 'PATHAO')
                ->where('unconnectedCouriers.1.label', 'Steadfast')
            );
    }
}
