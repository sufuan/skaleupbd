<?php

namespace Tests\Feature;

use App\Http\Controllers\SimulationShopController;
use App\Models\ApiKey;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\User;
use App\Services\Integrations\IntegrationHost;
use App\Services\StorefrontService;
use App\Support\ShopContext;
use Database\Seeders\SimulationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * UI-redesign Storefront wiring (2026-12-20): design exact, backend
 * honest. No fake success, no sample shop, no page ever emptied by a
 * broken payload.
 */
class StorefrontBuilderWiringTest extends TestCase
{
    use RefreshDatabase;

    private function shop(array $wallet = ['balance' => 500, 'first_purchase_at' => 'now'], string $name = 'Real Shop'): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => $wallet['balance'],
            'first_purchase_at' => $wallet['first_purchase_at'] === 'now' ? now() : $wallet['first_purchase_at']]);
        $user = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true]);

        return [$biz, $user];
    }

    private function addressed(Business $biz, string $sub = null): Storefront
    {
        Storefront::updateOrCreate(['business_id' => $biz->id], ['subdomain' => $sub ?? 'shop-'.$biz->id, 'status' => 'draft']);

        return app(StorefrontService::class)->ensureFor($biz->id);
    }

    private function design(array $over = []): array
    {
        return array_merge([
            'theme' => 'noksha', 'palette' => 'plum', 'font' => 'classic',
            'layout' => ['hero' => 'right', 'cols' => '3'],
            'sections' => [
                ['uid' => 'hero', 'type' => 'hero', 'visible' => true, 'config' => ['scheme' => 'soft', 'spacing' => 'medium', 'layout' => 'right', 'icon' => 'layout', 'title' => '']],
                ['uid' => 'product', 'type' => 'product', 'visible' => true, 'config' => ['title' => '']],
                ['uid' => 'offer', 'type' => 'offer', 'visible' => true, 'config' => ['title' => '']],
                ['uid' => 'about', 'type' => 'about', 'visible' => true, 'config' => ['title' => '']],
                ['uid' => 'review', 'type' => 'review', 'visible' => false, 'config' => ['title' => '']],
                ['uid' => 'contact', 'type' => 'contact', 'visible' => true, 'config' => ['title' => '']],
            ],
            'copy' => ['heroTitle' => 'আমার আসল শিরোনাম', 'heroText' => 'আসল বর্ণনা', 'aboutText' => 'আমাদের আসল পরিচয়',
                'offerTitle' => 'আসল অফার', 'offerText' => 'শর্ত', 'deliveryText' => 'ডেলিভারি', 'returnText' => 'রিটার্ন'],
            'productTitle' => 'আমাদের Product', 'aboutTitle' => 'আমাদের সম্পর্কে', 'contactTitle' => 'আমাদের লিখুন',
            'footerText' => 'Footer', 'styles' => [], 'icons' => [], 'hidden' => [],
            'setup' => ['phone' => '01711111111', 'whatsapp' => '01711111111', 'deliveryInside' => '60', 'deliveryOutside' => '120'],
        ], $over);
    }

    public function test_admin_own_shop_gets_root_page_and_customize_opens_it(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->get('/storefront/pages')->assertOk()
            ->assertInertia(fn ($p) => $p->has('pages', 1));
        $biz = Business::where('public_id', ShopContext::ADMIN_SHOP)->firstOrFail();
        $root = Storefront::where('business_id', $biz->id)->firstOrFail()->rootPage();
        $this->assertNotNull($root);
        $this->assertNotEmpty(Storefront::where('business_id', $biz->id)->first()->branding['display_name']);
        $this->actingAs($admin)->get('/storefront')->assertOk()
            ->assertInertia(fn ($p) => $p->where('rootEditUrl', '/storefront/pages/'.$root->id.'/edit'));
        $this->actingAs($admin)->get('/storefront/pages/'.$root->id.'/edit')->assertOk();
        // Owner rule 2026-12-20: the Create Wizard always opens,
        // prefilled, even though the admin shop already exists.
        $this->actingAs($admin)->get('/storefront/wizard')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Wizard'));
    }

    public function test_create_page_accepts_all_templates_and_crud(): void
    {
        [$biz, $user] = $this->shop();
        $this->addressed($biz);
        foreach (StorefrontService::TEMPLATES as $tpl) {
            $this->actingAs($user)->post('/storefront/pages', ['name' => 'Page '.$tpl, 'template' => $tpl])
                ->assertRedirect();
            $this->assertDatabaseHas('storefront_pages', ['business_id' => $biz->id, 'template' => $tpl, 'name' => 'Page '.$tpl]);
        }
        $page = Storefront::where('business_id', $biz->id)->first()->pages()->where('template', 'noksha')->first();
        $this->assertSame('noksha', $page->draft_blocks['theme']);
        $this->actingAs($user)->get('/storefront/pages/'.$page->id.'/edit')->assertOk();
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/duplicate')->assertRedirect();
        $this->actingAs($user)->delete('/storefront/pages/'.$page->id)->assertRedirect();
        $this->assertSoftDeleted('storefront_pages', ['id' => $page->id]);
    }

    public function test_seller_without_address_is_sent_to_wizard_with_error(): void
    {
        [$biz, $user] = $this->shop();
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'Promo Page', 'template' => 'noksha'])
            ->assertRedirect('/storefront/wizard')->assertSessionHas('error');
    }

    public function test_setup_always_renders_and_published_gates(): void
    {
        [$biz, $user] = $this->shop();
        $this->actingAs($user)->get('/storefront/published')->assertRedirect('/storefront/wizard');
        $sf = $this->addressed($biz);
        $this->actingAs($user)->get('/storefront/setup')->assertOk(); // finished seller too
        $this->actingAs($user)->get('/storefront/published')->assertRedirect('/storefront/pages'); // draft
        $root = $sf->rootPage();
        $root->update(['published_blocks' => $root->draft_blocks, 'status' => 'live']);
        $sf->update(['status' => 'published', 'published_at' => now()]);
        $this->actingAs($user)->get('/storefront/published')->assertOk()
            ->assertInertia(fn ($p) => $p->where('rootEditUrl', '/storefront/pages/'.$root->id.'/edit'));
    }

    public function test_onboarding_step_seven_and_design_roundtrip_publish(): void
    {
        [$biz, $user] = $this->shop();
        Product::create(['business_id' => $biz->id, 'name' => 'Real Kurti', 'sku' => 'R1', 'price' => 990, 'stock_qty' => 5, 'is_active' => true]);
        $this->actingAs($user)->postJson('/storefront/onboarding', ['step' => 7, 'payload' => ['design' => $this->design()]])
            ->assertOk();
        $this->actingAs($user)->get('/storefront/wizard')->assertOk()
            ->assertInertia(fn ($p) => $p->where('products.0.name', 'Real Kurti')->where('products.0.stock', 5));

        // No fake agree tick in the design, so none is sent.
        $this->actingAs($user)->post('/storefront/wizard/publish', [
            'template' => 'noksha', 'name' => 'Real Shop', 'color' => '#5b314d',
            'slug' => 'real-shop-'.$biz->id, 'design' => $this->design(),
        ])->assertRedirect('/storefront/published');

        $root = Storefront::where('business_id', $biz->id)->first()->rootPage();
        $this->assertSame('noksha', $root->template);
        $this->assertSame('আমার আসল শিরোনাম', $root->published_blocks['design']['copy']['heroTitle']);
        $types = array_column($root->published_blocks['blocks'], 'type');
        $this->assertSame(['hero', 'products', 'offer', 'info', 'info', 'order_form'], $types); // hidden review excluded
        $this->assertSame('আমার আসল শিরোনাম', $root->published_blocks['blocks'][0]['props']['title']);
        $this->assertStringContainsString('আমাদের আসল পরিচয়', $root->published_blocks['blocks'][3]['props']['text']);
        // Reopening hydrates the saved design.
        $this->actingAs($user)->get('/storefront/pages/'.$root->id.'/edit')->assertOk()
            ->assertInertia(fn ($p) => $p->where('page.draft.design.theme', 'noksha'));
    }

    public function test_catastrophic_draft_never_touches_page_and_publish_guard(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $root = $sf->rootPage();
        $before = $root->draft_blocks;
        $this->actingAs($user)->postJson('/storefront/pages/'.$root->id.'/draft', ['blocks' => ['version' => 2, 'blocks' => []]])
            ->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/pages/'.$root->id.'/draft',
            ['design' => $this->design(['sections' => [['uid' => 'h', 'type' => 'hero', 'visible' => false, 'config' => []]]])])->assertUnprocessable();
        $this->assertSame($before, $root->fresh()->draft_blocks);

        // Real design saves, then an empty hero title blocks publish.
        $this->actingAs($user)->postJson('/storefront/pages/'.$root->id.'/draft', ['design' => $this->design()])->assertOk();
        $bad = $root->fresh()->draft_blocks;
        $bad['blocks'][0]['props']['title'] = '';
        $root->update(['draft_blocks' => $bad]);
        $this->actingAs($user)->post('/storefront/pages/'.$root->id.'/publish')->assertSessionHasErrors('blocks');

        $bad['blocks'] = [];
        $root->update(['draft_blocks' => $bad]);
        $this->actingAs($user)->post('/storefront/pages/'.$root->id.'/publish')->assertSessionHasErrors('blocks');

        $cd = ['version' => 2, 'blocks' => [
            ['id' => 'a', 'type' => 'products', 'props' => ['product_ids' => [], 'title' => '']],
            ['id' => 'b', 'type' => 'countdown', 'props' => ['ends_at' => '2020-01-01 00:00:00', 'hidden' => false]]]];
        $root->update(['draft_blocks' => $cd]);
        $this->actingAs($user)->post('/storefront/pages/'.$root->id.'/publish')->assertSessionHasErrors('blocks');
    }

    public function test_delivery_section_alias_and_admin_identity_exemption_only_own_shop(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'delivery', 'delivery_inside' => 70, 'delivery_outside' => 130])
            ->assertSessionHas('success');
        $this->assertSame(70.0, $sf->fresh()->deliveryInside());
        // Seller may not take the platform brand.
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'identity', 'display_name' => 'Scalenow Bd', 'theme_color' => '#411550'])
            ->assertSessionHas('error');

        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'identity', 'display_name' => 'Scalenow Bd', 'theme_color' => '#411550'])
            ->assertSessionHas('success');
        // View-as into the seller shop gets NO exemption.
        $this->actingAs($admin)->post(route('platform.viewAs.enter', $biz));
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'identity', 'display_name' => 'Scalenow Bd', 'theme_color' => '#411550'])
            ->assertSessionHas('error');
    }

    public function test_simulation_shop_response_status_and_headers(): void
    {
        [$biz] = $this->shop();
        $sf = $this->addressed($biz, 'sim-test-shop');
        $root = $sf->rootPage();
        $root->update(['published_blocks' => $root->draft_blocks, 'status' => 'live']);
        $sf->update(['status' => 'published', 'published_at' => now()]);
        $c = app(SimulationShopController::class);
        $res = $c->show(Request::create('/shop/sim-test-shop'), 'sim-test-shop');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringNotContainsString('HTTP/1.1', (string) $res->getContent());
        $this->assertStringNotContainsString('Content-Type:', (string) $res->getContent());
        $missing = $c->show(Request::create('/shop/sim-test-shop/nope'), 'sim-test-shop', 'nope');
        $this->assertSame(404, $missing->getStatusCode());
    }

    public function test_connect_test_order_honesty(): void
    {
        [$biz, $user] = $this->shop();
        $this->addressed($biz);
        // No key: error, no order.
        $this->actingAs($user)->post('/storefront/connect/test-order')->assertSessionHas('error');
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());
        ApiKey::create(['business_id' => $biz->id, 'key_hash' => hash('sha256', 'x'), 'label' => 'Storefront Connect Website']);
        // Simulated wrong key: real server error, still no order.
        $this->actingAs($user)->post('/storefront/connect/test-order', ['simulate_error' => 'key_wrong'])->assertSessionHas('error');
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());
        $this->actingAs($user)->post('/storefront/connect/test-order')->assertSessionHas('success');
        $this->assertSame(1, Order::where('business_id', $biz->id)->count());
    }

    public function test_effective_status_and_woo_status_map_not_connected(): void
    {
        [$biz, $user] = $this->shop();
        [$zero] = $this->shop(['balance' => 0, 'first_purchase_at' => 'now']);
        $host = app(IntegrationHost::class);
        $this->assertSame('active', $host->effectiveStatus('paused', $biz->id));
        $this->assertSame('pending', $host->effectiveStatus('pending', $biz->id));
        $this->assertSame('disabled', $host->effectiveStatus('disabled', $zero->id));
        $this->assertSame('paused', $host->effectiveStatus('active', $zero->id));

        $this->addressed($biz);
        $this->actingAs($user)->getJson('/storefront/integrations/woo/status-map?refresh=1')
            ->assertOk()->assertJson(['connected' => false, 'fetched' => false]);
        IntegrationConnection::create(['business_id' => $biz->id, 'platform' => 'woo',
            'site_url' => 'https://woo.example.test', 'status' => 'paused', 'public_token' => str_repeat('a', 32)]);
        $this->actingAs($user)->getJson('/storefront/integrations/woo')->assertOk()->assertJson(['status' => 'active']);
    }

    public function test_simulation_case_repair_and_has_paid_rule_unchanged(): void
    {
        $seeder = new SimulationSeeder;
        // Builder: bare published row from the old seed.
        $biz = Business::create(['name' => 'Sim Builder Shop', 'public_id' => 'sim-builder', 'status' => 'approved']);
        Storefront::create(['business_id' => $biz->id, 'subdomain' => 'sim-builder', 'status' => 'published']);
        $seeder->repairCase('builder', $biz);
        $seeder->repairCase('builder', $biz); // idempotent
        $root = Storefront::where('business_id', $biz->id)->first()->rootPage();
        $this->assertSame('live', $root->status);
        $this->assertNotEmpty($root->published_blocks);
        $this->assertSame(3, Product::where('business_id', $biz->id)->count());

        $woo = Business::create(['name' => 'Sim Woo', 'public_id' => 'sim-woo', 'status' => 'approved']);
        IntegrationConnection::create(['business_id' => $woo->id, 'platform' => 'woo', 'status' => 'paused',
            'site_url' => 'https://woo.example.test', 'public_token' => str_repeat('b', 32)]);
        $seeder->repairCase('woo', $woo);
        $this->assertSame('active', IntegrationConnection::where('business_id', $woo->id)->first()->status);

        // Rule 2 itself is untouched: a manual grant is not a purchase.
        [$unpaid] = $this->shop(['balance' => 5000, 'first_purchase_at' => null]);
        $this->assertFalse(app(StorefrontService::class)->hasPaid($unpaid->id));
    }

    public function test_builder_file_restored_with_bridge(): void
    {
        $html = file_get_contents(public_path('scalenow-bd-storefront-v2.html'));
        $this->assertStringContainsString('scalenow:ack', $html);
        $this->assertStringContainsString('Array.isArray(payload.products)', $html);
        $this->assertStringNotContainsString("|| '01712345678'", $html);
    }
}
