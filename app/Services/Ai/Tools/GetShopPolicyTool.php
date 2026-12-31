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
        'delivery', 'payment', 'return', 'exchange', 'warranty', 'sizing', 'cod', 'general', 'all',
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

        return [
            'business_id' => $businessId,
            'type' => $type,
            'policies' => $policies,
            'knowledge_entries' => $knowledge,
            'shop_rules' => $training['shop_rules'],
            'training_profile' => [
                'cod_enabled' => $training['cod_enabled'],
                'advance_amount' => $training['advance_amount'],
                'bkash_number' => $training['bkash_number'],
                'delivery_inside' => $training['delivery_inside'],
                'delivery_outside' => $training['delivery_outside'],
                'delivery_time_inside' => $training['delivery_time_inside'],
                'delivery_time_outside' => $training['delivery_time_outside'],
                'exchange_rule' => $training['exchange_rule'],
                'return_rule' => $training['return_rule'],
                'shop_address' => $training['shop_address'],
                'opening_hours' => $training['opening_hours'],
            ],
            'discount_policy' => $training['discount_policy'],
        ];
    }
}
