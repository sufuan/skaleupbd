<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner rule 2026-12-20: admin has ALL seller menus working directly
 * (his own shop) plus the extra admin Overview. No "choose a shop",
 * no 403, no redirect. View-as still enters seller shops.
 */
class PlatformAdminNoShopTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_seller_pages_open_directly(): void
    {
        $seller = Business::create(['name' => 'Seller', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert(['business_id' => $seller->id, 'subdomain' => 'sf-'.uniqid(), 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $admin = User::factory()->platformAdmin()->create();

        foreach (['/storefront', '/storefront/pages', '/storefront/settings', '/storefront/connect',
            '/orders', '/orders/create', '/pos', '/billing', '/settings', '/finance',
            '/inventory/products', '/customers', '/reports', '/call-center/dashboard',
            '/dashboard', '/admin', '/admin/storefronts', '/admin/sellers'] as $url) {
            $r = $this->actingAs($admin)->get($url); $this->assertSame(200, $r->status(), $url.' => '.$r->status().' '.substr(strip_tags((string) $r->getContent()),0,200));
        }
        // His own shop, never the seller's; seller list does not show it.
        $own = Business::where('public_id', ShopContext::ADMIN_SHOP)->first();
        $this->assertNotNull($own);
        $this->assertNotSame($seller->id, $own->id);
        $this->actingAs($admin)->get('/admin/sellers')->assertInertia(
            fn ($p) => $p->where('sellers', fn ($s) => collect($s)->every(fn ($r) => ($r['id'] ?? null) !== $own->id))
        );
    }

    public function test_seller_unchanged(): void
    {
        $biz = Business::create(['name' => 'Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert(['business_id' => $biz->id, 'subdomain' => 'sf-'.uniqid(), 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $owner = User::factory()->owner()->create(['business_id' => $biz->id]);
        $this->actingAs($owner)->get('/admin/storefronts')->assertForbidden();
        $this->actingAs($owner)->get('/storefront/pages')->assertOk();
    }

    public function test_simulation_shop_opens_on_same_domain(): void
    {
        if (! config('simulation.enabled')) {
            $this->markTestSkipped('simulation only');
        }
        $biz = Business::create(['name' => 'Sim Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert(['business_id' => $biz->id, 'subdomain' => 'sim-builder', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/shop/sim-builder')->assertOk();
        $this->assertStringEndsWith('/shop/sim-builder', \App\Models\Storefront::first()->subdomainUrl());
    }
}
