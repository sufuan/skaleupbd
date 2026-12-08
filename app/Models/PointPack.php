<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointPack extends Model
{
    protected $guarded = [];

    protected $casts = ['price_bdt' => 'float', 'credits' => 'integer', 'is_active' => 'boolean', 'features' => 'array'];

    /**
     * Feature keys a pack can include (owner order 2026-12-08: features
     * vary by pack). Keys are stored in the pack's `features` JSON and
     * snapshotted onto the buyer's wallet at purchase.
     */
    public const FEATURE_CATALOG = [
        'call_center' => 'PBX Call Center',
    ];

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->features ?? [], true);
    }

    /** @return array<int, string> human labels for the pack's features */
    public function featureLabels(): array
    {
        return collect($this->features ?? [])
            ->map(fn ($f) => self::FEATURE_CATALOG[$f] ?? $f)
            ->all();
    }

    /** Derived per-order rate in BDT (price ÷ credits). Never stored. */
    public function rate(): float
    {
        return $this->credits > 0 ? (float) $this->price_bdt / $this->credits : 0.0;
    }
}
