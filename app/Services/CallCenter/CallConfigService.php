<?php

namespace App\Services\CallCenter;

use App\Models\CallMinutePack;
use App\Models\CallPackage;
use App\Services\PaymentGatewayService;
use App\Services\Pbx\PbxSettings;
use App\Services\SettingsService;

/**
 * Reads admin-controlled Call Center configuration from the database & settings.
 * Nothing is hardcoded in controllers or views.
 */
class CallConfigService
{
    public const DEFAULT_ANNOUNCEMENT = 'আসসালামু আলাইকুম, আপনি আমাদের দোকান থেকে অর্ডার করেছেন। কনফার্ম করতে ১ চাপুন, অর্ডার করেননি হলে ২ চাপুন।';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly PbxSettings $pbx,
    ) {}

    public function perMinuteRate(): float
    {
        return max(0.01, $this->pbx->rate());
    }

    public function installFee(): float
    {
        return max(0.0, (float) $this->settings->get('callcenter.install_fee', 300));
    }

    public function sharedNumber(): string
    {
        return $this->pbx->trunkNumber();
    }

    public function numberFee(): float
    {
        return max(0.0, (float) $this->settings->get('callcenter.number_fee', 500));
    }

    public function vatPercent(): float
    {
        return max(0.0, (float) $this->settings->get('callcenter.vat', 15));
    }

    public function minRechargeMinutes(): int
    {
        return max(0, (int) $this->settings->get('callcenter.min_recharge', 100));
    }

    public function defaultLateMinutes(): int
    {
        return max(0, (int) $this->settings->get('callcenter.default_late_minutes', 30));
    }

    /** All admin-editable Call Center settings in one payload. */
    public function adminSettings(): array
    {
        $pay = $this->paymentNumbers();

        return [
            'numFee' => $this->numberFee(),
            'install' => $this->installFee(),
            'rate' => $this->perMinuteRate(),
            'vat' => $this->vatPercent(),
            'minRech' => $this->minRechargeMinutes(),
            'bkash' => $pay['bKash'],
            'nagad' => $pay['Nagad'],
            'shared' => $this->sharedNumber(),
            'late' => $this->defaultLateMinutes(),
        ];
    }

    public function defaultAnnouncement(): string
    {
        return (string) $this->settings->get('callcenter.default_announcement', self::DEFAULT_ANNOUNCEMENT);
    }

    /**
     * Admin bKash / Nagad destination numbers.
     * Prefers callcenter.pay.{bkash|nagad}, falling back to platform PaymentGatewayService numbers.
     *
     * @return array{bKash: string, Nagad: string}
     */
    public function paymentNumbers(): array
    {
        $bkash = trim((string) $this->settings->get('callcenter.pay.bkash', ''));
        $nagad = trim((string) $this->settings->get('callcenter.pay.nagad', ''));

        if ($bkash === '' || $nagad === '') {
            foreach (app(PaymentGatewayService::class)->enabledNumbers(null) as $row) {
                if ($bkash === '' && ($row['label'] ?? '') === 'bKash') {
                    $bkash = (string) $row['number'];
                }
                if ($nagad === '' && ($row['label'] ?? '') === 'Nagad') {
                    $nagad = (string) $row['number'];
                }
            }
        }

        return [
            'bKash' => $bkash,
            'Nagad' => $nagad,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function packages(): array
    {
        return CallPackage::where('is_active', true)
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->map(fn (CallPackage $p) => [
                'id' => $p->id,
                'key' => $p->key,
                'name' => $p->name,
                'price_monthly' => $p->price_monthly !== null ? (float) $p->price_monthly : null,
                'staff_limit' => $p->staff_limit,
                'features' => array_values($p->features ?? []),
                'is_contact_only' => (bool) $p->is_contact_only,
                'is_popular' => (bool) $p->is_popular,
            ])->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function minutePacks(): array
    {
        $rate = $this->perMinuteRate();

        return CallMinutePack::where('is_active', true)
            ->orderBy('sort')
            ->orderBy('amount')
            ->get()
            ->map(function (CallMinutePack $p) use ($rate) {
                // Money audit 11: floor, never round — rounding up
                // sold minutes worth more than the pack price paid.
                $minutes = (int) floor($p->amount / $rate);

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'amount' => (float) $p->amount,
                    'minutes' => $minutes,
                    'is_featured' => (bool) $p->is_featured,
                ];
            })->all();
    }
}
