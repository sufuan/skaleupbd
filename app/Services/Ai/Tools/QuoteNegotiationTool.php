<?php

namespace App\Services\Ai\Tools;

use App\Models\Conversation;
use App\Models\Product;
use App\Services\Ai\Contracts\AiTool;
use App\Services\NegotiationService;

/**
 * STRICTLY READ-ONLY wrapper around NegotiationService for Phase 3.
 *
 * Computes the exact same quote decision (accept / counter / floor_repeat /
 * handover_needed), floor price, and discount ladder using NegotiationService
 * helpers WITHOUT mutating or persisting Conversation::neg_step, neg_offer,
 * or state_data['floor_repeats']!
 */
class QuoteNegotiationTool implements AiTool
{
    public function __construct(private readonly NegotiationService $negotiation) {}

    public function name(): string
    {
        return 'QuoteNegotiationTool';
    }

    public function description(): string
    {
        return 'Compute read-only bargaining ladder, floor price, and next counter-offer without advancing persisted state.';
    }

    public function validateArgs(array $args): array
    {
        $errors = [];
        if (empty($args['product_id']) || ! is_numeric($args['product_id']) || (int) $args['product_id'] <= 0) {
            $errors[] = 'product_id must be a positive integer';
        }
        if (isset($args['customer_offer']) && $args['customer_offer'] !== null && (! is_numeric($args['customer_offer']) || (float) $args['customer_offer'] < 0)) {
            $errors[] = 'customer_offer must be a non-negative number';
        }
        if (isset($args['conversation_id']) && $args['conversation_id'] !== null && ! is_numeric($args['conversation_id'])) {
            $errors[] = 'conversation_id must be numeric';
        }

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $product = Product::where('business_id', $businessId)->find((int) $args['product_id']);
        if (! $product || (int) $product->business_id !== $businessId) {
            return ['found' => false, 'product_id' => (int) $args['product_id']];
        }

        $conv = null;
        if (! empty($args['conversation_id'])) {
            $conv = Conversation::where('business_id', $businessId)->find((int) $args['conversation_id']);
        }

        // Detached in-memory copy so nothing can EVER save to the database.
        $simConv = new Conversation([
            'business_id' => $businessId,
            'neg_step' => $conv ? (int) $conv->neg_step : 0,
            'neg_offer' => $conv ? $conv->neg_offer : null,
            'state_data' => $conv ? (array) ($conv->state_data ?? []) : [],
        ]);

        $named = isset($args['customer_offer']) && $args['customer_offer'] !== null
            ? (float) $args['customer_offer']
            : null;

        $floor = $this->negotiation->floor($product);
        $ladder = $this->negotiation->ladder($product);
        $current = $simConv->neg_offer !== null ? (float) $simConv->neg_offer : $product->effectivePrice();
        $next = $this->negotiation->nextOfferValue($simConv, $product);

        // Mirror NegotiationService::quote() decision tree 100% read-only.
        $decision = null;
        if ($named !== null && $named >= $current) {
            $decision = ['kind' => 'accept', 'offer' => $current];
        } elseif ($named !== null && $named >= $floor && ($next === null || $named >= $next)) {
            $decision = ['kind' => 'accept', 'offer' => round($named, 2)];
        } elseif ($next !== null) {
            $decision = ['kind' => 'counter', 'offer' => $next];
        } elseif ($current <= $floor + 0.01 && (int) (($simConv->state_data ?? [])['floor_repeats'] ?? 0) < 1) {
            $decision = ['kind' => 'floor_repeat', 'offer' => $floor];
        }

        return [
            'found' => true,
            'read_only' => true,
            'product_id' => (int) $product->id,
            'effective_price' => $product->effectivePrice(),
            'max_discount_pct' => $this->negotiation->maxDiscount($product),
            'floor_price' => $floor,
            'ladder' => $ladder,
            'current_offer' => $current,
            'customer_offer' => $named,
            'decision' => $decision ?? ['kind' => 'handover_needed', 'offer' => null],
        ];
    }

    /**
     * Phase 4 Part B6: Advance persisted negotiation state ONLY AFTER the
     * outbound reply was successfully delivered, so a failed send never burns
     * a discount step!
     */
    public function commitAfterSend(Conversation $conversation, int $productId, float $offer, string $kind): bool
    {
        $product = Product::where('business_id', (int) $conversation->business_id)->find($productId);
        if (! $product) {
            return false;
        }
        $floor = $this->negotiation->floor($product);
        if ($offer < $floor - 0.01) {
            return false;
        }

        if ($kind === 'floor_repeat') {
            $state = (array) ($conversation->state_data ?? []);
            $state['floor_repeats'] = (int) ($state['floor_repeats'] ?? 0) + 1;
            $conversation->state_data = $state;
            $conversation->save();

            return true;
        }

        if (in_array($kind, ['counter', 'accept'], true)) {
            $conversation->product_id = $product->id;
            $conversation->neg_step = (int) $conversation->neg_step + 1;
            $conversation->neg_offer = round($offer, 2);
            $conversation->save();

            return true;
        }

        return false;
    }
}
