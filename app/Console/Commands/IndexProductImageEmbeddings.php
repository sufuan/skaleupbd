<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Ai\ProductPackDetectorService;
use App\Services\Ai\ProductVisualMatchService;
use Illuminate\Console\Command;

class IndexProductImageEmbeddings extends Command
{
    protected $signature = 'ai:index-product-embeddings {--business= : Optional business ID} {--no-vision : Skip Vision API summary (dHash only)}';

    protected $description = 'Backfill product image embeddings/visual fingerprints and proposal-only pack metadata per seller.';

    public function handle(ProductVisualMatchService $visual, ProductPackDetectorService $packDetector): int
    {
        $bizFilter = $this->option('business');
        $useVision = ! $this->option('no-vision');

        $query = Product::query()->where('is_active', true)->where('type', '!=', 'wrap');
        if ($bizFilter !== null && is_numeric($bizFilter)) {
            $query->where('business_id', (int) $bizFilter);
        }

        $products = $query->get();
        $totalImages = 0;
        $totalProposals = 0;

        foreach ($products as $p) {
            $totalImages += $visual->indexProduct($p, $useVision);
            if ($packDetector->attachProposalIfUnconfigured($p) !== null) {
                $totalProposals++;
            }
        }

        $this->info("Indexed {$totalImages} product images and checked {$products->count()} products ({$totalProposals} pack proposals stored as unconfirmed).");

        return self::SUCCESS;
    }
}
