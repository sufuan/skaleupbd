<?php

namespace App\Http\Controllers;

use App\Models\Coupon;
use App\Models\SmsCampaign;
use App\Services\Sms\SmsPartCalculator;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Marketing M12 Step 5 Extra Features:
 * - Festival ready draft campaigns (Eid-ul-Fitr, Eid-ul-Adha, Pohela Boishakh, Victory Day, Winter).
 *   Saved strictly as DRAFTS (never auto-sent, zero fabricated prices or discounts).
 * - Safe AI/Smart Message Suggester: returns 3 concise Bangla options with exact 145/70-67 part counts.
 *   NEVER invents a price, discount, or coupon code — only uses values the seller explicitly passes
 *   or verified coupons from the shop's own database.
 */
class MarketingExtraController extends Controller
{
    public const FESTIVALS = [
        [
            'key' => 'eid_fitr',
            'name' => 'ঈদুল ফিতর ক্যাম্পেইন (Draft)',
            'message' => 'প্রিয় {name}, ঈদের নতুন কালেকশন এসে গেছে! পছন্দমতো অর্ডার করতে রিপ্লাই করুন।',
        ],
        [
            'key' => 'eid_adha',
            'name' => 'ঈদুল আজহা ক্যাম্পেইন (Draft)',
            'message' => 'প্রিয় {name}, ঈদুল আজহার শুভেচ্ছা! আমাদের নতুন কালেকশন দেখুন ও অর্ডার করুন।',
        ],
        [
            'key' => 'pohela_boishakh',
            'name' => 'পহেলা বৈশাখ ক্যাম্পেইন (Draft)',
            'message' => 'প্রিয় {name}, শুভ নববর্ষ! বৈশাখের বিশেষ কালেকশন এখন স্টকে আছে।',
        ],
        [
            'key' => 'victory_day',
            'name' => 'বিজয় দিবস ক্যাম্পেইন (Draft)',
            'message' => 'প্রিয় {name}, বিজয় দিবসের শুভেচ্ছা! পছন্দের পণ্য অর্ডার করতে মেসেজ করুন।',
        ],
        [
            'key' => 'winter',
            'name' => 'শীতকালীন কালেকশন (Draft)',
            'message' => 'প্রিয় {name}, শীতের নতুন কালেকশন এসেছে! স্টক শেষ হওয়ার আগেই দেখুন।',
        ],
    ];

    private function biz(Request $request): int
    {
        return ShopContext::id($request);
    }

    public function createFestivalDrafts(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $created = 0;
        foreach (self::FESTIVALS as $fest) {
            $exists = SmsCampaign::where('business_id', $biz)
                ->where('audience_key', 'festival_'.$fest['key'])
                ->exists();
            if ($exists) {
                continue;
            }
            SmsCampaign::create([
                'business_id' => $biz,
                'name' => $fest['name'],
                'audience_key' => 'festival_'.$fest['key'],
                'audience_label' => 'Draft (select audience)',
                'message' => $fest['message'],
                'parts' => max(1, SmsPartCalculator::parts($fest['message'])),
                'status' => 'draft',
                'is_draft' => true,
                'sent_by' => $request->user()?->id,
            ]);
            $created++;
        }

        return back()->with('success', $created > 0
            ? __(':count festival draft campaigns created. Edit and confirm before sending.', ['count' => $created])
            : __('Festival drafts already exist for your shop.'));
    }

    /**
     * Generate 3 concise Bangla SMS suggestions using ONLY seller-provided facts.
     * Never invents prices, discounts, or fake promo codes.
     */
    public function suggestCopy(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'goal' => ['nullable', 'string', 'in:promo,new_arrival,winback,reminder'],
            'product_name' => ['nullable', 'string', 'max:80'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
        ]);

        $goal = $data['goal'] ?? 'promo';
        $product = trim((string) ($data['product_name'] ?? ''));
        $couponCode = strtoupper(trim((string) ($data['coupon_code'] ?? '')));
        $verifiedCoupon = null;
        if ($couponCode !== '' && Schema::hasTable('coupons')) {
            $verifiedCoupon = Coupon::where('business_id', $biz)->where('code', $couponCode)->first();
        }
        $discountClause = $verifiedCoupon ? " ({$verifiedCoupon->discountLabel()} ছাড়, Code: {$verifiedCoupon->code})" : '';
        $prodLabel = $product !== '' ? $product : 'পছন্দের পণ্য';

        $options = match ($goal) {
            'new_arrival' => [
                "প্রিয় {name}, নতুন {$prodLabel} স্টকে এসেছে! নিতে মেসেজ করুন।",
                "নতুন কালেকশন: {$prodLabel}{$discountClause}। স্টক সীমিত!",
                "প্রিয় {name}, আমাদের নতুন {$prodLabel} দেখতে রিপ্লাই দিন।",
            ],
            'winback' => [
                "অনেকদিন দেখা নেই {name}! নতুন {$prodLabel} দেখে যান{$discountClause}।",
                "প্রিয় {name}, আবার স্বাগতম! আপনার জন্য {$prodLabel} রেডি।",
                "হ্যালো {name}, অনেকদিন পর নতুন {$prodLabel} এসেছে{$discountClause}।",
            ],
            'reminder' => [
                "প্রিয় {name}, {$prodLabel} এখনো স্টকে আছে। অর্ডার করতে জানান।",
                "রিমাইন্ডার: {$prodLabel} নিতে চাইলে আজই মেসেজ করুন।",
                "প্রিয় {name}, আপনার পছন্দের {$prodLabel} শেষ হওয়ার আগেই নিন।",
            ],
            default => [
                "প্রিয় {name}, {$prodLabel} এখন পাওয়া যাচ্ছে{$discountClause}।",
                "সুখবর {name}! {$prodLabel} অর্ডার করতে রিপ্লাই করুন{$discountClause}।",
                "প্রিয় {name}, সীমিত স্টকে {$prodLabel}{$discountClause}। এখনই জানান।",
            ],
        };

        $out = [];
        foreach ($options as $text) {
            $info = SmsPartCalculator::analyze($text);
            $out[] = [
                'text' => $text,
                'encoding' => $info['encoding'],
                'units' => $info['units'],
                'parts' => max(1, $info['parts']),
            ];
        }

        return response()->json([
            'options' => $out,
            'verified_coupon' => $verifiedCoupon ? $verifiedCoupon->code : null,
            'note' => 'কোনো বানানো দাম বা ছাড় যোগ করা হয়নি। পাঠানোর আগে নিজে দেখে নিশ্চিত করুন।',
        ]);
    }
}
