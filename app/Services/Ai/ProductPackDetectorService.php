<?php

namespace App\Services\Ai;

use App\Models\Product;

/**
 * Proposal-only dynamic pack/combo detector (Owner Revision #3).
 *
 * Reads a product's name and description to PROPOSE `sale_type`, `unit_label`,
 * and `units_per_pack` into `products.ai_pack_meta` with `confirmed = false`.
 *
 * CRITICAL RULE:
 *   - NEVER mutates `products.sale_type` or `products.units_per_pack` automatically.
 *   - NEVER auto-applies an unconfirmed proposal to customer pricing/quantity math.
 *   - Explicitly recognises that "৩ পিস" / "থ্রি পিস" / "3 piece" can be EITHER a
 *     single traditional 3-piece outfit (kameez+salwar+orna) OR a 3-item combo pack,
 *     flagging `ambiguous_garment_name = true` so the seller confirms!
 */
class ProductPackDetectorService
{
    /**
     * Inspect a product's text and produce a proposal array (or null when clearly single-unit).
     *
     * @return array{
     *     suggested_sale_type: string,
     *     suggested_unit_label: string,
     *     suggested_units_per_pack: float,
     *     ambiguous_garment_name: bool,
     *     reason: string,
     *     confirmed: bool
     * }|null
     */
    public function proposeForProduct(Product $product): ?array
    {
        $text = trim(
            (string) ($product->name ?? '') . ' '
            . (string) ($product->short_description ?? '') . ' '
            . strip_tags((string) ($product->long_description ?? ''))
        );
        if ($text === '') {
            return null;
        }

        $norm = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $low = mb_strtolower($norm, 'UTF-8');

        // Weight-based product detection (e.g. "৫০০ গ্রাম", "1 kg", "২ কেজি")
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:কেজি|kg)\b/iu', $low, $m)) {
            $val = (float) $m[1];
            if ($val > 0 && $val <= 100) {
                return [
                    'suggested_sale_type' => 'weight',
                    'suggested_unit_label' => 'কেজি',
                    'suggested_units_per_pack' => $val,
                    'ambiguous_garment_name' => false,
                    'reason' => "প্রোডাক্টের বিবরণে ওজন ({$val} কেজি) পাওয়া গেছে — সেলারের কনফার্মেশন প্রয়োজন।",
                    'confirmed' => false,
                ];
            }
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:গ্রাম|gm|gram)\b/iu', $low, $m)) {
            $val = (float) $m[1];
            if ($val >= 50 && $val <= 5000) {
                return [
                    'suggested_sale_type' => 'weight',
                    'suggested_unit_label' => 'গ্রাম',
                    'suggested_units_per_pack' => $val,
                    'ambiguous_garment_name' => false,
                    'reason' => "প্রোডাক্টের বিবরণে ওজন ({$val} গ্রাম) পাওয়া গেছে — সেলারের কনফার্মেশন প্রয়োজন।",
                    'confirmed' => false,
                ];
            }
        }

        // Volume-based product detection (litre / ml)
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:লিটার|liter|litre|ltr|ml|মিলি)\b/iu', $low, $m)) {
            $val = (float) $m[1];
            $unit = preg_match('/ml|মিলি/iu', $m[0]) ? 'মিলি' : 'লিটার';
            if ($val > 0 && $val <= 5000) {
                return [
                    'suggested_sale_type' => 'volume',
                    'suggested_unit_label' => $unit,
                    'suggested_units_per_pack' => $val,
                    'ambiguous_garment_name' => false,
                    'reason' => "প্রোডাক্টের বিবরণে পরিমাপ ({$val} {$unit}) পাওয়া গেছে — সেলারের কনফার্মেশন প্রয়োজন।",
                    'confirmed' => false,
                ];
            }
        }

        // Length-based product detection (goj / yard / meter)
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:গজ|goj|yard|মিটার|meter)\b/iu', $low, $m)) {
            $val = (float) $m[1];
            $unit = preg_match('/মিটার|meter/iu', $m[0]) ? 'মিটার' : 'গজ';
            if ($val > 0 && $val <= 50) {
                return [
                    'suggested_sale_type' => 'length',
                    'suggested_unit_label' => $unit,
                    'suggested_units_per_pack' => $val,
                    'ambiguous_garment_name' => false,
                    'reason' => "প্রোডাক্টের বিবরণে দৈর্ঘ্য ({$val} {$unit}) পাওয়া গেছে — সেলারের কনফার্মেশন প্রয়োজন।",
                    'confirmed' => false,
                ];
            }
        }

        // Explicit pack/combo wording (e.g. "কম্বো", "প্যাক", "combo", "pack of 3", "3 pcs combo", "৩ পিস ১২০০ টাকা")
        $hasComboWord = (bool) preg_match('/কম্বো|combo|প্যাক|প্যাকেট|pack|বান্ডেল|bundle|একসাথে/iu', $low);
        if (preg_match('/(?:pack\s*of\s*|combo\s*of\s*|কম্বো\s*)(\d{1,2})\b/iu', $low, $m)
            || preg_match('/\b(\d{1,2})\s*(?:পিস|pcs?|pieces?|টা|টি)\s*(?:কম্বো|combo|প্যাক|pack|সেট|set|টাকা|\d{3,5})/iu', $low, $m)
            || preg_match('/\b(\d{1,2})\s*(?:পিস|pcs?|pieces?)\b/iu', $low, $m)
        ) {
            $count = (int) $m[1];
            if ($count >= 2 && $count <= 50) {
                $isThreePieceGarmentName = $count === 3 && (bool) preg_match('/থ্রি\s*পিস|থ্রি-পিস|৩\s*পিস|3\s*পিস|3\s*piece|three\s*piece/iu', $low);

                return [
                    'suggested_sale_type' => $hasComboWord ? 'combo' : 'pack',
                    'suggested_unit_label' => 'পিস',
                    'suggested_units_per_pack' => (float) $count,
                    'ambiguous_garment_name' => $isThreePieceGarmentName && ! $hasComboWord,
                    'reason' => $isThreePieceGarmentName && ! $hasComboWord
                        ? 'নামে "৩ পিস" আছে — এটি কি ৩টি আলাদা পণ্যের কম্বো, নাকি ১টি থ্রি-পিস সেট? অনুগ্রহ করে সেলার কনফার্ম করুন।'
                        : "নামে/বিবরণে {$count} পিসের প্যাক/কম্বো পাওয়া গেছে — হিসাব চালুর আগে সেলারের কনফার্মেশন প্রয়োজন।",
                    'confirmed' => false,
                ];
            }
        }

        return null;
    }

    /**
     * Store proposal in `products.ai_pack_meta` ONLY if seller hasn't already configured or confirmed it.
     */
    public function attachProposalIfUnconfigured(Product $product): ?array
    {
        if (! SchemaGuard::hasColumn('products', 'ai_pack_meta')) {
            return null;
        }
        $existing = is_array($product->ai_pack_meta) ? $product->ai_pack_meta : [];
        if (! empty($existing['confirmed']) || (isset($product->units_per_pack) && (float) $product->units_per_pack > 1.0)) {
            return $existing;
        }

        $proposal = $this->proposeForProduct($product);
        if ($proposal !== null) {
            $product->ai_pack_meta = $proposal;
            $product->save();
        }

        return $proposal;
    }
}
