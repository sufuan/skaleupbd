<?php

namespace App\Services;

use App\Models\Business;
use App\Models\CourierMethod;
use App\Models\FinanceAccount;
use App\Models\MessageTemplate;
use App\Models\OrderSource;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BusinessProvisioner
{
    /**
     * Set up everything a brand-new shop needs: the Business row, the owner's
     * link to it, and the default per-business data (order sources, the
     * standard SMS template library, finance categories and a Cash account).
     * Mirrors what the seeders create for the demo shops.
     */
    public function provision(User $user, ?string $shopName = null): Business
    {
        if ($user->business_id) {
            $existing = Business::find($user->business_id);
            if ($existing) {
                // The user provision() is called for is always the shop's
                // owner (registration is its only caller); keep the owner
                // marker honest for shops linked before it existed.
                if (! $user->is_owner) {
                    $user->forceFill(['is_owner' => true])->save();
                }

                return $existing;
            }
        }

        // The shop's name is what the seller typed on the register form;
        // the owner's personal name is only the fallback.
        $name = trim((string) $shopName) !== '' ? trim((string) $shopName) : (string) $user->name;
        $base = Str::slug($name) ?: 'shop';
        $publicId = $base;
        $n = 1;
        while (Business::where('public_id', $publicId)->exists()) {
            $publicId = $base . '-' . (++$n);
        }

        $biz = Business::create([
            'name' => $name,
            'public_id' => $publicId,
            'owner_name' => $user->name,
            'email' => $user->email,
            // Self-registered shops start pending platform approval;
            // seeded shops take the DB default ('approved').
            'status' => 'pending',
        ]);

        $user->forceFill(['business_id' => $biz->id, 'is_owner' => true])->save();

        $this->ensureSeeds($biz);

        return $biz;
    }

    /**
     * Idempotently install the default per-business data (order sources,
     * standard templates, finance categories, Cash account). Safe to call
     * on an existing shop — used by the backfill migration for shops that
     * were created before provisioning existed.
     */
    public function ensureSeeds(Business $biz): void
    {
        $sources = [
            ['FB', 'Facebook'], ['WEB', 'Website'], ['DIRECT', 'Direct'], ['POS', 'POS (Counter Sale)'], ['UNKNOWN', 'Unknown'],
            ['INSTAGRAM', 'Instagram'], ['TIKTOK', 'TikTok'], ['WHATSAPP', 'WhatsApp'], ['EXCHANGE', 'Exchange'],
            ['MESSENGER', 'Messenger'], ['CUSTOM_SOURCE', 'Custom Source'], ['CUSTOM_SOURCE_2', 'Custom Source 2'],
            ['INCOMPLETE_ORDER', 'Incomplete Order'], ['UPSALE', 'Upsale'],
        ];
        foreach ($sources as $i => [$code, $label]) {
            OrderSource::firstOrCreate(
                ['business_id' => $biz->id, 'code' => $code],
                ['label' => $label, 'is_visible' => true, 'sort' => $i]
            );
        }

        foreach (self::TEMPLATES as $key => [$name, $body]) {
            MessageTemplate::firstOrCreate(
                ['business_id' => $biz->id, 'key' => $key],
                ['name' => $name, 'body' => $body]
            );
        }

        app(FinanceService::class)->ensureCategories($biz->id);
        FinanceAccount::firstOrCreate(
            ['business_id' => $biz->id, 'name' => 'Cash'],
            ['type' => 'cash', 'opening_balance' => 0, 'sort' => 0]
        );

        $this->ensureDefaultCourierMethod($biz);

        // M10 Work Inbox: install the 36-rule defaults for the new shop.
        app(WorkInboxService::class)->seedDefaults($biz->id);

        // M19 Pricing: every business gets a points wallet (0 balance —
        // view-only until the first pack purchase; that IS the model).
        // Guarded: this seeder is also called by the 2026_11_20 backfill
        // migration, which runs BEFORE the migration that creates the
        // wallets table — that later migration backfills wallets for
        // existing shops itself, so skipping here loses nothing.
        if (Schema::hasTable('business_wallets')) {
            app(TokenService::class)->ensureWallet($biz->id);
        }
    }

    /**
     * A shop with no courier connection cannot deliver anything: the
     * New Order form's Delivery Method list is derived from the shop's
     * own CourierMethod rows, so a brand-new shop's dropdown was empty
     * and its first order was impossible until the seller found
     * Settings -> API Connection on their own (fresh-seller blocker,
     * clean-slate Round 1 Phase 1, 2026-11-26). Every shop therefore
     * starts with one manual method — the same "Manual (Other)" a
     * seller would add by hand, carrying the shop's Business Profile
     * delivery charges — active and default. A shop that already has
     * ANY courier method is left exactly as it is.
     */
    public function ensureDefaultCourierMethod(Business $biz): void
    {
        // Guarded like the wallet seed below: ensureSeeds is also called
        // by backfill migrations, and a missing table must never break
        // a migration run.
        if (! Schema::hasTable('courier_methods')) {
            return;
        }
        if (CourierMethod::where('business_id', $biz->id)->exists()) {
            return;
        }

        $settings = app(SettingsService::class);
        CourierMethod::create([
            'business_id' => $biz->id,
            'name' => CourierMethod::LABELS['OTHERS'],
            'courier_type' => 'OTHERS',
            'credentials' => [],
            'charge_inside_dhaka' => (float) $settings->bizGet($biz->id, "business.{$biz->id}.default_delivery_cost", 'business.default_delivery_cost', 60),
            'charge_outside_dhaka' => (float) $settings->bizGet($biz->id, "business.{$biz->id}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120),
            'is_active' => true,
            'is_default' => true,
        ]);

        // Keep the shop's form-facing delivery-method list in step,
        // exactly as CourierSettingsController does after a save.
        app(DeliveryMethodList::class)->syncFromConnections($biz->id);
    }

    /** The standard template library (same texts MarketingSeeder installs). */
    private const TEMPLATES = [
        'thankyou' => ['ধন্যবাদ (নতুন order)', 'ধন্যবাদ {name}! তোমার order {invoice} পেয়েছি। শীঘ্রই confirm করে জানাচ্ছি।'],
        'reminder' => ['Reminder (confirm হয়নি)', 'তোমার order {invoice} এখনো confirm হয়নি। Confirm করতে আমাদের call করো: {phone}'],
        'advance' => ['Advance চাওয়া', 'তোমার order-এর জন্য ৳{advance} advance পাঠাও এই নম্বরে: {number}'],
        'shipping' => ['Shipping খবর', 'তোমার parcel {courier}-এ পাঠানো হয়েছে। Tracking নম্বর: {cn}'],
        'delivered' => ['Delivered ধন্যবাদ', 'তোমার order পৌঁছে গেছে! পণ্য কেমন লাগলো, এক লাইনে জানিও।'],
        'back_in_stock' => ['Stock ফিরলে খবর', 'তুমি যে {product} চেয়েছিলে, আবার stock-এ এসেছে! ফুরোনোর আগে order করো।'],
        'winback' => ['ঘুমন্ত customer offer', 'অনেকদিন দেখা নেই! শুধু তোমার জন্য 10% ছাড় — code: FEST10'],
        'post_return' => ['Return-এর পর আহ্বান', 'আগের পণ্যটা পছন্দ হয়নি বলে দুঃখিত। আমাদের নতুন collection দেখো, পছন্দ হবেই।'],
        'offer' => ['Offer (coupon-সহ)', 'শুধু তোমার জন্য {discount} ছাড়! Code: {coupon} — order করার সময় code-টা বললেই হবে।'],
        'pos_due_reminder' => ['POS বাকি রিমাইন্ডার SMS', 'প্রিয় {name}, {shop}-এ আপনার ইনভয়েস {invoice}-এ ৳{due} বাকি রয়েছে। অনুগ্রহ করে পরিশোধ করুন। যোগাযোগ: {phone}'],
    ];
}
