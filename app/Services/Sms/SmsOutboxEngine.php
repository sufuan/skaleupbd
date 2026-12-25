<?php

namespace App\Services\Sms;

use App\Jobs\ProcessSmsCampaignBatchJob;
use App\Models\SmsCampaign;
use App\Models\SmsLog;
use App\Models\SmsOutbox;
use App\Models\SmsSetting;
use App\Models\User;
use App\Services\PhoneNormalizer;
use App\Services\SmsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Unified SMS Outbox & Campaign Batch Engine (Marketing M12 Step 1).
 *
 * Every SMS path (campaign, automation, test) flows through here:
 * - Phone stored strictly in 8801XXXXXXXXX canonical format.
 * - Parts computed per recipient AFTER variable substitution via SmsPartCalculator (145 GSM-7 / 70-67 Unicode).
 * - Dual mode:
 *   - 'own': dispatches via seller's own gateway; NEVER deducts Scalenow SMS wallet balance.
 *   - 'platform' ("Scalenow SMS"): requires admin-configured rate (>0), reserves paisa atomically
 *     before sending, captures on confirmed 'sent', releases on confirmed 'failed'/'cancelled',
 *     and holds reserve on timeout ('unknown') without blind retries.
 * - Never falls back from 'own' to 'platform' or vice versa.
 * - Unique idempotency_key prevents duplicate SMS and duplicate debits on double-clicks, retries, or double crons.
 */
class SmsOutboxEngine
{
    public function __construct(
        private readonly SmsService $sms,
        private readonly SmsWalletService $wallet,
    ) {}

    public function modeFor(int $biz): string
    {
        if (Schema::hasTable('sms_settings')) {
            $mode = SmsSetting::where('business_id', $biz)->value('mode');
            if (in_array($mode, ['own', 'platform'], true)) {
                return $mode;
            }
        }
        $legacy = (string) $this->sms->setting($biz, 'sms_channel_mode', 'own');

        return in_array($legacy, ['own', 'platform'], true) ? $legacy : 'own';
    }

    /**
     * Estimate parts and cost across a list of recipients with per-recipient variable substitution.
     *
     * @param  array<int, array{phone: string, name?: string, customer_id?: ?int, product?: string}>  $recipients
     * @return array{mode: string, rate_paisa: int, platform_rate_configured: bool, available_paisa: int, total_recipients: int, sendable: int, skipped_optout: int, skipped_cap: int, skipped_invalid: int, total_parts: int, total_cost_paisa: int, sample_analysis: array}
     */
    public function estimate(int $biz, array $recipients, string $messageTemplate, array $globalVars = []): array
    {
        $mode = $this->modeFor($biz);
        $ratePaisa = $mode === 'platform' ? $this->wallet->platformRatePaisa() : 0;
        $availablePaisa = $this->wallet->availablePaisa($biz);

        $seen = [];
        $sendable = 0;
        $skippedOptout = 0;
        $skippedCap = 0;
        $skippedInvalid = 0;
        $totalParts = 0;
        $sampleText = $this->renderTemplate($messageTemplate, $globalVars + ['name' => 'Customer', 'product' => 'Product']);

        foreach ($recipients as $r) {
            $rawPhone = (string) ($r['phone'] ?? '');
            if (! PhoneNormalizer::isValidBdMobile($rawPhone)) {
                $skippedInvalid++;
                continue;
            }
            $phone880 = PhoneNormalizer::to880($rawPhone);
            if (isset($seen[$phone880])) {
                continue;
            }
            $seen[$phone880] = true;

            $skip = $this->sms->marketingSkipReason($biz, $phone880);
            if ($skip === 'dnd') {
                $skippedOptout++;
                continue;
            }
            if ($skip === 'cap' || $skip === 'control') {
                $skippedCap++;
                continue;
            }

            $finalText = $this->renderTemplate($messageTemplate, $globalVars + [
                'name' => trim((string) ($r['name'] ?? '')) ?: 'Customer',
                'product' => trim((string) ($r['product'] ?? '')) ?: '',
            ]);
            if ($sendable === 0) {
                $sampleText = $finalText;
            }
            $analysis = SmsPartCalculator::analyze($finalText);
            $totalParts += max(1, $analysis['parts']);
            $sendable++;
        }

        $totalCostPaisa = $mode === 'platform' ? $totalParts * $ratePaisa : 0;

        return [
            'mode' => $mode,
            'rate_paisa' => $ratePaisa,
            'platform_rate_configured' => $this->wallet->isPlatformRateConfigured(),
            'available_paisa' => $availablePaisa,
            'total_recipients' => count($seen) + $skippedInvalid,
            'sendable' => $sendable,
            'skipped_optout' => $skippedOptout,
            'skipped_cap' => $skippedCap,
            'skipped_invalid' => $skippedInvalid,
            'total_parts' => $totalParts,
            'total_cost_paisa' => $totalCostPaisa,
            'can_afford' => $mode === 'own' || ($ratePaisa > 0 && $availablePaisa >= $totalCostPaisa),
            'sample_analysis' => SmsPartCalculator::analyze($sampleText),
        ];
    }

    /**
     * Send a single SMS (automation, manual order SMS, or test SMS) through the unified outbox.
     * Returns ['outbox' => SmsOutbox, 'log' => SmsLog].
     */
    public function sendImmediate(
        int $biz,
        string $rawPhone,
        string $body,
        array $source,
        ?int $customerId = null,
        ?string $idempotencyKey = null,
        ?int $campaignId = null,
        bool $bypassMarketingGuards = false,
        ?string $sourceKeyOverride = null,
    ): array {
        $phone880 = PhoneNormalizer::to880($rawPhone);
        $phoneLocal = PhoneNormalizer::normalize($rawPhone);
        $sourceType = (string) ($source['type'] ?? 'automation');
        $sourceKey = (string) ($source['key'] ?? 'custom');
        $sourceLabel = (string) ($source['label'] ?? $sourceKey);
        $ref = isset($source['ref']) ? (string) $source['ref'] : null;

        // Idempotency guard: if this exact key already ran, return existing record without re-sending or re-charging!
        if ($idempotencyKey !== null && Schema::hasTable('sms_outbox')) {
            $existing = SmsOutbox::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                $log = SmsLog::where('business_id', $biz)
                    ->where('source_type', $existing->source_type)
                    ->where('source_key', $existing->campaign_id ? (string) $existing->campaign_id : ($existing->flow_key ?? $sourceKeyOverride ?? 'custom'))
                    ->whereIn('phone', PhoneNormalizer::variants($existing->phone))
                    ->latest('id')
                    ->first()
                    ?? $this->mirrorToSmsLog($existing, $sourceKeyOverride);

                return ['outbox' => $existing, 'log' => $log];
            }
        }

        $mode = $this->modeFor($biz);
        $isTest = $sourceType === 'test';
        $isMarketing = ! $bypassMarketingGuards && ! $isTest && $this->sms->isMarketing($sourceType, $sourceKey);
        $analysis = SmsPartCalculator::analyze($body);
        $parts = max(1, $analysis['parts']);
        $ratePaisa = (! $isTest && $mode === 'platform') ? $this->wallet->platformRatePaisa() : 0;
        $costPaisa = $parts * $ratePaisa;

        if (! PhoneNormalizer::isValid($rawPhone)) {
            $outbox = $this->createOutboxRow([
                'business_id' => $biz,
                'campaign_id' => $campaignId,
                'flow_key' => $sourceType === 'automation' ? $sourceKey : null,
                'source_type' => $sourceType,
                'source_label' => $sourceLabel,
                'ref' => $ref,
                'customer_id' => $customerId,
                'phone' => $phone880 ?: mb_substr($rawPhone, 0, 20),
                'final_text' => $body,
                'encoding' => $analysis['encoding'],
                'units' => $analysis['units'],
                'parts' => $parts,
                'mode' => $mode,
                'rate_paisa' => $ratePaisa,
                'cost_paisa' => 0,
                'status' => 'skipped',
                'skip_reason' => 'invalid_phone',
                'idempotency_key' => $idempotencyKey,
            ]);

            return ['outbox' => $outbox, 'log' => $this->mirrorToSmsLog($outbox, $sourceKeyOverride)];
        }

        // Check opt-out & frequency cap for marketing sends (never blocks transactional flows)
        if ($isMarketing) {
            $skip = $this->sms->marketingSkipReason($biz, $phone880, locked: true);
            if ($skip !== null) {
                $outbox = $this->createOutboxRow([
                    'business_id' => $biz,
                    'campaign_id' => $campaignId,
                    'flow_key' => $sourceType === 'automation' ? $sourceKey : null,
                    'source_type' => $sourceType,
                    'source_label' => $sourceLabel,
                    'ref' => $ref,
                    'customer_id' => $customerId,
                    'phone' => $phone880,
                    'final_text' => $body,
                    'encoding' => $analysis['encoding'],
                    'units' => $analysis['units'],
                    'parts' => $parts,
                    'mode' => $mode,
                    'rate_paisa' => $ratePaisa,
                    'cost_paisa' => 0,
                    'status' => 'skipped',
                    'skip_reason' => $skip === 'dnd' ? 'opt_out' : 'cap',
                    'idempotency_key' => $idempotencyKey,
                ]);

                return ['outbox' => $outbox, 'log' => $this->mirrorToSmsLog($outbox, $sourceKeyOverride)];
            }
        }

        // Scalenow SMS mode checks: admin rate must be configured + balance must cover cost
        if (! $isTest && $mode === 'platform') {
            if ($ratePaisa <= 0) {
                $outbox = $this->createOutboxRow([
                    'business_id' => $biz,
                    'campaign_id' => $campaignId,
                    'flow_key' => $sourceType === 'automation' ? $sourceKey : null,
                    'source_type' => $sourceType,
                    'source_label' => $sourceLabel,
                    'ref' => $ref,
                    'customer_id' => $customerId,
                    'phone' => $phone880,
                    'final_text' => $body,
                    'encoding' => $analysis['encoding'],
                    'units' => $analysis['units'],
                    'parts' => $parts,
                    'mode' => $mode,
                    'rate_paisa' => 0,
                    'cost_paisa' => 0,
                    'status' => 'failed',
                    'error_code' => 'Scalenow SMS rate is not configured by Admin yet.',
                    'idempotency_key' => $idempotencyKey,
                ]);

                return ['outbox' => $outbox, 'log' => $this->mirrorToSmsLog($outbox, $sourceKeyOverride)];
            }
        }

        // Create outbox row in 'queued' state first (enforces idempotency_key unique constraint)
        $outbox = $this->createOutboxRow([
            'business_id' => $biz,
            'campaign_id' => $campaignId,
            'flow_key' => $sourceType === 'automation' ? $sourceKey : null,
            'source_type' => $sourceType,
            'source_label' => $sourceLabel,
            'ref' => $ref,
            'customer_id' => $customerId,
            'phone' => $phone880,
            'final_text' => $body,
            'encoding' => $analysis['encoding'],
            'units' => $analysis['units'],
            'parts' => $parts,
            'mode' => $mode,
            'rate_paisa' => $ratePaisa,
            'cost_paisa' => $costPaisa,
            'status' => 'queued',
            'idempotency_key' => $idempotencyKey,
        ]);

        // Reserve funds atomically for Scalenow SMS before calling external gateway
        $reserved = false;
        if (! $isTest && $mode === 'platform' && $costPaisa > 0) {
            try {
                $this->wallet->reserve(
                    $biz,
                    $costPaisa,
                    'outbox',
                    $outbox->id,
                    "reserve:outbox:{$outbox->id}",
                    null,
                    "Reserved for {$sourceLabel}",
                );
                $reserved = true;
            } catch (RuntimeException) {
                $outbox->update([
                    'status' => 'failed',
                    'cost_paisa' => 0,
                    'error_code' => 'Not enough SMS balance',
                ]);

                return ['outbox' => $outbox->fresh(), 'log' => $this->mirrorToSmsLog($outbox->fresh(), $sourceKeyOverride)];
            }
        }

        $this->dispatchOutboxRow($outbox, $reserved, isPreReservedByCampaign: false);
        $outbox->refresh();

        return ['outbox' => $outbox, 'log' => $this->mirrorToSmsLog($outbox, $sourceKeyOverride)];
    }

    /**
     * Prepare a campaign: filter audience, optionally split control group, create outbox rows,
     * reserve total paisa atomically (for Scalenow SMS), and dispatch background batch worker.
     *
     * @param  array<int, array{phone: string, name?: string, customer_id?: ?int, product?: string}>  $recipients
     * @param  array<string, mixed>  $options
     */
    public function launchCampaign(
        int $biz,
        SmsCampaign $campaign,
        array $recipients,
        string $messageTemplate,
        array $globalVars = [],
        ?User $actor = null,
        bool $runSync = false,
        array $controlPhones = [],
    ): array {
        $mode = $this->modeFor($biz);
        $ratePaisa = $mode === 'platform' ? $this->wallet->platformRatePaisa() : 0;

        if ($mode === 'platform' && $ratePaisa <= 0) {
            throw new RuntimeException('Scalenow SMS rate is not set by Admin yet.');
        }

        $controlSet = array_flip(array_map(fn ($p) => PhoneNormalizer::to880($p), $controlPhones));
        $seen = [];
        $queuedItems = [];
        $skippedOptout = 0;
        $skippedCap = 0;
        $skippedInvalid = 0;
        $totalParts = 0;

        foreach ($recipients as $r) {
            $rawPhone = (string) ($r['phone'] ?? '');
            if (! PhoneNormalizer::isValidBdMobile($rawPhone)) {
                $skippedInvalid++;
                continue;
            }
            $phone880 = PhoneNormalizer::to880($rawPhone);
            if (isset($seen[$phone880])) {
                continue;
            }
            $seen[$phone880] = true;

            if (isset($controlSet[$phone880])) {
                continue;
            }

            $skip = $this->sms->marketingSkipReason($biz, $phone880, excludeCampaignId: $campaign->id);
            if ($skip === 'dnd') {
                $skippedOptout++;
                continue;
            }
            if ($skip === 'cap' || $skip === 'control') {
                $skippedCap++;
                continue;
            }

            $finalText = $this->renderTemplate($messageTemplate, $globalVars + [
                'name' => trim((string) ($r['name'] ?? '')) ?: 'Customer',
                'product' => trim((string) ($r['product'] ?? '')) ?: '',
            ]);
            $analysis = SmsPartCalculator::analyze($finalText);
            $parts = max(1, $analysis['parts']);
            $costPaisa = $mode === 'platform' ? $parts * $ratePaisa : 0;
            $totalParts += $parts;

            $queuedItems[] = [
                'customer_id' => isset($r['customer_id']) ? (int) $r['customer_id'] : null,
                'phone' => $phone880,
                'final_text' => $finalText,
                'encoding' => $analysis['encoding'],
                'units' => $analysis['units'],
                'parts' => $parts,
                'cost_paisa' => $costPaisa,
                'idempotency_key' => "camp:{$biz}:{$campaign->id}:{$phone880}",
            ];
        }

        $totalReservePaisa = $mode === 'platform' ? array_sum(array_column($queuedItems, 'cost_paisa')) : 0;

        if ($queuedItems === []) {
            $campaign->update([
                'mode' => $mode,
                'rate_paisa_snapshot' => $ratePaisa,
                'recipients' => 0,
                'skipped_optout' => $skippedOptout,
                'skipped_cap' => $skippedCap,
                'skipped_invalid' => $skippedInvalid,
                'status' => 'not_sent',
                'completed_at' => now(),
            ]);

            return [
                'queued' => 0,
                'reserved_paisa' => 0,
                'skipped_optout' => $skippedOptout,
                'skipped_cap' => $skippedCap,
                'skipped_invalid' => $skippedInvalid,
            ];
        }

        // Atomic reserve BEFORE enqueueing: if balance < full cost, campaign does NOT start!
        if ($mode === 'platform' && $totalReservePaisa > 0) {
            $this->wallet->reserve(
                $biz,
                $totalReservePaisa,
                'campaign',
                $campaign->id,
                "reserve:campaign:{$campaign->id}",
                $actor,
                "Reserved for campaign #{$campaign->id}: {$campaign->name}",
            );
        }

        DB::transaction(function () use ($biz, $campaign, $queuedItems, $mode, $ratePaisa, $totalReservePaisa, $skippedOptout, $skippedCap, $skippedInvalid) {
            foreach ($queuedItems as $item) {
                SmsOutbox::firstOrCreate(
                    ['idempotency_key' => $item['idempotency_key']],
                    [
                        'business_id' => $biz,
                        'campaign_id' => $campaign->id,
                        'source_type' => 'campaign',
                        'source_label' => $campaign->name,
                        'customer_id' => $item['customer_id'],
                        'phone' => $item['phone'],
                        'final_text' => $item['final_text'],
                        'encoding' => $item['encoding'],
                        'units' => $item['units'],
                        'parts' => $item['parts'],
                        'mode' => $mode,
                        'rate_paisa' => $ratePaisa,
                        'cost_paisa' => $item['cost_paisa'],
                        'status' => 'queued',
                    ],
                );
            }

            $campaign->update([
                'mode' => $mode,
                'rate_paisa_snapshot' => $ratePaisa,
                'reserved_paisa' => $totalReservePaisa,
                'recipients' => count($queuedItems),
                'skipped_optout' => $skippedOptout,
                'skipped_cap' => $skippedCap,
                'skipped_invalid' => $skippedInvalid,
                'status' => 'queued',
                'started_at' => now(),
            ]);
        });

        if ($runSync) {
            while ($this->processCampaignBatch($campaign->fresh(), 50)) {
                // drain synchronously for small immediate/test campaigns
            }
        } else {
            ProcessSmsCampaignBatchJob::dispatch($biz, $campaign->id, 25);
        }

        return [
            'queued' => count($queuedItems),
            'reserved_paisa' => $totalReservePaisa,
            'skipped_optout' => $skippedOptout,
            'skipped_cap' => $skippedCap,
            'skipped_invalid' => $skippedInvalid,
        ];
    }

    /**
     * Claim and process one batch of queued outbox rows for a campaign.
     * Returns true if more queued rows remain.
     */
    public function processCampaignBatch(SmsCampaign $campaign, int $batchSize = 25): bool
    {
        $campaign->refresh();
        if (in_array($campaign->status, ['paused', 'cancelled', 'sent', 'not_sent'], true)) {
            return false;
        }
        if ($campaign->status === 'queued') {
            $campaign->update(['status' => 'sending']);
        }

        // Claim up to $batchSize queued rows atomically under lock
        $rows = DB::transaction(function () use ($campaign, $batchSize) {
            $picked = SmsOutbox::where('business_id', $campaign->business_id)
                ->where('campaign_id', $campaign->id)
                ->where('status', 'queued')
                ->orderBy('id')
                ->limit($batchSize)
                ->lockForUpdate()
                ->get();

            if ($picked->isNotEmpty()) {
                SmsOutbox::whereIn('id', $picked->pluck('id'))->update(['status' => 'sending']);
            }

            return $picked;
        });

        foreach ($rows as $row) {
            // Re-check campaign pause/cancel state before each SMS
            $freshStatus = SmsCampaign::whereKey($campaign->id)->value('status');
            if ($freshStatus === 'paused') {
                $row->update(['status' => 'queued']);

                return false;
            }
            if ($freshStatus === 'cancelled') {
                $row->update(['status' => 'cancelled', 'skip_reason' => 'cancelled']);
                if ($row->mode === 'platform' && $row->cost_paisa > 0) {
                    $this->wallet->release($row->business_id, $row->cost_paisa, 'outbox', $row->id, "release:outbox:{$row->id}", 'Campaign cancelled');
                }

                continue;
            }

            // Re-check opt-out, control holdout & frequency cap right before sending
            $skip = $this->sms->marketingSkipReason($row->business_id, $row->phone, locked: true, excludeCampaignId: $campaign->id);
            if ($skip !== null) {
                $row->update([
                    'status' => 'skipped',
                    'skip_reason' => match ($skip) {
                        'dnd' => 'opt_out',
                        'control' => 'control_group',
                        default => 'cap',
                    },
                ]);
                if ($row->mode === 'platform' && $row->cost_paisa > 0) {
                    $this->wallet->release($row->business_id, $row->cost_paisa, 'outbox', $row->id, "release:outbox:{$row->id}", "Skipped ({$skip}) before send");
                }
                $this->mirrorToSmsLog($row->fresh());

                continue;
            }

            $this->dispatchOutboxRow($row, hasReservation: ($row->mode === 'platform' && $row->cost_paisa > 0), isPreReservedByCampaign: true);
            $this->mirrorToSmsLog($row->fresh());
        }

        $this->refreshCampaignCounters($campaign);

        $remaining = SmsOutbox::where('business_id', $campaign->business_id)
            ->where('campaign_id', $campaign->id)
            ->where('status', 'queued')
            ->exists();

        if (! $remaining) {
            $fresh = $campaign->fresh();
            if ($fresh && in_array($fresh->status, ['queued', 'sending'], true)) {
                $finalStatus = ($fresh->sent_count > 0 || $fresh->unknown_count > 0) ? 'sent' : 'not_sent';
                $fresh->update([
                    'status' => $finalStatus,
                    'completed_at' => now(),
                ]);
            }
        }

        return $remaining;
    }

    public function pauseCampaign(SmsCampaign $campaign): void
    {
        if (in_array($campaign->status, ['queued', 'sending'], true)) {
            $campaign->update(['status' => 'paused']);
        }
    }

    public function resumeCampaign(SmsCampaign $campaign): void
    {
        if ($campaign->status === 'paused') {
            $campaign->update(['status' => 'queued']);
            ProcessSmsCampaignBatchJob::dispatch($campaign->business_id, $campaign->id, 25);
        }
    }

    /** Cancel a campaign and immediately refund reserved paisa for all unsent rows. */
    public function cancelCampaign(SmsCampaign $campaign): int
    {
        $campaign->update(['status' => 'cancelled', 'completed_at' => now()]);

        $refundedPaisa = 0;
        $unsent = SmsOutbox::where('business_id', $campaign->business_id)
            ->where('campaign_id', $campaign->id)
            ->where('status', 'queued')
            ->get();

        foreach ($unsent as $row) {
            $row->update(['status' => 'cancelled', 'skip_reason' => 'cancelled']);
            if ($row->mode === 'platform' && $row->cost_paisa > 0) {
                $this->wallet->release(
                    $row->business_id,
                    $row->cost_paisa,
                    'outbox',
                    $row->id,
                    "release:outbox:{$row->id}",
                    "Cancelled campaign #{$campaign->id}",
                );
                $refundedPaisa += $row->cost_paisa;
            }
        }

        $this->refreshCampaignCounters($campaign);

        return $refundedPaisa;
    }

    private function dispatchOutboxRow(SmsOutbox $row, bool $hasReservation, bool $isPreReservedByCampaign): void
    {
        $usePlatformGateway = $row->mode === 'platform';
        $dispatch = $this->sms->dispatchRaw($row->business_id, $row->phone, $row->final_text, platform: $usePlatformGateway);

        if ($dispatch['ok']) {
            $row->update([
                'status' => 'sent',
                'provider' => $usePlatformGateway ? 'platform' : ($dispatch['provider'] ?? null),
                'provider_message_id' => $dispatch['provider_message_id'] ?? null,
                'provider_parts' => $dispatch['provider_parts'] ?? null,
                'sent_at' => now(),
                'error_code' => null,
            ]);
            if ($hasReservation && $row->cost_paisa > 0) {
                $this->wallet->capture(
                    $row->business_id,
                    $row->cost_paisa,
                    'outbox',
                    $row->id,
                    "capture:outbox:{$row->id}",
                    "Captured for outbox #{$row->id}",
                );
            }

            return;
        }

        // Timeout / unknown network outcome: DO NOT retry blindly and DO NOT release reserve yet!
        if (! empty($dispatch['timeout'])) {
            $row->update([
                'status' => 'unknown',
                'provider' => $usePlatformGateway ? 'platform' : ($dispatch['provider'] ?? null),
                'error_code' => 'Provider timeout - delivery state unknown',
            ]);

            return;
        }

        // Confirmed failure: release reserved paisa immediately so seller never loses money!
        $row->update([
            'status' => 'failed',
            'provider' => $usePlatformGateway ? 'platform' : ($dispatch['provider'] ?? null),
            'provider_message_id' => $dispatch['provider_message_id'] ?? null,
            'error_code' => isset($dispatch['error']) ? mb_substr((string) $dispatch['error'], 0, 155) : 'Provider send failed',
            'cost_paisa' => 0,
        ]);
        if ($hasReservation) {
            $origCost = (int) ($row->parts * $row->rate_paisa);
            if ($origCost > 0) {
                $this->wallet->release(
                    $row->business_id,
                    $origCost,
                    'outbox',
                    $row->id,
                    "release:outbox:{$row->id}",
                    "Refunded confirmed SMS failure #{$row->id}",
                );
            }
        }
    }

    public function refreshCampaignCounters(SmsCampaign $campaign): void
    {
        $counts = SmsOutbox::where('business_id', $campaign->business_id)
            ->where('campaign_id', $campaign->id)
            ->selectRaw("
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent_c,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_c,
                SUM(CASE WHEN status = 'unknown' THEN 1 ELSE 0 END) as unknown_c,
                SUM(CASE WHEN status = 'sent' THEN cost_paisa ELSE 0 END) as captured_p
            ")
            ->first();

        $sent = (int) ($counts->sent_c ?? 0);
        $capturedPaisa = (int) ($counts->captured_p ?? 0);

        $campaign->update([
            'recipients' => $sent,
            'sent_count' => $sent,
            'failed_count' => (int) ($counts->failed_c ?? 0),
            'unknown_count' => (int) ($counts->unknown_c ?? 0),
            'captured_paisa' => $capturedPaisa,
            'total_cost_paisa' => $capturedPaisa,
            'total_cost' => round($capturedPaisa / 100, 2),
        ]);
    }

    public function renderTemplate(string $body, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{'.$k.'}'] = (string) $v;
        }

        return strtr($body, $map);
    }

    private function createOutboxRow(array $attrs): SmsOutbox
    {
        if (! empty($attrs['idempotency_key'])) {
            return SmsOutbox::firstOrCreate(
                ['idempotency_key' => $attrs['idempotency_key']],
                $attrs,
            );
        }

        return SmsOutbox::create($attrs);
    }

    /** Mirror an outbox row into legacy sms_logs so existing reports/tests stay 100% compatible. */
    private function mirrorToSmsLog(SmsOutbox $row, ?string $sourceKeyOverride = null): SmsLog
    {
        $legacyStatus = match ($row->status) {
            'sent' => 'sent',
            'skipped' => $row->skip_reason === 'opt_out' ? 'skipped_dnd' : 'skipped_cap',
            default => 'failed',
        };

        return SmsLog::create([
            'business_id' => $row->business_id,
            'phone' => PhoneNormalizer::normalize($row->phone),
            'customer_id' => $row->customer_id,
            'source_type' => $row->source_type,
            'source_key' => $row->campaign_id ? (string) $row->campaign_id : ($row->flow_key ?? $sourceKeyOverride ?? 'custom'),
            'source_label' => $row->source_label ?? 'SMS',
            'ref' => $row->ref,
            'body' => $row->final_text,
            'parts' => $row->parts,
            'cost' => $row->status === 'sent' ? round($row->cost_paisa / 100, 2) : 0,
            'status' => $legacyStatus,
            'provider' => $row->provider,
            'provider_message_id' => $row->provider_message_id,
            'delivery_status' => $row->status === 'unknown' ? 'unknown' : $row->delivery_status,
            'error' => $row->error_code,
            'created_at' => $row->sent_at ?? now(),
        ]);
    }
}
