<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Product;
use App\Models\ProductImageHash;
use App\Services\ImageMatchService;
use Illuminate\Console\Command;

/**
 * Phase 4 Part A6 — Zero-cost local GD perceptual hash backfill for product
 * images so ImageMatchService can match customer photos accurately.
 */
class BackfillProductImageHashes extends Command
{
    protected $signature = 'ai:backfill-image-hashes
        {--dry-run : Report how many product images need hashing without writing}
        {--business= : Limit backfill to one business_id}';

    protected $description = 'Backfill local 64-bit GD perceptual hashes (product_image_hashes) for product photos (zero API cost)';

    public function handle(ImageMatchService $matcher): int
    {
        $bizOpt = $this->option('business');
        $businessId = ($bizOpt !== null && $bizOpt !== '') ? (int) $bizOpt : null;
        if ($businessId !== null && ! Business::whereKey($businessId)->exists()) {
            $this->error("Business #{$businessId} not found.");

            return self::FAILURE;
        }

        $products = Product::query()
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->get(['id', 'business_id', 'image', 'gallery']);

        $candidates = [];
        foreach ($products as $p) {
            $paths = array_filter(array_merge([(string) ($p->image ?? '')], (array) ($p->gallery ?? [])));
            foreach ($paths as $rawPath) {
                $rel = ImageMatchService::normalizeStoragePath((string) $rawPath);
                if ($rel === null) {
                    continue;
                }
                $exists = ProductImageHash::where('business_id', $p->business_id)
                    ->where('image_path', $rel)
                    ->exists();
                if (! $exists) {
                    $candidates[] = ['business_id' => (int) $p->business_id, 'product_id' => (int) $p->id, 'path' => $rel];
                }
            }
        }

        $this->info('AI Product Image Hash Backfill');
        $this->table(
            ['Metric', 'Value'],
            [
                ['Products scanned', $products->count()],
                ['Missing image hashes', count($candidates)],
                ['GD extension available', function_exists('imagecreatefromstring') ? 'Yes' : 'No'],
                ['Estimated API cost', '$0.00 (local GD pHash only — no LLM API calls)'],
            ]
        );

        if ($this->option('dry-run')) {
            $this->info('[DRY-RUN] No image hashes written.');

            return self::SUCCESS;
        }

        $hashed = 0;
        $skipped = 0;
        foreach ($candidates as $c) {
            $before = ProductImageHash::where('business_id', $c['business_id'])
                ->where('image_path', $c['path'])
                ->exists();
            $matcher->learn($c['business_id'], $c['product_id'], $c['path'], 'gallery');
            $after = ProductImageHash::where('business_id', $c['business_id'])
                ->where('image_path', $c['path'])
                ->exists();
            if (! $before && $after) {
                $hashed++;
            } else {
                $skipped++;
            }
        }

        $this->info("Image hash backfill complete: hashed={$hashed}, skipped_unreadable={$skipped}");

        return self::SUCCESS;
    }
}
