<?php

namespace App\Services\Ai\Tools;

use App\Services\Ai\Contracts\AiTool;
use App\Services\NegotiationService;
use App\Services\SettingsService;

/**
 * Read-only live delivery charge & free-delivery threshold lookup for one seller.
 */
class GetDeliveryInfoTool implements AiTool
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly NegotiationService $negotiation,
    ) {}

    public function name(): string
    {
        return 'GetDeliveryInfoTool';
    }

    public function description(): string
    {
        return 'Fetch authoritative inside-Dhaka and outside-Dhaka delivery charges and free-delivery threshold.';
    }

    public function validateArgs(array $args): array
    {
        if (isset($args['area']) && ! is_string($args['area'])) {
            return ['area must be a string'];
        }

        return [];
    }

    public function execute(int $businessId, array $args): array
    {
        $area = trim((string) ($args['area'] ?? ''));
        $productId = isset($args['product_id']) && is_numeric($args['product_id']) ? (int) $args['product_id'] : null;
        $inside = (float) $this->settings->bizGet(
            $businessId,
            "business.{$businessId}.default_delivery_cost",
            'business.default_delivery_cost',
            60
        );
        $outside = (float) $this->settings->bizGet(
            $businessId,
            "business.{$businessId}.default_delivery_cost_outside",
            'business.default_delivery_cost_outside',
            120
        );
        $negCfg = $this->negotiation->config($businessId);
        $freeMin = (float) ($negCfg['free_delivery_min'] ?? 0);
        $policyNote = null;
        $productDeliverySource = 'seller_settings';

        // Authoritative structured delivery policy overrides when configured by seller.
        if (\App\Services\Ai\SchemaGuard::hasTable('policies')) {
            $deliveryPolicy = \App\Models\Policy::forBusiness($businessId)
                ->where('type', 'delivery')
                ->where('is_active', true)
                ->latest('id')
                ->first();
            if ($deliveryPolicy) {
                $struct = (array) ($deliveryPolicy->structured_json ?? []);
                if (isset($struct['inside_dhaka']) && is_numeric($struct['inside_dhaka'])) {
                    $inside = (float) $struct['inside_dhaka'];
                    $productDeliverySource = 'seller_policy';
                }
                if (isset($struct['outside_dhaka']) && is_numeric($struct['outside_dhaka'])) {
                    $outside = (float) $struct['outside_dhaka'];
                    $productDeliverySource = 'seller_policy';
                }
                if (isset($struct['free_delivery_min']) && is_numeric($struct['free_delivery_min'])) {
                    $freeMin = (float) $struct['free_delivery_min'];
                }
                $policyNote = trim((string) $deliveryPolicy->content) ?: null;
            }
        }

        // Highest precedence: Product-specific delivery rule in product's shipping_note (strictly tenant-scoped)
        if ($productId !== null && $productId > 0) {
            $prod = \App\Models\Product::where('business_id', $businessId)->find($productId);
            if ($prod) {
                $shipNote = trim((string) ($prod->shipping_note ?? ''));
                if ($shipNote !== '') {
                    $normShip = strtr($shipNote, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
                    if (preg_match('/(?:free\s*delivery|ডেলিভারি\s*(?:চার্জ\s*)?ফ্রি|ফ্রি\s*ডেলিভারি)/iu', $normShip)) {
                        $inside = 0.0;
                        $outside = 0.0;
                        $productDeliverySource = 'product_free_delivery';
                        $policyNote = $shipNote;
                    } elseif (preg_match('/(?:delivery|ডেলিভারি)[^\d]{0,20}(\d{2,4})/iu', $normShip, $pm)) {
                        $prodCharge = (float) $pm[1];
                        if ($prodCharge > 0 && $prodCharge <= 2000) {
                            $inside = $prodCharge;
                            $outside = $prodCharge;
                            $productDeliverySource = 'product_shipping_note';
                            $policyNote = $shipNote;
                        }
                    }
                }
            }
        }

        $lowerArea = mb_strtolower($area, 'UTF-8');
        $zone = null;
        $applicableCharge = null;
        if ($lowerArea !== '') {
            $isExplicitOutside = (bool) preg_match('/(?:ঢাকার\s*বাইরে|ঢাকা(?:র|এর)?\s*বাইরে|outside\s*dhaka|dhaka(?:r|er)?\s*(?:baire|bahire|outside)|^বাইরে$|\boutside\b)/iu', $lowerArea);
            $isDhaka = ! $isExplicitOutside && (
                str_contains($lowerArea, 'dhaka')
                || str_contains($lowerArea, 'ঢাকা')
                || str_contains($lowerArea, 'mirpur')
                || str_contains($lowerArea, 'uttara')
                || str_contains($lowerArea, 'dhanmondi')
                || str_contains($lowerArea, 'gulshan')
                || str_contains($lowerArea, 'banani')
                || str_contains($lowerArea, 'mohammadpur')
                || str_contains($lowerArea, 'motijheel')
            );
            $zone = $isDhaka ? 'inside_dhaka' : 'outside_dhaka';
            $applicableCharge = $isDhaka ? $inside : $outside;
        }

        return [
            'business_id' => $businessId,
            'delivery_source' => $productDeliverySource,
            'inside_dhaka_charge' => $inside,
            'outside_dhaka_charge' => $outside,
            'free_delivery_min_order' => $freeMin,
            'delivery_policy_note' => $policyNote,
            'requested_area' => $area !== '' ? $area : null,
            'matched_zone' => $zone,
            'applicable_charge' => $applicableCharge,
        ];
    }
}
