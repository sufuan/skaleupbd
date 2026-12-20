<?php

namespace Tests\Feature;

use App\Models\DeletionLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSource;
use App\Models\Purchase;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Settings completion vs EcomDrive: Order Sources add/edit/delete with
 * order counts, Templates tabs (Invoice/Sticker/Purchase Voucher/
 * Shipping Label/Message) saved and used by their print pages, App
 * Integration cards, Advanced sections, Deletion Logs restore.
 */
class SettingsCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Pass the store-setup gate the same way PrintSizeTest does.
        foreach ([1, 2] as $biz) {
            \App\Models\IntegrationConnection::create([
                'business_id' => $biz, 'platform' => 'woo', 'site_url' => "https://shop{$biz}.example",
                'status' => 'pending', 'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
                'webhook_secret_enc' => 'whsec_test1234', 'webhook_secret_last4' => '1234',
                'public_token' => 'tok_' . str_repeat((string) $biz, 44), 'failure_count' => 0,
            ]);
        }
        // Fund both shops so the zero-balance view-only block stays off.
        $pack = \App\Models\PointPack::create([
            'name' => 'Fund Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => [],
        ]);
        foreach ([1, 2] as $biz) {
            app(\App\Services\TokenService::class)->purchase($biz, $pack->id, 500, 'test', null, null);
        }
    }

    private function seller(int $biz = 1): User
    {
        return User::factory()->create(['business_id' => $biz, 'is_owner' => true]);
    }

    private function order(array $attrs = []): Order
    {
        $order = Order::create(array_merge([
            'business_id' => 1, 'invoice_no' => 'OB1001', 'customer_name' => 'Karim',
            'customer_phone' => '01712345678', 'source' => 'FB', 'status' => 'Pending',
            'subtotal' => 500, 'grand_total' => 560, 'delivery_charge' => 60,
        ], $attrs));
        OrderItem::create(['order_id' => $order->id, 'name' => 'Shirt', 'sku' => 'SH-1', 'qty' => 1, 'price' => 500, 'cost' => 300]);

        return $order;
    }

    public function test_order_source_add_edit_delete_and_order_count(): void
    {
        $seller = $this->seller();
        OrderSource::create(['business_id' => 1, 'code' => 'FB', 'label' => 'Facebook', 'is_visible' => true, 'sort' => 0]);
        $this->order();

        // Add: code derived from label, unique per shop.
        $this->actingAs($seller)->post('/settings/sources/add', ['label' => 'Daraz Shop'])
            ->assertSessionHasNoErrors();
        $custom = OrderSource::where('business_id', 1)->where('code', 'DARAZ_SHOP')->firstOrFail();
        $this->actingAs($seller)->post('/settings/sources/add', ['label' => 'Daraz Shop']);
        $this->assertTrue(OrderSource::where('business_id', 1)->where('code', 'DARAZ_SHOP_2')->exists());

        // Edit single source.
        $this->actingAs($seller)->patch("/settings/sources/{$custom->id}", ['label' => 'Daraz', 'is_visible' => false])
            ->assertSessionHasNoErrors();
        $this->assertSame('Daraz', $custom->fresh()->label);
        $this->assertFalse((bool) $custom->fresh()->is_visible);

        // Settings page carries order counts + system flag.
        $this->actingAs($seller)->get('/settings')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Settings/Index')
                ->where('m2.sources.0.order_count', 1)
                ->where('m2.sources.0.is_system', true));

        // Delete custom source with no orders: works.
        $this->actingAs($seller)->delete("/settings/sources/{$custom->id}")->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('order_sources', ['id' => $custom->id]);

        // System source and source carrying orders: refused.
        $fb = OrderSource::where('code', 'FB')->firstOrFail();
        $this->actingAs($seller)->delete("/settings/sources/{$fb->id}")->assertSessionHas('error');
        $this->assertDatabaseHas('order_sources', ['id' => $fb->id]);
        $used = OrderSource::create(['business_id' => 1, 'code' => 'MELA', 'label' => 'Mela', 'is_visible' => true, 'sort' => 9]);
        $this->order(['invoice_no' => 'OB1002', 'source' => 'MELA']);
        $this->actingAs($seller)->delete("/settings/sources/{$used->id}")->assertSessionHas('error');
        $this->assertDatabaseHas('order_sources', ['id' => $used->id]);

        // Another shop's source is not editable/deletable here.
        $other = OrderSource::create(['business_id' => 2, 'code' => 'X1', 'label' => 'X', 'is_visible' => true, 'sort' => 0]);
        $this->actingAs($seller)->patch("/settings/sources/{$other->id}", ['label' => 'Y', 'is_visible' => true])->assertForbidden();
        $this->actingAs($seller)->delete("/settings/sources/{$other->id}")->assertForbidden();
    }

    public function test_template_selections_saved_and_used_by_print_pages(): void
    {
        $seller = $this->seller();
        $order = $this->order();
        $purchase = Purchase::create(['business_id' => 1, 'date' => now()->toDateString(), 'kind' => 'bill', 'total' => 900]);

        $this->actingAs($seller)->post('/settings/templates', [
            'reminder' => 'Reminder {name}', 'advance' => 'Advance {name}',
            'invoice_template' => 't80', 'slip_template' => 't80',
            'shipping_label_template' => 'a5', 'purchase_voucher_template' => 'a5',
        ])->assertSessionHasNoErrors();

        $settings = app(SettingsService::class);
        $this->assertSame('a5', $settings->bizGet(1, 'invoice.1.shipping_label_template', 'invoice.shipping_label_template'));
        $this->assertSame('a5', $settings->bizGet(1, 'invoice.1.purchase_voucher_template', 'invoice.purchase_voucher_template'));

        $this->actingAs($seller)->get("/orders/{$order->id}/invoice")
            ->assertInertia(fn (Assert $page) => $page->where('template', '80mm')); // print screen paper key
        // Sticker = packing slip size; shipping label = its own size.
        $this->actingAs($seller)->get("/orders/{$order->id}/packing-slip")
            ->assertInertia(fn (Assert $page) => $page->where('template', '80mm')->where('doc', 'sticker'));
        $this->actingAs($seller)->get("/orders/{$order->id}/packing-slip?doc=shipping-label")
            ->assertInertia(fn (Assert $page) => $page->where('template', 'a5')->where('doc', 'shipping-label'));
        $this->actingAs($seller)->get("/purchases/{$purchase->id}/voucher")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Purchase/Voucher')->where('template', 'a5'));

        // Invalid sizes are rejected, old callers without new fields still save.
        $this->actingAs($seller)->post('/settings/templates', [
            'reminder' => 'R', 'advance' => 'A', 'invoice_template' => 'bogus', 'slip_template' => 'a4',
        ])->assertSessionHasErrors('invoice_template');
        $this->actingAs($seller)->post('/settings/templates', [
            'reminder' => 'R', 'advance' => 'A', 'invoice_template' => 'a4', 'slip_template' => 'a4',
        ])->assertSessionHasNoErrors();
    }

    public function test_advanced_invoice_sku_default_source_and_cache_clear(): void
    {
        $seller = $this->seller();
        OrderSource::create(['business_id' => 1, 'code' => 'FB', 'label' => 'Facebook', 'is_visible' => true, 'sort' => 0]);
        $order = $this->order();

        $this->actingAs($seller)->post('/settings/advanced', [
            'invoice_show_sku' => false, 'default_source' => 'FB',
        ])->assertSessionHasNoErrors();

        $this->actingAs($seller)->get("/orders/{$order->id}/invoice")
            ->assertInertia(fn (Assert $page) => $page->where('showSku', false));
        $this->actingAs($seller)->get('/orders/create')
            ->assertInertia(fn (Assert $page) => $page->where('defaults.source', 'FB'));
        $this->actingAs($seller)->get('/settings')
            ->assertInertia(fn (Assert $page) => $page
                ->where('m2.advanced.invoice_show_sku', false)
                ->where('m2.advanced.default_source', 'FB')
                ->has('m2.integrations'));

        // Hidden/unknown default source refused.
        $this->actingAs($seller)->post('/settings/advanced', [
            'invoice_show_sku' => true, 'default_source' => 'NOPE',
        ])->assertSessionHasErrors('default_source');

        $this->actingAs($seller)->post('/settings/cache-clear')->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->actingAs($seller)->post('/settings/maintenance/rederive-stock')->assertSessionHasNoErrors();
    }

    public function test_deleted_order_can_be_restored_from_deletion_log(): void
    {
        $seller = $this->seller();
        $order = $this->order();

        $this->actingAs($seller)->delete("/orders/{$order->id}", ['reason' => 'Duplicate'])
            ->assertRedirect();
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $log = DeletionLog::where('business_id', 1)->firstOrFail();
        $this->assertNotEmpty($log->snapshot);

        $this->actingAs($seller)->get('/settings')
            ->assertInertia(fn (Assert $page) => $page
                ->where('m2.deletionLogs.0.ref', 'OB1001')
                ->where('m2.deletionLogs.0.restorable', true));

        $this->actingAs($seller)->post("/settings/deletion-logs/{$log->id}/restore")
            ->assertSessionHasNoErrors();
        $restored = Order::where('business_id', 1)->where('invoice_no', 'OB1001')->firstOrFail();
        $this->assertSame('Karim', $restored->customer_name);
        $this->assertSame(1, $restored->items()->count());
        $this->assertNotNull($log->fresh()->restored_at);

        // Second restore is refused; another shop cannot restore it either.
        $this->actingAs($seller)->post("/settings/deletion-logs/{$log->id}/restore")
            ->assertSessionHas('error');
        $this->assertSame(1, Order::where('business_id', 1)->count());
        $otherSeller = $this->seller(2);
        $log2 = DeletionLog::create(['business_id' => 1, 'order_ref' => 'OB9', 'deleted_by' => 'x', 'snapshot' => ['order' => ['invoice_no' => 'OB9']]]);
        $this->actingAs($otherSeller)->post("/settings/deletion-logs/{$log2->id}/restore")->assertForbidden();
    }
}
