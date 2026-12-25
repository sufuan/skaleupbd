<?php

namespace App\Services;

use App\Services\Sms\SmsAttributionService;
use Carbon\Carbon;

/**
 * Facade kept for backward compatibility; delegates to SmsAttributionService
 * (Marketing M12 Step 2: coupon priority, dual phone matching, delivered-only
 * sales, honest cost completeness, persisted sms_attributions, control lift).
 */
class AttributionService
{
    public function __construct(private readonly SmsService $sms) {}

    public function windowDays(int $biz): int
    {
        return app(SmsAttributionService::class)->windowDays($biz);
    }

    public function report(int $biz, Carbon $from, Carbon $to): array
    {
        return app(SmsAttributionService::class)->report($biz, $from, $to);
    }
}
