<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Storefront;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SettingsRefactorSteps6To8Test extends TestCase
{
    use RefreshDatabase;

    private function makeSellerShop(string $name = 'Studio Shop'): array
    {
        $biz = Business::create([
            'public_id' => 's68-'.uniqid(),
            'name' => $name,
            'status' => 'approved',
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 's68-'.uniqid(),
            'status' => 'published',
        ]);
        $pack = PointPack::create([
            'name' => 'Pro '.uniqid(),
            'price_bdt' => 500,
            'credits' => 500,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => ['ads', 'pos', 'finance', 'inventory', 'purchase', 'delivery'],
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
            'pack_id' => $pack->id,
            'pack_snapshot' => ['name' => $pack->name, 'features' => $pack->features],
            'first_purchase_at' => now(),
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'email_verified_at' => now(),
        ]);

        return [$biz, $seller];
    }

    public function test_step_6_ai_settings_loads_and_saves_channel_modes(): void
    {
        [, $seller] = $this->makeSellerShop('AI Studio Shop');

        $this->actingAs($seller)
            ->get('/settings?group=ai')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('group', 'ai')
                ->has('ai.autonomy')
                ->has('ai.training')
                ->has('ai.negotiation')
            );

        $this->actingAs($seller)
            ->post('/settings/ai-reply', [
                'facebook' => 'auto',
                'whatsapp' => 'full_auto',
                'instagram' => 'draft',
                'tiktok' => 'off',
                'comment' => 'draft',
                'tone' => 'professional',
                'languages' => ['bn', 'en'],
                'outside_hours_action' => 'holding_reply',
                'handoff_sla_minutes' => 10,
                'ai_disclosure_enabled' => false,
            ])
            ->assertRedirect();

        $this->actingAs($seller)
            ->get('/settings?group=ai')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ai.autonomy.facebook', 'auto')
                ->where('ai.autonomy.whatsapp', 'full_auto')
                ->where('ai.autonomy.tiktok', 'off')
                ->where('ai.seller_settings.tone', 'professional')
            );
    }

    public function test_step_8_templates_studio_persists_print_options_and_flows_to_invoice_and_packing_slip(): void
    {
        [$biz, $seller] = $this->makeSellerShop('Print Studio Shop');

        $this->actingAs($seller)
            ->post('/settings/templates', [
                'invoice_template' => 'thermal',
                'slip_template' => 't80',
                'shipping_label_template' => 'label',
                'purchase_voucher_template' => 'a5',
                'invoice_show_sku' => false,
                'invoice_show_logo' => false,
                'invoice_show_phone' => false,
                'invoice_show_barcode' => false,
                'invoice_header_note' => 'Original Customer Copy',
                'invoice_footer_note' => '7-day easy exchange with invoice.',
                'label_show_items' => false,
                'label_show_cod' => true,
                'label_show_phone' => false,
                'label_footer_note' => 'Call before delivery.',
                'voucher_footer_note' => 'Verified by store manager.',
                'reminder' => 'Hello {name}, order {invoice} total {amount} from {shop}.',
                'advance' => 'Please send {advance} for {invoice}.',
            ])
            ->assertRedirect();

        // Reload Settings Templates and confirm all fields persisted.
        $this->actingAs($seller)
            ->get('/settings?group=calls')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('m2.templates.invoice_template', 'thermal')
                ->where('m2.templates.slip_template', 't80')
                ->where('m2.templates.shipping_label_template', 'label')
                ->where('m2.templates.purchase_voucher_template', 'a5')
                ->where('m2.templates.invoice_show_sku', false)
                ->where('m2.templates.invoice_show_logo', false)
                ->where('m2.templates.invoice_show_phone', false)
                ->where('m2.templates.invoice_show_barcode', false)
                ->where('m2.templates.invoice_header_note', 'Original Customer Copy')
                ->where('m2.templates.invoice_footer_note', '7-day easy exchange with invoice.')
                ->where('m2.templates.label_show_items', false)
                ->where('m2.templates.label_show_cod', true)
                ->where('m2.templates.label_show_phone', false)
                ->where('m2.templates.label_footer_note', 'Call before delivery.')
                ->where('m2.templates.voucher_footer_note', 'Verified by store manager.')
                ->where('m2.templates.reminder', 'Hello {name}, order {invoice} total {amount} from {shop}.')
            );

        // Create an order and verify real Invoice & Packing Slip pages receive mapped template + options.
        $order = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'INV-TPL-1001',
            'customer_name' => 'Rahim',
            'customer_phone' => '01711111111',
            'subtotal' => 1000,
            'delivery_charge' => 60,
            'grand_total' => 1060,
            'status' => 'Processing',
        ]);

        $this->actingAs($seller)
            ->get("/orders/{$order->id}/invoice")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Invoice')
                ->where('template', 'label')
                ->where('showSku', false)
                ->where('templateOptions.showLogo', false)
                ->where('templateOptions.showPhone', false)
                ->where('templateOptions.showBarcode', false)
                ->where('templateOptions.headerNote', 'Original Customer Copy')
                ->where('templateOptions.footerNote', '7-day easy exchange with invoice.')
            );

        $this->actingAs($seller)
            ->get("/orders/{$order->id}/packing-slip")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/PackingSlip')
                ->where('template', '80mm')
                ->where('templateOptions.showItems', false)
                ->where('templateOptions.showCod', true)
                ->where('templateOptions.showPhone', false)
                ->where('templateOptions.footerNote', 'Call before delivery.')
            );
    }

    public function test_step_7_seller_module_pages_render_cleanly_with_settings_shortcuts(): void
    {
        [, $seller] = $this->makeSellerShop('Shortcut Shop');

        foreach (['/orders', '/delivery/ready', '/inventory/products', '/purchases', '/finance', '/pos', '/ads'] as $path) {
            $this->actingAs($seller)->get($path)->assertOk();
        }
    }
}
