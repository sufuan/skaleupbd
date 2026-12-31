<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Product;

/**
 * The price ladder. The floor is held here, in code — the AI can phrase an
 * offer, it can never choose one below the floor.
 */
class NegotiationService
{
    public function __construct(private SettingsService $settings)
    {
    }

    /**
     * The negotiation ladder for one shop. A shop's own saved values
     * (ai.{biz}.negotiation) win; until a shop saves its own, the
     * platform-global ai.negotiation is the fallback every shop shares.
     * No business given = the platform defaults themselves.
     *
     * @return array{max:int, step:int, free_delivery_min:float}
     */
    public function config(?int $businessId = null): array
    {
        $n = $businessId !== null && $businessId > 0
            ? $this->settings->bizGet($businessId, "ai.{$businessId}.negotiation", 'ai.negotiation', [])
            : $this->settings->get('ai.negotiation', []);
        $n = is_array($n) ? $n : [];

        return [
            'max' => (int) ($n['max_discount'] ?? 15),
            'step' => max(1, (int) ($n['step'] ?? 5)),
            'free_delivery_min' => (float) ($n['free_delivery_min'] ?? 1000),
        ];
    }

    /** Max discount for one product: its own setting wins over the shop-wide one. */
    public function maxDiscount(Product $product): int
    {
        return $product->max_discount_pct !== null ? (int) $product->max_discount_pct : $this->config((int) $product->business_id)['max'];
    }

    public function floor(Product $product): float
    {
        // Whole taka only — customers were quoted ৳1,187.5. The floor rounds
        // UP so rounding can never push an offer below the seller's floor.
        return (float) ceil($product->effectivePrice() * (1 - $this->maxDiscount($product) / 100));
    }

    /** The full ladder for a product: [price, step1, step2, ..., floor]. */
    public function ladder(Product $product): array
    {
        $cfg = $this->config((int) $product->business_id);
        $price = $product->effectivePrice();
        $rungs = [$price];
        $steps = (int) floor($this->maxDiscount($product) / $cfg['step']);
        for ($i = 1; $i <= $steps; $i++) {
            // Never let whole-taka rounding dip a rung below the floor.
            $rungs[] = max(round($price * (1 - ($cfg['step'] * $i) / 100)), $this->floor($product));
        }
        if (end($rungs) > $this->floor($product)) {
            $rungs[] = $this->floor($product);
        }

        return $rungs;
    }

    /** The next rung's value, without changing any state. */
    public function nextOfferValue(Conversation $conversation, Product $product): ?float
    {
        // The SHOP's step, like floor()/ladder() read it — with no
        // business id this silently fell back to the platform default
        // step, so the pane's ladder and the AI's real offers disagreed
        // (Hunt Y2-9). One config, one definition.
        $cfg = $this->config((int) $product->business_id);
        $floor = $this->floor($product);
        $nextStep = (int) $conversation->neg_step + 1;
        $offer = round($product->effectivePrice() * (1 - ($cfg['step'] * $nextStep) / 100));
        if ($offer < $floor) {
            $offer = $floor;
        }
        $current = $conversation->neg_offer !== null ? (float) $conversation->neg_offer : $product->effectivePrice();
        if ($current <= $floor || $offer >= $current) {
            return null;
        }

        return $offer;
    }

    /**
     * Next offer for a conversation, or null when the floor is already
     * reached and a human must take over.
     */
    public function nextOffer(Conversation $conversation, Product $product): ?float
    {
        $offer = $this->nextOfferValue($conversation, $product);
        if ($offer === null) {
            return null;
        }
        $conversation->neg_step = (int) $conversation->neg_step + 1;
        $conversation->neg_offer = $offer;
        $conversation->save();

        return $offer;
    }

    /**
     * Authoritative READ-ONLY negotiation quote decision (single source of truth for both
     * QuoteNegotiationTool and NegotiationService::quote). Never mutates Conversation state.
     *
     * @return array{kind: string, offer: float}|null  null = handover_needed
     */
    public function previewQuote(Conversation $conversation, Product $product, ?float $named): ?array
    {
        $maxDisc = $this->maxDiscount($product);
        $asking = $product->effectivePrice();
        if ($asking <= 0) {
            return null;
        }
        if ($maxDisc <= 0) {
            if ($named !== null && $named >= $asking) {
                return ['kind' => 'accept', 'offer' => $asking];
            }

            return ['kind' => 'fixed_price', 'offer' => $asking];
        }

        $floor = $this->floor($product);
        $current = $conversation->neg_offer !== null ? (float) $conversation->neg_offer : $asking;
        if ($current < $floor - 0.01 || $current > $asking + 0.01) {
            $current = $asking;
        }

        if ($named !== null && $named >= $current) {
            return ['kind' => 'accept', 'offer' => min($asking, round($named, 2))];
        }
        if ($named !== null && $named >= $floor) {
            $next = $this->nextOfferValue($conversation, $product);
            if ($next === null || $named >= $next) {
                return ['kind' => 'accept', 'offer' => round($named, 2)];
            }
        }
        $next = $this->nextOfferValue($conversation, $product);
        if ($next !== null) {
            return ['kind' => 'counter', 'offer' => max($floor, $next)];
        }
        if ($current <= $floor + 0.01) {
            $state = (array) ($conversation->state_data ?? []);
            if ((int) ($state['floor_repeats'] ?? 0) < 1) {
                return ['kind' => 'floor_repeat', 'offer' => $floor];
            }
        }

        return null;
    }

    /**
     * Authoritative Central Pricing Engine calculation for a single product line + delivery.
     * Enforces zero-price guard, volume discounts, negotiated floor guard, and free-delivery threshold.
     *
     * @return array<string, mixed>
     */
    public function calculateLinePricing(
        Product $product,
        float $orderQty = 1.0,
        ?float $negotiatedUnitPrice = null,
        ?float $deliveryCharge = null,
        ?float $freeDeliveryMin = null,
    ): array {
        $qty = max(0.0, $orderQty);
        $regularUnit = (float) $product->effectivePrice();
        $volumeUnit = $qty > 0 ? (float) $product->effectiveUnitPriceForQty($qty) : $regularUnit;
        $floor = $this->floor($product);

        $unitPrice = $volumeUnit;
        $negotiatedApplied = false;
        if ($negotiatedUnitPrice !== null && $negotiatedUnitPrice >= $floor - 0.01 && $negotiatedUnitPrice <= $regularUnit + 0.01) {
            $unitPrice = min($unitPrice, round($negotiatedUnitPrice, 2));
            $negotiatedApplied = true;
        }

        $validPrice = $unitPrice > 0 && $qty > 0;
        $subtotal = $validPrice ? round($unitPrice * $qty, 2) : 0.0;
        $regularSubtotal = $validPrice ? round($regularUnit * $qty, 2) : 0.0;
        $discount = $validPrice ? max(0.0, round($regularSubtotal - $subtotal, 2)) : 0.0;

        $cfg = $this->config((int) $product->business_id);
        $freeMin = $freeDeliveryMin ?? (float) ($cfg['free_delivery_min'] ?? 0);
        $freeDeliveryApplied = false;
        $effectiveDelivery = $deliveryCharge;
        if ($effectiveDelivery !== null && $freeMin > 0 && $subtotal >= $freeMin) {
            $effectiveDelivery = 0.0;
            $freeDeliveryApplied = true;
        }

        $payableTotal = $validPrice
            ? round($subtotal + ($effectiveDelivery ?? 0.0), 2)
            : 0.0;

        $unitsPerPack = max(1.0, (float) ($product->units_per_pack ?: 1));
        $saleType = (string) ($product->sale_type ?: 'single');
        $unitLabel = (string) ($product->unit_label ?: 'পিস');
        $totalPhysicalItems = round($qty * $unitsPerPack, 2);
        $pricingExplanation = $unitsPerPack > 1.0
            ? sprintf(
                '1 %s contains %s %s and costs %s BDT per %s (NOT per individual garment). Order quantity: %s %s(s) = %s %s total. Product subtotal: %s BDT.',
                $saleType,
                rtrim(rtrim(number_format($unitsPerPack, 2, '.', ''), '0'), '.'),
                $unitLabel,
                rtrim(rtrim(number_format($unitPrice, 2, '.', ''), '0'), '.'),
                $saleType,
                rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.'),
                $saleType,
                rtrim(rtrim(number_format($totalPhysicalItems, 2, '.', ''), '0'), '.'),
                $unitLabel,
                rtrim(rtrim(number_format($subtotal, 2, '.', ''), '0'), '.')
            )
            : sprintf(
                'Single-unit product: %s %s x %s BDT = %s BDT.',
                rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.'),
                $unitLabel,
                rtrim(rtrim(number_format($unitPrice, 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($subtotal, 2, '.', ''), '0'), '.')
            );

        return [
            'valid_price' => $validPrice,
            'product_id' => (int) $product->id,
            'sale_type' => $saleType,
            'order_qty' => $qty,
            'product_quantity' => $qty,
            'unit_label' => $unitLabel,
            'units_per_pack' => $unitsPerPack,
            'pieces_per_unit' => $unitsPerPack,
            'total_physical_items' => $totalPhysicalItems,
            'regular_unit_price' => $regularUnit,
            'unit_price' => $unitPrice,
            'floor_price' => $floor,
            'volume_discount_applied' => $volumeUnit < $regularUnit - 0.01,
            'negotiated_price_applied' => $negotiatedApplied,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'delivery_charge' => $effectiveDelivery,
            'free_delivery_applied' => $freeDeliveryApplied,
            'payable_total' => $payableTotal,
            'pricing_explanation' => $pricingExplanation,
        ];
    }

    /**
     * Decide the answer to a bargaining message. $named is the price the
     * customer named, if any. Returns ['kind' => accept|counter|floor_repeat,
     * 'offer' => float], or null when a human must take over:
     *  - accept: the customer named a workable price at/above the floor and
     *    at/above the next rung — take it, do not haggle past their offer.
     *  - counter: the normal next rung.
     *  - floor_repeat: the floor is already the last word — repeat it once,
     *    then hand over on the next push.
     */
    public function quote(Conversation $conversation, Product $product, ?float $named): ?array
    {
        $decision = $this->previewQuote($conversation, $product, $named);
        if ($decision === null) {
            return null;
        }

        if ($decision['kind'] === 'accept' && $named !== null) {
            $asking = $product->effectivePrice();
            $current = $conversation->neg_offer !== null ? (float) $conversation->neg_offer : $asking;
            if ($named < $current && $decision['offer'] >= $this->floor($product)) {
                $conversation->neg_step = (int) $conversation->neg_step + 1;
                $conversation->neg_offer = $decision['offer'];
                $conversation->save();
            }
        } elseif ($decision['kind'] === 'counter') {
            $conversation->neg_step = (int) $conversation->neg_step + 1;
            $conversation->neg_offer = $decision['offer'];
            $conversation->save();
        } elseif ($decision['kind'] === 'floor_repeat') {
            $state = (array) ($conversation->state_data ?? []);
            $state['floor_repeats'] = 1;
            $conversation->state_data = $state;
            $conversation->save();
        }

        return $decision;
    }
}
