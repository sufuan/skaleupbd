<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Business;
use App\Models\CourierMethod;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\TokenLedger;
use App\Models\User;
use App\Models\WorkEvent;
use App\Services\FinanceService;
use App\Services\OrderService;
use App\Services\SettlementService;
use App\Services\SidebarCountsService;
use App\Services\StorefrontService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Part1AdminE2eFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->platformAdmin()->create();
    }

    public function test_admin_wizard_publishes_with_default_scalenow_name_and_lapse_sweep_skips_admin_shop(): void
    {
        $this->actingAs($this->admin)->post('/storefront/wizard/publish', [
            'template' => 'noksha',
            'name' => 'Scalenow Bd',
            'color' => '#411550',
            'slug' => 'scalenow-admin',
        ])->assertRedirect('/storefront/published');

        $adminBiz = ShopContext::adminShopId();
        $sf = Storefront::where('business_id', $adminBiz)->firstOrFail();
        $this->assertSame('published', $sf->status);
        $this->assertSame('Scalenow Bd', $sf->branding['display_name']);

        // Fast-forward past grace period: Admin's own storefront must never be auto-unpublished.
        $sf->update(['published_at' => now()->subDays(30)]);
        app(StorefrontService::class)->lapseSweep();
        $this->assertSame('published', $sf->fresh()->status);
    }

    public function test_admin_unmatched_courier_settlement_records_work_event_on_admin_shop(): void
    {
        $adminBiz = ShopContext::adminShopId();
        $this->actingAs($this->admin);

        $res = app(SettlementService::class)->matchUpload(
            $adminBiz,
            [['invoice' => 'NO-SUCH-INV-999', 'paid_amount' => 500]],
            true,
            $this->admin,
            'manual',
        );

        $this->assertCount(1, $res['unmatched']);
        $event = WorkEvent::where('kind', 'settlement_difference')->latest('id')->first();
        $this->assertNotNull($event);
        $this->assertSame($adminBiz, (int) $event->business_id);
    }

    public function test_admin_hidden_menus_and_sidebar_counts_use_admin_shop(): void
    {
        $adminBiz = ShopContext::adminShopId();

        // Hide 'Ads' in Features & Menu for admin's shop
        $this->actingAs($this->admin)->post('/settings/features-menu', ['hidden' => ['Ads']])
            ->assertSessionHas('success');

        $page = $this->actingAs($this->admin)->get('/orders')->assertOk()->viewData('page')['props'];
        $labels = collect($page['nav']['sections'] ?? [])->flatMap(fn ($s) => collect($s['items'] ?? [])->pluck('label'))->all();
        $this->assertNotContains('Ads', $labels);

        // Create a Pending order in admin's shop -> SidebarCountsService must count it
        Order::create([
            'business_id' => $adminBiz, 'invoice_no' => 'ADM100',
            'customer_name' => 'Buyer', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'source' => 'DIRECT', 'subtotal' => 500, 'grand_total' => 500,
        ]);
        $counts = app(SidebarCountsService::class)->countsFor($this->admin, null);
        $this->assertGreaterThanOrEqual(1, $counts['orders_list']);
    }

    public function test_deleting_order_with_advance_voids_finance_advance_transaction(): void
    {
        $adminBiz = ShopContext::adminShopId();
        app(FinanceService::class)->ensureCategories($adminBiz);
        if (! FinanceAccount::where('business_id', $adminBiz)->exists()) {
            FinanceAccount::create(['business_id' => $adminBiz, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0, 'active' => true]);
        }

        $order = app(OrderService::class)->create($adminBiz, [
            'customer_name' => 'Advance Buyer', 'customer_phone' => '01712345678',
            'customer_address' => 'Dhaka', 'source' => 'DIRECT', 'advance' => 300,
            'items' => [['name' => 'Item A', 'qty' => 1, 'price' => 1000]],
        ], $this->admin);

        $liveBefore = FinanceTransaction::where('business_id', $adminBiz)
            ->where('type', 'advance')->where('ref_type', 'order')->where('ref_id', $order->id)
            ->whereNull('voided_at')->whereNull('reversal_of')->count();
        $this->assertSame(1, $liveBefore);

        $this->actingAs($this->admin)->delete("/orders/{$order->id}", ['reason' => 'Test delete'])
            ->assertRedirect('/orders');

        $this->assertFalse(Order::whereKey($order->id)->exists());
        $liveAfter = FinanceTransaction::where('business_id', $adminBiz)
            ->where('type', 'advance')->where('ref_type', 'order')->where('ref_id', $order->id)
            ->whereNull('voided_at')->whereNull('reversal_of')->count();
        $this->assertSame(0, $liveAfter);
        $this->assertSame(0, TokenLedger::where('business_id', $adminBiz)->count());
    }

    public function test_storefront_overview_includes_woo_and_api_summaries(): void
    {
        $adminBiz = ShopContext::adminShopId();
        IntegrationConnection::create([
            'business_id' => $adminBiz, 'platform' => 'woo', 'status' => 'active',
            'site_url' => 'https://example-shop.test', 'webhook_token' => 'tok-'.uniqid(),
        ]);
        ApiKey::create([
            'business_id' => $adminBiz, 'key_hash' => hash('sha256', 'secret-key'),
            'last4' => '9999', 'label' => 'Storefront Connect Website',
        ]);

        $props = $this->actingAs($this->admin)->get('/storefront')->assertOk()->viewData('page')['props'];
        $this->assertSame('https://example-shop.test', $props['wooSummary']['site_url'] ?? null);
        $this->assertSame('9999', $props['apiSummary']['last4'] ?? null);
    }

    public function test_admin_update_channels_sets_channels_business_id_to_admin_shop(): void
    {
        $seller = Business::create(['id' => 1, 'name' => 'Seller One', 'public_id' => 'seller-one', 'status' => 'approved']);
        $adminBiz = ShopContext::adminShopId();
        $this->assertNotSame($seller->id, $adminBiz);

        $this->actingAs($this->admin)->post('/settings/channels', [
            'app_id' => '123456',
            'facebook_account_id' => '999888',
            'facebook_page_name' => 'Admin Page',
        ])->assertSessionHas('success');

        $savedBiz = (int) app(\App\Services\SettingsService::class)->get('channels.business_id', 0);
        $this->assertSame($adminBiz, $savedBiz);
    }

    public function test_seller_cannot_access_admin_call_center_routes(): void
    {
        $biz = Business::create(['name' => 'Seller Two', 'public_id' => 's2-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert(['business_id' => $biz->id, 'subdomain' => 'sf-'.uniqid(), 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $seller = User::factory()->owner()->create(['business_id' => $biz->id]);

        $this->actingAs($seller)->get('/admin/call-center')->assertForbidden();
        $this->actingAs($seller)->get('/admin/call-center/packages-pricing')->assertForbidden();
    }
}
