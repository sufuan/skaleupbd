<?php

namespace App\Services;

use App\Models\BusinessWallet;

/**
 * Which pack features a business currently holds (owner order
 * 2026-12-08: features vary by pack — e.g. the PBX Call Center shows
 * only when the seller's pack includes it).
 *
 * The source of truth is the wallet's pack SNAPSHOT taken at purchase
 * (TokenService::purchase stores the pack's features there), so an
 * admin editing a pack later never adds or removes a feature for a
 * seller who already bought it. Wallets bought before features
 * existed have no snapshot entry and fall back to the live pack row.
 */
class PlanFeatureService
{
    /** @var array<int, array<int, string>> */
    private array $memo = [];

    /** @return array<int, string> feature keys the business holds */
    public function featuresForBusiness(?int $businessId): array
    {
        if (! $businessId) {
            return [];
        }
        if (isset($this->memo[$businessId])) {
            return $this->memo[$businessId];
        }

        $wallet = BusinessWallet::where('business_id', $businessId)->first();
        if (! $wallet || ! $wallet->pack_id) {
            return $this->memo[$businessId] = [];
        }

        $snapshot = $wallet->pack_snapshot['features'] ?? null;
        if (is_array($snapshot)) {
            return $this->memo[$businessId] = array_values(array_filter($snapshot, 'is_string'));
        }

        $pack = $wallet->pack;

        return $this->memo[$businessId] = $pack ? array_values($pack->features ?? []) : [];
    }

    public function businessHas(?int $businessId, string $feature): bool
    {
        return in_array($feature, $this->featuresForBusiness($businessId), true);
    }
}
