<?php

namespace App\Services\Ai;

use App\Models\Business;
use App\Models\Policy;
use App\Services\Ai\Pipeline\BrainRuleEngine;
use App\Services\SettingsService;

/**
 * Single Source of Truth for a seller's PUBLIC Merchant Profile & Business Policies.
 *
 * Strictly enforces a Public Information Allowlist so the Unified AI Brain ALWAYS
 * has the seller's real shop name, public phone, public address, opening hours,
 * COD/Advance Payment policy, Return/Exchange policy, and 30-minute Cancellation policy
 * across ALL channels (TikTok, Messenger, WhatsApp, Instagram) — while NEVER exposing
 * bank account numbers, gateway secrets, API keys, passwords, or internal finance data.
 */
class MerchantPublicProfileService
{
    public const DEFAULT_CANCELLATION_WINDOW_MINUTES = 30;

    public const DEFAULT_RETURN_POLICY_BN = 'পছন্দ না হলে পার্সেল হাতে পেয়ে ডেলিভারি ম্যানের সামনে চেক করে প্রযোজ্য কুরিয়ার/ডেলিভারি চার্জ দিয়ে রিটার্ন করতে পারবেন।';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly BrainRuleEngine $brainRules,
    ) {}

    /**
     * Return a strictly allowlisted public profile projection for $businessId.
     *
     * @return array{
     *     business_id: int,
     *     shop_name: string,
     *     public_phone: string,
     *     public_address: string,
     *     public_email: string,
     *     public_website: string,
     *     opening_hours: string,
     *     cod_enabled: bool,
     *     advance_required: bool,
     *     advance_amount: string,
     *     payment_policy_bn: string,
     *     return_policy_bn: string,
     *     exchange_policy_bn: string,
     *     refund_policy_bn: string,
     *     cancellation_window_minutes: int,
     *     cancellation_policy_bn: string,
     *     delivery_inside: float,
     *     delivery_outside: float
     * }
     */
    public function forBusiness(int $businessId): array
    {
        if ($businessId <= 0) {
            return $this->emptyProfile(0);
        }

        $business = Business::find($businessId);
        $training = $this->brainRules->loadTrainingProfile($businessId);
        $rawTraining = (array) $this->settings->bizGet($businessId, "ai.{$businessId}.training", 'ai.training', []);

        // Strictly allowlisted public contact fields ONLY (never bank/finance/secrets)
        $shopName = trim((string) ($business?->name ?: $this->settings->shopName($businessId)));
        $publicPhone = trim((string) ($business?->phone ?: $this->settings->shopContact($businessId, 'mobile')));
        $publicAddress = trim((string) (
            $training['shop_address']
            ?: ($business?->address ?: $this->settings->shopContact($businessId, 'address'))
        ));
        $publicEmail = trim((string) ($business?->email ?: $this->settings->get("business.{$businessId}.email", '')));
        $publicWebsite = trim((string) ($business?->website ?: $this->settings->get("business.{$businessId}.website", '')));

        $workingHoursRaw = $this->settings->bizGet($businessId, "ai.{$businessId}.working_hours", 'ai.working_hours', '');
        $openingHours = trim((string) ($training['opening_hours'] ?: (is_string($workingHoursRaw) ? $workingHoursRaw : '')));

        // Check active Policy table rows for this business (strictly tenant-scoped)
        $policyByType = [];
        if (SchemaGuard::hasTable('policies')) {
            $rows = Policy::forBusiness($businessId)
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['type', 'title', 'content', 'structured_json']);
            foreach ($rows as $row) {
                $t = strtolower(trim((string) $row->type));
                if ($t !== '' && ! isset($policyByType[$t])) {
                    $policyByType[$t] = $row;
                }
            }
        }

        // 1. Payment / COD / Advance Policy (Source of truth = Seller's own config)
        $codEnabled = (bool) ($training['cod_enabled'] ?? true);
        $advanceAmount = trim((string) ($training['advance_amount'] ?? ''));
        $advanceRequired = (! $codEnabled) || ($advanceAmount !== '' && ! preg_match('/^(?:0|০|none|no|না|নাই|lagbe\s*na|লাগবে\s*না)$/iu', $advanceAmount));

        $paymentPolicyContent = trim((string) (($policyByType['payment'] ?? null)?->content ?? ($policyByType['cod'] ?? null)?->content ?? ''));
        if ($paymentPolicyContent !== '') {
            $paymentPolicyBn = $paymentPolicyContent;
        } elseif ($codEnabled && ! $advanceRequired) {
            $paymentPolicyBn = 'না, অগ্রিম টাকা দিতে হবে না। সম্পূর্ণ ক্যাশ অন ডেলিভারিতে (COD) অর্ডার করতে পারবেন।';
        } elseif ($codEnabled && $advanceRequired) {
            $paymentPolicyBn = "ক্যাশ অন ডেলিভারি চালু আছে, তবে অর্ডার কনফার্ম করতে {$advanceAmount} অগ্রিম দিতে হবে।";
        } else {
            $paymentPolicyBn = $advanceAmount !== ''
                ? "এই শপে ক্যাশ অন ডেলিভারি চালু নেই; অগ্রিম পেমেন্ট ({$advanceAmount}) প্রযোজ্য।"
                : 'এই শপে ক্যাশ অন ডেলিভারি চালু নেই; অনুমোদিত পেমেন্ট মাধ্যমে অগ্রিম পেমেন্ট প্রযোজ্য।';
        }

        // 2. Return / Exchange / Refund Policies (distinct policies — never conflate them!)
        $returnPolicyBn = trim((string) (
            ($policyByType['return'] ?? null)?->content
            ?: ($training['return_rule'] ?? '')
        ));
        if ($returnPolicyBn === '') {
            $returnPolicyBn = self::DEFAULT_RETURN_POLICY_BN;
        }

        $exchangePolicyBn = trim((string) (
            ($policyByType['exchange'] ?? null)?->content
            ?: ($training['exchange_rule'] ?? '')
        ));

        $refundPolicyBn = trim((string) (($policyByType['refund'] ?? null)?->content ?? ''));

        // 3. Cancellation Policy & Window (seller-configurable, defaults to 30 minutes)
        $cancelWin = self::DEFAULT_CANCELLATION_WINDOW_MINUTES;
        if (isset($rawTraining['cancellation_window_minutes']) && is_numeric($rawTraining['cancellation_window_minutes'])) {
            $cancelWin = max(0, min(1440, (int) $rawTraining['cancellation_window_minutes']));
        } elseif (isset(($policyByType['cancellation'] ?? null)?->structured_json['window_minutes']) && is_numeric($policyByType['cancellation']->structured_json['window_minutes'])) {
            $cancelWin = max(0, min(1440, (int) $policyByType['cancellation']->structured_json['window_minutes']));
        }

        $customCancelPolicy = trim((string) (($policyByType['cancellation'] ?? null)?->content ?? ($rawTraining['cancellation_rule'] ?? '')));
        $cancelWinBn = strtr((string) $cancelWin, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
        $cancellationPolicyBn = $customCancelPolicy !== ''
            ? $customCancelPolicy
            : ($cancelWin > 0
                ? "অর্ডার করার পর সর্বোচ্চ {$cancelWinBn} মিনিটের মধ্যে জানালে অর্ডার ক্যানসেল করার সুযোগ থাকে। সময়সীমা পার হয়ে গেলে বা পার্সেল কুরিয়ারে চলে গেলে সরাসরি ক্যানসেল সম্ভব নয় — তবে পার্সেল হাতে পৌঁছালে ডেলিভারি ম্যানকে প্রযোজ্য কুরিয়ার চার্জ দিয়ে পার্সেলটি রিটার্ন করতে পারবেন।"
                : 'অর্ডার কনফার্ম হওয়ার পর সরাসরি ক্যানসেল করার সুযোগ নেই; পার্সেল হাতে পৌঁছালে ডেলিভারি ম্যানকে প্রযোজ্য কুরিয়ার চার্জ দিয়ে রিটার্ন করতে পারবেন।');

        return [
            'business_id' => $businessId,
            'shop_name' => $shopName,
            'public_phone' => $publicPhone,
            'public_address' => $publicAddress,
            'public_email' => $publicEmail,
            'public_website' => $publicWebsite,
            'opening_hours' => $openingHours,
            'cod_enabled' => $codEnabled,
            'advance_required' => $advanceRequired,
            'advance_amount' => $advanceAmount,
            'payment_policy_bn' => $paymentPolicyBn,
            'return_policy_bn' => $returnPolicyBn,
            'exchange_policy_bn' => $exchangePolicyBn,
            'refund_policy_bn' => $refundPolicyBn,
            'cancellation_window_minutes' => $cancelWin,
            'cancellation_policy_bn' => $cancellationPolicyBn,
            'delivery_inside' => (float) ($training['delivery_inside'] ?? 60),
            'delivery_outside' => (float) ($training['delivery_outside'] ?? 120),
        ];
    }

    /** Format the allowlisted public merchant profile for ContextBuilder (NEVER trimmed). */
    public function formatPromptSection(int $businessId, string $tone = 'friendly', string $honorific = 'auto'): string
    {
        $p = $this->forBusiness($businessId);
        $lines = [
            'Shop Name: '.($p['shop_name'] !== '' ? $p['shop_name'] : 'Shop'),
            "Tone: {$tone} | Honorific: {$honorific} | Reply Language: bn (Bengali script ONLY)",
        ];
        if ($p['public_phone'] !== '') {
            $lines[] = 'Public Shop Phone: '.$p['public_phone'];
        }
        if ($p['public_address'] !== '') {
            $lines[] = 'Public Shop Address: '.$p['public_address'];
        }
        if ($p['public_email'] !== '') {
            $lines[] = 'Public Shop Email: '.$p['public_email'];
        }
        if ($p['public_website'] !== '') {
            $lines[] = 'Public Website: '.$p['public_website'];
        }
        if ($p['opening_hours'] !== '') {
            $lines[] = 'Business Hours: '.$p['opening_hours'];
        }
        $lines[] = 'Payment / COD Policy (AUTHORITATIVE): '.$p['payment_policy_bn'];
        $lines[] = 'Return Policy (AUTHORITATIVE): '.$p['return_policy_bn'];
        if ($p['exchange_policy_bn'] !== '') {
            $lines[] = 'Exchange Policy (AUTHORITATIVE): '.$p['exchange_policy_bn'];
        }
        if ($p['refund_policy_bn'] !== '') {
            $lines[] = 'Refund Policy (AUTHORITATIVE): '.$p['refund_policy_bn'];
        }
        $lines[] = 'Cancellation Policy (AUTHORITATIVE): '.$p['cancellation_policy_bn'];
        $lines[] = 'SECURITY NOTE: Share ONLY the public shop details listed above. NEVER share bank account numbers, private finance data, API keys, or secrets.';

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private function emptyProfile(int $businessId): array
    {
        return [
            'business_id' => $businessId,
            'shop_name' => '',
            'public_phone' => '',
            'public_address' => '',
            'public_email' => '',
            'public_website' => '',
            'opening_hours' => '',
            'cod_enabled' => true,
            'advance_required' => false,
            'advance_amount' => '',
            'payment_policy_bn' => 'না, অগ্রিম টাকা দিতে হবে না। সম্পূর্ণ ক্যাশ অন ডেলিভারিতে (COD) অর্ডার করতে পারবেন।',
            'return_policy_bn' => self::DEFAULT_RETURN_POLICY_BN,
            'exchange_policy_bn' => '',
            'refund_policy_bn' => '',
            'cancellation_window_minutes' => self::DEFAULT_CANCELLATION_WINDOW_MINUTES,
            'cancellation_policy_bn' => 'অর্ডার করার পর সর্বোচ্চ ৩০ মিনিটের মধ্যে জানালে অর্ডার ক্যানসেল করার সুযোগ থাকে। সময়সীমা পার হয়ে গেলে পার্সেল হাতে পৌঁছালে ডেলিভারি ম্যানকে প্রযোজ্য কুরিয়ার চার্জ দিয়ে পার্সেলটি রিটার্ন করতে পারবেন।',
            'delivery_inside' => 60.0,
            'delivery_outside' => 120.0,
        ];
    }
}
