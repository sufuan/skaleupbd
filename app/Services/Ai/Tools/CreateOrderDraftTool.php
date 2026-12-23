<?php

namespace App\Services\Ai\Tools;

use App\Exceptions\InsufficientTokensException;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Product;
use App\Services\Ai\Contracts\AiTool;
use App\Services\Ai\Pipeline\HandoffService;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Services\SettingsService;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4 Part B6 — Server-side Order Draft & Creation tool.
 *
 * Strictly reuses the existing OrderService::create() for ALL pricing, stock
 * reservation, and 1-point non-refundable deduction:
 *   1. Collects step-by-step: product -> variant -> quantity -> name -> phone -> address -> payment.
 *   2. Requires explicit customer confirmation (`confirmed: true`) on a server-priced summary.
 *   3. Idempotent via deterministic `idempotency_key` (`ai-conv-{id}-v{summary_version}`) so
 *      duplicate webhooks/retries NEVER create a second order or burn a second point.
 *   4. Stock 0 / insufficient stock -> refuses order and returns live in-stock alternatives.
 *   5. Zero points (`InsufficientTokensException`) -> saves confirmed hold on conversation,
 *      opens Handoff (`zero_points`), and returns `status = 'held_zero_points'` so customer
 *      ALWAYS gets a polite holding reply (never silent!).
 */
class CreateOrderDraftTool implements AiTool
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly SettingsService $settings,
        private readonly HandoffService $handoffs,
    ) {}

    public function name(): string
    {
        return 'CreateOrderDraftTool';
    }

    public function description(): string
    {
        return 'Validate order fields, compute server-side summary, check live stock, and create one idempotent order upon customer confirmation.';
    }

    public function validateArgs(array $args): array
    {
        $errors = [];
        if (empty($args['conversation_id']) || ! is_numeric($args['conversation_id'])) {
            $errors[] = 'conversation_id is required';
        }
        if (isset($args['quantity']) && (! is_numeric($args['quantity']) || (int) $args['quantity'] < 1 || (int) $args['quantity'] > 50)) {
            $errors[] = 'quantity must be between 1 and 50';
        }

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $conv = Conversation::where('business_id', $businessId)->find((int) $args['conversation_id']);
        if (! $conv || (int) $conv->business_id !== $businessId) {
            return ['status' => 'error', 'error' => 'conversation_not_found'];
        }

        $state = (array) ($conv->state_data ?? []);
        $draft = is_array($state['ai_order_draft'] ?? null) ? $state['ai_order_draft'] : [];

        // Merge newly provided fields over any previously collected draft fields.
        // Accept common LLM parameter aliases (phone/customer_phone, address/customer_address, name/customer_name, qty/quantity, confirm/confirmed).
        $incomingProductId = ! empty($args['product_id']) ? (int) $args['product_id'] : 0;
        $draftProductId = (int) ($draft['product_id'] ?? 0);
        if ($incomingProductId > 0 && $draftProductId > 0 && $incomingProductId !== $draftProductId) {
            $draft['variant'] = '';
        }
        $productId = $incomingProductId > 0 ? $incomingProductId : ($draftProductId > 0 ? $draftProductId : (int) ($conv->product_id ?? 0));
        $variantName = trim((string) ($args['variant'] ?? $args['variant_name'] ?? $args['size'] ?? $draft['variant'] ?? ''));
        $qty = max(1, (int) ($args['quantity'] ?? $args['qty'] ?? $draft['quantity'] ?? 1));
        $name = trim((string) ($args['customer_name'] ?? $args['name'] ?? $draft['customer_name'] ?? $conv->customer_name ?? ''));
        if (in_array(strtolower($name), ['messenger user', 'facebook user', 'unknown', 'customer'], true)) {
            $name = '';
        }
        $rawPhone = trim((string) ($args['customer_phone'] ?? $args['phone'] ?? $args['mobile'] ?? $draft['customer_phone'] ?? $conv->customer_phone ?? ''));
        $phone = PhoneNormalizer::normalize($rawPhone);
        if (! preg_match('/^01[3-9]\d{8}$/', $phone)) {
            $phone = '';
        }
        $address = trim((string) ($args['customer_address'] ?? $args['address'] ?? $args['delivery_address'] ?? $draft['customer_address'] ?? $conv->customer_address ?? ''));
        $paymentMethod = strtoupper(trim((string) ($args['payment_method'] ?? $draft['payment_method'] ?? 'COD')));
        $confirmed = (bool) ($args['confirmed'] ?? $args['confirm'] ?? false);

        // Step 1: Product verification (tenant-scoped)
        $product = $productId > 0
            ? Product::where('business_id', $businessId)->with('variants')->find($productId)
            : null;

        if (! $product) {
            return [
                'status' => 'collect_more',
                'missing_fields' => ['product'],
                'next_field' => 'product',
            ];
        }

        // Step 2: Variant resolution if product has variants
        $matchedVariant = null;
        if ($product->variants->isNotEmpty()) {
            if ($variantName !== '') {
                $lowerV = mb_strtolower($variantName, 'UTF-8');
                $matchedVariant = $product->variants->first(
                    fn ($v) => str_contains(mb_strtolower((string) $v->name, 'UTF-8'), $lowerV)
                );
            }
            if (! $matchedVariant) {
                $this->saveDraft($conv, $state, $draft, $product->id, '', $qty, $name, $phone, $address, $paymentMethod);

                return [
                    'status' => 'collect_more',
                    'missing_fields' => ['variant'],
                    'next_field' => 'variant',
                    'available_variants' => $product->variants->map(fn ($v) => [
                        'name' => (string) $v->name,
                        'available' => $v->available(),
                        'effective_price' => $v->effectivePrice(),
                    ])->values()->all(),
                ];
            }
        }

        // Step 3: Live stock availability check (NEVER take an out-of-stock order!)
        $available = $matchedVariant
            ? $matchedVariant->available()
            : ($product->variants->isNotEmpty() ? (int) $product->variants->sum(fn ($v) => $v->available()) : max(0, $product->available()));

        if ((bool) $product->manage_stock && $available < $qty) {
            $alternatives = Product::where('business_id', $businessId)
                ->where('id', '!=', $product->id)
                ->get(['id', 'name', 'price', 'offer_price', 'offer_starts_at', 'offer_ends_at', 'stock_qty', 'reserved_qty', 'manage_stock'])
                ->filter(fn (Product $p) => ! $p->manage_stock || $p->available() > 0)
                ->take(3)
                ->map(fn (Product $p) => [
                    'id' => (int) $p->id,
                    'name' => (string) $p->name,
                    'effective_price' => $p->effectivePrice(),
                    'available_stock' => max(0, $p->available()),
                ])
                ->values()
                ->all();

            return [
                'status' => 'out_of_stock',
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'requested_qty' => $qty,
                'available_stock' => $available,
                'alternatives' => $alternatives,
            ];
        }

        // Step 4: Check required customer fields in exact step-by-step order
        $missing = [];
        if ($name === '') {
            $missing[] = 'name';
        }
        if ($phone === '') {
            $missing[] = 'phone';
        }
        if ($address === '') {
            $missing[] = 'address';
        }

        $draftSaved = $this->saveDraft($conv, $state, $draft, $product->id, $matchedVariant?->name ?? $variantName, $qty, $name, $phone, $address, $paymentMethod);

        // Server-side authoritative pricing (NEVER trust frontend or LLM math!)
        $regularUnit = $matchedVariant ? $matchedVariant->effectivePrice() : $product->effectivePrice();
        $unitPrice = $regularUnit;
        $discount = 0.0;
        if ($conv->neg_offer !== null && (int) $conv->product_id === (int) $product->id && (float) $conv->neg_offer < $regularUnit) {
            $discount = round(($regularUnit - (float) $conv->neg_offer) * $qty, 2);
        }
        $subtotal = round($unitPrice * $qty, 2);
        $delivery = $this->deliveryChargeFor($businessId, $address);
        $grandTotal = max(0.0, round($subtotal - $discount + $delivery, 2));

        if ($missing !== []) {
            return [
                'status' => 'collect_more',
                'missing_fields' => $missing,
                'next_field' => $missing[0],
                'collected' => [
                    'product_id' => (int) $product->id,
                    'product_name' => (string) $product->name,
                    'variant' => $matchedVariant?->name,
                    'quantity' => $qty,
                    'customer_name' => $name !== '' ? $name : null,
                    'customer_phone' => $phone !== '' ? $phone : null,
                    'customer_address' => $address !== '' ? $address : null,
                    'payment_method' => $paymentMethod,
                ],
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $delivery,
                'grand_total' => $grandTotal,
            ];
        }

        $summaryVersion = (int) ($draftSaved['version'] ?? 1);

        // Step 5: Require explicit summary confirmation before creating order!
        if (! $confirmed) {
            return [
                'status' => 'awaiting_confirmation',
                'summary_version' => $summaryVersion,
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'variant' => $matchedVariant?->name,
                'quantity' => $qty,
                'customer_name' => $name,
                'customer_phone' => $phone,
                'customer_address' => $address,
                'payment_method' => $paymentMethod,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $delivery,
                'grand_total' => $grandTotal,
            ];
        }

        // Step 6: Idempotency check (duplicate webhook/retry MUST NEVER create a second order!)
        $idempotencyKey = "ai-conv-{$conv->id}-v{$summaryVersion}";
        $existingOrder = Order::where('business_id', $businessId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingOrder) {
            return [
                'status' => 'order_created',
                'idempotent_replay' => true,
                'order_id' => (int) $existingOrder->id,
                'invoice_no' => (string) $existingOrder->invoice_no,
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'variant' => $matchedVariant?->name,
                'quantity' => $qty,
                'customer_name' => (string) $existingOrder->customer_name,
                'customer_phone' => (string) $existingOrder->customer_phone,
                'customer_address' => (string) $existingOrder->customer_address,
                'subtotal' => (float) $existingOrder->subtotal,
                'discount' => (float) $existingOrder->discount,
                'delivery_charge' => (float) $existingOrder->delivery_charge,
                'grand_total' => (float) $existingOrder->grand_total,
            ];
        }

        // Step 7: Create order via the ONE authoritative OrderService::create()
        try {
            $order = $this->orders->create($businessId, [
                'customer_name' => $name,
                'customer_phone' => $phone,
                'customer_address' => $address,
                'source' => ucfirst((string) ($conv->channel ?: 'Facebook')),
                'status' => 'Processing',
                'payment_method' => $paymentMethod,
                'discount' => $discount,
                'delivery_charge' => $delivery,
                'idempotency_key' => $idempotencyKey,
                'items' => [[
                    'product_id' => $product->id,
                    'variant_id' => $matchedVariant?->id,
                    'variant_name' => $matchedVariant?->name,
                    'name' => $product->name,
                    'sku' => $matchedVariant?->sku ?: $product->sku,
                    'qty' => $qty,
                    'price' => $unitPrice,
                ]],
            ], null, 'AI Chat');
        } catch (InsufficientTokensException $e) {
            // Zero-points hold: store confirmed hold & open handoff so customer STILL gets a polite holding reply!
            $state['ai_order_hold'] = [
                'reason' => 'zero_points',
                'detail' => $e->getMessage(),
                'held_at' => now()->toIso8601String(),
                'draft' => $draftSaved,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $delivery,
                'grand_total' => $grandTotal,
            ];
            $conv->state_data = $state;
            $conv->save();

            $this->handoffs->openOrTouch($conv, 'zero_points', 'high', null, 'Confirmed AI order held because shop points balance is 0.');

            return [
                'status' => 'held_zero_points',
                'hold_reason' => 'zero_points',
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $delivery,
                'grand_total' => $grandTotal,
            ];
        } catch (ValidationException $e) {
            return [
                'status' => 'out_of_stock',
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'error' => implode('; ', array_merge(...array_values($e->errors()))),
                'alternatives' => [],
            ];
        }

        // Clear draft & bump version for any future order in this conversation.
        unset($state['ai_order_draft'], $state['ai_order_hold']);
        $state['ai_last_order'] = ['order_id' => $order->id, 'invoice_no' => $order->invoice_no];
        $state['ai_order_next_version'] = $summaryVersion + 1;
        $conv->state_data = $state;
        $conv->customer_phone = $phone;
        $conv->customer_address = $address;
        $conv->save();

        return [
            'status' => 'order_created',
            'idempotent_replay' => false,
            'order_id' => (int) $order->id,
            'invoice_no' => (string) $order->invoice_no,
            'product_id' => (int) $product->id,
            'product_name' => (string) $product->name,
            'variant' => $matchedVariant?->name,
            'quantity' => $qty,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_address' => $address,
            'subtotal' => (float) $order->subtotal,
            'discount' => (float) $order->discount,
            'delivery_charge' => (float) $order->delivery_charge,
            'grand_total' => (float) $order->grand_total,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $existingDraft
     * @return array<string, mixed>
     */
    private function saveDraft(
        Conversation $conv,
        array &$state,
        array $existingDraft,
        int $productId,
        string $variant,
        int $qty,
        string $name,
        string $phone,
        string $address,
        string $paymentMethod,
    ): array {
        $version = (int) ($existingDraft['version'] ?? $state['ai_order_next_version'] ?? 1);
        $draft = [
            'version' => $version,
            'product_id' => $productId,
            'variant' => $variant,
            'quantity' => $qty,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_address' => $address,
            'payment_method' => $paymentMethod,
            'updated_at' => now()->toIso8601String(),
        ];
        $state['ai_order_draft'] = $draft;
        $conv->state_data = $state;
        if ($phone !== '' && empty($conv->customer_phone)) {
            $conv->customer_phone = $phone;
        }
        if ($address !== '' && empty($conv->customer_address)) {
            $conv->customer_address = $address;
        }
        $conv->save();

        return $draft;
    }

    private function deliveryChargeFor(int $businessId, string $address): float
    {
        $inside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost", 'business.default_delivery_cost', 60);
        $outside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120);
        $lower = mb_strtolower($address, 'UTF-8');
        $isDhaka = str_contains($lower, 'dhaka') || str_contains($lower, 'ঢাকা')
            || str_contains($lower, 'mirpur') || str_contains($lower, 'uttara')
            || str_contains($lower, 'dhanmondi') || str_contains($lower, 'gulshan')
            || str_contains($lower, 'banani') || str_contains($lower, 'mohammadpur');

        return $isDhaka ? $inside : $outside;
    }
}
