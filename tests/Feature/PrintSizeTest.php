<?php

// Print paper sizes (owner 2026-12-10): the invoice and the packing
// slip each follow the shop's printer. The chosen size is a per-shop
// setting, saved from Settings -> Templates, and handed to the print
// pages as the `template` prop (the page can still switch at print
// time). Before this, Settings offered a "thermal" invoice template
// that the invoice page silently ignored.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PrintSizeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        IntegrationConnection::create([
            'business_id' => 1, 'platform' => 'woo', 'site_url' => 'https://testshop.example',
            'status' => 'pending', 'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc' => 'whsec_test1234', 'webhook_secret_last4' => '1234',
            'public_token' => 'tok_'.str_repeat('a', 44), 'failure_count' => 0,
        ]);
    }

    private function seller(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    /** A real counter sale, so the invoice and slip have an order. */
    private function order(User $seller): Order
    {
        $pack = PointPack::create([
            'name' => 'Fund Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => [],
        ]);
        app(TokenService::class)->purchase(1, $pack->id, 500, 'test', null, null);
        $p = Product::create([
            'business_id' => 1, 'name' => 'Counter Shirt', 'sku' => 'CS-1',
            'price' => 500, 'cost' => 300, 'stock_qty' => 10, 'is_active' => true,
        ]);
        $this->actingAs($seller)->post('/pos', [
            'items' => [['product_id' => $p->id, 'variant_id' => null, 'qty' => 1]],
            'discount' => 0, 'payment_method' => 'Cash',
        ])->assertRedirect();

        return Order::where('business_id', 1)->latest('id')->first();
    }

    public function test_invoice_and_slip_default_to_a4(): void
    {
        $seller = $this->seller();
        $order = $this->order($seller);

        $this->actingAs($seller)->get("/orders/{$order->id}/invoice")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Orders/Invoice')->where('template', 'a4'));
        $this->actingAs($seller)->get("/orders/{$order->id}/packing-slip")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Orders/PackingSlip')->where('template', 'a4'));
    }

    public function test_saved_sizes_reach_both_print_pages(): void
    {
        $seller = $this->seller();
        $order = $this->order($seller);

        $this->actingAs($seller)->post('/settings/templates', [
            'reminder' => 'Reminder for {name}',
            'advance' => 'Advance for {name}',
            'invoice_template' => 't80',
            'slip_template' => 'label',
        ])->assertSessionHasNoErrors();

        $settings = app(SettingsService::class);
        $this->assertSame('t80', $settings->bizGet(1, 'invoice.1.template', 'invoice.template', 'a4'));
        $this->assertSame('label', $settings->bizGet(1, 'invoice.1.slip_template', 'invoice.slip_template', 'a4'));

        // The prop carries the PRINT SCREEN's paper key, not the Settings
        // key: t80 -> 80mm and label -> label100 (OrderController::invoice,
        // DeliveryController::packingSlip). Passing t80/label through was
        // the bug those mappings fixed - the screens knew neither key, so
        // a thermal shop silently printed A4 / the 100x150 label.
        $this->actingAs($seller)->get("/orders/{$order->id}/invoice")
            ->assertInertia(fn (Assert $page) => $page->where('template', '80mm'));
        $this->actingAs($seller)->get("/orders/{$order->id}/packing-slip")
            ->assertInertia(fn (Assert $page) => $page->where('template', 'label100'));
    }
}
