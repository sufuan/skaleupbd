<?php

namespace App\Models;

use App\Support\DhakaTime;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    public const SALE_TYPES = ['single', 'pack', 'combo', 'set', 'weight', 'length', 'volume'];

    public const STOCK_UNIT_MODES = ['pack', 'piece'];

    protected $guarded = [];

    protected $casts = [
        'offer_starts_at' => 'date',
        'offer_ends_at' => 'date',
        'gallery' => 'array',
        'post_ids' => 'array',
        'ai_specs' => 'array',
        'volume_discounts' => 'array',
        'ai_pack_meta' => 'array',
        'featured' => 'boolean',
        'show_on_storefront' => 'boolean',
        'allow_mix_variants' => 'boolean',
        'storefront_sort' => 'integer',
        'units_per_pack' => 'float',
        'min_order_qty' => 'float',
        'qty_step' => 'float',
    ];

    /** True while a campaign price exists and its window is open today. */
    public function offerActive(): bool
    {
        if ($this->offer_price === null) {
            return false;
        }
        $today = DhakaTime::today();
        $started = $this->offer_starts_at === null || $this->offer_starts_at->toDateString() <= $today;
        $notEnded = $this->offer_ends_at === null || $this->offer_ends_at->toDateString() >= $today;

        return $started && $notEnded;
    }

    /** The price a customer pays today: the campaign price while it runs, else the regular price. */
    public function effectivePrice(): float
    {
        return $this->offerActive() ? (float) $this->offer_price : (float) $this->price;
    }

    /**
     * Effective per-order-unit price including seller-configured volume_discounts tiers.
     * Example volume_discounts: [{"min_qty": 2, "price": 1150}, {"min_qty": 5, "discount_pct": 10}]
     */
    public function effectiveUnitPriceForQty(float $orderQty): float
    {
        $base = $this->effectivePrice();
        $tiers = is_array($this->volume_discounts) ? $this->volume_discounts : [];
        if ($tiers === [] || $orderQty <= 0) {
            return $base;
        }

        $best = $base;
        foreach ($tiers as $tier) {
            if (! is_array($tier)) {
                continue;
            }
            $minQty = isset($tier['min_qty']) && is_numeric($tier['min_qty']) ? (float) $tier['min_qty'] : 0.0;
            if ($minQty <= 0 || $orderQty < $minQty) {
                continue;
            }
            $tierPrice = $tier['price'] ?? $tier['unit_price'] ?? null;
            if ($tierPrice !== null && is_numeric($tierPrice) && (float) $tierPrice > 0) {
                $best = min($best, (float) $tierPrice);
            } elseif (isset($tier['discount_pct']) && is_numeric($tier['discount_pct']) && (float) $tier['discount_pct'] > 0) {
                $pct = min(90.0, max(0.0, (float) $tier['discount_pct']));
                $best = min($best, round($base * (1 - $pct / 100), 2));
            }
        }

        return $best;
    }

    /** Confirmed selling type (NEVER auto-applies unconfirmed ai_pack_meta proposals). */
    public function effectiveSaleType(): string
    {
        $raw = strtolower(trim((string) ($this->sale_type ?? '')));
        if (in_array($raw, self::SALE_TYPES, true)) {
            return $raw;
        }

        return $this->type === 'combo' ? 'combo' : 'single';
    }

    /** Confirmed units per sellable pack/combo (defaults to 1 unless seller explicitly configured or confirmed). */
    public function effectiveUnitsPerPack(): float
    {
        $configured = isset($this->units_per_pack) && is_numeric($this->units_per_pack) ? (float) $this->units_per_pack : 1.0;
        if ($configured > 1.0) {
            return $configured;
        }

        $meta = is_array($this->ai_pack_meta) ? $this->ai_pack_meta : [];
        if (! empty($meta['confirmed']) && isset($meta['suggested_units_per_pack']) && is_numeric($meta['suggested_units_per_pack'])) {
            return max(1.0, (float) $meta['suggested_units_per_pack']);
        }

        return 1.0;
    }

    /** Whether seller has an unconfirmed AI pack proposal awaiting review. */
    public function hasUnconfirmedPackProposal(): bool
    {
        $meta = is_array($this->ai_pack_meta) ? $this->ai_pack_meta : [];

        return empty($meta['confirmed'])
            && isset($meta['suggested_units_per_pack'])
            && (float) $meta['suggested_units_per_pack'] > 1.0
            && $this->effectiveUnitsPerPack() <= 1.0;
    }

    /** How many stock ledger units 1 ordered unit consumes (`pack` = 1, `piece` = units_per_pack). */
    public function stockUnitsPerOrderUnit(): int
    {
        $mode = strtolower(trim((string) ($this->stock_unit_mode ?? 'pack')));
        if ($mode === 'piece') {
            return max(1, (int) round($this->effectiveUnitsPerPack()));
        }

        return 1;
    }

    /** Available sellable order units respecting stock_unit_mode. */
    public function availableOrderUnits(): int
    {
        return intdiv(max(0, $this->available()), max(1, $this->stockUnitsPerOrderUnit()));
    }

    /**
     * The product photo as a URL the browser can load from any page.
     * Stored uploads live on the public disk under /storage/; a pasted
     * link (or an already-rooted path) passes through untouched. This is
     * the ONE resolution every surface uses - the pickers used to each
     * improvise their own (an APP_URL absolute URL in Purchase, nothing
     * at all in New Order) and the photo silently broke there.
     */
    public function imageUrl(): ?string
    {
        if (empty($this->image)) {
            return null;
        }

        return str_starts_with($this->image, 'http') || str_starts_with($this->image, '/')
            ? $this->image
            : '/storage/'.$this->image;
    }

    /**
     * Original / real product photo public URLs (Extra Gallery Photos first,
     * falling back to the main product photo) for AI & seller chat sharing.
     *
     * @return list<string>
     */
    public function originalPhotoUrls(): array
    {
        $out = [];
        foreach ((array) ($this->gallery ?? []) as $entry) {
            $g = trim((string) $entry);
            if ($g === '' || str_starts_with(strtolower($g), 'blob:') || str_starts_with(strtolower($g), 'data:')) {
                continue;
            }
            $out[] = preg_match('#^https?://#i', $g)
                ? $g
                : url(str_starts_with($g, '/') ? $g : '/storage/'.ltrim($g, '/'));
        }
        if ($out === [] && ($main = $this->imageUrl())) {
            $out[] = preg_match('#^https?://#i', $main) ? $main : url($main);
        }

        return array_values(array_unique($out));
    }

    /**
     * Structured product detail summary for AI replies (fabric, width, yards, colors, designs, color fastness).
     */
    public function aiSpecsSummary(): string
    {
        $specs = is_array($this->ai_specs) ? $this->ai_specs : [];
        $labels = [
            'fabric' => 'কাপড়',
            'width' => 'বহর',
            'yards' => 'গজ/মাপ',
            'colors' => 'কালার',
            'designs' => 'ডিজাইন',
            'color_fastness' => 'রং গ্যারান্টি',
            'extra_notes' => 'অতিরিক্ত তথ্য',
        ];
        $parts = [];
        foreach ($labels as $k => $lbl) {
            $v = trim((string) ($specs[$k] ?? ''));
            if ($v !== '') {
                $parts[] = "{$lbl}: {$v}";
            }
        }

        return implode('; ', $parts);
    }

    /** The recipe rows of a combo product (empty for other types). */
    public function components(): HasMany
    {
        return $this->hasMany(ComboComponent::class, 'combo_product_id');
    }

    /** Optional default supplier saved on this product for auto-selection in New Purchase (Note 20). */
    public function supplier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Stock that can still be promised. The one definition behind the
     * Inventory list's "available" and every product picker's Stock
     * figure (owner rule, 2026-11-24: one product has ONE listing and
     * its own stock - the Stock Link / Shared Inventory pools were
     * removed on his order):
     * - a combo with a recipe: how many full combos its components can
     *   still make (the combo's own stock row never carries units);
     * - anything else: its own stock_qty - reserved_qty.
     */
    public function available(int $depth = 0): int
    {
        if ($this->type === 'combo' && $depth < 3) {
            $comps = ComboComponent::where('combo_product_id', $this->id)->get();
            if ($comps->isNotEmpty()) {
                $min = null;
                foreach ($comps as $c) {
                    $cp = static::where('business_id', $this->business_id)->find($c->component_product_id);
                    $can = $cp ? intdiv($cp->available($depth + 1), max(1, (int) $c->qty)) : 0;
                    $min = $min === null ? $can : min($min, $can);
                }

                return $min ?? 0;
            }
        }

        return (int) $this->stock_qty - (int) $this->reserved_qty;
    }

    /**
     * How ready this product is for the AI to sell it (brief §8): the AI can
     * only answer well about products that have a photo, a price, a written
     * description, the other names customers use, and recorded stock.
     *
     * @return array{score: int, missing: string[]}
     */
    public function aiReadiness(): array
    {
        $checks = [
            'Photo added' => [25, ! empty($this->image)],
            'Price set' => [20, (float) $this->price > 0],
            'Description written' => [20, trim((string) $this->short_description) !== '' || trim((string) $this->long_description) !== ''],
            'Other names added' => [15, trim((string) $this->aliases) !== ''],
            // Variant units live in the variants' pools and a combo's in
            // its components - the parent row alone read "no stock" over
            // a fully stocked product (Products CRUD gate 2026-12-20).
            'Stock recorded' => [20, ! (bool) $this->manage_stock || (int) $this->stock_qty > 0
                || $this->variants()->where('stock_qty', '>', 0)->exists()
                || ($this->type === 'combo' && $this->available() > 0)],
        ];
        $score = 0;
        $missing = [];
        foreach ($checks as $label => [$weight, $ok]) {
            if ($ok) {
                $score += $weight;
            } else {
                $missing[] = $label;
            }
        }

        return ['score' => $score, 'missing' => $missing];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function activeVariants(): Collection
    {
        return $this->variants()->orderBy('id')->get();
    }

    public function hasVariants(): bool
    {
        return $this->variants()->exists();
    }
}
