<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointPack extends Model
{
    protected $guarded = [];

    protected $casts = ['price_bdt' => 'float', 'credits' => 'integer', 'validity_days' => 'integer', 'is_active' => 'boolean', 'features' => 'array'];

    /** Effective validity duration in days (custom days win, else 30 for monthly / 365 for yearly wallet). */
    public function effectiveValidityDays(): int
    {
        if ($this->validity_days !== null && (int) $this->validity_days > 0) {
            return (int) $this->validity_days;
        }

        return $this->validity_type === 'yearly_wallet' ? 365 : 30;
    }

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

    /** @return array<int, string> custom feature lines configured by admin for Landing & Pricing */
    public function customFeatureLines(): array
    {
        $raw = (string) ($this->custom_features ?? '');
        if (trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', $raw) ?: []),
            fn ($line) => $line !== '',
        ));
    }

    /** Derived per-order rate in BDT (price ÷ credits). Never stored. */
    public function rate(): float
    {
        return $this->credits > 0 ? (float) $this->price_bdt / $this->credits : 0.0;
    }
}
