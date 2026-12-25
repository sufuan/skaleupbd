<?php

namespace App\Services;

use App\Models\Product;
use App\Support\DecimalMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 2.4 (P0-8): Single source of truth for Inventory Valuation (used by Finance Dashboard
 * and future Reports module).
 *
 * Rules:
 * - Simple product (no variants, not combo): max(0, stock_qty) * cost
 * - Variant product (has rows in product_variants): SUM(max(0, variant.stock_qty) * COALESCE(NULLIF(variant.cost, 0), product.cost, 0))
 *   (ignores parent products.stock_qty so variant stock is NEVER valued at ৳0 and NEVER double-counted)
 * - Combo / bundle product (type = 'combo'): excluded (component SKUs are already physically counted)
 * - Inactive product (is_active = false): excluded from active valuation
 * - Flags stocked SKUs with cost <= 0 as a clear warning list
 */
class InventoryValuationService
{
    /**
     * @return array{
     *   total_value: string,
     *   total_value_float: float,
     *   total_units: int,
     *   zero_cost_count: int,
     *   zero_cost_items: array<int, array{product_id:int,variant_id:?int,name:string,sku:?string,stock_qty:int}>,
     *   by_category: array<int, array{category_id:?int,name:string,units:int,value:string}>,
     *   by_branch: array<int, array{branch_id:int,name:string,units:int,value:string}>
     * }
     */
    public function valuation(int $businessId): array
    {
        $products = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->with('variants')
            ->get();

        $catNames = Schema::hasTable('product_categories')
            ? DB::table('product_categories')->where('business_id', $businessId)->pluck('name', 'id')
            : collect();

        $totalValue = '0.00';
        $totalUnits = 0;
        $zeroCostItems = [];
        $byCategory = [];

        foreach ($products as $p) {
            if ($p->type === 'combo') {
                continue;
            }

            $rawCatId = $p->category_id ? (int) $p->category_id : null;
            $hasCat = $rawCatId !== null && isset($catNames[$rawCatId]);
            $catId = $hasCat ? $rawCatId : null;
            $catName = $hasCat ? (string) $catNames[$rawCatId] : __('Uncategorised');
            $catKey = (string) ($catId ?? 0);
            if (! isset($byCategory[$catKey])) {
                $byCategory[$catKey] = ['category_id' => $catId, 'name' => $catName, 'units' => 0, 'value' => '0.00'];
            }

            if ($p->variants && $p->variants->isNotEmpty()) {
                foreach ($p->variants as $v) {
                    $qty = max(0, (int) $v->stock_qty);
                    if ($qty <= 0) {
                        continue;
                    }
                    $unitCost = DecimalMoney::compare($v->cost, '0', 2) > 0
                        ? DecimalMoney::normalize($v->cost, 2)
                        : DecimalMoney::normalize($p->cost, 2);

                    if (DecimalMoney::compare($unitCost, '0', 2) <= 0) {
                        $zeroCostItems[] = [
                            'product_id' => $p->id,
                            'variant_id' => $v->id,
                            'name' => trim($p->name.' - '.$v->name),
                            'sku' => $v->sku ?: $p->sku,
                            'stock_qty' => $qty,
                        ];
                    }

                    $lineVal = DecimalMoney::mul($unitCost, (string) $qty, 2);
                    $totalValue = DecimalMoney::add($totalValue, $lineVal, 2);
                    $totalUnits += $qty;
                    $byCategory[$catKey]['units'] += $qty;
                    $byCategory[$catKey]['value'] = DecimalMoney::add($byCategory[$catKey]['value'], $lineVal, 2);
                }
            } else {
                $qty = max(0, (int) $p->stock_qty);
                if ($qty <= 0) {
                    continue;
                }
                $unitCost = DecimalMoney::normalize($p->cost, 2);
                if (DecimalMoney::compare($unitCost, '0', 2) <= 0) {
                    $zeroCostItems[] = [
                        'product_id' => $p->id,
                        'variant_id' => null,
                        'name' => $p->name,
                        'sku' => $p->sku,
                        'stock_qty' => $qty,
                    ];
                }

                $lineVal = DecimalMoney::mul($unitCost, (string) $qty, 2);
                $totalValue = DecimalMoney::add($totalValue, $lineVal, 2);
                $totalUnits += $qty;
                $byCategory[$catKey]['units'] += $qty;
                $byCategory[$catKey]['value'] = DecimalMoney::add($byCategory[$catKey]['value'], $lineVal, 2);
            }
        }

        $byBranch = [];
        if (Schema::hasTable('branch_stock') && Schema::hasTable('branches')) {
            $branchRows = DB::table('branch_stock as bs')
                ->join('branches as b', 'b.id', '=', 'bs.branch_id')
                ->join('products as p', 'p.id', '=', 'bs.product_id')
                ->where('b.business_id', $businessId)
                ->where('p.business_id', $businessId)
                ->where('p.is_active', true)
                ->where(function ($q) {
                    $q->whereNull('p.type')->orWhere('p.type', '!=', 'combo');
                })
                ->select('b.id as branch_id', 'b.name as branch_name', 'bs.qty', 'p.cost')
                ->get();

            foreach ($branchRows as $r) {
                $qty = max(0, (int) $r->qty);
                if ($qty <= 0) {
                    continue;
                }
                $bid = (int) $r->branch_id;
                if (! isset($byBranch[$bid])) {
                    $byBranch[$bid] = ['branch_id' => $bid, 'name' => (string) $r->branch_name, 'units' => 0, 'value' => '0.00'];
                }
                $val = DecimalMoney::mul(DecimalMoney::normalize($r->cost, 2), (string) $qty, 2);
                $byBranch[$bid]['units'] += $qty;
                $byBranch[$bid]['value'] = DecimalMoney::add($byBranch[$bid]['value'], $val, 2);
            }
        }

        $categoryList = array_values(array_filter($byCategory, fn ($c) => $c['units'] > 0));
        usort($categoryList, fn ($a, $b) => DecimalMoney::compare($b['value'], $a['value'], 2));

        return [
            'total_value' => $totalValue,
            'total_value_float' => (float) $totalValue,
            'total_units' => $totalUnits,
            'zero_cost_count' => count($zeroCostItems),
            'zero_cost_items' => array_slice($zeroCostItems, 0, 50),
            'by_category' => $categoryList,
            'by_branch' => array_values($byBranch),
        ];
    }
}
