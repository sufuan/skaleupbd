<?php

namespace App\Observers;

use App\Jobs\Ai\ReindexSellerKnowledgeJob;
use App\Models\AiRule;
use App\Models\KnowledgeEntry;
use App\Models\Policy;
use App\Models\Product;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use Illuminate\Database\Eloquent\Model;

/**
 * Queues non-blocking knowledge reindexing when a seller saves or deletes a
 * Product, KnowledgeEntry, Policy, or AiRule.
 *
 * Strictly guarded with SchemaGuard + try/catch and skipped for `legacy` shops
 * so existing save paths and tests are NEVER slowed down or disrupted.
 */
class AiKnowledgeReindexObserver
{
    public function saved(Model $model): void
    {
        $this->dispatchFor($model);
    }

    public function deleted(Model $model): void
    {
        $this->dispatchFor($model);
    }

    private function dispatchFor(Model $model): void
    {
        try {
            if (! SchemaGuard::hasTable('knowledge_chunks') || ! SchemaGuard::hasTable('seller_settings')) {
                return;
            }
            $bizId = (int) ($model->getAttribute('business_id') ?? 0);
            if ($bizId <= 0) {
                return;
            }
            if (app(SellerAiSettingsService::class)->isLegacy($bizId)) {
                return;
            }

            $type = match (true) {
                $model instanceof Product => 'product',
                $model instanceof KnowledgeEntry => 'knowledge_entry',
                $model instanceof Policy => 'policy',
                $model instanceof AiRule => 'rule',
                default => null,
            };

            if ($type !== null) {
                ReindexSellerKnowledgeJob::dispatch($bizId, $type, (int) $model->getKey(), true);
            }
        } catch (\Throwable) {
            // Never disrupt seller CRUD operations.
        }
    }
}
