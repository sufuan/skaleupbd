<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\CourierMethod;
use App\Models\Customer;
use App\Models\Handoff;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Policy;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerSetting;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\Tools\CheckStockTool;
use App\Services\Ai\Tools\CreateOrderDraftTool;
use App\Services\Ai\Tools\EscalateToHumanTool;
use App\Services\Ai\Tools\GetDeliveryInfoTool;
use App\Services\Ai\Tools\GetProductDetailsTool;
use App\Services\Ai\Tools\GetShopPolicyTool;
use App\Services\Ai\Tools\LookupOrderStatusTool;
use App\Services\Ai\Tools\QuoteNegotiationTool;
use App\Services\Ai\Tools\SearchProductsTool;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\Tools\UpdateOrderDetailsTool;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 6 — Backend Sales Action Integration comprehensive test suite.
 *
 * Covers every section of Phase 6:
 *   1. All 10 tools via ToolRegistry: input validation, error handling, seller isolation
 *   2. Inventory & product execution: live stock, variant stock, inactive refusal, variant OOS alternatives
 *   3. Order draft & execution: collect_more -> awaiting_confirmation -> order_created, idempotency, ownership
 *   4. Multi-item order: add/remove/qty update, server-side price recalculation, single delivery charge, DB consistency
 *   5. Payment & COD: per-seller COD vs advance policy grounding (zero hardcoding, zero cross-seller bleed)
 *   6. Cancellation: 30-min eligible, expired window denied, courier handover denied, duplicate cancel idempotent, foreign denied
 *   7. Tracking & courier: live courier status/tracking, privacy mismatch block, foreign rejection, delivery info
 *   8. Return, exchange, refund & cancellation policy retrieval + human escalation
 */
class Phase6BackendSalesActionsTest extends TestCase
{
    use RefreshDatabase;

    private Business $sellerA;

    private Business $sellerB;

    private Product $dressA;

    private Product $scarfA;

    private Product $inactiveA;

    private Product $sellerBProd;

    private ProductVariant $varM;

    private ProductVariant $varL;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->sellerA = Business::create(['name' => 'Phase6 Shop A', 'public_id' => 'p6-a-'.uniqid(), 'phone' => '01711001100', 'address' => 'Mirpur, Dhaka']);
        $this->sellerB = Business::create(['name' => 'Phase6 Shop B', 'public_id' => 'p6-b-'.uniqid(), 'phone' => '01822002200', 'address' => 'Sylhet']);

        foreach ([$this->sellerA, $this->sellerB] as $biz) {
            app(TokenService::class)->manualCredit($biz->id, 50, 'p6 seed', null);
            SellerSetting::create([
                'business_id' => $biz->id,
                'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
                'ai_mode' => 'full_auto',
                'tiktok_enabled' => true,
            ]);
        }

        $settings = app(SettingsService::class);
        $settings->set("business.{$this->sellerA->id}.default_delivery_cost", 70);
        $settings->set("business.{$this->sellerA->id}.default_delivery_cost_outside", 130);
        $settings->set("ai.{$this->sellerA->id}.training", [
            'cod_enabled' => true,
            'advance_amount' => '',
            'delivery_inside' => 70,
            'delivery_outside' => 130,
            'return_rule' => 'ডেলিভারি ম্যানের সামনে চেক করে কুরিয়ার চার্জ দিয়ে রিটার্ন করা যাবে।',
            'exchange_rule' => '৩ দিনের মধ্যে সাইজ এক্সচেঞ্জ করা যাবে।',
            'cancellation_window_minutes' => 30,
        ]);
        Policy::create(['business_id' => $this->sellerA->id, 'type' => 'refund', 'title' => 'Refund Policy', 'content' => 'ডিফেক্টিভ পণ্যে ৭ কর্মদিবসে রিফান্ড।', 'is_active' => true]);

        $settings->set("business.{$this->sellerB->id}.default_delivery_cost", 90);
        $settings->set("business.{$this->sellerB->id}.default_delivery_cost_outside", 160);
        $settings->set("ai.{$this->sellerB->id}.training", [
            'cod_enabled' => true,
            'advance_amount' => '150 টাকা',
            'delivery_inside' => 90,
            'delivery_outside' => 160,
            'cancellation_window_minutes' => 60,
        ]);

        $this->dressA = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'প্রিমিয়াম জর্জেট ড্রেস',
            'sku' => 'P6-DRESS-1',
            'price' => 2000,
            'stock_qty' => 5,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        $this->varM = ProductVariant::create([
            'business_id' => $this->sellerA->id,
            'product_id' => $this->dressA->id,
            'name' => 'কালো - M',
            'sku' => 'P6-DRESS-M',
            'price' => 2000,
            'stock_qty' => 0, // OOS variant!
            'reserved_qty' => 0,
        ]);
        $this->varL = ProductVariant::create([
            'business_id' => $this->sellerA->id,
            'product_id' => $this->dressA->id,
            'name' => 'কালো - L',
            'sku' => 'P6-DRESS-L',
            'price' => 2000,
            'stock_qty' => 5, // In-stock variant!
            'reserved_qty' => 0,
        ]);

        $this->scarfA = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'কটন ওড়না',
            'sku' => 'P6-SCARF-1',
            'price' => 450,
            'stock_qty' => 20,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $this->inactiveA = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'বন্ধ করা পুরোনো ড্রেস',
            'sku' => 'P6-OLD-OFF',
            'price' => 900,
            'stock_qty' => 30,
            'manage_stock' => true,
            'is_active' => false,
        ]);

        $this->sellerBProd = Product::create([
            'business_id' => $this->sellerB->id,
            'name' => 'B_SECRET প্রিমিয়াম ঘড়ি',
            'sku' => 'P6-B-WATCH',
            'price' => 3500,
            'stock_qty' => 10,
            'manage_stock' => true,
            'is_active' => true,
        ]);
    }

    private function makeConv(Business $biz, string $text = 'অর্ডার করব', ?string $phone = null): Conversation
    {
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'p6-ext-'.uniqid(),
            'customer_name' => 'Test Buyer',
            'customer_phone' => $phone,
            'status' => 'open',
            'last_inbound_at' => now(),
        ]);
        ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => $text,
            'status' => 'sent',
        ]);

        return $conv;
    }

    // ------------------------------------------------------------------ 1. Inventory, Variant OOS & Inactive Guard

    public function test_check_stock_and_order_draft_reject_inactive_products_and_return_in_stock_variants_and_active_alternatives(): void
    {
        $stockTool = app(CheckStockTool::class);

        // Inactive product MUST report in_stock=false, is_active=false, available_total=0
        $inactiveRes = $stockTool->execute($this->sellerA->id, ['product_id' => $this->inactiveA->id]);
        $this->assertTrue($inactiveRes['found']);
        $this->assertFalse($inactiveRes['is_active']);
        $this->assertFalse($inactiveRes['in_stock']);
        $this->assertSame(0, $inactiveRes['available_total']);

        // Active variant stock check (42 maps to L!)
        $varRes = $stockTool->execute($this->sellerA->id, ['product_id' => $this->dressA->id, 'variant' => '42', 'quantity' => 2]);
        $this->assertTrue($varRes['is_active']);
        $this->assertTrue($varRes['in_stock']);
        $this->assertSame('কালো - L', $varRes['matched_variant']['name']);

        // Order draft on inactive product MUST fail with out_of_stock (product_inactive) and NEVER suggest inactive/foreign alternatives
        $conv = $this->makeConv($this->sellerA, 'অর্ডার করব');
        $draftTool = app(CreateOrderDraftTool::class);
        $inactDraft = $draftTool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->inactiveA->id,
            'quantity' => 1,
            'customer_name' => 'রিনা বেগম',
            'customer_phone' => '01711223344',
            'customer_address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => false,
        ]);
        $this->assertSame('out_of_stock', $inactDraft['status']);
        $this->assertSame('product_inactive', $inactDraft['reason']);
        $altIds = array_column($inactDraft['alternatives'], 'id');
        $this->assertNotContains($this->inactiveA->id, $altIds);
        $this->assertNotContains($this->sellerBProd->id, $altIds);
        $this->assertContains($this->scarfA->id, $altIds);

        // Order draft on OOS variant (কালো - M, stock=0) returns out_of_stock PLUS in_stock_variants ([কালো - L])!
        $varOos = $draftTool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->dressA->id,
            'variant' => 'কালো - M',
            'quantity' => 1,
            'customer_name' => 'রিনা বেগম',
            'customer_phone' => '01711223344',
            'customer_address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => false,
        ]);
        $this->assertSame('out_of_stock', $varOos['status']);
        $this->assertCount(1, $varOos['in_stock_variants']);
        $this->assertSame('কালো - L', $varOos['in_stock_variants'][0]['name']);
        $this->assertNotContains($this->inactiveA->id, array_column($varOos['alternatives'], 'id'));
    }

    // ------------------------------------------------------------------ 2. Draft -> Confirm -> Order Created + Idempotency + Payment Policy

    public function test_order_draft_lifecycle_collect_more_awaiting_confirmation_order_created_and_idempotent_replay(): void
    {
        $conv = $this->makeConv($this->sellerA, 'কটন ওড়না অর্ডার করব');
        $tool = app(CreateOrderDraftTool::class);

        // 1. Missing fields + invalid phone -> collect_more with one-message checklist
        $missing = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->scarfA->id,
            'quantity' => 2,
            'customer_phone' => '01100000000', // invalid prefix
            'confirmed' => false,
        ]);
        $this->assertSame('collect_more', $missing['status']);
        $this->assertNotEmpty($missing['phone_error']);
        $this->assertNotEmpty($missing['ask_all_missing_bn']);

        // 2. All mandatory fields -> awaiting_confirmation with authoritative Seller A payment_policy (COD, no advance)
        $preview = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->scarfA->id,
            'quantity' => 2,
            'unit_price' => 1, // spoofed price MUST be ignored (server uses 450 * 2 = 900!)
            'customer_name' => 'করিম মিয়া',
            'customer_phone' => '01712345678',
            'customer_address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $preview['status']);
        $this->assertSame(900.0, (float) $preview['subtotal']);
        $this->assertSame(70.0, (float) $preview['delivery_charge']);
        $this->assertSame(970.0, (float) $preview['grand_total']);
        $this->assertTrue($preview['payment_policy']['cod_enabled']);
        $this->assertFalse($preview['payment_policy']['advance_required']);

        // 3. Explicit confirm -> creates ONE real DB order + reserves 2 units
        ChatMessage::create(['business_id' => $this->sellerA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'হ্যাঁ কনফার্ম করেন', 'status' => 'sent']);
        $created = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->scarfA->id,
            'quantity' => 2,
            'customer_name' => 'করিম মিয়া',
            'customer_phone' => '01712345678',
            'customer_address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $created['status']);
        $this->assertSame(1, Order::where('business_id', $this->sellerA->id)->count());
        $this->assertSame(2, (int) $this->scarfA->fresh()->reserved_qty);

        // 4. Duplicate retry -> idempotent replay, ZERO duplicate orders, ZERO double reservation!
        $replay = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->scarfA->id,
            'quantity' => 2,
            'customer_name' => 'করিম মিয়া',
            'customer_phone' => '01712345678',
            'customer_address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $replay['status']);
        $this->assertSame($created['order_id'], $replay['order_id']);
        $this->assertSame(1, Order::where('business_id', $this->sellerA->id)->count());
        $this->assertSame(2, (int) $this->scarfA->fresh()->reserved_qty);
    }

    // ------------------------------------------------------------------ 3. Multi-Item Cart, Quantity Update, Item Removal & Single Delivery Charge

    public function test_multi_item_order_supports_add_quantity_update_item_removal_and_single_delivery_charge(): void
    {
        $conv = $this->makeConv($this->sellerA, 'দুইটা প্রোডাক্ট একসাথে অর্ডার করব');
        $tool = app(CreateOrderDraftTool::class);

        // Add 2 products (1x dressA L = 2000 + 2x scarfA = 900 -> subtotal 2900 + ONE outside delivery 130 = 3030)
        $draft2 = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'items' => [
                ['product_id' => $this->dressA->id, 'variant' => 'কালো - L', 'quantity' => 1],
                ['product_id' => $this->scarfA->id, 'quantity' => 2],
            ],
            'customer_name' => 'সালমা খাতুন',
            'customer_phone' => '01733445566',
            'customer_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $draft2['status']);
        $this->assertSame(2, $draft2['item_count']);
        $this->assertSame(2900.0, (float) $draft2['subtotal']);
        $this->assertSame(130.0, (float) $draft2['delivery_charge']);
        $this->assertSame(3030.0, (float) $draft2['grand_total']);

        // Update scarf quantity 2 -> 3 (recalculates to 2000 + 1350 = 3350 + 130 = 3480)
        $draftUpdated = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'items' => [
                ['product_id' => $this->dressA->id, 'variant' => 'কালো - L', 'quantity' => 1],
                ['product_id' => $this->scarfA->id, 'quantity' => 3],
            ],
            'confirmed' => false,
        ]);
        $this->assertSame(3350.0, (float) $draftUpdated['subtotal']);
        $this->assertSame(3480.0, (float) $draftUpdated['grand_total']);

        // Remove scarfA from cart -> recalculates to 2000 + 130 = 2130
        $draftRemoved = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'remove_product_id' => $this->scarfA->id,
            'confirmed' => false,
        ]);
        $this->assertSame(1, $draftRemoved['item_count']);
        $this->assertSame(2000.0, (float) $draftRemoved['subtotal']);
        $this->assertSame(2130.0, (float) $draftRemoved['grand_total']);

        // Add scarfA back and confirm -> DB order has 2 OrderItems and ONE delivery charge!
        $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'add_items' => [['product_id' => $this->scarfA->id, 'quantity' => 1]],
            'confirmed' => false,
        ]);
        ChatMessage::create(['business_id' => $this->sellerA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'কনফার্ম করেন', 'status' => 'sent']);
        $created = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $created['status']);
        $order = Order::with('items')->findOrFail($created['order_id']);
        $this->assertSame(2, $order->items->count());
        $this->assertSame(2450.0, (float) $order->subtotal);
        $this->assertSame(130.0, (float) $order->delivery_charge);
        $this->assertSame(2580.0, (float) $order->grand_total);
    }

    // ------------------------------------------------------------------ 4. Per-Seller COD & Advance Payment Isolation

    public function test_seller_specific_cod_and_advance_payment_policies_never_cross_sellers(): void
    {
        $convB = $this->makeConv($this->sellerB, 'ঘড়ি অর্ডার করব');
        $previewB = app(CreateOrderDraftTool::class)->execute($this->sellerB->id, [
            'conversation_id' => $convB->id,
            'product_id' => $this->sellerBProd->id,
            'quantity' => 1,
            'customer_name' => 'তানিয়া আক্তার',
            'customer_phone' => '01855667788',
            'customer_address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $previewB['status']);
        $this->assertTrue($previewB['payment_policy']['advance_required']);
        $this->assertSame('150 টাকা', $previewB['payment_policy']['advance_amount']);
        $this->assertSame(90.0, (float) $previewB['delivery_charge']);
    }

    // ------------------------------------------------------------------ 5. Cancellation (30m eligible, expired, shipped, duplicate, foreign)

    public function test_cancellation_enforces_30m_window_courier_handover_idempotency_and_tenant_isolation(): void
    {
        $updateTool = app(UpdateOrderDetailsTool::class);
        $cust = Customer::create(['business_id' => $this->sellerA->id, 'name' => 'Buyer', 'phone' => '01744556677', 'address' => 'Mirpur, Dhaka']);

        // A. Eligible fresh order (5 min old, Pending) -> cancels & releases reservation!
        $freshOrder = Order::create([
            'business_id' => $this->sellerA->id, 'customer_id' => $cust->id, 'invoice_no' => 'ORD-P6-FRESH',
            'customer_name' => 'Buyer', 'customer_phone' => '01744556677', 'customer_address' => 'Mirpur, Dhaka',
            'subtotal' => 450, 'delivery_charge' => 70, 'discount' => 0, 'grand_total' => 520, 'status' => 'Pending',
        ]);
        OrderItem::create(['order_id' => $freshOrder->id, 'product_id' => $this->scarfA->id, 'name' => $this->scarfA->name, 'qty' => 1, 'price' => 450]);
        $freshOrder->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $convA = $this->makeConv($this->sellerA, 'ক্যানসেল করেন', '01744556677');
        $c1 = $updateTool->execute($this->sellerA->id, ['conversation_id' => $convA->id, 'invoice_no' => 'ORD-P6-FRESH', 'cancel' => true]);
        $this->assertSame('order_cancelled', $c1['status']);
        $this->assertSame('Cancelled', $freshOrder->fresh()->status);

        // Duplicate cancel -> idempotent already_cancelled=true
        $cDup = $updateTool->execute($this->sellerA->id, ['conversation_id' => $convA->id, 'invoice_no' => 'ORD-P6-FRESH', 'cancel' => true]);
        $this->assertSame('order_cancelled', $cDup['status']);
        $this->assertTrue($cDup['already_cancelled']);

        // B. Expired (>30m) order -> cancellation_window_expired, DB untouched!
        $oldOrder = Order::create([
            'business_id' => $this->sellerA->id, 'customer_id' => $cust->id, 'invoice_no' => 'ORD-P6-OLD',
            'customer_name' => 'Buyer', 'customer_phone' => '01744556677', 'customer_address' => 'Mirpur, Dhaka',
            'subtotal' => 450, 'delivery_charge' => 70, 'discount' => 0, 'grand_total' => 520, 'status' => 'Pending',
        ]);
        $oldOrder->forceFill(['created_at' => now()->subMinutes(45)])->save();
        $cOld = $updateTool->execute($this->sellerA->id, ['conversation_id' => $convA->id, 'invoice_no' => 'ORD-P6-OLD', 'cancel' => true]);
        $this->assertSame('cancellation_window_expired', $cOld['status']);
        $this->assertSame('Pending', $oldOrder->fresh()->status);

        // C. Shipped / courier-handed order (even 5 min old!) -> already_shipped, DB untouched!
        $shippedOrder = Order::create([
            'business_id' => $this->sellerA->id, 'customer_id' => $cust->id, 'invoice_no' => 'ORD-P6-SHIP',
            'customer_name' => 'Buyer', 'customer_phone' => '01744556677', 'customer_address' => 'Mirpur, Dhaka',
            'subtotal' => 450, 'delivery_charge' => 70, 'discount' => 0, 'grand_total' => 520, 'status' => 'Shipped',
            'consignment_id' => 'STF-999', 'courier_status' => 'in_review',
        ]);
        $shippedOrder->forceFill(['created_at' => now()->subMinutes(5)])->save();
        $cShip = $updateTool->execute($this->sellerA->id, ['conversation_id' => $convA->id, 'invoice_no' => 'ORD-P6-SHIP', 'cancel' => true]);
        $this->assertSame('already_shipped', $cShip['status']);
        $this->assertSame('Shipped', $shippedOrder->fresh()->status);

        // D. Foreign seller order -> order_not_found!
        $custB = Customer::create(['business_id' => $this->sellerB->id, 'name' => 'B Buyer', 'phone' => '01744556677', 'address' => 'Sylhet']);
        $ordB = Order::create([
            'business_id' => $this->sellerB->id, 'customer_id' => $custB->id, 'invoice_no' => 'ORD-P6-B',
            'customer_name' => 'B Buyer', 'customer_phone' => '01744556677', 'customer_address' => 'Sylhet',
            'subtotal' => 3500, 'delivery_charge' => 90, 'discount' => 0, 'grand_total' => 3590, 'status' => 'Pending',
        ]);
        $cForeign = $updateTool->execute($this->sellerA->id, ['conversation_id' => $convA->id, 'invoice_no' => 'ORD-P6-B', 'cancel' => true]);
        $this->assertSame('order_not_found', $cForeign['status']);
        $this->assertSame('Pending', $ordB->fresh()->status);
    }

    // ------------------------------------------------------------------ 6. Tracking, Courier, Delivery Info, Policies & Escalation

    public function test_tracking_delivery_return_exchange_refund_policies_escalation_and_registry_validation(): void
    {
        $cm = CourierMethod::create([
            'business_id' => $this->sellerA->id, 'courier_type' => 'STEADFAST', 'name' => 'Steadfast',
            'is_active' => true, 'charge_inside_dhaka' => 70, 'charge_outside_dhaka' => 130,
        ]);
        $cust = Customer::create(['business_id' => $this->sellerA->id, 'name' => 'Track Buyer', 'phone' => '01766778899', 'address' => 'Dhaka']);
        $ord = Order::create([
            'business_id' => $this->sellerA->id, 'customer_id' => $cust->id, 'invoice_no' => 'ORD-P6-TRK',
            'customer_name' => 'Track Buyer', 'customer_phone' => '01766778899', 'customer_address' => 'Dhaka',
            'subtotal' => 450, 'delivery_charge' => 70, 'discount' => 0, 'grand_total' => 520,
            'status' => 'Shipped', 'courier_method_id' => $cm->id, 'consignment_id' => 'STF-P6-123', 'courier_status' => 'in_transit',
        ]);
        OrderItem::create(['order_id' => $ord->id, 'product_id' => $this->scarfA->id, 'name' => $this->scarfA->name, 'qty' => 1, 'price' => 450]);

        $conv = $this->makeConv($this->sellerA, 'পার্সেল কোথায়?', '01766778899');

        // Tracking returns real courier & status
        $trk = app(LookupOrderStatusTool::class)->execute($this->sellerA->id, ['conversation_id' => $conv->id, 'invoice_no' => 'ORD-P6-TRK']);
        $this->assertTrue($trk['allowed']);
        $this->assertSame(1, $trk['count']);
        $this->assertTrue($trk['orders'][0]['handed_to_courier']);
        $this->assertSame('STF-P6-123', $trk['orders'][0]['consignment_id']);

        // Privacy block when caller requests another phone number
        $priv = app(LookupOrderStatusTool::class)->execute($this->sellerA->id, ['conversation_id' => $conv->id, 'phone' => '01999999999']);
        $this->assertFalse($priv['allowed']);
        $this->assertSame('phone_mismatch_privacy_blocked', $priv['reason']);

        // GetShopPolicyTool accepts return, exchange, refund, cancellation cleanly!
        $reg = app(ToolRegistry::class);
        foreach (['return', 'exchange', 'refund', 'cancellation', 'payment', 'delivery'] as $pType) {
            $pRes = $reg->execute('GetShopPolicyTool', $this->sellerA->id, ['type' => $pType]);
            $this->assertTrue($pRes['ok'], "GetShopPolicyTool must accept type={$pType}");
        }
        $refundRes = $reg->execute('GetShopPolicyTool', $this->sellerA->id, ['type' => 'refund']);
        $this->assertStringContainsString('৭ কর্মদিবসে রিফান্ড', json_encode($refundRes['result'], JSON_UNESCAPED_UNICODE));

        // Delivery info returns seller-specific charges
        $delIn = app(GetDeliveryInfoTool::class)->execute($this->sellerA->id, ['area' => 'মিরপুর, ঢাকা']);
        $this->assertSame(70.0, (float) $delIn['inside_dhaka_charge']);
        $this->assertSame(130.0, (float) $delIn['outside_dhaka_charge']);
        $this->assertSame(70.0, (float) $delIn['applicable_charge']);

        // EscalateToHumanTool opens handoff for own conv & rejects foreign conv
        $escOwn = app(EscalateToHumanTool::class)->execute($this->sellerA->id, ['conversation_id' => $conv->id, 'reason_code' => 'refund_request']);
        $this->assertTrue($escOwn['ok']);
        $this->assertSame(1, Handoff::where('business_id', $this->sellerA->id)->where('conversation_id', $conv->id)->count());

        $convB = $this->makeConv($this->sellerB, 'hi');
        $escForeign = app(EscalateToHumanTool::class)->execute($this->sellerA->id, ['conversation_id' => $convB->id, 'reason_code' => 'attack']);
        $this->assertFalse($escForeign['ok']);

        // ToolRegistry rejects invalid args & unknown tools & biz<=0
        $this->assertFalse($reg->execute('NonExistentTool', $this->sellerA->id, [])['ok']);
        $this->assertFalse($reg->execute('CheckStockTool', $this->sellerA->id, ['product_id' => -5])['ok']);
        $this->assertFalse($reg->execute('GetProductDetailsTool', 0, ['product_id' => $this->scarfA->id])['ok']);
        $this->assertSame(10, count($reg->whitelistedNames()));

        // Remaining 3 tools explicitly verified via ToolRegistry: SearchProductsTool, GetProductDetailsTool, QuoteNegotiationTool
        $searchRes = $reg->execute('SearchProductsTool', $this->sellerA->id, ['query' => 'ওড়না', 'in_stock_only' => true]);
        $this->assertTrue($searchRes['ok']);
        $this->assertNotContains($this->inactiveA->id, array_column($searchRes['result']['products'], 'id'));
        $this->assertNotContains($this->sellerBProd->id, array_column($searchRes['result']['products'], 'id'));

        $detailOwn = $reg->execute('GetProductDetailsTool', $this->sellerA->id, ['product_id' => $this->dressA->id]);
        $this->assertTrue($detailOwn['ok']);
        $this->assertTrue($detailOwn['result']['found']);
        $this->assertSame(2000.0, (float) $detailOwn['result']['effective_price']);

        $detailForeign = $reg->execute('GetProductDetailsTool', $this->sellerA->id, ['product_id' => $this->sellerBProd->id]);
        $this->assertTrue($detailForeign['ok']);
        $this->assertFalse($detailForeign['result']['found']);

        $quoteOwn = $reg->execute('QuoteNegotiationTool', $this->sellerA->id, [
            'product_id' => $this->dressA->id,
            'conversation_id' => $conv->id,
            'customer_offer' => 1800,
        ]);
        $this->assertTrue($quoteOwn['ok']);
        $this->assertTrue($quoteOwn['result']['found']);
        $this->assertTrue($quoteOwn['result']['read_only']);
        $this->assertSame(0, (int) $conv->fresh()->neg_step); // strictly read-only

        $quoteForeign = $reg->execute('QuoteNegotiationTool', $this->sellerA->id, ['product_id' => $this->sellerBProd->id]);
        $this->assertTrue($quoteForeign['ok']);
        $this->assertFalse($quoteForeign['result']['found']);

        // LookupOrderStatusTool rejects foreign order & nonexistent invoice
        $ordB = Order::create([
            'business_id' => $this->sellerB->id, 'invoice_no' => 'ORD-P6-B-TRK',
            'customer_name' => 'B Buyer', 'customer_phone' => '01766778899', 'customer_address' => 'Sylhet',
            'subtotal' => 3500, 'delivery_charge' => 90, 'discount' => 0, 'grand_total' => 3590, 'status' => 'Pending',
        ]);
        $trkForeign = app(LookupOrderStatusTool::class)->execute($this->sellerA->id, ['conversation_id' => $conv->id, 'invoice_no' => $ordB->invoice_no]);
        $this->assertSame(0, $trkForeign['count']);
        $trkMissing = app(LookupOrderStatusTool::class)->execute($this->sellerA->id, ['conversation_id' => $conv->id, 'invoice_no' => 'ORD-DOES-NOT-EXIST']);
        $this->assertSame(0, $trkMissing['count']);
    }

    // ------------------------------------------------------------------ 7. Backend Cancellation Failure, Draft Cancel & Multiple Orders Disambiguation

    public function test_backend_cancellation_failure_never_claims_success_and_draft_cancel_works(): void
    {
        $cust = Customer::create(['business_id' => $this->sellerA->id, 'name' => 'Fail Buyer', 'phone' => '01788990011', 'address' => 'Dhaka']);
        $ord1 = Order::create([
            'business_id' => $this->sellerA->id, 'customer_id' => $cust->id, 'invoice_no' => 'ORD-P6-M1',
            'customer_name' => 'Fail Buyer', 'customer_phone' => '01788990011', 'customer_address' => 'Dhaka',
            'subtotal' => 450, 'delivery_charge' => 70, 'discount' => 0, 'grand_total' => 520, 'status' => 'Pending',
        ]);
        $ord2 = Order::create([
            'business_id' => $this->sellerA->id, 'customer_id' => $cust->id, 'invoice_no' => 'ORD-P6-M2',
            'customer_name' => 'Fail Buyer', 'customer_phone' => '01788990011', 'customer_address' => 'Dhaka',
            'subtotal' => 450, 'delivery_charge' => 70, 'discount' => 0, 'grand_total' => 520, 'status' => 'Pending',
        ]);

        $conv = $this->makeConv($this->sellerA, 'ক্যানসেল করব', '01788990011');

        // Without explicit invoice when 2 active orders exist -> asks to select invoice!
        $multi = app(UpdateOrderDetailsTool::class)->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'cancel' => true,
        ]);
        $this->assertSame('multiple_orders_select', $multi['status']);
        $this->assertFalse($multi['cancellation_allowed']);
        $this->assertCount(2, $multi['orders']);

        // Simulated backend OrderService exception -> returns cancellation_failed, NEVER fake order_cancelled!
        $mockOrderService = \Mockery::mock(\App\Services\OrderService::class)->makePartial();
        $mockOrderService->shouldReceive('isModifiableBeforeCourier')->andReturn(true);
        $mockOrderService->shouldReceive('cancelOrder')->once()->andThrow(new \RuntimeException('DB lock timeout'));
        $failingTool = new UpdateOrderDetailsTool($mockOrderService, app(SettingsService::class));

        $failed = $failingTool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'invoice_no' => $ord1->invoice_no,
            'cancel' => true,
        ]);
        $this->assertSame('cancellation_failed', $failed['status']);
        $this->assertFalse($failed['cancellation_allowed']);
        $this->assertSame('Pending', $ord1->fresh()->status);

        // Unconfirmed order draft cancellation (no DB order yet) -> draft_cancelled cleanly
        $convDraft = $this->makeConv($this->sellerA, 'বাদ দিন', '01799887766');
        $convDraft->state_data = ['ai_order_draft' => ['items' => [['product_id' => $this->scarfA->id, 'quantity' => 1]]]];
        $convDraft->save();
        $draftCancel = app(UpdateOrderDetailsTool::class)->execute($this->sellerA->id, [
            'conversation_id' => $convDraft->id,
            'cancel' => true,
        ]);
        $this->assertSame('draft_cancelled', $draftCancel['status']);
        $this->assertTrue($draftCancel['cancellation_allowed']);
        $this->assertArrayNotHasKey('ai_order_draft', (array) ($convDraft->fresh()->state_data ?? []));
    }
}
