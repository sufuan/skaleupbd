<?php

namespace App\Services\Ai\Tools;

use App\Models\KnowledgeEntry;
use App\Models\Policy;
use App\Services\Ai\Contracts\AiTool;
use App\Services\Ai\SchemaGuard;

/**
 * Read-only shop policy & FAQ lookup strictly scoped to $businessId.
 */
class GetShopPolicyTool implements AiTool
{
    public const VALID_TYPES = [
        'delivery', 'payment', 'return', 'exchange', 'refund', 'cancellation', 'warranty', 'sizing', 'cod', 'general', 'all',
    ];

    public function name(): string
    {
        return 'GetShopPolicyTool';
    }

    public function description(): string
    {
        return 'Fetch active written shop policies and matching knowledge entries for this business.';
    }

    public function validateArgs(array $args): array
    {
        if (isset($args['type']) && ! in_array(strtolower((string) $args['type']), self::VALID_TYPES, true)) {
            return ['type must be one of: '.implode(', ', self::VALID_TYPES)];
        }

        return [];
    }

    public function execute(int $businessId, array $args): array
    {
        $type = strtolower(trim((string) ($args['type'] ?? 'all')));
        $policies = [];

        if (SchemaGuard::hasTable('policies')) {
            $query = Policy::forBusiness($businessId)->where('is_active', true);
            if ($type !== 'all') {
                $query->where('type', $type);
            }
            $policies = $query->orderBy('id')->take(10)->get()->map(fn (Policy $p) => [
                'id' => (int) $p->id,
                'type' => (string) $p->type,
                'title' => (string) $p->title,
                'content' => (string) $p->content,
            ])->all();
        }

        $knowledge = KnowledgeEntry::where('business_id', $businessId)
            ->when($type !== 'all', function ($q) use ($type) {
                $q->where(function ($sub) use ($type) {
                    $sub->where('title', 'like', "%{$type}%")
                        ->orWhere('body', 'like', "%{$type}%");
                });
            })
            ->orderBy('id')
            ->take(5)
            ->get()
            ->map(fn (KnowledgeEntry $k) => [
                'id' => (int) $k->id,
                'title' => (string) $k->title,
                'body' => mb_substr((string) $k->body, 0, 500, 'UTF-8'),
            ])->all();

        $training = app(\App\Services\Ai\Pipeline\BrainRuleEngine::class)->loadTrainingProfile($businessId);
        $publicProfile = app(\App\Services\Ai\MerchantPublicProfileService::class)->forBusiness($businessId);

        return [
            'business_id' => $businessId,
            'type' => $type,
            'policies' => $policies,
            'knowledge_entries' => $knowledge,
            'shop_rules' => $training['shop_rules'],
            'merchant_public_profile' => $publicProfile,
            'training_profile' => [
                'cod_enabled' => $publicProfile['cod_enabled'],
                'advance_required' => $publicProfile['advance_required'],
                'advance_amount' => $publicProfile['advance_amount'],
                'payment_policy_bn' => $publicProfile['payment_policy_bn'],
                'delivery_inside' => $training['delivery_inside'],
                'delivery_outside' => $training['delivery_outside'],
                'delivery_time_inside' => $training['delivery_time_inside'],
                'delivery_time_outside' => $training['delivery_time_outside'],
                'exchange_rule' => $publicProfile['exchange_policy_bn'],
                'return_rule' => $publicProfile['return_policy_bn'],
                'refund_rule' => $publicProfile['refund_policy_bn'],
                'cancellation_window_minutes' => $publicProfile['cancellation_window_minutes'],
                'cancellation_policy_bn' => $publicProfile['cancellation_policy_bn'],
                'shop_name' => $publicProfile['shop_name'],
                'public_phone' => $publicProfile['public_phone'],
                'shop_address' => $publicProfile['public_address'],
                'opening_hours' => $publicProfile['opening_hours'],
            ],
            'discount_policy' => $training['discount_policy'],
        ];
    }
}
