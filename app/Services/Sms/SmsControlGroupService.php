<?php

namespace App\Services\Sms;

use App\Models\Order;
use App\Models\SmsCampaign;
use App\Models\SmsControlMember;
use App\Services\PhoneNormalizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Optional Control Group (Holdout) Engine for SMS Marketing (Marketing M12 Step 2).
 *
 * - Default OFF per campaign; seller can opt in (default 10%, clamped 5-30%).
 * - Deterministically selects holdout members (unbiased crc32 hash per campaign+phone).
 * - Held members are excluded from the campaign AND from OTHER marketing SMS during
 *   the hold window (never blocks transactional flows like thank-you/shipped/delivered).
 * - Computes honest lift comparing Delivered conversion rate of sent vs control group.
 * - Flags unreliable samples when control_count < 100 or total delivered orders < 10.
 */
class SmsControlGroupService
{
    /**
     * Split recipients into send vs control group. Persists control members when enabled.
     *
     * @param  array<int, array{phone: string, name?: string, customer_id?: ?int}>  $recipients
     * @return array{send_recipients: array<int, array{phone: string, name?: string, customer_id?: ?int}>, control_phones: string[]}
     */
    public function split(
        int $biz,
        SmsCampaign $campaign,
        array $recipients,
        bool $enabled,
        int $pct = 10,
        int $holdDays = 7,
    ): array {
        if (! $enabled || ! Schema::hasTable('sms_control_members')) {
            return ['send_recipients' => $recipients, 'control_phones' => []];
        }

        $pct = max(5, min(30, $pct));
        $holdDays = max(1, min(30, $holdDays));

        // Deduplicate by canonical 8801XXXXXXXXX before splitting
        $unique = [];
        foreach ($recipients as $r) {
            $phone = (string) ($r['phone'] ?? '');
            if (! PhoneNormalizer::isValidBdMobile($phone)) {
                $unique[] = ['key' => 'invalid:'.count($unique), 'phone880' => '', 'row' => $r];
                continue;
            }
            $p880 = PhoneNormalizer::to880($phone);
            if (! isset($unique[$p880])) {
                $unique[$p880] = ['key' => $p880, 'phone880' => $p880, 'row' => $r];
            }
        }

        $valid = array_values(array_filter($unique, fn ($x) => $x['phone880'] !== ''));
        $targetControl = (int) floor(count($valid) * ($pct / 100));
        if ($targetControl <= 0) {
            $campaign->update([
                'control_enabled' => true,
                'control_pct' => $pct,
                'control_count' => 0,
                'control_hold_days' => $holdDays,
            ]);

            return ['send_recipients' => $recipients, 'control_phones' => []];
        }

        // Deterministic unbiased shuffle per campaign id
        usort($valid, function ($a, $b) use ($campaign) {
            $ha = sprintf('%u', crc32($campaign->id.':'.$a['phone880']));
            $hb = sprintf('%u', crc32($campaign->id.':'.$b['phone880']));

            return strcmp($ha, $hb);
        });

        $controlSlice = array_slice($valid, 0, $targetControl);
        $controlSet = array_flip(array_column($controlSlice, 'phone880'));
        $holdUntil = Carbon::now()->addDays($holdDays);

        foreach ($controlSlice as $entry) {
            SmsControlMember::firstOrCreate(
                ['campaign_id' => $campaign->id, 'phone' => $entry['phone880']],
                [
                    'business_id' => $biz,
                    'customer_id' => isset($entry['row']['customer_id']) ? (int) $entry['row']['customer_id'] : null,
                    'hold_until' => $holdUntil,
                ],
            );
        }

        $campaign->update([
            'control_enabled' => true,
            'control_pct' => $pct,
            'control_count' => count($controlSlice),
            'control_hold_days' => $holdDays,
        ]);

        $sendRecipients = array_values(array_filter($recipients, function ($r) use ($controlSet) {
            $p880 = PhoneNormalizer::to880((string) ($r['phone'] ?? ''));

            return ! isset($controlSet[$p880]);
        }));

        return [
            'send_recipients' => $sendRecipients,
            'control_phones' => array_keys($controlSet),
        ];
    }

    /** True if this phone is currently inside an active control holdout window for the shop. */
    public function isHeld(int $biz, string $phone, ?int $excludeCampaignId = null): bool
    {
        if (! Schema::hasTable('sms_control_members')) {
            return false;
        }
        $p880 = PhoneNormalizer::to880($phone);
        if ($p880 === '') {
            return false;
        }

        return SmsControlMember::where('business_id', $biz)
            ->where('phone', $p880)
            ->where('hold_until', '>', Carbon::now())
            ->when($excludeCampaignId !== null, fn ($q) => $q->where('campaign_id', '!=', $excludeCampaignId))
            ->exists();
    }

    /**
     * Recompute control-group order counts and honest incremental lift for a campaign.
     *
     * @return array<string, mixed>|null
     */
    public function stats(SmsCampaign $campaign, int $sentCount = 0, int $sentDeliveredOrders = 0, int $sentDeliveredSalesPaisa = 0): ?array
    {
        if (! $campaign->control_enabled || ! Schema::hasTable('sms_control_members')) {
            return null;
        }

        $members = SmsControlMember::where('business_id', $campaign->business_id)
            ->where('campaign_id', $campaign->id)
            ->get();
        $controlCount = $members->count();
        if ($controlCount === 0) {
            return [
                'enabled' => true,
                'pct' => (int) $campaign->control_pct,
                'control_count' => 0,
                'control_orders' => 0,
                'control_rate' => 0.0,
                'control_sales' => 0.0,
                'sent_count' => $sentCount,
                'sent_orders' => $sentDeliveredOrders,
                'sent_rate' => $sentCount > 0 ? round(($sentDeliveredOrders / $sentCount) * 100, 2) : 0.0,
                'sent_sales' => round($sentDeliveredSalesPaisa / 100, 2),
                'lift_pct' => null,
                'lift_orders_est' => 0,
                'reliable' => false,
                'note' => 'ফল ভরসাযোগ্য হওয়ার মতো যথেষ্ট customer নেই',
            ];
        }

        $start = $campaign->started_at ? Carbon::parse($campaign->started_at) : Carbon::parse($campaign->created_at);
        $maxHold = $members->max('hold_until');
        $end = $maxHold ? Carbon::parse($maxHold) : $start->copy()->addDays((int) ($campaign->control_hold_days ?: 7));

        $allVariants = [];
        $phoneByVariant = [];
        foreach ($members as $m) {
            foreach (PhoneNormalizer::variants($m->phone) as $v) {
                $allVariants[] = $v;
                $phoneByVariant[$v] = $m->phone;
            }
        }

        $orders = Order::where('business_id', $campaign->business_id)
            ->whereIn('customer_phone', array_unique($allVariants))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end)
            ->whereNotIn('status', ['Cancelled'])
            ->get(['customer_phone', 'status', 'grand_total']);

        $byMember = [];
        $controlDeliveredOrders = 0;
        $controlDeliveredSalesPaisa = 0;
        foreach ($orders as $o) {
            $canon = $phoneByVariant[(string) $o->customer_phone] ?? PhoneNormalizer::to880((string) $o->customer_phone);
            if (! isset($byMember[$canon])) {
                $byMember[$canon] = ['ordered' => 0, 'delivered' => 0, 'sales' => 0];
            }
            $byMember[$canon]['ordered']++;
            if ($o->status === 'Delivered') {
                $byMember[$canon]['delivered']++;
                $byMember[$canon]['sales'] += (int) round((float) $o->grand_total * 100);
                $controlDeliveredOrders++;
                $controlDeliveredSalesPaisa += (int) round((float) $o->grand_total * 100);
            }
        }

        foreach ($members as $m) {
            $stat = $byMember[$m->phone] ?? ['ordered' => 0, 'delivered' => 0, 'sales' => 0];
            $m->update([
                'ordered_count' => $stat['ordered'],
                'delivered_count' => $stat['delivered'],
                'delivered_sales_paisa' => $stat['sales'],
            ]);
        }

        $sentRate = $sentCount > 0 ? $sentDeliveredOrders / $sentCount : 0.0;
        $ctrlRate = $controlDeliveredOrders / $controlCount;
        $liftPct = round(($sentRate - $ctrlRate) * 100, 2);
        $expectedWithoutSms = $sentCount * $ctrlRate;
        $liftOrdersEst = round($sentDeliveredOrders - $expectedWithoutSms, 1);
        $reliable = $controlCount >= 100 && ($controlDeliveredOrders + $sentDeliveredOrders) >= 10;

        return [
            'enabled' => true,
            'pct' => (int) $campaign->control_pct,
            'control_count' => $controlCount,
            'control_orders' => $controlDeliveredOrders,
            'control_rate' => round($ctrlRate * 100, 2),
            'control_sales' => round($controlDeliveredSalesPaisa / 100, 2),
            'sent_count' => $sentCount,
            'sent_orders' => $sentDeliveredOrders,
            'sent_rate' => round($sentRate * 100, 2),
            'sent_sales' => round($sentDeliveredSalesPaisa / 100, 2),
            'lift_pct' => $liftPct,
            'lift_orders_est' => $liftOrdersEst,
            'reliable' => $reliable,
            'note' => $reliable ? null : 'ফল ভরসাযোগ্য হওয়ার মতো যথেষ্ট customer নেই',
        ];
    }
}
